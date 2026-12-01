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
        ]);

        /*
         * Only use the portal context captured by this Laravel browser
         * session. Never accept a MAC/IP supplied by the voucher form.
         */
        $contextToken = $request->session()->get(
            "wifi_portal_context_token:{$site->id}"
        );

        $sessionHash = hash('sha256', $request->session()->getId());

        $context = WifiPortalContext::query()
            ->where('context_token', $contextToken)
            ->where('session_hash', $sessionHash)
            ->where('site_id', $site->id)
            ->where('context_status', 'captured')
            ->where('authorization_status', 'not_started')
            ->where('expires_at', '>', now())
            ->whereNotNull('client_mac')
            ->whereNotNull('client_ip')
            ->whereNotNull('ap_mac')
            ->whereNotNull('ssid_name')
            ->whereNotNull('radio_id')
            ->whereNotNull('controller_site_id')
            ->whereNotNull('redirect_url')
            ->first();

        if (! $context) {
            throw ValidationException::withMessages([
                'voucher_code' =>
                    'Kifaa chako hakijatambuliwa na mfumo wa WiFi. Tafadhali fungua upya ukurasa wa portal ukiwa umeunganishwa kwenye WiFi.',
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

        try {
            $result = DB::transaction(function () use (
                $site,
                $validated,
                $redemptionService,
                $deviceClaimService,
                $networkCommandService,
                $context,
                $integration
            ) {
                $lockedContext = WifiPortalContext::query()
                    ->whereKey($context->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $lockedContext ||
                    $lockedContext->context_status !== 'captured' ||
                    $lockedContext->authorization_status !== 'not_started' ||
                    ! $lockedContext->expires_at ||
                    $lockedContext->expires_at->lessThanOrEqualTo(now())
                ) {
                    throw new InvalidArgumentException(
                        'Portal context is no longer available. Reload the WiFi portal.'
                    );
                }

                $redemption = $redemptionService->redeem(
                    $site,
                    $validated['voucher_code'],
                    $validated['phone']
                );

                $subscription = $redemption['subscription'];

                $wifiSession = $deviceClaimService->claim(
                    $redemption['access_token'],
                    $lockedContext->client_mac,
                    $lockedContext->client_ip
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

                $command = $networkCommandService->authorizeClient(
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
