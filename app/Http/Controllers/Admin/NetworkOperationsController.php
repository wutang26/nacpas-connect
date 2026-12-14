<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\NetworkIntegration;
use App\Models\NetworkCommand;
use App\Models\Organization;
use App\Models\Site;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class NetworkOperationsController extends Controller
{
    private const TELEMETRY_MAX_AGE_SECONDS = 90;

    public function hotspot(Request $request): Response
    {
        $routers = $this->routerTelemetry($request);

        return Inertia::render('NetworkOperations/Hotspot', [
            'routers' => $routers,
            'serverCount' => $routers->sum(
                fn (array $router) => $router['telemetry_fresh']
                    ? count($router['hotspot_servers'])
                    : 0
            ),
            'onlineRouterCount' => $routers->where('telemetry_fresh', true)->count(),
        ]);
    }

    public function onlineUsers(Request $request): Response
    {
        $routers = $this->routerTelemetry($request);

        $users = $routers
            ->filter(fn (array $router) => $router['telemetry_fresh'])
            ->flatMap(function (array $router) {
                return collect($router['active_users'])->map(
                    fn (array $user) => array_merge($user, [
                        'router_id' => $router['id'],
                        'router_name' => $router['router_name'],
                        'site_name' => $router['site_name'],
                    ])
                );
            })
            ->values();

        return Inertia::render('NetworkOperations/OnlineUsers', [
            'routers' => $routers->map(fn (array $router) => [
                'id' => $router['id'],
                'router_name' => $router['router_name'],
                'site_name' => $router['site_name'],
                'telemetry_fresh' => $router['telemetry_fresh'],
                'reported_at' => $router['reported_at'],
            ])->values(),
            'users' => $users,
            'totalOnlineUsers' => $users->count(),
        ]);
    }

    public function routerOsAgent(Request $request): Response
    {
        $routers = $this->routerTelemetry($request);

        if ($routers->isEmpty()) {
            return Inertia::render('NetworkOperations/RouterOsAgent', [
                'routers' => [],
                'summary' => [
                    'total_routers' => 0,
                    'online_agents' => 0,
                    'offline_agents' => 0,
                    'active_users' => 0,
                    'hotspot_servers' => 0,
                    'pending_commands' => 0,
                    'processing_commands' => 0,
                    'succeeded_commands' => 0,
                    'failed_commands' => 0,
                    'unknown_commands' => 0,
                ],
            ]);
        }

        $integrationIds = $routers->pluck('id')->all();

        $integrations = NetworkIntegration::query()
            ->whereIn('id', $integrationIds)
            ->get(['id', 'router_device_id', 'last_connected_at', 'last_error'])
            ->keyBy('id');

        $deviceIds = $integrations
            ->pluck('router_device_id')
            ->filter()
            ->unique()
            ->values();

        $devices = Device::query()
            ->whereIn('id', $deviceIds)
            ->get([
                'id',
                'name',
                'model',
                'mac_address',
                'ip_address',
                'serial_number',
                'firmware_version',
                'status',
                'last_seen_at',
            ])
            ->keyBy('id');

        $commandCounts = NetworkCommand::query()
            ->whereIn('network_integration_id', $integrationIds)
            ->selectRaw('network_integration_id, status, COUNT(*) as aggregate')
            ->groupBy('network_integration_id', 'status')
            ->get()
            ->groupBy('network_integration_id');

        $routers = $routers->map(function (array $router) use (
            $integrations,
            $devices,
            $commandCounts
        ): array {
            $integration = $integrations->get($router['id']);
            $device = $integration
                ? $devices->get($integration->router_device_id)
                : null;

            $counts = $commandCounts->get($router['id'], collect())
                ->pluck('aggregate', 'status');

            $recentCommands = NetworkCommand::query()
                ->where('network_integration_id', $router['id'])
                ->latest('id')
                ->limit(20)
                ->get([
                    'id',
                    'command_uuid',
                    'command_type',
                    'target_mac',
                    'status',
                    'attempts',
                    'response',
                    'error_message',
                    'created_at',
                    'last_attempt_at',
                    'executed_at',
                ])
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
                    'last_attempt_at' => $command->last_attempt_at?->toIso8601String(),
                    'executed_at' => $command->executed_at?->toIso8601String(),
                ])
                ->values();

            return array_merge($router, [
                'router' => $device ? [
                    'name' => $device->name,
                    'model' => $device->model,
                    'mac_address' => $device->mac_address,
                    'ip_address' => $device->ip_address,
                    'serial_number' => $device->serial_number,
                    'firmware_version' => $device->firmware_version,
                    'device_status' => $device->status,
                    'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                ] : null,
                'integration_status' => $integration?->status,
                'last_connected_at' => $integration?->last_connected_at?->toIso8601String(),
                'last_error' => $integration?->last_error,
                'hotspot_server_count' => count($router['hotspot_servers']),
                'active_user_count' => count($router['active_users']),
                'commands' => [
                    'pending' => (int) ($counts['pending'] ?? 0),
                    'processing' => (int) ($counts['processing'] ?? 0),
                    'succeeded' => (int) ($counts['succeeded'] ?? 0),
                    'failed' => (int) ($counts['failed'] ?? 0),
                    'unknown' => (int) ($counts['unknown'] ?? 0),
                ],
                'recent_commands' => $recentCommands,
            ]);
        })->values();

        $summary = [
            'total_routers' => $routers->count(),
            'online_agents' => $routers->where('telemetry_fresh', true)->count(),
            'offline_agents' => $routers->where('telemetry_fresh', false)->count(),
            'active_users' => $routers->sum('active_user_count'),
            'hotspot_servers' => $routers->sum('hotspot_server_count'),
            'pending_commands' => $routers->sum('commands.pending'),
            'processing_commands' => $routers->sum('commands.processing'),
            'succeeded_commands' => $routers->sum('commands.succeeded'),
            'failed_commands' => $routers->sum('commands.failed'),
            'unknown_commands' => $routers->sum('commands.unknown'),
        ];

        return Inertia::render('NetworkOperations/RouterOsAgent', [
            'routers' => $routers,
            'summary' => $summary,
        ]);
    }

    public function sms(): Response
    {
        return Inertia::render('NetworkOperations/SMS', [
            'smsConfigured' => false,
            'sendingEnabled' => false,
            'message' => 'SMS provider haijaunganishwa. Hakuna SMS inayotumwa kwa sasa.',
        ]);
    }

    /**
     * Return only MikroTik integrations belonging to sites
     * the authenticated user is allowed to access.
     */
    private function routerTelemetry(Request $request)
    {
        $siteIds = $this->visibleSiteIds($request);

        if ($siteIds->isEmpty()) {
            return collect();
        }

        $integrations = NetworkIntegration::query()
            ->where('provider', 'mikrotik')
            ->whereIn('site_id', $siteIds)
            ->orderBy('name')
            ->get();

        $siteIdsForLookup = $integrations->pluck('site_id')->filter()->unique();
        $deviceIdsForLookup = $integrations->pluck('router_device_id')->filter()->unique();

        $sites = Site::query()
            ->whereIn('id', $siteIdsForLookup)
            ->get()
            ->keyBy('id');

        $devices = Device::query()
            ->whereIn('id', $deviceIdsForLookup)
            ->get()
            ->keyBy('id');

        return $integrations->map(function (NetworkIntegration $integration) use (
            $sites,
            $devices
        ): array {
            $settings = $integration->settings;

            if (! is_array($settings)) {
                $settings = [];
            }

            $telemetry = $settings['mikrotik_telemetry'] ?? [];

            if (! is_array($telemetry)) {
                $telemetry = [];
            }

            $reportedAt = null;

            try {
                if (! empty($telemetry['reported_at'])) {
                    $reportedAt = Carbon::parse($telemetry['reported_at']);
                }
            } catch (Throwable) {
                $reportedAt = null;
            }

            $telemetryFresh = $reportedAt !== null
                && $reportedAt->greaterThanOrEqualTo(
                    now()->subSeconds(self::TELEMETRY_MAX_AGE_SECONDS)
                )
                && $reportedAt->lessThanOrEqualTo(now()->addSeconds(30));

            $site = $sites->get($integration->site_id);
            $device = $devices->get($integration->router_device_id);

            return [
                'id' => $integration->id,
                'router_name' => $integration->name
                    ?: ($device?->name ?: $device?->model ?: 'MikroTik Router'),
                'router_model' => $device?->model,
                'router_status' => $integration->status,
                'site_id' => $integration->site_id,
                'site_name' => $site?->name ?? 'Unknown site',
                'telemetry_fresh' => $telemetryFresh,
                'reported_at' => $reportedAt?->toISOString(),
                'hotspot_servers' => $telemetryFresh
                    && is_array($telemetry['hotspot_servers'] ?? null)
                        ? array_values($telemetry['hotspot_servers'])
                        : [],
                'active_users' => $telemetryFresh
                    && is_array($telemetry['active_users'] ?? null)
                        ? array_values($telemetry['active_users'])
                        : [],
            ];
        })->values();
    }

    /**
     * Resolve site access using organization ownership/membership
     * and active direct site membership.
     */
    private function visibleSiteIds(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return collect();
        }

        if ($user->hasRole('super_admin')) {
            return Site::query()->pluck('id');
        }

        $organizationIds = Organization::query()
            ->where(function ($query) use ($user) {
                $query->where('owner_user_id', $user->id)
                    ->orWhereHas('users', function ($members) use ($user) {
                        $members->where('users.id', $user->id)
                            ->where('organization_user.status', 'active');
                    });
            })
            ->pluck('id');

        return Site::query()
            ->where(function ($query) use ($user, $organizationIds) {
                $query->whereIn('organization_id', $organizationIds)
                    ->orWhereHas('users', function ($members) use ($user) {
                        $members->where('users.id', $user->id)
                            ->where('site_user.status', 'active');
                    });
            })
            ->pluck('id');
    }
}
