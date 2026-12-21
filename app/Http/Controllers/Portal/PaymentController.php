<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\NetworkCommand;
use App\Models\NetworkIntegration;
use App\Models\Payment;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Models\WifiSessionCredential;
use App\Services\Network\NetworkCommandService;
use App\Services\Payments\FastLipaNetworkFulfillment;
use App\Services\Payments\FastLipaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class PaymentController extends Controller
{
    /**
     * Create a new package purchase and initiate FastLipa payment.
     */
    public function checkout(
        Request $request,
        Site $site,
        FastLipaService $fastLipa
    ) {
        abort_if(
            $site->status !== 'active' ||
            $site->organization?->status !== 'active',
            404
        );

        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'min:1'],
            'phone' => ['required', 'string', 'max:30'],
            'context_token' => ['nullable', 'uuid'],
        ]);

        /*
         * Bind an Omada portal context to this browser session.
         * The hash is calculated from Laravel's current session ID.
         */
        $sessionHash = hash(
            'sha256',
            $request->session()->getId()
        );

        $sessionContextKey = "wifi_portal_context_token:{$site->id}";

        $contextToken = ($validated['context_token'] ?? null)
            ?: $request->session()->get($sessionContextKey);

        /*
         * Normalize Tanzanian mobile numbers.
         */
        $phone = preg_replace(
            '/[\s\-()]/',
            '',
            $validated['phone']
        );

        if (str_starts_with($phone, '0')) {
            $phone = '+255'.substr($phone, 1);
        } elseif (str_starts_with($phone, '255')) {
            $phone = '+'.$phone;
        } elseif (preg_match('/^[67][0-9]{8}$/', $phone)) {
            $phone = '+255'.$phone;
        }

        $phoneValidation = Validator::make(
            ['phone' => $phone],
            [
                'phone' => [
                    'required',
                    'regex:/^\+255[67][0-9]{8}$/',
                ],
            ],
            [
                'phone.regex' => 'Tafadhali ingiza namba sahihi ya simu ya Tanzania.',
            ]
        );

        if ($phoneValidation->fails()) {
            throw ValidationException::withMessages([
                'phone' => $phoneValidation->errors()->first('phone'),
            ]);
        }

        /*
         * FastLipa allows a maximum of 5 create requests per minute.
         */
        $rateLimitKey = 'fastlipa-create-transactions-global';

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            throw ValidationException::withMessages([
                'phone' => 'Maombi mengi ya malipo yametumwa kwa sasa. Tafadhali subiri dakika moja ujaribu tena.',
            ]);
        }

        /*
         * Create subscription, payment and access token.
         *
         * Only the token hash is stored in the database.
         */
        $result = DB::transaction(function () use (
            $site,
            $validated,
            $phone,
            $sessionHash,
            $contextToken
        ) {
            $package = $site->packages()
                ->where('id', $validated['package_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $package) {
                throw ValidationException::withMessages([
                    'package_id' => 'Kifurushi hiki hakipatikani kwa sasa.',
                ]);
            }

            /*
             * Validate and lock the Omada portal context.
             *
             * A context must belong to this site and browser session,
             * must not have expired, and must not already be attached.
             */
            $portalContext = null;

            if (! empty($contextToken)) {
                $portalContext = WifiPortalContext::query()
                    ->where('context_token', $contextToken)
                    ->where('site_id', $site->id)
                    ->where('session_hash', $sessionHash)
                    ->where('context_status', 'captured')
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->first();

                if (! $portalContext) {
                    throw ValidationException::withMessages([
                        'context_token' => 'Taarifa za kifaa hazijathibitishwa au zimekwisha muda. Tafadhali fungua upya ukurasa wa WiFi.',
                    ]);
                }

                $provider = $portalContext->provider ?: 'omada';

                if ($provider === 'mikrotik') {
                    $routerIntegration = NetworkIntegration::query()
                        ->whereKey($portalContext->network_integration_id)
                        ->where('site_id', $site->id)
                        ->where('provider', 'mikrotik')
                        ->where('status', 'active')
                        ->where('router_device_id', $portalContext->device_id)
                        ->first();

                    if (
                        ! $portalContext->identity_verified_at ||
                        ! $portalContext->device_id ||
                        ! $routerIntegration
                    ) {
                        throw ValidationException::withMessages([
                            'context_token' => 'Router bado haijathibitisha kifaa chako. Subiri uthibitisho kisha ujaribu tena.',
                        ]);
                    }
                } elseif (
                    $provider !== 'omada' ||
                    ! $portalContext->client_mac ||
                    ! $portalContext->client_ip ||
                    ! $portalContext->ap_mac ||
                    ! $portalContext->ssid_name ||
                    $portalContext->radio_id === null ||
                    trim((string) $portalContext->radio_id) === '' ||
                    ! $portalContext->controller_site_id ||
                    ! $portalContext->redirect_url
                ) {
                    throw ValidationException::withMessages([
                        'context_token' => 'Taarifa za portal hazijakamilika. Tafadhali fungua upya ukurasa wa WiFi.',
                    ]);
                }
            }

            $customer = Customer::where('site_id', $site->id)
                ->where('phone', $phone)
                ->lockForUpdate()
                ->first();

            if (! $customer) {
                $customer = new Customer;

                $customer->forceFill([
                    'site_id' => $site->id,
                    'phone' => $phone,
                    'status' => 'active',
                ]);

                $customer->save();
            }

            if ($customer->status !== 'active') {
                throw ValidationException::withMessages([
                    'phone' => 'Namba hii ya simu imezuiwa kutumia huduma.',
                ]);
            }

            $subscriptionReference =
                'NCP-SUB-'.Str::upper(Str::random(12));

            $paymentReference =
                'NCP-PAY-'.Str::upper(Str::random(12));

            /*
             * Generate a secure access token.
             */
            $accessToken = Str::random(64);

            $accessTokenHash = hash('sha256', $accessToken);

            /*
             * Snapshot package information.
             */
            $packageSnapshot = [
                'package_id' => $package->id,
                'name' => $package->name,
                'description' => $package->description,
                'price' => (string) $package->price,
                'currency' => $package->currency,
                'duration_minutes' => $package->duration_minutes,
                'download_speed_kbps' => $package->download_speed_kbps,
                'upload_speed_kbps' => $package->upload_speed_kbps,
                'data_limit_bytes' => $package->data_limit_bytes,
                'device_limit' => $package->device_limit,
            ];

            $now = now();

            /*
             * Create an independent subscription for this purchase.
             */
            $subscriptionId = DB::table('subscriptions')->insertGetId([
                'site_id' => $site->id,
                'customer_id' => $customer->id,
                'package_id' => $package->id,
                'reference' => $subscriptionReference,
                'package_name' => $package->name,
                'amount' => $package->price,
                'duration_minutes' => $package->duration_minutes,
                'package_snapshot' => json_encode($packageSnapshot),
                'access_token_hash' => $accessTokenHash,
                'status' => 'pending',
                'starts_at' => null,
                'expires_at' => null,
                'activated_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            /*
             * Create an independent payment.
             */
            $paymentId = DB::table('payments')->insertGetId([
                'subscription_id' => $subscriptionId,
                'customer_id' => $customer->id,
                'provider' => 'fastlipa',
                'provider_reference' => null,
                'internal_reference' => $paymentReference,
                'phone' => $phone,
                'amount' => $package->price,
                'currency' => $package->currency ?: 'TZS',
                'status' => 'pending',
                'paid_at' => null,
                'metadata' => json_encode([
                    'mode' => 'live',
                    'payment_initiated' => false,
                    'initiation_state' => 'not_started',
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            /*
             * Attach the context to both records atomically.
             * This does not authorize the WiFi client.
             */
            if ($portalContext) {
                $portalContext->update([
                    'payment_id' => $paymentId,
                    'subscription_id' => $subscriptionId,
                    'context_status' => 'attached',
                ]);
            }

            return [
                'payment_id' => $paymentId,
                'payment_reference' => $paymentReference,
                'amount' => (float) $package->price,
                'phone' => $phone,
                'access_token' => $accessToken,
            ];
        });

        /*
         * Keep original access token in Laravel session.
         *
         * Never expose it in the URL, Inertia props,
         * payment metadata or application logs.
         */
        $tokenSessionKey =
            "subscription_access_tokens.{$site->id}.{$result['payment_reference']}";

        $request->session()->put(
            $tokenSessionKey,
            $result['access_token']
        );

        /*
         * Count this attempt before making the external request.
         */
        RateLimiter::hit($rateLimitKey, 60);

        /*
         * Prepare FastLipa request.
         */
        $payload = [
            'amount' => $result['amount'],
            'number' => preg_replace(
                '/^\+/',
                '',
                $result['phone']
            ),
            'reference' => $result['payment_reference'],
        ];

        /*
         * Only provide a webhook URL when APP_URL is publicly reachable.
         */
        $appUrl = rtrim(
            (string) config('app.url'),
            '/'
        );

        $appHost = parse_url($appUrl, PHP_URL_HOST);

        if (
            $appHost &&
            ! in_array(
                $appHost,
                ['localhost', '127.0.0.1', '::1'],
                true
            )
        ) {
            $payload['webhook_url'] =
                $appUrl.'/api/webhooks/fastlipa';
        }

        $payment = Payment::findOrFail($result['payment_id']);

        try {
            $gatewayResult = $fastLipa->createTransaction($payload);

            $body = $gatewayResult['body'] ?? [];

            $gatewayData = $body['data'] ?? [];

            $tranId =
                $gatewayData['tranID'] ??
                $gatewayData['tranid'] ??
                null;

            /*
             * FastLipa rejected the initiation request.
             *
             * A successful HTTP response alone is not enough.
             * We also require FastLipa's application status
             * and a valid transaction ID.
             */
            if (
                ! ($gatewayResult['successful'] ?? false) ||
                ! is_array($body) ||
                ! ($body['status'] ?? false) ||
                ! is_string($tranId) ||
                $tranId === ''
            ) {
                DB::transaction(function () use (
                    $payment,
                    $gatewayResult,
                    $body
                ) {
                    $lockedPayment = Payment::whereKey($payment->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $lockedPayment) {
                        return;
                    }

                    /*
                     * Do not overwrite a successful payment.
                     * A webhook may already have processed it.
                     */
                    if ($lockedPayment->status === 'pending') {
                        $metadata = $lockedPayment->metadata ?? [];

                        $lockedPayment->update([
                            'status' => 'failed',
                            'metadata' => array_merge($metadata, [
                                'payment_initiated' => false,
                                'initiation_state' => 'rejected',
                                'gateway_http_status' => $gatewayResult['http_status'] ?? null,
                                'gateway_response' => $body,
                            ]),
                        ]);

                        DB::table('subscriptions')
                            ->where('id', $lockedPayment->subscription_id)
                            ->where('status', 'pending')
                            ->update([
                                'status' => 'cancelled',
                                'updated_at' => now(),
                            ]);
                    }
                });

                $request->session()->forget($tokenSessionKey);

                Log::warning(
                    'FastLipa rejected payment initiation.',
                    [
                        'payment_reference' => $payment->internal_reference,
                        'http_status' => $gatewayResult['http_status'] ?? null,
                    ]
                );
            } else {
                /*
                 * FastLipa accepted the initiation request.
                 *
                 * This does NOT mean the customer has paid.
                 * It also does not independently prove that
                 * the USSD prompt reached the customer's phone.
                 */
                DB::transaction(function () use (
                    $payment,
                    $tranId,
                    $body,
                    $gatewayData
                ) {
                    $lockedPayment = Payment::whereKey($payment->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $lockedPayment) {
                        return;
                    }

                    /*
                     * Do not overwrite a payment already confirmed
                     * by the webhook.
                     */
                    if ($lockedPayment->status === 'pending') {
                        $metadata = $lockedPayment->metadata ?? [];

                        $lockedPayment->update([
                            'provider' => 'fastlipa',
                            'provider_reference' => $tranId,
                            'metadata' => array_merge($metadata, [
                                'payment_initiated' => true,
                                'initiation_state' => 'initiated',
                                'gateway_payment_status' => $gatewayData['payment_status'] ?? 'PENDING',
                                'gateway_response' => $body,
                            ]),
                        ]);
                    }
                });
            }
        } catch (Throwable $exception) {
            /*
             * A timeout or connection error may happen after FastLipa
             * has already received the request.
             *
             * Never automatically retry or mark failed in this case.
             */
            try {
                DB::transaction(function () use (
                    $payment,
                    $exception
                ) {
                    $lockedPayment = Payment::whereKey($payment->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        ! $lockedPayment ||
                        $lockedPayment->status !== 'pending'
                    ) {
                        return;
                    }

                    $metadata = $lockedPayment->metadata ?? [];

                    $lockedPayment->update([
                        'metadata' => array_merge($metadata, [
                            'payment_initiated' => false,
                            'initiation_state' => 'uncertain',
                            'initiation_uncertain' => true,
                            'error_type' => class_basename($exception),
                        ]),
                    ]);
                });
            } catch (Throwable $updateException) {
                Log::error(
                    'Could not update uncertain FastLipa payment state.',
                    [
                        'payment_reference' => $payment->internal_reference,
                        'exception' => class_basename($updateException),
                    ]
                );
            }

            Log::error(
                'FastLipa payment initiation result is uncertain.',
                [
                    'payment_reference' => $payment->internal_reference,
                    'exception' => class_basename($exception),
                ]
            );
        }

        return redirect()->route('portal.payment.pending', [
            'site' => $site->slug,
            'reference' => $result['payment_reference'],
        ]);
    }

    /**
     * Display payment status.
     *
     * Payment status comes from the database.
     * The original access token is never exposed to Inertia.
     */

    /**
     * Recover a verified FastLipa payment using a freshly verified
     * MikroTik context from the same browser and physical device.
     */
    public function recoverFastLipa(
        Request $request,
        Site $site,
        string $reference,
        FastLipaNetworkFulfillment $fulfillment,
        NetworkCommandService $networkCommandService
    ) {
        abort_if(
            $site->status !== 'active' ||
            $site->organization?->status !== 'active',
            404
        );

        $sessionHash = hash(
            'sha256',
            $request->session()->getId()
        );

        $recovery = DB::transaction(function () use (
            $site,
            $reference,
            $sessionHash,
            $networkCommandService
        ) {
            $payment = Payment::query()
                ->where('internal_reference', $reference)
                ->whereHas('subscription', function ($query) use ($site) {
                    $query->where('site_id', $site->id);
                })
                ->lockForUpdate()
                ->first();

            abort_unless($payment, 404);

            $metadata = is_array($payment->metadata)
                ? $payment->metadata
                : (json_decode($payment->metadata ?? '{}', true) ?: []);

            abort_unless(
                $payment->provider === 'fastlipa' &&
                $payment->status === 'successful' &&
                $payment->paid_at &&
                ($metadata['verified_by_fastlipa'] ?? false) === true,
                404
            );

            $subscription = Subscription::query()
                ->whereKey($payment->subscription_id)
                ->where('site_id', $site->id)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $subscription &&
                (int) $subscription->duration_minutes > 0,
                409,
                'Kifurushi hakijathibitishwa.'
            );

            /*
             * Recover payments that failed before a WiFi session,
             * credential or provisioning command was created.
             */
            $preSessionContexts = WifiPortalContext::query()
                ->where('payment_id', $payment->id)
                ->where('subscription_id', $subscription->id)
                ->where('site_id', $site->id)
                ->where('provider', 'mikrotik')
                ->where('authorization_status', 'failed')
                ->whereNull('wifi_session_id')
                ->whereNotNull('session_hash')
                ->whereNotNull('identity_verified_at')
                ->whereNotNull('client_mac')
                ->whereNotNull('device_id')
                ->whereNotNull('network_integration_id')
                ->lockForUpdate()
                ->get();

            $hasPreviousSession = WifiPortalContext::query()
                ->where('payment_id', $payment->id)
                ->whereNotNull('wifi_session_id')
                ->exists();

            if ($preSessionContexts->isNotEmpty() && ! $hasPreviousSession) {
                $oldContext = $preSessionContexts->sortByDesc('id')->first();

                $normalizeMac = static fn ($mac) => strtoupper(
                    str_replace('-', ':', trim((string) $mac))
                );

                $hasConflictingContext = $preSessionContexts->contains(
                    function ($context) use ($oldContext, $normalizeMac) {
                        return
                            $normalizeMac($context->client_mac) !==
                                $normalizeMac($oldContext->client_mac) ||
                            (int) $context->device_id !== (int) $oldContext->device_id ||
                            (int) $context->network_integration_id !==
                                (int) $oldContext->network_integration_id ||
                            ! hash_equals(
                                (string) $oldContext->session_hash,
                                (string) $context->session_hash
                            );
                    }
                );

                abort_if(
                    $hasConflictingContext,
                    409,
                    'Taarifa za kifaa cha awali zina utata. Msimamizi anahitaji kukagua.'
                );

                abort_unless(
                    hash_equals(
                        (string) $oldContext->session_hash,
                        $sessionHash
                    ),
                    409,
                    'Recovery inahitaji browser session ileile iliyotumika kufanya malipo.'
                );

                // Do not silently restart an expired or previously activated package.
                abort_unless(
                    $subscription->status === 'pending' &&
                    ! $subscription->starts_at &&
                    ! $subscription->expires_at &&
                    ! $subscription->activated_at,
                    409,
                    'Kifurushi hiki hakiruhusiwi kuanzishwa upya moja kwa moja.'
                );

                // A session from an earlier attempt needs manual reconciliation.
                abort_if(
                    WifiSession::query()
                        ->where('subscription_id', $subscription->id)
                        ->exists(),
                    409,
                    'WiFi session ya awali ipo. Msimamizi anahitaji kukagua.'
                );

                $freshContext = WifiPortalContext::query()
                    ->where('site_id', $site->id)
                    ->where('provider', 'mikrotik')
                    ->where('session_hash', $sessionHash)
                    ->whereNull('payment_id')
                    ->whereNull('subscription_id')
                    ->whereNull('wifi_session_id')
                    ->where('context_status', 'captured')
                    ->where('authorization_status', 'not_started')
                    ->whereNotNull('identity_verified_at')
                    ->where('device_id', $oldContext->device_id)
                    ->where(
                        'network_integration_id',
                        $oldContext->network_integration_id
                    )
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->latest('id')
                    ->get()
                    ->first(fn ($context) => $normalizeMac($context->client_mac) ===
                        $normalizeMac($oldContext->client_mac)
                    );

                abort_unless(
                    $freshContext,
                    409,
                    'Fungua captive portal kupitia kifaa kilekile na subiri uthibitisho wa MikroTik.'
                );

                abort_unless(
                    filter_var($freshContext->client_ip, FILTER_VALIDATE_IP),
                    409,
                    'IP address ya kifaa haijathibitishwa.'
                );

                $integration = NetworkIntegration::query()
                    ->whereKey($freshContext->network_integration_id)
                    ->where('site_id', $site->id)
                    ->where('provider', 'mikrotik')
                    ->where('status', 'active')
                    ->where('router_device_id', $freshContext->device_id)
                    ->first();

                abort_unless(
                    $integration,
                    409,
                    'MikroTik integration haijathibitishwa.'
                );

                // Attach the new verified context to the original payment.
                // FastLipa fulfillment will create the session and credential.
                $freshContext->update([
                    'payment_id' => $payment->id,
                    'subscription_id' => $subscription->id,
                    'context_status' => 'attached',
                    'authorization_status' => 'not_started',
                    'last_error' => null,
                ]);

                return [
                    'payment' => $payment->fresh(),
                    'authorization_retried' => false,
                ];
            }

            /*
             * Recover a definitive MikroTik authorization failure after
             * HotSpot provisioning was already acknowledged successfully.
             *
             * This path reuses the original session, provisioned credential
             * and failed authorization command. It never provisions again.
             */
            $authorizationContexts = WifiPortalContext::query()
                ->where('payment_id', $payment->id)
                ->where('subscription_id', $subscription->id)
                ->where('site_id', $site->id)
                ->where('provider', 'mikrotik')
                ->where('authorization_status', 'failed')
                ->whereNotNull('wifi_session_id')
                ->whereNotNull('session_hash')
                ->whereNotNull('identity_verified_at')
                ->whereNotNull('client_mac')
                ->whereNotNull('device_id')
                ->whereNotNull('network_integration_id')
                ->lockForUpdate()
                ->get();

            $normalizeMac = static fn ($mac) => strtoupper(
                str_replace('-', ':', trim((string) $mac))
            );

            $hasAuthorizationCommand = $authorizationContexts->isNotEmpty()
                && NetworkCommand::query()
                    ->whereIn(
                        'wifi_session_id',
                        $authorizationContexts->pluck('wifi_session_id')->unique()
                    )
                    ->where('command_type', 'authorize_client')
                    ->exists();

            if ($hasAuthorizationCommand) {
                $oldContext = $authorizationContexts->sortByDesc('id')->first();

                abort_unless(
                    hash_equals((string) $oldContext->session_hash, $sessionHash),
                    409,
                    'Authorization recovery inahitaji browser session ileile.'
                );

                $hasConflictingContext = $authorizationContexts->contains(
                    function ($context) use ($oldContext, $normalizeMac) {
                        return
                            (int) $context->wifi_session_id !== (int) $oldContext->wifi_session_id ||
                            $normalizeMac($context->client_mac) !== $normalizeMac($oldContext->client_mac) ||
                            (int) $context->device_id !== (int) $oldContext->device_id ||
                            (int) $context->network_integration_id !== (int) $oldContext->network_integration_id ||
                            ! hash_equals(
                                (string) $oldContext->session_hash,
                                (string) $context->session_hash
                            );
                    }
                );

                abort_if(
                    $hasConflictingContext,
                    409,
                    'Contexts za authorization zina vifaa au sessions tofauti.'
                );

                abort_unless(
                    $subscription->status === 'pending' &&
                    ! $subscription->starts_at &&
                    ! $subscription->expires_at &&
                    ! $subscription->activated_at,
                    409,
                    'Kifurushi tayari kimeanzishwa au hakiruhusiwi kuanzishwa upya.'
                );

                $wifiSession = WifiSession::query()
                    ->whereKey($oldContext->wifi_session_id)
                    ->where('site_id', $site->id)
                    ->where('subscription_id', $subscription->id)
                    ->where('device_id', $oldContext->device_id)
                    ->where('status', 'pending')
                    ->whereNull('started_at')
                    ->whereNull('expires_at')
                    ->whereNull('ended_at')
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $wifiSession &&
                    $normalizeMac($wifiSession->client_mac) === $normalizeMac($oldContext->client_mac),
                    409,
                    'WiFi session ya awali haijathibitishwa.'
                );

                $credential = WifiSessionCredential::query()
                    ->where('wifi_session_id', $wifiSession->id)
                    ->where('site_id', $site->id)
                    ->where('network_integration_id', $oldContext->network_integration_id)
                    ->where('username', $normalizeMac($oldContext->client_mac))
                    ->where('browser_session_hash', $sessionHash)
                    ->where('status', 'provisioned')
                    ->whereNotNull('provisioned_at')
                    ->whereNull('revoked_at')
                    ->whereNull('consumed_at')
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $credential &&
                    WifiSessionCredential::query()
                        ->where('wifi_session_id', $wifiSession->id)
                        ->count() === 1,
                    409,
                    'Credential iliyoprovisioniwa haijathibitishwa au kuna credentials nyingi.'
                );

                $provisionCommands = NetworkCommand::query()
                    ->where('wifi_session_id', $wifiSession->id)
                    ->where('site_id', $site->id)
                    ->where('network_integration_id', $oldContext->network_integration_id)
                    ->where('command_type', 'provision_hotspot_user')
                    ->lockForUpdate()
                    ->get();

                abort_unless(
                    $provisionCommands->count() === 1,
                    409,
                    'Provisioning command haipo au kuna commands nyingi.'
                );

                $provisionCommand = $provisionCommands->first();
                $provisionResponse = is_array($provisionCommand->response)
                    ? $provisionCommand->response
                    : [];

                abort_unless(
                    $provisionCommand->status === 'succeeded' &&
                    ($provisionResponse['outcome'] ?? null) === 'succeeded' &&
                    ($provisionResponse['provisioned'] ?? false) === true &&
                    $normalizeMac($provisionResponse['client_mac'] ?? '') === $normalizeMac($oldContext->client_mac),
                    409,
                    'Router provisioning ACK haijathibitishwa.'
                );

                $authorizationCommands = NetworkCommand::query()
                    ->where('wifi_session_id', $wifiSession->id)
                    ->where('site_id', $site->id)
                    ->where('network_integration_id', $oldContext->network_integration_id)
                    ->where('command_type', 'authorize_client')
                    ->lockForUpdate()
                    ->get();

                abort_unless(
                    $authorizationCommands->count() === 1,
                    409,
                    'Authorization command haipo au kuna commands nyingi.'
                );

                $authorizationCommand = $authorizationCommands->first();
                $authorizationResponse = is_array($authorizationCommand->response)
                    ? $authorizationCommand->response
                    : [];

                $authorizationPayload = is_array($authorizationCommand->payload)
                    ? $authorizationCommand->payload
                    : [];

                abort_unless(
                    $authorizationCommand->status === 'failed' &&
                    ($authorizationResponse['outcome'] ?? null) === 'failed' &&
                    $authorizationCommand->executed_at !== null &&
                    (int) $authorizationCommand->attempts > 0 &&
                    (int) $authorizationCommand->site_id === (int) $site->id &&
                    (int) $authorizationCommand->network_integration_id === (int) $oldContext->network_integration_id &&
                    (int) $authorizationCommand->device_id === (int) $oldContext->device_id &&
                    $normalizeMac($authorizationCommand->target_mac) === $normalizeMac($oldContext->client_mac) &&
                    (int) ($authorizationPayload['wifi_session_id'] ?? 0) === (int) $wifiSession->id &&
                    $normalizeMac($authorizationPayload['client_mac'] ?? '') === $normalizeMac($oldContext->client_mac) &&
                    (string) ($authorizationPayload['client_ip'] ?? '') === (string) $wifiSession->client_ip,
                    409,
                    'Authorization command haijathibitishwa kuwa ya kifaa na session hii.'
                );

                abort_if(
                    NetworkCommand::query()
                        ->where('wifi_session_id', $wifiSession->id)
                        ->where('command_type', 'disconnect_client')
                        ->exists(),
                    409,
                    'Kuna disconnect command. Msimamizi anahitaji kukagua.'
                );

                abort_if(
                    WifiPortalContext::query()
                        ->where('payment_id', $payment->id)
                        ->whereIn('authorization_status', [
                            'queued',
                            'authorizing',
                            'unknown',
                            'authorized',
                        ])
                        ->exists(),
                    409,
                    'Kuna authorization attempt ambayo hali yake haijathibitishwa.'
                );

                $freshContexts = WifiPortalContext::query()
                    ->where('site_id', $site->id)
                    ->where('provider', 'mikrotik')
                    ->where('session_hash', $sessionHash)
                    ->whereNull('payment_id')
                    ->whereNull('subscription_id')
                    ->whereNull('wifi_session_id')
                    ->where('context_status', 'captured')
                    ->where('authorization_status', 'not_started')
                    ->whereNotNull('identity_verified_at')
                    ->where('device_id', $oldContext->device_id)
                    ->where('network_integration_id', $oldContext->network_integration_id)
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->latest('id')
                    ->get();

                $freshContext = $freshContexts->first(
                    fn ($context) => $normalizeMac($context->client_mac) ===
                        $normalizeMac($oldContext->client_mac)
                );

                abort_unless(
                    $freshContext,
                    409,
                    'Fungua captive portal kupitia kifaa kilekile na uthibitishe identity tena.'
                );

                abort_unless(
                    filter_var($freshContext->client_ip, FILTER_VALIDATE_IP),
                    409,
                    'IP address ya kifaa haijathibitishwa.'
                );

                $integration = NetworkIntegration::query()
                    ->whereKey($freshContext->network_integration_id)
                    ->where('site_id', $site->id)
                    ->where('provider', 'mikrotik')
                    ->where('status', 'active')
                    ->where('router_device_id', $freshContext->device_id)
                    ->first();

                abort_unless(
                    $integration,
                    409,
                    'MikroTik integration haijathibitishwa.'
                );

                // Renew only the short provisioning lease. Package time
                // remains unstarted until a verified authorization ACK.
                $wifiSession->update([
                    'client_ip' => $freshContext->client_ip,
                    'provisioning_expires_at' => now()->addMinutes(20),
                ]);

                $freshContext->update([
                    'payment_id' => $payment->id,
                    'subscription_id' => $subscription->id,
                    'wifi_session_id' => $wifiSession->id,
                    'context_status' => 'attached',
                    'authorization_status' => 'queued',
                    'last_error' => null,
                ]);

                // NetworkCommandService rearms the existing failed command.
                // The checks above prevent pending/unknown/succeeded commands
                // or a second authorization from being sent.
                $retriedCommand = $networkCommandService->authorizeClient(
                    $integration,
                    $wifiSession->fresh()
                );

                abort_unless(
                    (int) $retriedCommand->id === (int) $authorizationCommand->id &&
                    $retriedCommand->status === 'pending',
                    409,
                    'Authorization command iliyopo haikuweza kurejeshwa salama.'
                );

                return [
                    'payment' => $payment->fresh(),
                    'authorization_retried' => true,
                ];
            }

            // The original paid context establishes the device identity.
            $oldContexts = WifiPortalContext::query()
                ->where('payment_id', $payment->id)
                ->where('subscription_id', $subscription->id)
                ->where('site_id', $site->id)
                ->where('provider', 'mikrotik')
                ->where('authorization_status', 'failed')
                ->whereNotNull('wifi_session_id')
                ->whereNotNull('client_mac')
                ->whereNotNull('device_id')
                ->whereNotNull('network_integration_id')
                ->lockForUpdate()
                ->get();

            abort_unless(
                $oldContexts->isNotEmpty(),
                409,
                'Taarifa za kifaa cha awali hazipo au zina utata.'
            );

            // Multiple failed contexts are valid only when every retry
            // belongs to the exact same browser, WiFi session and router.
            $oldContext = $oldContexts->sortByDesc('id')->first();

            $hasConflictingContext = $oldContexts->contains(
                function ($context) use ($oldContext) {
                    $contextMac = strtoupper(
                        str_replace('-', ':', trim((string) $context->client_mac))
                    );

                    $originalMac = strtoupper(
                        str_replace('-', ':', trim((string) $oldContext->client_mac))
                    );

                    return
                        (int) $context->wifi_session_id !== (int) $oldContext->wifi_session_id ||
                        $contextMac !== $originalMac ||
                        (int) $context->device_id !== (int) $oldContext->device_id ||
                        (int) $context->network_integration_id !== (int) $oldContext->network_integration_id ||
                        ! hash_equals(
                            (string) $oldContext->session_hash,
                            (string) $context->session_hash
                        );
                }
            );

            abort_if(
                $hasConflictingContext,
                409,
                'Contexts za malipo zina vifaa au sessions tofauti. Msimamizi anahitaji kukagua.'
            );

            $wifiSession = WifiSession::query()
                ->whereKey($oldContext->wifi_session_id)
                ->where('site_id', $site->id)
                ->where('subscription_id', $subscription->id)
                ->where('client_mac', $oldContext->client_mac)
                ->where('device_id', $oldContext->device_id)
                ->where('status', 'pending')
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->first();

            abort_unless(
                $wifiSession,
                409,
                'WiFi session ya awali haijathibitishwa kwa recovery.'
            );

            $credential = DB::table('wifi_session_credentials')
                ->where('wifi_session_id', $wifiSession->id)
                ->where('site_id', $site->id)
                ->where('network_integration_id', $oldContext->network_integration_id)
                ->where('username', strtoupper(str_replace('-', ':', $oldContext->client_mac)))
                ->where('status', 'failed')
                ->whereNotNull('revoked_at')
                ->whereNull('provisioned_at')
                ->whereNull('consumed_at')
                ->where('browser_session_hash', $oldContext->session_hash)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $credential,
                409,
                'Credential ya awali haikidhi masharti ya recovery salama.'
            );

            $provisionCommands = NetworkCommand::query()
                ->where('wifi_session_id', $wifiSession->id)
                ->where('site_id', $site->id)
                ->where('network_integration_id', $oldContext->network_integration_id)
                ->where('command_type', 'provision_hotspot_user')
                ->lockForUpdate()
                ->get();

            abort_unless(
                $provisionCommands->count() === 1,
                409,
                'Provisioning command haipo au kuna commands nyingi. Msimamizi anahitaji kukagua.'
            );

            $oldCommand = $provisionCommands->first();
            $oldResponse = is_array($oldCommand->response)
                ? $oldCommand->response
                : [];

            abort_unless(
                $oldCommand->status === 'failed' &&
                ($oldResponse['reason'] ?? null) === 'fastlipa_provisioning_lease_expired' &&
                (int) $oldCommand->attempts === 0 &&
                ! $oldCommand->claimed_at &&
                ! $oldCommand->claim_token &&
                ! $oldCommand->claim_expires_at,
                409,
                'Router command inaweza kuwa tayari imetumwa. Recovery ya moja kwa moja imezuiwa.'
            );

            abort_if(
                NetworkCommand::query()
                    ->where('wifi_session_id', $wifiSession->id)
                    ->whereIn('command_type', ['authorize_client', 'disconnect_client'])
                    ->exists(),
                409,
                'Kuna authorization au disconnect command ya awali. Msimamizi anahitaji kukagua.'
            );

            // An uncertain or completed previous authorization must
            // never be replaced by a second authorization attempt.
            abort_if(
                WifiPortalContext::query()
                    ->where('payment_id', $payment->id)
                    ->whereIn('authorization_status', [
                        'queued',
                        'authorizing',
                        'unknown',
                        'authorized',
                    ])
                    ->exists(),
                409,
                'Jaribio la awali lina hali isiyothibitishwa. Msimamizi anahitaji kukagua.'
            );

            // Require a new, unlinked context from this exact browser
            // session, same MAC, router device and integration.
            $freshContext = WifiPortalContext::query()
                ->where('site_id', $site->id)
                ->where('provider', 'mikrotik')
                ->where('session_hash', $sessionHash)
                ->whereNull('payment_id')
                ->whereNull('subscription_id')
                ->where('context_status', 'captured')
                ->where('authorization_status', 'not_started')
                ->whereNotNull('identity_verified_at')
                ->whereNotNull('device_id')
                ->whereNotNull('network_integration_id')
                ->where('expires_at', '>', now())
                ->where('client_mac', $oldContext->client_mac)
                ->where('device_id', $oldContext->device_id)
                ->where(
                    'network_integration_id',
                    $oldContext->network_integration_id
                )
                ->lockForUpdate()
                ->latest('id')
                ->first();

            abort_unless(
                $freshContext,
                409,
                'Fungua captive portal kupitia kifaa kilekile na subiri uthibitisho wa MikroTik.'
            );

            $integration = NetworkIntegration::query()
                ->whereKey($freshContext->network_integration_id)
                ->where('site_id', $site->id)
                ->where('provider', 'mikrotik')
                ->where('status', 'active')
                ->where('router_device_id', $freshContext->device_id)
                ->first();

            abort_unless(
                $integration,
                409,
                'MikroTik integration haijathibitishwa.'
            );

            $canRearm =
                (
                    $subscription->status === 'active' &&
                    $subscription->expires_at &&
                    $subscription->expires_at->isPast()
                ) ||
                (
                    $subscription->status === 'pending' &&
                    ! $subscription->starts_at &&
                    ! $subscription->expires_at
                );

            abort_unless(
                $canRearm,
                409,
                'Hali ya kifurushi hairuhusu recovery ya moja kwa moja.'
            );

            // Keep the same payment and package duration.
            // Package time starts only after a successful router ACK.
            $subscription->update([
                'status' => 'pending',
                'starts_at' => null,
                'expires_at' => null,
                'activated_at' => null,
            ]);

            // Reuse the exact original pending session. Renew only its
            // short provisioning lease; package time still starts on router ACK.
            $wifiSession->update([
                'client_ip' => $freshContext->client_ip,
                'device_id' => $freshContext->device_id,
                'status' => 'pending',
                'expires_at' => null,
                'ended_at' => null,
                'provisioning_expires_at' => now()->addMinutes(20),
            ]);

            $freshContext->update([
                'payment_id' => $payment->id,
                'subscription_id' => $subscription->id,
                'wifi_session_id' => $wifiSession->id,
                'context_status' => 'attached',
                'authorization_status' => 'not_started',
                'last_error' => null,
            ]);

            return [
                'payment' => $payment->fresh(),
                'authorization_retried' => false,
            ];
        }, 3);

        $payment = $recovery['payment'];

        if (! ($recovery['authorization_retried'] ?? false)) {
            $result = $fulfillment->fulfill($payment);

            if (! ($result['success'] ?? false)) {
                Log::warning(
                    'FastLipa recovery fulfillment did not complete.',
                    [
                        'payment_reference' => $reference,
                        'result_status' => $result['status'] ?? 'unknown',
                    ]
                );
            }
        } else {
            Log::info(
                'FastLipa failed authorization command safely rearmed.',
                [
                    'payment_reference' => $reference,
                    'payment_id' => $payment->id,
                ]
            );
        }

        return redirect()->route('portal.payment.pending', [
            'site' => $site->slug,
            'reference' => $reference,
        ]);
    }

    public function pending(
        Request $request,
        Site $site,
        string $reference
    ): Response {
        abort_if(
            $site->status !== 'active' ||
            $site->organization?->status !== 'active',
            404
        );

        $payment = DB::table('payments')
            ->join(
                'subscriptions',
                'payments.subscription_id',
                '=',
                'subscriptions.id'
            )
            ->leftJoin('wifi_portal_contexts', function ($join) use ($site) {
                $join->on(
                    'wifi_portal_contexts.payment_id',
                    '=',
                    'payments.id'
                )->on(
                    'wifi_portal_contexts.subscription_id',
                    '=',
                    'subscriptions.id'
                )->where(
                    'wifi_portal_contexts.site_id',
                    '=',
                    $site->id
                )->whereRaw(
                    'wifi_portal_contexts.id = (
                        SELECT MAX(latest_context.id)
                        FROM wifi_portal_contexts AS latest_context
                        WHERE latest_context.payment_id = payments.id
                          AND latest_context.subscription_id = subscriptions.id
                          AND latest_context.site_id = ?
                    )',
                    [$site->id]
                );
            })
            ->leftJoin(
                'wifi_sessions',
                'wifi_portal_contexts.wifi_session_id',
                '=',
                'wifi_sessions.id'
            )
            ->where('payments.internal_reference', $reference)
            ->where('subscriptions.site_id', $site->id)
            ->select([
                'payments.internal_reference',
                'payments.provider',
                'payments.provider_reference',
                'payments.amount',
                'payments.currency',
                'payments.phone',
                'payments.status',
                'payments.metadata',
                'payments.created_at',
                'payments.paid_at',

                'subscriptions.reference as subscription_reference',
                'subscriptions.package_name',
                'subscriptions.status as subscription_status',

                'wifi_portal_contexts.provider as network_provider',
                'wifi_portal_contexts.authorization_status as network_authorization_status',
                'wifi_portal_contexts.last_error as network_error',
                'wifi_sessions.status as wifi_session_status',
            ])
            ->first();

        abort_unless($payment, 404);

        $metadata = json_decode(
            $payment->metadata ?? '{}',
            true
        ) ?: [];

        return Inertia::render('Portal/PaymentPending', [
            'site' => [
                'name' => $site->name,
                'slug' => $site->slug,
            ],

            'payment' => [
                'reference' => $payment->internal_reference,
                'provider' => $payment->provider,
                'network_provider' => $payment->network_provider ?: 'omada',
                'provider_reference' => $payment->provider_reference,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'phone' => $payment->phone,
                'status' => $payment->status,

                'initiation_state' => $metadata['initiation_state'] ?? 'unknown',

                'payment_initiated' => (bool) ($metadata['payment_initiated'] ?? false),

                'gateway_payment_status' => $metadata['gateway_payment_status'] ?? null,

                'verified_by_fastlipa' => (bool) ($metadata['verified_by_fastlipa'] ?? false),

                'recovery_available' => $payment->provider === 'fastlipa' &&
                    $payment->status === 'successful' &&
                    (bool) ($metadata['verified_by_fastlipa'] ?? false) &&
                    ($payment->network_provider ?? null) === 'mikrotik' &&
                    ($payment->network_authorization_status ?? null) === 'failed',

                'package_name' => $payment->package_name,

                'subscription_reference' => $payment->subscription_reference,

                'subscription_status' => $payment->subscription_status,

                'network_authorization_status' => $payment->network_authorization_status ?? 'not_started',

                'network_error' => $payment->network_error,

                'wifi_session_status' => $payment->wifi_session_status,

                'created_at' => $payment->created_at,
                'paid_at' => $payment->paid_at,
            ],
        ]);
    }
}
