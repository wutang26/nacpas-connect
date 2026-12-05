<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class FastLipaPaymentConfirmationService
{
    public function __construct(
        private FastLipaService $fastLipa,
        private FastLipaNetworkFulfillment $networkFulfillment,
    ) {
    }

    /**
     * Verify the transaction directly with FastLipa.
     *
     * $expectedEvent is used by webhooks to ensure the gateway's
     * independently verified status matches the received event.
     */
    public function confirm(
        Payment $payment,
        string $tranId,
        ?string $expectedEvent = null
    ): array {
        if (
            $payment->provider !== 'fastlipa' ||
            $tranId === '' ||
            !$payment->provider_reference ||
            !hash_equals((string) $payment->provider_reference, $tranId)
        ) {
            return $this->failure('transaction_reference_mismatch');
        }

        $result = $this->fastLipa->transactionStatus($tranId);
        $body = $result['body'] ?? null;
        $data = is_array($body) ? ($body['data'] ?? null) : null;

        if (!($result['successful'] ?? false) || !is_array($data)) {
            return $this->failure('gateway_unavailable');
        }

        $verifiedTranId = $data['tranid'] ?? $data['tranID'] ?? null;
        $verifiedStatus = strtoupper(
            (string) ($data['payment_status'] ?? '')
        );
        $verifiedAmount = $data['amount'] ?? null;

        if (
            !is_string($verifiedTranId) ||
            !hash_equals($tranId, $verifiedTranId)
        ) {
            return $this->failure('transaction_id_mismatch');
        }

        if (
            !is_numeric($verifiedAmount) ||
            !is_finite((float) $verifiedAmount)
        ) {
            return $this->failure('invalid_gateway_amount');
        }

        $gatewayCents = (int) round((float) $verifiedAmount * 100);
        $localCents = (int) round((float) $payment->amount * 100);

        if ($gatewayCents !== $localCents) {
            return $this->failure('amount_mismatch');
        }

        if (!in_array($verifiedStatus, [
            'COMPLETED',
            'PENDING',
            'CANCELLED',
            'FAILED',
        ], true)) {
            return $this->failure('unknown_gateway_status');
        }

        if (
            $expectedEvent === 'payment.completed' &&
            $verifiedStatus !== 'COMPLETED'
        ) {
            return $this->failure('event_status_mismatch');
        }

        if (
            $expectedEvent === 'payment.cancelled' &&
            !in_array($verifiedStatus, ['CANCELLED', 'FAILED'], true)
        ) {
            return $this->failure('event_status_mismatch');
        }

        if ($verifiedStatus === 'PENDING') {
            return [
                'success' => true,
                'payment_confirmed' => false,
                'payment_status' => 'pending',
                'fulfillment_success' => false,
                'status' => 'pending',
            ];
        }

        DB::transaction(function () use (
            $payment,
            $tranId,
            $verifiedStatus,
            $verifiedAmount
        ): void {
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if (
                $lockedPayment->provider !== 'fastlipa' ||
                (
                    $lockedPayment->provider_reference &&
                    !hash_equals(
                        (string) $lockedPayment->provider_reference,
                        $tranId
                    )
                )
            ) {
                throw new RuntimeException(
                    'Payment is linked to another FastLipa transaction.'
                );
            }

            $anotherPayment = Payment::query()
                ->where('provider', 'fastlipa')
                ->where('provider_reference', $tranId)
                ->where('id', '!=', $lockedPayment->id)
                ->exists();

            if ($anotherPayment) {
                throw new RuntimeException(
                    'FastLipa transaction ID belongs to another payment.'
                );
            }

            $subscription = Subscription::query()
                ->lockForUpdate()
                ->findOrFail($lockedPayment->subscription_id);

            if ($verifiedStatus === 'COMPLETED') {
                if ($lockedPayment->status === 'successful') {
                    $metadata = $lockedPayment->metadata ?? [];

                    if (!($metadata['verified_by_fastlipa'] ?? false)) {
                        throw new RuntimeException(
                            'Successful payment lacks FastLipa verification metadata.'
                        );
                    }

                    // Idempotency: never reactivate or extend an existing subscription.
                    return;
                }

                if ($lockedPayment->status !== 'pending') {
                    throw new RuntimeException(
                        'A non-pending payment cannot be activated.'
                    );
                }

                if (
                    $subscription->status !== 'pending' ||
                    (int) $subscription->duration_minutes <= 0
                ) {
                    throw new RuntimeException(
                        'Subscription is not eligible for activation.'
                    );
                }

                $now = now();

                $subscription->update([
                    'status' => 'active',
                    'starts_at' => $now,
                    'expires_at' => $now->copy()->addMinutes(
                        (int) $subscription->duration_minutes
                    ),
                    'activated_at' => $now,
                ]);

                $metadata = $lockedPayment->metadata ?? [];

                $metadata = array_merge($metadata, [
                    'payment_initiated' => true,
                    'initiation_state' => 'completed',
                    'verified_by_fastlipa' => true,
                    'verified_payment_status' => 'COMPLETED',
                    'verified_transaction' => [
                        'tranid' => $tranId,
                        'payment_status' => 'COMPLETED',
                        'amount' => (string) $verifiedAmount,
                        'verified_at' => $now->toISOString(),
                    ],
                ]);

                $lockedPayment->update([
                    'status' => 'successful',
                    'provider_reference' => $tranId,
                    'paid_at' => $now,
                    'metadata' => $metadata,
                ]);

                return;
            }

            // A cancellation can never downgrade a successful payment.
            if (
                in_array($verifiedStatus, ['CANCELLED', 'FAILED'], true) &&
                $lockedPayment->status === 'pending'
            ) {
                $metadata = $lockedPayment->metadata ?? [];

                $metadata = array_merge($metadata, [
                    'initiation_state' => strtolower($verifiedStatus),
                    'verified_by_fastlipa' => true,
                    'verified_payment_status' => $verifiedStatus,
                ]);

                $lockedPayment->update([
                    'status' => 'failed',
                    'provider_reference' => $tranId,
                    'metadata' => $metadata,
                ]);

                if ($subscription->status === 'pending') {
                    $subscription->update([
                        'status' => 'cancelled',
                    ]);
                }
            }
        }, 3);

        if ($verifiedStatus !== 'COMPLETED') {
            return [
                'success' => true,
                'payment_confirmed' => false,
                'payment_status' => 'failed',
                'fulfillment_success' => false,
                'status' => strtolower($verifiedStatus),
            ];
        }

        /*
         * Financial confirmation has committed.
         * Network failure must not undo or downgrade the payment.
         */
        $confirmedPayment = $payment->fresh();

        try {
            $fulfillment = $this->networkFulfillment->fulfill(
                $confirmedPayment
            );

            $fulfillmentSuccess = (bool) ($fulfillment['success'] ?? false);
            $fulfillmentStatus = $fulfillment['status'] ?? 'unknown';

            if (!$fulfillmentSuccess) {
                Log::warning(
                    'FastLipa payment confirmed; network fulfillment remains incomplete.',
                    [
                        'payment_id' => $confirmedPayment->id,
                        'internal_reference' => $confirmedPayment->internal_reference,
                        'provider_reference' => $tranId,
                        'fulfillment_status' => $fulfillmentStatus,
                    ]
                );
            }

            return [
                'success' => true,
                'payment_confirmed' => true,
                'payment_status' => 'successful',
                'fulfillment_success' => $fulfillmentSuccess,
                'status' => $fulfillmentSuccess
                    ? 'payment_confirmed_and_fulfilled'
                    : 'payment_confirmed_fulfillment_pending',
                'fulfillment' => $fulfillment,
            ];
        } catch (Throwable $exception) {
            Log::error(
                'FastLipa payment confirmed but network fulfillment threw an exception.',
                [
                    'payment_id' => $confirmedPayment->id,
                    'provider_reference' => $tranId,
                    'error' => $exception->getMessage(),
                ]
            );

            return [
                'success' => true,
                'payment_confirmed' => true,
                'payment_status' => 'successful',
                'fulfillment_success' => false,
                'status' => 'payment_confirmed_fulfillment_pending',
            ];
        }
    }

    private function failure(string $status): array
    {
        return [
            'success' => false,
            'payment_confirmed' => false,
            'payment_status' => null,
            'fulfillment_success' => false,
            'status' => $status,
        ];
    }
}
