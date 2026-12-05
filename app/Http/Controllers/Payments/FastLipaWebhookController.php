<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentCallback;
use App\Services\Payments\FastLipaPaymentConfirmationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class FastLipaWebhookController extends Controller
{
    public function handle(
        Request $request,
        FastLipaPaymentConfirmationService $confirmation
    ): JsonResponse {
        /*
         * 1. Verify webhook signature against the original raw body.
         */
        $secret = config('services.fastlipa.webhook_secret');

        if (!$secret) {
            Log::critical('FastLipa webhook secret is not configured.');

            return response()->json([
                'success' => false,
                'message' => 'Webhook is not configured.',
            ], 503);
        }

        $signature = $request->header('X-FastLipa-Signature');

        if (
            !$signature ||
            !str_starts_with($signature, 'sha256=')
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Missing or invalid signature.',
            ], 401);
        }

        $rawBody = $request->getContent();

        $expectedSignature = 'sha256=' . hash_hmac(
            'sha256',
            $rawBody,
            $secret
        );

        if (!hash_equals($expectedSignature, $signature)) {
            Log::warning('FastLipa webhook signature verification failed.');

            return response()->json([
                'success' => false,
                'message' => 'Invalid signature.',
            ], 401);
        }

        /*
         * 2. Validate callback structure.
         */
        $payload = $request->json()->all();
        $event = $payload['event'] ?? null;
        $data = $payload['data'] ?? null;

        if (!is_array($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid webhook data.',
            ], 422);
        }

        $tranId = $data['tranid'] ?? $data['tranID'] ?? null;
        $reference = $data['reference'] ?? null;
        $callbackStatus = strtoupper(
            (string) ($data['payment_status'] ?? '')
        );

        if (
            !is_string($tranId) ||
            $tranId === '' ||
            !is_string($reference) ||
            $reference === '' ||
            !in_array($event, [
                'payment.completed',
                'payment.cancelled',
            ], true)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid callback payload.',
            ], 422);
        }

        if (
            ($event === 'payment.completed' && $callbackStatus !== 'COMPLETED') ||
            (
                $event === 'payment.cancelled' &&
                !in_array($callbackStatus, ['CANCELLED', 'FAILED'], true)
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Callback status does not match event.',
            ], 422);
        }

        /*
         * 3. Deterministic callback ID protects against duplicate delivery.
         */
        $eventId = $payload['event_id']
            ?? ($tranId . ':' . $event . ':' . $callbackStatus);

        if (
            !is_string($eventId) ||
            $eventId === '' ||
            strlen($eventId) > 255
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid event ID.',
            ], 422);
        }

        /*
         * 4. Match callback reference to our internal payment reference.
         */
        $payment = Payment::query()
            ->where('provider', 'fastlipa')
            ->where('internal_reference', $reference)
            ->first();

        $callback = PaymentCallback::firstOrCreate(
            [
                'provider' => 'fastlipa',
                'event_id' => $eventId,
            ],
            [
                'payment_id' => $payment?->id,
                'reference' => $reference,
                'payload' => $payload,
                'signature_verified' => true,
                'processing_status' => 'pending',
            ]
        );

        if (!$payment) {
            $callback->update([
                'processing_status' => 'failed',
            ]);

            Log::warning('FastLipa callback has no matching payment.', [
                'reference' => $reference,
                'tranid' => $tranId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment reference not found.',
            ], 404);
        }

        /*
         * 5. Protect against a transaction ID being assigned to another payment.
         */
        $anotherPayment = Payment::query()
            ->where('provider', 'fastlipa')
            ->where('provider_reference', $tranId)
            ->where('id', '!=', $payment->id)
            ->exists();

        if ($anotherPayment) {
            $callback->update([
                'processing_status' => 'failed',
            ]);

            Log::critical(
                'FastLipa transaction ID belongs to another payment.',
                [
                    'reference' => $reference,
                    'tranid' => $tranId,
                ]
            );

            return response()->json([
                'success' => false,
                'message' => 'Transaction reference conflict.',
            ], 409);
        }

        /*
         * 6. One confirmation path for both webhook and reconciliation.
         *
         * This independently checks transaction ID, amount and final status
         * with FastLipa before changing financial records.
         */
        try {
            $result = $confirmation->confirm(
                $payment->fresh(),
                $tranId,
                $event
            );

            if (!($result['success'] ?? false)) {
                $callback->update([
                    'processing_status' => 'failed',
                ]);

                Log::warning('FastLipa webhook could not confirm payment.', [
                    'reference' => $reference,
                    'tranid' => $tranId,
                    'verification_status' => $result['status'] ?? 'unknown',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Payment verification is not complete.',
                    'status' => $result['status'] ?? 'verification_failed',
                ], 503);
            }

            /*
             * A completed event must result in a confirmed payment.
             * Network fulfillment may still be pending; that does not
             * invalidate the confirmed financial transaction.
             */
            if (
                $event === 'payment.completed' &&
                !($result['payment_confirmed'] ?? false)
            ) {
                $callback->update([
                    'processing_status' => 'failed',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Payment has not been confirmed.',
                ], 503);
            }

            $callback->update([
                'payment_id' => $payment->id,
                'signature_verified' => true,
                'processing_status' => 'processed',
                'processed_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Callback processed successfully.',
                'payment_status' => $result['payment_status'] ?? null,
                'fulfillment_status' => $result['status'] ?? null,
            ]);
        } catch (Throwable $exception) {
            $callback->update([
                'processing_status' => 'failed',
            ]);

            Log::error('FastLipa webhook processing failed.', [
                'reference' => $reference,
                'tranid' => $tranId,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment verification or processing failed.',
            ], 503);
        }
    }
}
