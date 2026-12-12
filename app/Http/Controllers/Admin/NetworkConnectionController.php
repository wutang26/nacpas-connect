<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NetworkCredential;
use App\Models\NetworkIntegration;
use App\Models\WifiSession;
use App\Models\NetworkLog;
use App\Models\NetworkCommand;
use App\Models\Organization;
use App\Models\Site;
use App\Services\Network\NetworkManager;
use App\Services\Network\NetworkCommandService;
use App\Services\Network\Omada\OmadaSessionManager;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Models\Device;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;
use InvalidArgumentException;

class NetworkConnectionController extends Controller
{
    /**
     * Display configured network controller integrations.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $canManageCredentials = $user->can('network.credentials.manage');
        $visibleSiteIds = $this->visibleSites($request)->select('id');

        $canManageDevices = $user->can('network.devices.manage');

        $availableSites = $canManageDevices
            ? $this->visibleSites($request)
                ->orderBy('name')
                ->get(['id', 'name', 'organization_id'])
                ->map(fn (Site $site) => [
                    'id' => $site->id,
                    'name' => $site->name,
                    'organization_id' => $site->organization_id,
                ])
                ->values()
            : collect();

        $integrations = NetworkIntegration::query()
            ->whereIn('site_id', $visibleSiteIds)
            ->with([
                'organization:id,name',
                'site:id,name,slug',
            ])
            ->latest()
            ->get()
            ->map(function (NetworkIntegration $integration) use (
                $canManageCredentials
            ) {
                $credential = null;

                if ($integration->provider === 'omada') {
                    $credential = NetworkCredential::query()
                        ->where('site_id', $integration->site_id)
                        ->where('provider', 'omada')
                        ->where('credential_type', 'hotspot_operator')
                        ->where('status', 'active')
                        ->latest('id')
                        ->first();
                }

                return [
                    'id' => $integration->id,
                    'provider' => $integration->provider,
                    'name' => $integration->name,
                    'controller_url' => $integration->controller_url,
                    'controller_version' => $integration->controller_version,
                    'controller_site_id' => $integration->controller_site_id,
                    'status' => $integration->status,

                    'last_connected_at' => $integration->last_connected_at
                        ? $integration->last_connected_at->toIso8601String()
                        : null,

                    'last_error' => $integration->last_error,

                    'organization' => [
                        'id' => $integration->organization?->id,
                        'name' => $integration->organization?->name,
                    ],

                    'site' => [
                        'id' => $integration->site?->id,
                        'name' => $integration->site?->name,
                        'slug' => $integration->site?->slug,
                    ],

                    'controller_id_configured' => !empty(
                        data_get($integration->settings, 'controller_id')
                    ),

                    'api_region' => data_get(
                        $integration->settings,
                        'api_region'
                    ),

                    'controller_id' => $canManageCredentials
                        ? data_get($integration->settings, 'controller_id')
                        : null,

                    'credential_configured' => (bool) (
                        $credential &&
                        $credential->username &&
                        $credential->secret
                    ),

                    'credential_username' => $canManageCredentials
                        ? $credential?->username
                        : null,

                    'can_manage_credentials' => $canManageCredentials,
                ];
            });

        // Credentials: never select or expose the encrypted secret.
        $credentials = NetworkCredential::query()
            ->whereIn('site_id', $visibleSiteIds)
            ->with(['site:id,name', 'device:id'])
            ->latest('id')
            ->limit(10)
            ->get([
                'id',
                'site_id',
                'device_id',
                'provider',
                'credential_type',
                'username',
                'status',
                'created_at',
            ])
            ->map(fn (NetworkCredential $credential) => [
                'id' => $credential->id,
                'provider' => $credential->provider,
                'credential_type' => $credential->credential_type,
                'username' => $credential->username,
                'status' => $credential->status,
                'site' => $credential->site?->name,
                'device_id' => $credential->device_id,
                'created_at' => $credential->created_at?->toIso8601String(),
            ]);

        $commands = NetworkCommand::query()
            ->whereIn('site_id', $visibleSiteIds)
            ->with([
                'integration:id,name,provider',
                'site:id,name',
            ])
            ->latest('id')
            ->limit(10)
            ->get([
                'id',
                'network_integration_id',
                'site_id',
                'device_id',
                'wifi_session_id',
                'command_uuid',
                'command_type',
                'target_mac',
                'status',
                'attempts',
                'last_attempt_at',
                'executed_at',
                'created_at',
            ])
            ->map(fn (NetworkCommand $command) => [
                'id' => $command->id,
                'command_uuid' => $command->command_uuid,
                'command_type' => $command->command_type,
                'target_mac' => $command->target_mac,
                'status' => $command->status,
                'attempts' => $command->attempts,
                'site' => $command->site?->name,
                'integration' => $command->integration?->name,
                'device_id' => $command->device_id,
                'wifi_session_id' => $command->wifi_session_id,
                'last_attempt_at' => $command->last_attempt_at?->toIso8601String(),
                'executed_at' => $command->executed_at?->toIso8601String(),
                'created_at' => $command->created_at?->toIso8601String(),
            ]);

        $sessions = WifiSession::query()
            ->whereIn('site_id', $visibleSiteIds)
            ->orderByRaw(
                "CASE WHEN status = 'expired' OR (status = 'active' AND expires_at IS NOT NULL AND expires_at <= ?) THEN 0 ELSE 1 END",
                [now()]
            )
            ->with([
                'site:id,name',
                'customer:id,name,phone',
                'subscription:id,customer_id,package_id,package_name,amount,package_snapshot,status,expires_at',
            ])
            ->latest('id')
            ->limit(50)
            ->get([
                'id',
                'site_id',
                'subscription_id',
                'customer_id',
                'device_id',
                'client_mac',
                'client_ip',
                'started_at',
                'expires_at',
                'ended_at',
                'bytes_in',
                'bytes_out',
                'status',
                'created_at',
            ])
            ->map(function (WifiSession $session) {
                $expiredByTime = $session->status === 'active'
                    && $session->expires_at
                    && $session->expires_at->isPast();

                $isExpired = $session->status === 'expired' || $expiredByTime;

                return [
                'id' => $session->id,
                'site' => $session->site?->name,
                'subscription_id' => $session->subscription_id,
                'customer_name' => $session->customer?->name,
                'customer_phone' => $session->customer?->phone,
                'package_name' => $session->subscription?->package_name
                    ?: data_get(
                        $session->subscription?->package_snapshot,
                        'name'
                    ),
                'subscription_status' => $session->subscription?->status,
                'amount' => $session->subscription?->amount,
                'device_id' => $session->device_id,
                'client_mac' => $session->client_mac,
                'client_ip' => $session->client_ip,
                'status' => $isExpired ? 'expired' : $session->status,
                'expiry_note' => $isExpired
                    ? 'Expired in NACPASI; Omada disconnect not verified.'
                    : null,
                'started_at' => $session->started_at?->toIso8601String(),
                'expires_at' => $session->expires_at?->toIso8601String(),
                'ended_at' => $session->ended_at?->toIso8601String(),
                'bytes_in' => $session->bytes_in,
                'bytes_out' => $session->bytes_out,
                ];
            });

        $logs = NetworkLog::query()
            ->whereIn('site_id', $visibleSiteIds)
            ->with(['site:id,name', 'device:id'])
            ->latest('occurred_at')
            ->limit(10)
            ->get([
                'id',
                'site_id',
                'device_id',
                'level',
                'event',
                'message',
                'occurred_at',
            ])
            ->map(fn (NetworkLog $log) => [
                'id' => $log->id,
                'site' => $log->site?->name,
                'device_id' => $log->device_id,
                'level' => $log->level,
                'event' => $log->event,
                // Do not expose the raw context JSON.
                'message' => $log->message
                    ? \Illuminate\Support\Str::limit(
                        preg_replace(
                            '/(password|secret|token|authorization)\\s*[:=]\\s*\\S+/i',
                            '$1=[REDACTED]',
                            $log->message
                        ),
                        240
                    )
                    : null,
                'occurred_at' => $log->occurred_at?->toIso8601String(),
            ]);

        $records = [
            'integrations' => $integrations->take(10)->values(),
            'credentials' => $credentials,
            'commands' => $commands,
            'sessions' => $sessions,
            'logs' => $logs,
            'counts' => [
                'integrations' => NetworkIntegration::whereIn('site_id', $visibleSiteIds)->count(),
                'credentials' => NetworkCredential::whereIn('site_id', $visibleSiteIds)->count(),
                'commands' => NetworkCommand::whereIn('site_id', $visibleSiteIds)->count(),
                'sessions' => WifiSession::whereIn('site_id', $visibleSiteIds)->count(),
                'logs' => NetworkLog::whereIn('site_id', $visibleSiteIds)->count(),
            ],
        ];

        return Inertia::render('NetworkConnections/Index', [
            'integrations' => $integrations,
            'canManageCredentials' => $canManageCredentials,
            'records' => $records,
            'canManageDevices' => $canManageDevices,
            'availableSites' => $availableSites,
        ]);
    }

    /**
     * Display the available network technology integrations.
     */
    public function technologiesIndex(): Response
    {
        return Inertia::render('NetworkConnections/Technologies');
    }

    /**
     * Display MikroTik routers separately from Omada integrations.
     */
    public function mikrotikIndex(Request $request): Response
    {
        $visibleSiteIds = $this->visibleSites($request)->select('id');
        $canManageDevices = $request->user()->can('network.devices.manage');

        $integrations = NetworkIntegration::query()
            ->whereIn('site_id', $visibleSiteIds)
            ->where('provider', 'mikrotik')
            ->with([
                'organization:id,name',
                'site:id,name,slug',
                'routerDevice:id,site_id,name,model,mac_address,ip_address,serial_number,firmware_version,status,last_seen_at',
            ])
            ->latest()
            ->get()
            ->map(function (NetworkIntegration $integration) {
                $device = $integration->routerDevice;

                $commandCounts = NetworkCommand::query()
                    ->where('network_integration_id', $integration->id)
                    ->selectRaw('status, COUNT(*) as aggregate')
                    ->groupBy('status')
                    ->pluck('aggregate', 'status');

                $sessionsQuery = WifiSession::query()
                    ->where('site_id', $integration->site_id)
                    ->whereHas('networkCommands', function ($query) use ($integration) {
                        $query->where('network_integration_id', $integration->id);
                    });

                $sessions = (clone $sessionsQuery)
                    ->with([
                        'customer:id,name,phone',
                        'subscription:id,package_name,status,expires_at,amount,reference',
                    ])
                    ->latest('id')
                    ->limit(100)
                    ->get()
                    ->map(fn (WifiSession $session) => [
                        'id' => $session->id,
                        'client_mac' => $session->client_mac,
                        'client_ip' => $session->client_ip,
                        'status' => $session->status,
                        'started_at' => $session->started_at?->toIso8601String(),
                        'expires_at' => $session->expires_at?->toIso8601String(),
                        'ended_at' => $session->ended_at?->toIso8601String(),
                        'bytes_in' => (int) $session->bytes_in,
                        'bytes_out' => (int) $session->bytes_out,
                        'customer' => [
                            'name' => $session->customer?->name,
                            'phone' => $session->customer?->phone,
                        ],
                        'subscription' => [
                            'reference' => $session->subscription?->reference,
                            'package_name' => $session->subscription?->package_name,
                            'status' => $session->subscription?->status,
                            'amount' => $session->subscription?->amount,
                            'expires_at' => $session->subscription?->expires_at?->toIso8601String(),
                        ],
                    ])
                    ->values();

                $recentCommands = NetworkCommand::query()
                    ->where('network_integration_id', $integration->id)
                    ->with('wifiSession:id,client_mac,client_ip,status')
                    ->latest('id')
                    ->limit(50)
                    ->get()
                    ->map(fn (NetworkCommand $command) => [
                        'id' => $command->id,
                        'uuid' => $command->command_uuid,
                        'type' => $command->command_type,
                        'target_mac' => $command->target_mac,
                        'status' => $command->status,
                        'attempts' => (int) $command->attempts,
                        'response' => $command->response,
                        'error_message' => $command->error_message,
                        'created_at' => $command->created_at?->toIso8601String(),
                        'executed_at' => $command->executed_at?->toIso8601String(),
                        'session' => $command->wifiSession ? [
                            'id' => $command->wifiSession->id,
                            'client_mac' => $command->wifiSession->client_mac,
                            'client_ip' => $command->wifiSession->client_ip,
                            'status' => $command->wifiSession->status,
                        ] : null,
                    ])
                    ->values();

                return [
                    'id' => $integration->id,
                    'name' => $integration->name,
                    'status' => $integration->status,
                    'last_error' => $integration->last_error,
                    'last_connected_at' => $integration->last_connected_at?->toIso8601String(),
                    'site' => $integration->site?->name,
                    'organization' => $integration->organization?->name,
                    'router' => $device ? [
                        'id' => $device->id,
                        'name' => $device->name,
                        'model' => $device->model,
                        'mac_address' => $device->mac_address,
                        'ip_address' => $device->ip_address,
                        'serial_number' => $device->serial_number,
                        'firmware_version' => $device->firmware_version,
                        'status' => $device->status,
                        'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                    ] : null,
                    'commands' => [
                        'pending' => (int) ($commandCounts['pending'] ?? 0),
                        'processing' => (int) ($commandCounts['processing'] ?? 0),
                        'succeeded' => (int) ($commandCounts['succeeded'] ?? 0),
                        'failed' => (int) ($commandCounts['failed'] ?? 0),
                    ],
                    'session_counts' => [
                        'total' => (clone $sessionsQuery)->count(),
                        'active' => (clone $sessionsQuery)->where('wifi_sessions.status', 'active')->count(),
                        'expired' => (clone $sessionsQuery)->where('wifi_sessions.status', 'expired')->count(),
                        'disconnected' => (clone $sessionsQuery)->where('wifi_sessions.status', 'disconnected')->count(),
                    ],
                    'sessions' => $sessions,
                    'recent_commands' => $recentCommands,
                ];
            })
            ->values();

        $availableSites = $canManageDevices
            ? $this->visibleSites($request)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Site $site) => [
                    'id' => $site->id,
                    'name' => $site->name,
                ])
                ->values()
            : collect();

        return Inertia::render('NetworkConnections/MikroTik', [
            'integrations' => $integrations,
            'availableSites' => $availableSites,
            'canManageDevices' => $canManageDevices,
        ]);
    }

    /**
     * Queue a disconnect request for a session owned by this MikroTik router.
     */
    public function disconnectMikrotik(
        Request $request,
        NetworkIntegration $integration,
        WifiSession $session,
        NetworkCommandService $commandService
    ): RedirectResponse {
        abort_unless($request->user()->can('network.devices.manage'), 403);

        abort_unless($integration->provider === 'mikrotik', 404);

        abort_unless(
            $this->visibleSites($request)
                ->whereKey($integration->site_id)
                ->exists(),
            404
        );

        $belongsToRouter = WifiSession::query()
            ->whereKey($session->id)
            ->where('site_id', $integration->site_id)
            ->whereHas('networkCommands', function ($query) use ($integration) {
                $query->where('network_integration_id', $integration->id);
            })
            ->exists();

        abort_unless($belongsToRouter, 404);

        if ($session->status !== 'active' || $session->ended_at !== null) {
            throw ValidationException::withMessages([
                'session' => 'Only an active session can be disconnected.',
            ]);
        }

        try {
            $command = $commandService->disconnectClient($integration, $session);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'session' => $exception->getMessage(),
            ]);
        }

        return back()->with(
            'success',
            $command->status === 'succeeded'
                ? 'The router has already confirmed this disconnect.'
                : 'Disconnect command queued. The session will update after the router acknowledges it.'
        );
    }

    /**
 * Register a MikroTik router and issue its one-time API token.
 */
public function registerMikrotik(Request $request): RedirectResponse
{
    abort_unless(
        $request->user()->can('network.devices.manage'),
        403
    );

    $data = $request->validate([
        'site_id' => ['required', 'integer'],
        'name' => ['required', 'string', 'max:255'],
        'model' => ['required', 'string', 'max:255'],
        'mac_address' => [
            'nullable',
            'string',
            'max:50',
            'regex:/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/',
        ],
        'serial_number' => ['nullable', 'string', 'max:255'],
    ]);

    $site = $this->visibleSites($request)
        ->whereKey($data['site_id'])
        ->firstOrFail();

    // Never issue a second MikroTik integration for the same site.
    if (
        NetworkIntegration::query()
            ->where('site_id', $site->id)
            ->where('provider', 'mikrotik')
            ->exists()
    ) {
        throw ValidationException::withMessages([
            'site_id' => 'This site already has a MikroTik integration.',
        ]);
    }

    // 256-bit random token, URL-safe for RouterOS configuration.
    $token = rtrim(
        strtr(base64_encode(random_bytes(32)), '+/', '-_'),
        '='
    );

    DB::transaction(function () use ($data, $site, $token) {
        $device = Device::create([
            'site_id' => $site->id,
            'name' => $data['name'],
            'vendor' => 'MikroTik',
            'model' => $data['model'],
            'device_type' => 'router',
            'mac_address' => $data['mac_address'] ?? null,
            'serial_number' => $data['serial_number'] ?? null,
            'status' => 'offline',
        ]);

        $integration = NetworkIntegration::create([
            'organization_id' => $site->organization_id,
            'site_id' => $site->id,
            'router_device_id' => $device->id,
            'provider' => 'mikrotik',
            'name' => $data['name'],
            'controller_url' => null,
            'status' => 'pending',
            'settings' => [
                'transport' => 'https',
                'authentication' => 'bearer_token',
            ],
        ]);

        $credential = new NetworkCredential();

        $credential->site_id = $site->id;
        $credential->device_id = $device->id;
        $credential->provider = 'mikrotik';
        $credential->credential_type = 'router_api_token';
        $credential->username = $device->name;

        // Store only the SHA-256 digest; never store the raw token.
        // Both fields contain the same digest. The secret field is encrypted
        // by the NetworkCredential model, while token_hash is indexed for lookup.
        $tokenHash = hash('sha256', $token);

        $credential->secret = $tokenHash;
        $credential->token_hash = $tokenHash;
        $credential->status = 'active';
        $credential->save();
    });

    return back()
        ->with('success', 'MikroTik router registered successfully.')
        ->with('mikrotik_router_token', $token);
}

    /**
     * Regenerate the API token for an existing MikroTik router.
     */
    public function regenerateMikrotikToken(
        Request $request,
        NetworkIntegration $integration
    ): RedirectResponse {
        abort_unless(
            $request->user()->can('network.devices.manage'),
            403
        );

        $visibleSiteIds = $this->visibleSites($request)->select('id');

        $integration = NetworkIntegration::query()
            ->whereKey($integration->id)
            ->whereIn('site_id', $visibleSiteIds)
            ->where('provider', 'mikrotik')
            ->whereNotNull('router_device_id')
            ->whereIn('status', ['pending', 'active'])
            ->firstOrFail();

        $token = rtrim(
            strtr(base64_encode(random_bytes(32)), '+/', '-_'),
            '='
        );

        DB::transaction(function () use (
            $integration,
            $token,
            $visibleSiteIds
        ): void {
            $lockedIntegration = NetworkIntegration::query()
                ->whereKey($integration->id)
                ->whereIn('site_id', $visibleSiteIds)
                ->where('provider', 'mikrotik')
                ->whereNotNull('router_device_id')
                ->whereIn('status', ['pending', 'active'])
                ->lockForUpdate()
                ->firstOrFail();

            $credential = NetworkCredential::query()
                ->where('site_id', $lockedIntegration->site_id)
                ->where('device_id', $lockedIntegration->router_device_id)
                ->where('provider', 'mikrotik')
                ->where('credential_type', 'router_api_token')
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $credential) {
                throw ValidationException::withMessages([
                    'token' => 'The existing MikroTik router credential was not found. No new credential was created.',
                ]);
            }

            $tokenHash = hash('sha256', $token);

            $credential->secret = $tokenHash;
            $credential->token_hash = $tokenHash;
            $credential->save();
        });

        return back()
            ->with('success', 'MikroTik router token regenerated. Configure the new token on the router.')
            ->with('mikrotik_router_token', $token);
    }


    /**
     * Save Omada controller configuration and Hotspot Operator credentials.
     */
    public function updateOmadaSettings(
        Request $request,
        NetworkIntegration $integration,
        OmadaSessionManager $sessionManager
    ): RedirectResponse {
        abort_unless(
            $request->user()->can('network.credentials.manage'),
            403
        );

        abort_unless(
            $this->visibleSites($request)
                ->whereKey($integration->site_id)
                ->exists(),
            404
        );

        abort_unless($integration->provider === 'omada', 404);

        $existingCredential = NetworkCredential::query()
            ->where('site_id', $integration->site_id)
            ->where('provider', 'omada')
            ->where('credential_type', 'hotspot_operator')
            ->latest('id')
            ->first();

        $passwordRules = (
            $existingCredential &&
            filled($existingCredential->secret)
        )
            ? ['nullable', 'string', 'max:1024']
            : ['required', 'string', 'min:1', 'max:1024'];

        $data = $request->validate([
            'controller_url' => [
                'required',
                'string',
                'url',
                'max:2048',
            ],

            'controller_version' => [
                'nullable',
                'string',
                'max:50',
            ],

            'controller_site_id' => [
                'nullable',
                'string',
                'max:255',
            ],

            'controller_id' => [
                'required',
                'string',
                'min:8',
                'max:128',
                'regex:/^[A-Za-z0-9_-]+$/',
            ],

            'api_region' => [
                'required',
                'string',
                'max:30',
                'regex:/^[a-z0-9-]+$/',
            ],

            'hotspot_username' => [
                'required',
                'string',
                'max:255',
            ],

            'hotspot_password' => $passwordRules,
        ]);

        $controllerUrl = rtrim($data['controller_url'], '/');

        $host = strtolower(
            (string) parse_url($controllerUrl, PHP_URL_HOST)
        );

        if (
            !str_starts_with($controllerUrl, 'https://') ||
            (
                $host !== 'tplinkcloud.com' &&
                !str_ends_with($host, '.tplinkcloud.com')
            )
        ) {
            throw ValidationException::withMessages([
                'controller_url' =>
                    'Tumia HTTPS Omada Cloud Controller URL halali ya tplinkcloud.com.',
            ]);
        }

        DB::transaction(function () use (
            $integration,
            $data,
            $controllerUrl,
            $existingCredential
        ) {
            $integration->refresh();

            $settings = $integration->settings ?? [];

            $settings['controller_id'] = $data['controller_id'];
            $settings['api_region'] = $data['api_region'];

            $integration->forceFill([
                'controller_url' => $controllerUrl,
                'controller_version' => $data['controller_version'] ?? null,
                'controller_site_id' => $data['controller_site_id'] ?: null,
                'settings' => $settings,

                // Previous authentication no longer verifies
                // the newly saved configuration.
                'status' => 'pending',
                'last_connected_at' => null,
                'last_error' => null,
            ])->save();

            $credential = $existingCredential
                ? NetworkCredential::query()->findOrFail(
                    $existingCredential->id
                )
                : new NetworkCredential();

            $credential->site_id = $integration->site_id;
            $credential->device_id = null;
            $credential->provider = 'omada';
            $credential->credential_type = 'hotspot_operator';
            $credential->username = $data['hotspot_username'];
            $credential->status = 'active';

            // Empty password means retain the existing encrypted secret.
            if (
                isset($data['hotspot_password']) &&
                $data['hotspot_password'] !== ''
            ) {
                // NetworkCredential model encrypts this automatically.
                $credential->secret = $data['hotspot_password'];
            }

            $credential->save();
        });

        // Remove the previous cached authentication session.
        $sessionManager->invalidate($integration);

        return back()->with('success', 'Omada configuration saved successfully.');
    }

    /**
     * Perform a fresh authentication test against a network controller.
     */
    public function test(
        Request $request,
        NetworkIntegration $integration,
        NetworkManager $networkManager
    ): RedirectResponse {
        abort_unless(
            $this->visibleSites($request)
                ->whereKey($integration->site_id)
                ->exists(),
            404
        );

        $startedAt = hrtime(true);

        try {
            $result = $networkManager->testConnection($integration);

            $latencyMs = round(
                (hrtime(true) - $startedAt) / 1_000_000,
                2
            );

            $result = [
                'integration_id' => $integration->id,
                'provider' => $integration->provider,
                'success' => (bool) ($result['success'] ?? false),
                'message' => $result['message'] ?? 'Connection test completed.',
                'test_type' => 'fresh_api_authentication',
                'latency_ms' => $latencyMs,
                'tested_at' => now()->toIso8601String(),
                'controller_version' => $integration->controller_version,
            ];

            return back()->with('connection_test', $result);
        } catch (Throwable $exception) {
            report($exception);

            $integration->forceFill([
                'status' => 'error',
                'last_error' => 'Connection test could not be completed. Check server logs.',
            ])->save();

            Log::warning('Network connection test failed.', [
                'integration_id' => $integration->id,
                'provider' => $integration->provider,
                'exception' => get_class($exception),
            ]);

            return back()->with('connection_test', [
                'integration_id' => $integration->id,
                'provider' => $integration->provider,
                'success' => false,
                'message' => 'Connection test could not be completed. Check the integration configuration and server logs.',
                'test_type' => 'fresh_api_authentication',
                'latency_ms' => round(
                    (hrtime(true) - $startedAt) / 1_000_000,
                    2
                ),
                'tested_at' => now()->toIso8601String(),
                'controller_version' => $integration->controller_version,
            ]);
        }
    }

    /**
     * Organizations visible to the authenticated user.
     */
    private function visibleOrganizations(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Organization::query();
        }

        return Organization::query()
            ->where(function ($query) use ($user) {
                $query->where('owner_user_id', $user->id)
                    ->orWhereHas('users', function ($members) use ($user) {
                        $members->where('users.id', $user->id)
                            ->where('organization_user.status', 'active');
                    });
            });
    }

    /**
     * Sites visible through organization or direct active site membership.
     */
    private function visibleSites(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Site::query();
        }

        $organizationIds = $this->visibleOrganizations($request)->select('id');

        return Site::query()
            ->where(function ($query) use ($user, $organizationIds) {
                $query->whereIn('organization_id', $organizationIds)
                    ->orWhereHas('users', function ($members) use ($user) {
                        $members->where('users.id', $user->id)
                            ->where('site_user.status', 'active');
                    });
            });
    }

}