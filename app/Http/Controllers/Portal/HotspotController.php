<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\Advertisement;
use App\Models\NetworkIntegration;
use App\Models\WifiPortalContext;
use App\Services\Network\NetworkCommandService;
use InvalidArgumentException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class HotspotController extends Controller
{
    public function show(Request $request, Site $site): Response
    {
        $site->load('organization');

        abort_if(
            $site->status !== 'active' ||
            $site->organization?->status !== 'active',
            404
        );

        $packages = $site->packages()
            ->where('is_active', true)
            ->where('price', '>=', 1000)
            ->orderBy('price')
            ->get([
                'id',
                'name',
                'description',
                'price',
                'currency',
                'duration_minutes',
                'download_speed_kbps',
                'upload_speed_kbps',
                'data_limit_bytes',
                'device_limit',
            ]);

        // Load only published, active ads scheduled for this portal site.
        $advertisements = Advertisement::query()
            ->forPortalSite($site)
            ->get([
                'id',
                'title',
                'message',
                'image_path',
                'images',
                'logo_path',
                'image_alt',
                'cta_text',
                'destination_url',
            ])
            ->map(function ($advertisement) {
            $imagePaths = is_array($advertisement->images)
                ? array_values(array_filter($advertisement->images))
                : [];

            if (empty($imagePaths) && $advertisement->image_path) {
                $imagePaths = [$advertisement->image_path];
            }

            $advertisement->images_url = collect($imagePaths)
                ->map(fn ($path) => Storage::disk('public')->url($path))
                ->values()
                ->all();

            $advertisement->image_url = $advertisement->images_url[0] ?? null;

            $advertisement->logo_url = $advertisement->logo_path
                ? Storage::disk('public')->url($advertisement->logo_path)
                : null;

            return $advertisement;
        });

        // Route Omada redirects directly to Omada context capture.
        // This avoids unnecessary MikroTik database recovery queries
        // on every initial Omada captive-portal redirect.
        $omadaParameters = [
            'clientMac',
            'clientIp',
            'apMac',
            'ssidName',
            'radioId',
            'site',
            'redirectUrl',
            't',
        ];

        $hasOmadaParameters = collect($omadaParameters)
            ->contains(fn ($name) => $request->query->has($name));

        if ($hasOmadaParameters) {
            $contextToken = $this->captureOmadaContext(
                $request,
                $site
            );
        } else {
            // MikroTik redirects still require router identity verification.
            $contextToken = $this->captureMikrotikContext(
                $request,
                $site
            );

            // Preserve recovery of existing Omada contexts on normal reloads.
            if (!$contextToken) {
                $contextToken = $this->captureOmadaContext(
                    $request,
                    $site
                );
            }
        }

        $contextProvider = $contextToken
            ? WifiPortalContext::query()
                ->where('context_token', $contextToken)
                ->where('site_id', $site->id)
                ->value('provider')
            : null;

        return Inertia::render('Portal/Index', [
            'site' => [
                'id' => $site->id,
                'name' => $site->name,
                'slug' => $site->slug,
                'region' => $site->region,
                'district' => $site->district,
            ],
            'packages' => $packages,
            'advertisements' => $advertisements,
            'contextToken' => $contextToken,
            'contextProvider' => $contextProvider,
        ]);
    }

    /**
     * Return the MikroTik identity verification state for this browser.
     *
     * The context is bound to the current Laravel session, site and provider.
     * This endpoint is read-only and never authorizes a WiFi client.
     */
    public function mikrotikIdentityStatus(
        Request $request,
        Site $site,
        string $contextToken
    ) {
        $sessionId = $request->session()->getId();

        abort_if(!$sessionId, 419);

        $context = WifiPortalContext::query()
            ->where('context_token', $contextToken)
            ->where('site_id', $site->id)
            ->where('provider', 'mikrotik')
            ->where('session_hash', hash('sha256', $sessionId))
            ->first();

        // Do not reveal whether a token belongs to another browser or site.
        abort_if(!$context, 404);

        if (!$context->expires_at || $context->expires_at->isPast()) {
            return response()->json([
                'success' => true,
                'identity_status' => 'expired',
                'verified' => false,
            ]);
        }

        $verified = $context->identity_verified_at !== null;

        return response()->json([
            'success' => true,
            'identity_status' => $verified
                ? 'verified'
                : ($context->last_error ? 'failed' : 'pending'),
            'verified' => $verified,
            'message' => $verified ? null : $context->last_error,
            'expires_at' => $context->expires_at->toISOString(),
        ]);
    }

    /**
     * Capture MikroTik HotSpot redirect identity and ask the registered
     * router to verify it. Query-string MAC/IP values are not trusted
     * until the router acknowledges the verification command.
     */
    private function captureMikrotikContext(
        Request $request,
        Site $site
    ): ?string {
        $hasMikrotikParameters =
            $request->query->has('mac') ||
            $request->query->has('ip');

        // Recover an existing MikroTik context on a normal page reload.
        // Never create a new context or verification command during recovery.
        if (!$hasMikrotikParameters) {
            $sessionId = $request->session()->getId();

            if (!$sessionId) {
                return null;
            }

            $sessionKey = 'wifi_portal_context_token:' . $site->id;
            $sessionHash = hash('sha256', $sessionId);
            $sessionToken = $request->session()->get($sessionKey);

            $context = null;

            if ($sessionToken) {
                $context = WifiPortalContext::query()
                    ->where('context_token', $sessionToken)
                    ->where('site_id', $site->id)
                    ->where('session_hash', $sessionHash)
                    ->where('provider', 'mikrotik')
                    ->where('context_status', 'captured')
                    ->where('expires_at', '>', now())
                    ->whereNotNull('client_mac')
                    ->whereNotNull('client_ip')
                    ->first();
            }

            // Recover only a context belonging to this exact browser session
            // and site. Never fall back to another provider.
            if (!$context) {
                $context = WifiPortalContext::query()
                    ->where('site_id', $site->id)
                    ->where('session_hash', $sessionHash)
                    ->where('provider', 'mikrotik')
                    ->where('context_status', 'captured')
                    ->where('expires_at', '>', now())
                    ->whereNotNull('client_mac')
                    ->whereNotNull('client_ip')
                    ->latest('id')
                    ->first();
            }

            if (!$context) {
                $request->session()->forget($sessionKey);

                return null;
            }

            $request->session()->put(
                $sessionKey,
                $context->context_token
            );

            return $context->context_token;
        }

        $validator = Validator::make(
            $request->query(),
            [
                'mac' => [
                    'required',
                    'string',
                    'max:50',
                    'regex:/\A(?:[0-9a-fA-F]{2}[:-]){5}[0-9a-fA-F]{2}\z/',
                ],
                'ip' => [
                    'required',
                    'ip',
                    'max:45',
                ],
            ]
        );

        if ($validator->fails()) {
            abort(
                422,
                'MikroTik imetuma utambulisho wa kifaa usio sahihi. Tafadhali reconnect WiFi.'
            );
        }

        $sessionId = $request->session()->getId();

        abort_if(
            !$sessionId,
            419,
            'Browser session haijaanzishwa. Tafadhali jaribu tena.'
        );

        $integration = NetworkIntegration::query()
            ->where('site_id', $site->id)
            ->where('provider', 'mikrotik')
            ->where('status', 'active')
            ->whereNotNull('router_device_id')
            ->first();

        abort_if(
            !$integration,
            503,
            'MikroTik router haijaunganishwa kikamilifu na NACPASI. Tafadhali jaribu tena baadaye.'
        );

        $clientMac = strtoupper(
            str_replace('-', ':', $validator->validated()['mac'])
        );

        $clientIp = $validator->validated()['ip'];

        $sessionHash = hash('sha256', $sessionId);
        $sessionKey = 'wifi_portal_context_token:' . $site->id;
        $sessionToken = $request->session()->get($sessionKey);

        // Reuse this browser's matching context on refresh. This also
        // prevents duplicate verification commands for the same redirect.
        $context = null;

        if ($sessionToken) {
            $context = WifiPortalContext::query()
                ->where('context_token', $sessionToken)
                ->where('site_id', $site->id)
                ->where('session_hash', $sessionHash)
                ->where('provider', 'mikrotik')
                ->where('network_integration_id', $integration->id)
                ->where('client_mac', $clientMac)
                ->where('client_ip', $clientIp)
                ->where('context_status', 'captured')
                ->where('expires_at', '>', now())
                ->first();
        }

        // A failed, unverified context must not block a fresh captive
        // redirect from retrying device verification.
        if (
            $context &&
            !$context->identity_verified_at &&
            filled($context->last_error)
        ) {
            $context = null;
        }

        if (!$context) {
            $context = WifiPortalContext::create([
                'context_token' => (string) Str::uuid(),
                'session_hash' => $sessionHash,
                'site_id' => $site->id,
                'provider' => 'mikrotik',
                'network_integration_id' => $integration->id,
                'device_id' => $integration->router_device_id,
                'client_mac' => $clientMac,
                'client_ip' => $clientIp,
                'context_status' => 'captured',
                'authorization_status' => 'not_started',
                'expires_at' => now()->addMinutes(60),
            ]);
        }

        if (!$context->identity_verified_at) {
            try {
                app(NetworkCommandService::class)
                    ->verifyPortalClient($integration, $context);
            } catch (InvalidArgumentException $exception) {
                report($exception);

                abort(
                    409,
                    'Router haijaweza kuthibitisha kifaa hiki. Tafadhali reconnect WiFi ujaribu tena.'
                );
            }
        }

        $request->session()->put(
            $sessionKey,
            $context->context_token
        );

        return $context->context_token;
    }

    /**
     * Capture and securely bind Omada External Portal parameters
     * to the current Laravel browser session.
     */
    private function captureOmadaContext(
        Request $request,
        Site $site
    ): ?string {
        $parameterNames = [
            'clientMac',
            'clientIp',
            'apMac',
            'ssidName',
            'radioId',
            'site',
            'redirectUrl',
            't',
        ];

        $hasOmadaParameters = collect($parameterNames)
            ->contains(
                fn ($name) => $request->query->has($name)
            );

        // Reuse a valid Omada context from this same browser session.
        // Never create a synthetic context for an ordinary portal visit.
        if (!$hasOmadaParameters) {
            $sessionId = $request->session()->getId();

            if (!$sessionId) {
                return null;
            }

            $sessionKey = 'wifi_portal_context_token:' . $site->id;
            $sessionHash = hash('sha256', $sessionId);

            $sessionToken = $request->session()->get($sessionKey);

            $context = null;

            // First try the token already stored in the browser session.
            if ($sessionToken) {
                $context = WifiPortalContext::query()
                    ->where('context_token', $sessionToken)
                    ->where('site_id', $site->id)
                    ->where('session_hash', $sessionHash)
                    ->where(function ($query) {
                        $query->where('provider', 'omada')
                            ->orWhereNull('provider');
                    })
                    ->where('context_status', 'captured')
                    ->where('expires_at', '>', now())
                    ->whereNotNull('client_mac')
                    ->whereNotNull('client_ip')
                    ->first();
            }

            // Recover the latest valid context if the session token is missing
            // or stale, but only for this exact browser session and site.
            if (!$context) {
                $context = WifiPortalContext::query()
                    ->where('site_id', $site->id)
                    ->where('session_hash', $sessionHash)
                    ->where(function ($query) {
                        $query->where('provider', 'omada')
                            ->orWhereNull('provider');
                    })
                    ->where('context_status', 'captured')
                    ->where('expires_at', '>', now())
                    ->whereNotNull('client_mac')
                    ->whereNotNull('client_ip')
                    ->latest('id')
                    ->first();
            }

            if (!$context) {
                $request->session()->forget($sessionKey);

                return null;
            }

            // Restore the token into the current browser session.
            $request->session()->put(
                $sessionKey,
                $context->context_token
            );

            return $context->context_token;
        }

        $validator = Validator::make(
            $request->query(),
            [
                'clientMac' => [
                    'required',
                    'string',
                    'max:50',
                    'regex:/\A(?:[0-9a-fA-F]{2}[:-]){5}[0-9a-fA-F]{2}\z/',
                ],

                'clientIp' => [
                    'required',
                    'ip',
                    'max:45',
                ],

                'apMac' => [
                    'required',
                    'string',
                    'max:50',
                    'regex:/\A(?:[0-9a-fA-F]{2}[:-]){5}[0-9a-fA-F]{2}\z/',
                ],

                'ssidName' => [
                    'required',
                    'string',
                    'max:255',
                ],

                'radioId' => [
                    'required',
                    'string',
                    'max:50',
                ],

                'site' => [
                    'required',
                    'string',
                    'max:255',
                ],

                'redirectUrl' => [
                    'required',
                    'string',
                    'url:http,https',
                    'max:2048',
                ],

                't' => [
                    'required',
                    'integer',
                    'min:1',
                ],
            ]
        );

        if ($validator->fails()) {
            abort(
                422,
                'Taarifa zilizotumwa na Omada hazijakamilika au si sahihi.'
            );
        }

        $data = $validator->validated();

        /*
         * Validate redirect URL structure.
         *
         * HTTP is accepted because Omada may send HTTP connectivity
         * check URLs. This URL is stored as context only. It must
         * never be used as proof of payment or WiFi authorization.
         */
        $redirectUrl = parse_url($data['redirectUrl']);

        if (
            !is_array($redirectUrl) ||
            !in_array(
                strtolower($redirectUrl['scheme'] ?? ''),
                ['http', 'https'],
                true
            ) ||
            empty($redirectUrl['host']) ||
            isset($redirectUrl['user']) ||
            isset($redirectUrl['pass']) ||
            preg_match('/[\r\n]/', $data['redirectUrl'])
        ) {
            abort(
                422,
                'Omada imetuma redirect URL isiyoruhusiwa.'
            );
        }

        /*
         * Reject stale Omada requests.
         *
         * Allow 10 minutes of clock difference to accommodate
         * network delays and small clock synchronization differences.
         */

        $omadaTimestamp = (int) $data['t'];

        // Omada may send Unix seconds (10 digits) or milliseconds (13 digits).
        // Normalize both formats to seconds before checking the clock difference.
        $omadaTimestampSeconds = $omadaTimestamp > 9999999999
            ? intdiv($omadaTimestamp, 1000)
            : $omadaTimestamp;

        abort_if(
            abs(now()->timestamp - $omadaTimestampSeconds) > 600,
            422,
            'Omada request imepitwa na muda. Tafadhali reconnect WiFi.'
        );

        /*
         * Bind the captured context to the current Laravel session.
         */
        $sessionId = $request->session()->getId();

        abort_if(
            !$sessionId,
            419,
            'Browser session haijaanzishwa. Tafadhali jaribu tena.'
        );

        $contextToken = (string) Str::uuid();

        WifiPortalContext::create([
            'context_token' => $contextToken,

            'session_hash' => hash(
                'sha256',
                $sessionId
            ),

            'site_id' => $site->id,

            'client_mac' => strtoupper(
                str_replace('-', ':', $data['clientMac'])
            ),

            'client_ip' => $data['clientIp'],

            'ap_mac' => strtoupper(
                str_replace('-', ':', $data['apMac'])
            ),

            'ssid_name' => $data['ssidName'],

            'radio_id' => $data['radioId'],

            'controller_site_id' => $data['site'],

            'redirect_url' => $data['redirectUrl'],

            'omada_timestamp' => $omadaTimestamp,

            'context_status' => 'captured',

            'authorization_status' => 'not_started',

            'expires_at' => now()->addMinutes(60),
        ]);

        $request->session()->put(
            'wifi_portal_context_token:' . $site->id,
            $contextToken
        );

        return $contextToken;
    }
}
