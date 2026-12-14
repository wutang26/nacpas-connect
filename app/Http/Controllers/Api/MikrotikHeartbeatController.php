<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\NetworkIntegration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MikrotikHeartbeatController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'firmware_version' => ['nullable', 'string', 'max:100'],
            'router_model' => ['nullable', 'string', 'max:100'],

            'hotspot_servers' => ['sometimes', 'array', 'max:100'],
            'hotspot_servers.*.name' => ['nullable', 'string', 'max:100'],
            'hotspot_servers.*.interface' => ['nullable', 'string', 'max:100'],
            'hotspot_servers.*.profile' => ['nullable', 'string', 'max:100'],
            'hotspot_servers.*.address_pool' => ['nullable', 'string', 'max:100'],

            'active_users' => ['sometimes', 'array', 'max:500'],
            'active_users.*.user' => ['nullable', 'string', 'max:100'],
            'active_users.*.address' => ['nullable', 'ip'],
            'active_users.*.mac_address' => [
                'nullable',
                'regex:/^[0-9a-fA-F]{2}(:[0-9a-fA-F]{2}){5}$/',
            ],
            'active_users.*.uptime' => ['nullable', 'string', 'max:50'],
            'active_users.*.bytes_in' => ['nullable', 'integer', 'min:0'],
            'active_users.*.bytes_out' => ['nullable', 'integer', 'min:0'],
        ]);

        /** @var Device $device */
        $device = $request->attributes->get('mikrotik_device');

        /** @var NetworkIntegration $integration */
        $integration = $request->attributes->get('mikrotik_integration');

        $hasCompleteTelemetry =
            array_key_exists('hotspot_servers', $validated)
            && array_key_exists('active_users', $validated);

        DB::transaction(function () use (
            $device,
            $integration,
            $validated,
            $hasCompleteTelemetry
        ): void {
            $device->forceFill([
                'status' => 'online',
                'last_seen_at' => now(),
                'firmware_version' => $validated['firmware_version']
                    ?? $device->firmware_version,
                'model' => $validated['router_model']
                    ?? $device->model,
            ])->save();

            $settings = $integration->settings ?? [];

            if (! is_array($settings)) {
                $settings = [];
            }

            if ($hasCompleteTelemetry) {
                $settings['mikrotik_telemetry'] = [
                    'reported_at' => now()->toISOString(),
                    'hotspot_servers' => array_values(array_map(
                        static fn (array $server): array => [
                            'name' => $server['name'] ?? null,
                            'interface' => $server['interface'] ?? null,
                            'profile' => $server['profile'] ?? null,
                            'address_pool' => $server['address_pool'] ?? null,
                        ],
                        $validated['hotspot_servers']
                    )),
                    'active_users' => array_values(array_map(
                        static fn (array $user): array => [
                            'user' => $user['user'] ?? null,
                            'address' => $user['address'] ?? null,
                            'mac_address' => isset($user['mac_address'])
                                ? strtoupper($user['mac_address'])
                                : null,
                            'uptime' => $user['uptime'] ?? null,
                            'bytes_in' => isset($user['bytes_in'])
                                ? (int) $user['bytes_in']
                                : 0,
                            'bytes_out' => isset($user['bytes_out'])
                                ? (int) $user['bytes_out']
                                : 0,
                        ],
                        $validated['active_users']
                    )),
                ];
            }

            $integration->forceFill([
                'status' => 'active',
                'last_connected_at' => now(),
                'last_error' => null,
                'settings' => $settings,
            ])->save();
        });

        return response()->json([
            'success' => true,
            'router' => [
                'id' => $device->id,
                'status' => 'online',
                'last_seen_at' => $device->fresh()
                    ->last_seen_at?->toISOString(),
            ],
            'integration' => [
                'id' => $integration->id,
                'status' => 'active',
                'telemetry_received' => $hasCompleteTelemetry,
            ],
            'server_time' => now()->toISOString(),
        ]);
    }
}
