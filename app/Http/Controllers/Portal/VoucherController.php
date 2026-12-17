<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\NetworkCredential;
use App\Models\NetworkIntegration;
use App\Models\Site;
use App\Models\VoucherRedemption;
use App\Models\WifiPortalContext;
use App\Services\Network\DeviceClaimService;
use App\Services\Network\NetworkCommandService;
use App\Services\Vouchers\VoucherRedemptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class VoucherController extends Controller
{
    public function redeem(
        Request $request,
        Site $site,
        VoucherRedemptionService $redemptionService,
        DeviceClaimService $deviceClaimService,
        NetworkCommandService $networkCommandService
    ): RedirectResponse {
        abort_if(
            $site->status !== 'active' ||
            $site->organization?->status !== 'active',
            404
        );

        $validated = $request->validate([
            'voucher_code' => ['required', 'string', 'max:40'],
            'phone' => ['required', 'string', 'max:30'],
            'context_token' => ['nullable', 'string', 'uuid'],
        ]);

        /*
         * The token is accepted only when it belongs to this exact
         * Laravel browser session and this site.
         *
         * Never accept a MAC address or IP address from the form.
         */
        $sessionId = $request->session()->getId();

        if (! is_string($sessionId) || $sessionId === '') {
            throw ValidationException::withMessages([
                'voucher_code' =>
                    'Session ya portal haijatambulika. Tafadhali fungua upya ukurasa wa WiFi.',
            ]);
        }

        $sessionHash = hash('sha256', $sessionId);

        $sessionKey = "wifi_portal_context_token:{$site->id}";

        $submittedToken = ($validated['context_token'] ?? null)
            ?: $request->session()->get($sessionKey);

        $contextQuery = WifiPortalContext::query()
            ->where('session_hash', $sessionHash)
            ->where('site_id', $site->id)
            ->where('context_status', 'captured')
            ->where('authorization_status', 'not_started')
            ->where('expires_at', '>', now())
            ->whereNotNull('client_mac')
            ->whereNotNull('client_ip');

        $context = null;

        // First choice: token submitted by the portal form or saved in session.
        if (is_string($submittedToken) && $submittedToken !== '') {
            $context = (clone $contextQuery)
                ->where('context_token', $submittedToken)
                ->first();
        }

        // Recovery: latest valid context belonging to this same session and site.
        if (! $context) {
            $context = (clone $contextQuery)
                ->latest('id')
                ->first();
        }

        if (! $context) {
            throw ValidationException::withMessages([
                'voucher_code' =>
                    'Kifaa chako hakijatambuliwa na mfumo wa WiFi. Tafadhali fungua upya ukurasa wa portal ukiwa umeunganishwa kwenye WiFi.',
            ]);
        }

        // Restore the valid token so subsequent portal requests use the same context.
        $request->session()->put($sessionKey, $context->context_token);

        $provider = $context->provider ?: 'omada';

        if ($provider === 'mikrotik') {
            $integration = NetworkIntegration::query()
                ->whereKey($context->network_integration_id)
                ->where('site_id', $site->id)
                ->where('provider', 'mikrotik')
                ->where('status', 'active')
                ->where('router_device_id', $context->device_id)
                ->first();

            if (
                ! $context->identity_verified_at ||
                ! $context->device_id ||
                ! $integration
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' =>
                        'Router bado haijathibitisha kifaa chako. Subiri uthibitisho kisha ujaribu tena.',
                ]);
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
                throw ValidationException::withMessages([
                    'voucher_code' =>
                        'Taarifa za Omada hazijakamilika. Tafadhali fungua upya ukurasa wa WiFi.',
                ]);
            }

            $integration = NetworkIntegration::query()
                ->where('site_id', $site->id)
                ->where('provider', 'omada')
                ->where('status', 'active')
                ->latest('id')
                ->first();

            if (! $integration) {
                throw ValidationException::withMessages([
                    'voucher_code' =>
                        'Huduma ya kuunganisha kifaa haipatikani kwa sasa. Voucher yako haijatumika.',
                ]);
            }

            $settings = $integration->settings ?? [];
            $controllerId = $settings['controller_id'] ?? null;

            $configuredControllerSite = $integration->controller_site_id
                ?: ($settings['controller_site_id'] ?? null);

            if (
                empty($controllerId) ||
                ! is_string($integration->controller_url) ||
                ! str_starts_with($integration->controller_url, 'https://') ||
                (
                    $configuredControllerSite &&
                    ! hash_equals(
                        (string) $configuredControllerSite,
                        (string) $context->controller_site_id
                    )
                )
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' =>
                        'Mipangilio ya kuunganisha WiFi haijakamilika. Voucher yako haijatumika.',
                ]);
            }

            $hasOperatorCredential = NetworkCredential::query()
                ->where('site_id', $site->id)
                ->where('provider', 'omada')
                ->where('credential_type', 'hotspot_operator')
                ->where('status', 'active')
                ->whereNotNull('username')
                ->whereNotNull('secret')
                ->exists();

            if (! $hasOperatorCredential) {
                throw ValidationException::withMessages([
                    'voucher_code' =>
                        'Taarifa za kuingia kwenye Omada hazijakamilika. Voucher yako haijatumika.',
                ]);
            }
        } else {
            throw ValidationException::withMessages([
                'voucher_code' =>
                    'Aina ya mtandao haijaungwa mkono kwa portal hii.',
            ]);
        }

        try {
            $result = DB::transaction(function () use (
                $site,
                $validated,
                $redemptionService,
                $deviceClaimService,
                $networkCommandService,
                $context,
                $integration,
                $sessionHash
            ) {
                /*
                 * Recheck ownership and validity while holding the row lock.
                 * This prevents a stale or already-consumed context being used.
                 */
                $lockedContext = WifiPortalContext::query()
                    ->whereKey($context->id)
                    ->where('site_id', $site->id)
                    ->where('session_hash', $sessionHash)
                    ->where('context_status', 'captured')
                    ->where('authorization_status', 'not_started')
                    ->where('expires_at', '>', now())
                    ->whereNotNull('client_mac')
                    ->whereNotNull('client_ip')
                    ->lockForUpdate()
                    ->first();

                if (! $lockedContext) {
                    throw new InvalidArgumentException(
                        'Portal context is no longer available. Reload the WiFi portal.'
                    );
                }

                if ($lockedContext->provider === 'mikrotik') {
                    if (
                        ! $lockedContext->identity_verified_at ||
                        (int) $lockedContext->network_integration_id !== (int) $integration->id ||
                        (int) $lockedContext->device_id !== (int) $integration->router_device_id
                    ) {
                        throw new InvalidArgumentException(
                            'MikroTik has not verified this client or its router binding changed.'
                        );
                    }
                } elseif (
                    ($lockedContext->provider ?: 'omada') !== 'omada' ||
                    ! $lockedContext->ap_mac ||
                    ! $lockedContext->ssid_name ||
                    $lockedContext->radio_id === null ||
                    trim((string) $lockedContext->radio_id) === '' ||
                    ! $lockedContext->controller_site_id ||
                    ! $lockedContext->redirect_url
                ) {
                    throw new InvalidArgumentException(
                        'Omada portal context is incomplete or invalid.'
                    );
                }

                // Internal NACPASI voucher redemption. No Omada voucher creation.
                $redemption = $redemptionService->redeem(
                    $site,
                    $validated['voucher_code'],
                    $validated['phone']
                );

                $subscription = $redemption['subscription'];

                // Claim the client using its trusted portal identity and router binding.
                $wifiSession = $deviceClaimService->claim(
                    $redemption['access_token'],
                    $lockedContext->client_mac,
                    $lockedContext->client_ip,
                    ($lockedContext->provider ?: 'omada') === 'mikrotik'
                        ? (int) $lockedContext->device_id
                        : null
                );

                $voucherRedemption = VoucherRedemption::query()
                    ->where('subscription_id', $subscription->id)
                    ->lockForUpdate()
                    ->first();

                if (! $voucherRedemption) {
                    throw new InvalidArgumentException(
                        'Voucher redemption record could not be linked.'
                    );
                }

                $voucherRedemption->update([
                    'wifi_session_id' => $wifiSession->id,
                    'client_mac' => $wifiSession->client_mac,
                    'client_ip' => $wifiSession->client_ip,
                ]);

                $lockedContext->update([
                    'subscription_id' => $subscription->id,
                    'wifi_session_id' => $wifiSession->id,
                    'context_status' => 'attached',
                    'authorization_status' => 'queued',
                    'last_error' => null,
                ]);

                // Provision MikroTik HotSpot credentials or authorize through Omada.
                $command = $integration->provider === 'mikrotik'
                    ? $networkCommandService->provisionHotspotUser(
                        $integration,
                        $wifiSession
                    )
                    : $networkCommandService->authorizeClient(
                        $integration,
                        $wifiSession
                    );

                return [
                    'subscription' => $subscription,
                    'access_token' => $redemption['access_token'],
                    'command' => $command,
                ];
            }, 3);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'voucher_code' => $exception->getMessage(),
            ]);
        }

        /*
         * Keep the original access token server-side.
         * Never expose it in the URL or Inertia response.
         */
        $request->session()->put(
            "subscription_access_tokens.{$site->id}.voucher.{$result['subscription']->reference}",
            $result['access_token']
        );

        return back()->with(
            'success',
            'Voucher imekubaliwa. Kifaa chako kinaunganishwa na WiFi; subiri uthibitisho wa mtandao.'
        );
    }
}
