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
        ]);

        /** @var Device $device */
        $device = $request->attributes->get('mikrotik_device');

        /** @var NetworkIntegration $integration */
        $integration = $request->attributes->get('mikrotik_integration');

        DB::transaction(function () use (
            $device,
            $integration,
            $validated
        ): void {
            $device->forceFill([
                'status' => 'online',
                'last_seen_at' => now(),
                'firmware_version' => $validated['firmware_version']
                    ?? $device->firmware_version,
                'model' => $validated['router_model']
                    ?? $device->model,
            ])->save();

            $integration->forceFill([
                'status' => 'active',
                'last_connected_at' => now(),
                'last_error' => null,
            ])->save();
        });

        return response()->json([
            'success' => true,
            'router' => [
                'id' => $device->id,
                'status' => 'online',
                'last_seen_at' => $device->fresh()->last_seen_at?->toISOString(),
            ],
            'integration' => [
                'id' => $integration->id,
                'status' => 'active',
            ],
            'server_time' => now()->toISOString(),
        ]);
    }
}