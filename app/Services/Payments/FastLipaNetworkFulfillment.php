<?php

namespace App\Services\Payments;

use App\Models\NetworkCredential;
use App\Models\NetworkIntegration;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\WifiPortalContext;
use App\Services\Network\DeviceClaimService;
use App\Services\Network\NetworkCommandService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class FastLipaNetworkFulfillment
{
    public function __construct(
        private DeviceClaimService $deviceClaimService,
        private NetworkCommandService $networkCommandService,
    ) {
    }

    /**
     * Fulfil a payment that FastLipa has independently verified.
     *
     * Financial payment status is never changed by this service.
     */
    public function fulfill(Payment $payment): array
    {
        try {
            return DB::transaction(function () use ($payment) {
                $lockedPayment = Payment::query()
                    ->lockForUpdate()
                    ->findOrFail($payment->id);

                if (
                    $lockedPayment->provider !== 'fastlipa' ||
                    $lockedPayment->status !== 'successful' ||
                    ! $lockedPayment->paid_at
                ) {
                    return [
                        'success' => false,
                        'status' => 'payment_not_verified',
                    ];
                }

                $metadata = $lockedPayment->metadata ?? [];

                if (! ($metadata['verified_by_fastlipa'] ?? false)) {
                    return [
                        'success' => false,
                        'status' => 'payment_not_verified',
                    ];
                }

                $subscription = Subscription::query()
                    ->whereKey($lockedPayment->subscription_id)
                    ->lockForUpdate()
                    ->first();

                $pendingSubscription = $subscription
                    && $subscription->status === 'pending'
                    && ! $subscription->starts_at
                    && ! $subscription->expires_at
                    && (int) $subscription->duration_minutes > 0;

                $activeSubscription = $subscription
                    && $subscription->status === 'active'
                    && $subscription->expires_at
                    && $subscription->expires_at->isFuture();

                if (! $pendingSubscription && ! $activeSubscription) {
                    return [
                        'success' => false,
                        'status' => 'subscription_unavailable',
                    ];
                }

                $context = WifiPortalContext::query()
                    ->where('payment_id', $lockedPayment->id)
                    ->where('subscription_id', $subscription->id)
                    ->where('site_id', $subscription->site_id)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (! $context) {
                    return [
                        'success' => false,
                        'status' => 'portal_context_missing',
                    ];
                }

                if (
                    $context->authorization_status === 'authorized' &&
                    $context->wifi_session_id
                ) {
                    return [
                        'success' => true,
                        'status' => 'authorized',
                        'wifi_session_id' => $context->wifi_session_id,
                    ];
                }

                /*
                 * Do not dispatch another Omada request when one is
                 * already queued, running, or has an uncertain outcome.
                 */
                if (in_array($context->authorization_status, [
                    'queued',
                    'authorizing',
                    'unknown',
                ], true)) {
                    return [
                        'success' => true,
                        'status' => $context->authorization_status,
                        'wifi_session_id' => $context->wifi_session_id,
                    ];
                }

                /*
                 * A failed authorization requires a deliberate,
                 * separately controlled retry. Duplicate callbacks
                 * must never reset and resend it automatically.
                 */
                if ($context->authorization_status === 'failed') {
                    return [
                        'success' => false,
                        'status' => 'authorization_failed',
                        'wifi_session_id' => $context->wifi_session_id,
                    ];
                }

                if ($context->authorization_status !== 'not_started') {
                    return [
                        'success' => false,
                        'status' => 'authorization_state_invalid',
                    ];
                }

                if (
                    $context->context_status !== 'attached' ||
                    ! $context->client_mac ||
                    ! $context->client_ip ||
                    ! $context->expires_at ||
                    ! $context->expires_at->isFuture()
                ) {
                    $context->update([
                        'authorization_status' => 'failed',
                        'last_error' => 'Attached portal context is incomplete or expired.',
                    ]);

                    return [
                        'success' => false,
                        'status' => 'portal_context_incomplete_or_expired',
                    ];
                }

                $provider = $context->provider ?: 'omada';

                if ($provider === 'mikrotik') {
                    $integration = NetworkIntegration::query()
                        ->whereKey($context->network_integration_id)
                        ->where('site_id', $subscription->site_id)
                        ->where('provider', 'mikrotik')
                        ->where('status', 'active')
                        ->where('router_device_id', $context->device_id)
                        ->first();

                    if (
                        ! $context->identity_verified_at ||
                        ! $context->device_id ||
                        ! $integration
                    ) {
                        $context->update([
                            'authorization_status' => 'failed',
                            'last_error' => 'MikroTik client identity or router integration binding is not verified.',
                        ]);

                        return [
                            'success' => false,
                            'status' => 'mikrotik_identity_not_verified',
                        ];
                    }
                } elseif ($provider === 'omada') {
                    if (
                        ! $context->ap_mac ||
                        ! $context->ssid_name ||
                        $context->radio_id === null ||
                        trim((string) $context->radio_id) === '' ||
                        ! $context->controller_site_id ||
                        ! $context->redirect_url
                    ) {
                        $context->update([
                            'authorization_status' => 'failed',
                            'last_error' => 'Attached Omada portal context is incomplete.',
                        ]);

                        return [
                            'success' => false,
                            'status' => 'portal_context_incomplete',
                        ];
                    }

                    $integration = NetworkIntegration::query()
                        ->where('site_id', $subscription->site_id)
                        ->where('provider', 'omada')
                        ->where('status', 'active')
                        ->first();

                    if (! $integration) {
                        $context->update([
                            'authorization_status' => 'failed',
                            'last_error' => 'Active Omada integration was not found.',
                        ]);

                        return [
                            'success' => false,
                            'status' => 'omada_integration_unavailable',
                        ];
                    }

                    $settings = $integration->settings ?? [];
                    $controllerId = $settings['controller_id'] ?? null;

                    $configuredControllerSite = $integration->controller_site_id
                        ?: ($settings['controller_site_id'] ?? null);

                    $controllerUrl = parse_url(
                        (string) $integration->controller_url
                    );

                    if (
                        empty($controllerId) ||
                        ! is_array($controllerUrl) ||
                        strtolower($controllerUrl['scheme'] ?? '') !== 'https' ||
                        empty($controllerUrl['host']) ||
                        (
                            $configuredControllerSite &&
                            ! hash_equals(
                                (string) $configuredControllerSite,
                                (string) $context->controller_site_id
                            )
                        )
                    ) {
                        $context->update([
                            'authorization_status' => 'failed',
                            'last_error' => 'Omada controller configuration is incomplete or does not match the portal context.',
                        ]);

                        return [
                            'success' => false,
                            'status' => 'omada_configuration_invalid',
                        ];
                    }

                    $hasOperatorCredential = NetworkCredential::query()
                        ->where('site_id', $subscription->site_id)
                        ->where('provider', 'omada')
                        ->where('credential_type', 'hotspot_operator')
                        ->where('status', 'active')
                        ->whereNotNull('username')
                        ->whereNotNull('secret')
                        ->exists();

                    if (! $hasOperatorCredential) {
                        $context->update([
                            'authorization_status' => 'failed',
                            'last_error' => 'Active Omada hotspot operator credentials were not found.',
                        ]);

                        return [
                            'success' => false,
                            'status' => 'omada_credentials_missing',
                        ];
                    }
                } else {
                    $context->update([
                        'authorization_status' => 'failed',
                        'last_error' => 'Unsupported network provider for this portal context.',
                    ]);

                    return [
                        'success' => false,
                        'status' => 'unsupported_network_provider',
                    ];
                }

                try {
                    $wifiSession = $this->deviceClaimService
                        ->claimForVerifiedPayment(
                            $lockedPayment,
                            $subscription,
                            $context->client_mac,
                            $context->client_ip,
                            $integration->provider === 'mikrotik'
                                ? (int) $integration->router_device_id
                                : null,
                        );
                } catch (InvalidArgumentException $exception) {
                    $context->update([
                        'authorization_status' => 'failed',
                        'last_error' => $exception->getMessage(),
                    ]);

                    return [
                        'success' => false,
                        'status' => 'device_claim_failed',
                    ];
                }

                $context->update([
                    'wifi_session_id' => $wifiSession->id,
                    'context_status' => 'attached',
                    'authorization_status' => 'queued',
                    'last_error' => null,
                ]);

                $command = $integration->provider === 'mikrotik'
                    ? $this->networkCommandService->provisionHotspotUser(
                        $integration,
                        $wifiSession
                    )
                    : $this->networkCommandService->authorizeClient(
                        $integration,
                        $wifiSession
                    );

                return [
                    'success' => true,
                    'status' => 'queued',
                    'wifi_session_id' => $wifiSession->id,
                    'network_command_id' => $command->id,
                    'network_command_status' => $command->status,
                ];
            }, 3);
        } catch (Throwable $exception) {
            report($exception);

            /*
             * Keep payment successful. Record the network failure separately.
             */
            try {
                WifiPortalContext::query()
                    ->where('payment_id', $payment->id)
                    ->where('subscription_id', $payment->subscription_id)
                    ->where('authorization_status', 'not_started')
                    ->update([
                        'authorization_status' => 'failed',
                        'last_error' => 'Network fulfillment could not be completed. Check application logs.',
                        'updated_at' => now(),
                    ]);
            } catch (Throwable $recordException) {
                report($recordException);
            }

            return [
                'success' => false,
                'status' => 'network_fulfillment_error',
            ];
        }
    }
}
