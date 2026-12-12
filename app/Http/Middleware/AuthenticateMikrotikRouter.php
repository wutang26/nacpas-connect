<?php

namespace App\Http\Middleware;

use App\Models\NetworkCredential;
use App\Models\NetworkIntegration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMikrotikRouter
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (
            ! is_string($token) ||
            strlen($token) !== 43 ||
            ! preg_match('/^[A-Za-z0-9_-]{43}$/', $token)
        ) {
            return response()->json([
                'message' => 'Unauthenticated router.',
            ], 401);
        }

        $tokenHash = hash('sha256', $token);

        $credential = NetworkCredential::query()
            ->where('provider', 'mikrotik')
            ->where('credential_type', 'router_api_token')
            ->where('status', 'active')
            ->where('token_hash', $tokenHash)
            ->first();

        if (
            ! $credential ||
            ! is_string($credential->token_hash) ||
            ! hash_equals($credential->token_hash, $tokenHash)
        ) {
            return response()->json([
                'message' => 'Unauthenticated router.',
            ], 401);
        }

        $device = $credential->device;
        $site = $credential->site;

        if (
            ! $device ||
            ! $site ||
            (int) $device->site_id !== (int) $credential->site_id ||
            (int) $site->id !== (int) $credential->site_id ||
            $device->device_type !== 'router' ||
            strtolower($device->vendor) !== 'mikrotik' ||
            $device->status === 'disabled'
        ) {
            return response()->json([
                'message' => 'Router registration is invalid.',
            ], 403);
        }

        $integration = NetworkIntegration::query()
            ->where('provider', 'mikrotik')
            ->where('site_id', $credential->site_id)
            ->where('router_device_id', $device->id)
            ->where('organization_id', $site->organization_id)
            ->whereIn('status', ['pending', 'active'])
            ->first();

        if (! $integration) {
            return response()->json([
                'message' => 'Router integration is unavailable.',
            ], 403);
        }

        $request->attributes->set('mikrotik_credential', $credential);
        $request->attributes->set('mikrotik_device', $device);
        $request->attributes->set('mikrotik_site', $site);
        $request->attributes->set('mikrotik_integration', $integration);

        return $next($request);
    }
}