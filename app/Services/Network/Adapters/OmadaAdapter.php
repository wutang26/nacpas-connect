<?php

namespace App\Services\Network\Adapters;

use App\Models\NetworkIntegration;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Services\Network\Contracts\NetworkAdapterInterface;
use App\Services\Network\Omada\OmadaSessionManager;
use Illuminate\Support\Facades\Http;
use Throwable;

class OmadaAdapter implements NetworkAdapterInterface
{
    public function __construct(
        private OmadaSessionManager $sessionManager
    ) {
    }

    public function testConnection(NetworkIntegration $integration): array
    {
        try {
            $session = $this->sessionManager->refresh($integration);

            if (empty($session['csrf_token']) || empty($session['session_cookie'])) {
                throw new \RuntimeException('Omada session data is incomplete.');
            }

            $integration->forceFill([
                'status' => 'active',
                'last_connected_at' => now(),
                'last_error' => null,
            ])->save();

            return [
                'success' => true,
                'provider' => 'omada',
                'message' => 'Fresh authentication with the Omada API succeeded.',
                'controller_version' => $integration->controller_version,
            ];
        } catch (Throwable $exception) {
            report($exception);

            $integration->forceFill([
                'status' => 'error',
                'last_error' => 'Omada authentication failed. Check the integration configuration and server logs.',
            ])->save();

            return [
                'success' => false,
                'provider' => 'omada',
                'message' => 'Omada API authentication failed. Check the integration configuration and server logs.',
                'controller_version' => $integration->controller_version,
            ];
        }
    }

    public function authorizeClient(
        NetworkIntegration $integration,
        WifiSession $session
    ): array {
        $context = WifiPortalContext::query()
            ->where('wifi_session_id', $session->id)
            ->where('subscription_id', $session->subscription_id)
            ->where('site_id', $session->site_id)
            ->where('context_status', 'attached')
            ->whereIn('authorization_status', ['queued', 'authorizing'])
            ->latest('id')
            ->first();

        if (! $context) {
            return [
                'success' => false,
                'outcome' => 'rejected',
                'provider' => 'omada',
                'message' => 'Trusted Omada portal context was not found for this WiFi session.',
            ];
        }

        if (
            empty($context->client_mac) ||
            empty($context->client_ip) ||
            empty($context->ap_mac) ||
            empty($context->ssid_name) ||
            ($context->radio_id === null || trim((string) $context->radio_id) === '') ||
            empty($context->controller_site_id) ||
            empty($context->redirect_url)
        ) {
            return [
                'success' => false,
                'outcome' => 'rejected',
                'provider' => 'omada',
                'message' => 'Required Omada external portal parameters are incomplete.',
            ];
        }

        if (
            strtoupper($context->client_mac) !== strtoupper($session->client_mac) ||
            (int) $integration->site_id !== (int) $session->site_id
        ) {
            return [
                'success' => false,
                'outcome' => 'rejected',
                'provider' => 'omada',
                'message' => 'Omada portal context does not match the claimed WiFi device.',
            ];
        }

        $settings = $integration->settings ?? [];
        $controllerId = $settings['controller_id'] ?? null;
        $baseUrl = rtrim((string) $integration->controller_url, '/');

        $configuredControllerSite = $integration->controller_site_id
            ?: ($settings['controller_site_id'] ?? null);

        if (
            empty($controllerId) ||
            ! str_starts_with($baseUrl, 'https://') ||
            (
                $configuredControllerSite &&
                ! hash_equals(
                    (string) $configuredControllerSite,
                    (string) $context->controller_site_id
                )
            )
        ) {
            return [
                'success' => false,
                'outcome' => 'rejected',
                'provider' => 'omada',
                'message' => 'Omada controller configuration does not match the portal context.',
            ];
        }

        $redirect = parse_url($context->redirect_url);

        if (
            ! is_array($redirect) ||
            ! in_array(strtolower($redirect['scheme'] ?? ''), ['http', 'https'], true) ||
            empty($redirect['host']) ||
            isset($redirect['user']) ||
            isset($redirect['pass'])
        ) {
            return [
                'success' => false,
                'outcome' => 'rejected',
                'provider' => 'omada',
                'message' => 'The original Omada redirect URL is invalid.',
            ];
        }

        try {
            $credentials = $this->sessionManager->getSession($integration);

            $snapshot = $session->subscription?->package_snapshot ?? [];
            $expiresAt = $session->expires_at;

            if (! $expiresAt) {
                return [
                    'success' => false,
                    'outcome' => 'rejected',
                    'provider' => 'omada',
                    'message' => 'WiFi session expiry is missing.',
                ];
            }

            $payload = [
                'clientMac' => $context->client_mac,
                'clientIp' => $context->client_ip,
                'apMac' => $context->ap_mac,
                'ssidName' => $context->ssid_name,
                'radioId' => $context->radio_id,
                'time' => $expiresAt->getTimestamp() * 1000,
                'authType' => '4',
                'originUrl' => $context->redirect_url,
            ];

            if (! empty($snapshot['data_limit_bytes'])) {
                $payload['totalTrafficLimitBytes'] =
                    (int) $snapshot['data_limit_bytes'];
            } elseif (! empty($snapshot['data_limit'])) {
                $payload['totalTrafficLimitBytes'] =
                    (int) $snapshot['data_limit'];
            } elseif (! empty($snapshot['data_limit_bytes'])) {
                $payload['totalTrafficLimitBytes'] =
                    (int) $snapshot['data_limit_bytes'];
            }

            if (! empty($snapshot['download_speed_kbps'])) {
                $payload['downloadRateLimitKbps'] =
                    (int) $snapshot['download_speed_kbps'];
            }

            if (! empty($snapshot['upload_speed_kbps'])) {
                $payload['uploadRateLimitKbps'] =
                    (int) $snapshot['upload_speed_kbps'];
            }

            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders([
                    'Csrf-Token' => $credentials['csrf_token'],
                    'Cookie' => 'TPOMADA_SESSIONID='.$credentials['session_cookie'],
                ])
                ->timeout(25)
                ->post(
                    "{$baseUrl}/{$controllerId}/api/v2/hotspot/extPortal/auth",
                    $payload
                );

            $data = $response->json();

            if (
                is_array($data) &&
                array_key_exists('errorCode', $data) &&
                (int) $data['errorCode'] !== 0
            ) {
                return [
                    'success' => false,
                    'outcome' => 'rejected',
                    'provider' => 'omada',
                    'message' => 'Omada rejected the client authorization request.',
                ];
            }

            if (! $response->successful() || ! is_array($data)) {
                return [
                    'success' => false,
                    'outcome' => 'unknown',
                    'provider' => 'omada',
                    'message' => 'Omada authorization response could not be confirmed.',
                ];
            }

            if ((int) ($data['errorCode'] ?? -1) === 0) {
                return [
                    'success' => true,
                    'provider' => 'omada',
                    'message' => 'Client authorization successfully confirmed by Omada.',
                ];
            }

            return [
                'success' => false,
                'outcome' => 'unknown',
                'provider' => 'omada',
                'message' => 'Omada authorization response could not be confirmed.',
            ];
        } catch (Throwable $exception) {
            report($exception);

            return [
                'success' => false,
                'outcome' => 'unknown',
                'provider' => 'omada',
                'message' => 'Omada request outcome could not be confirmed.',
            ];
        }
    }

    public function disconnectClient(
        NetworkIntegration $integration,
        WifiSession $session
    ): array {
        return [
            'success' => false,
            'provider' => 'omada',
            'message' => 'Client disconnection is not implemented yet.',
        ];
    }

    public function getClientStatus(
        NetworkIntegration $integration,
        string $macAddress
    ): array {
        return [
            'success' => false,
            'provider' => 'omada',
            'mac_address' => $macAddress,
            'message' => 'Client status lookup is not implemented yet.',
        ];
    }
}
