<?php

namespace App\Services\Network;

use App\Models\NetworkIntegration;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Models\WifiSessionCredential;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WifiSessionCredentialService
{
    public function ensureForSession(
        NetworkIntegration $integration,
        WifiSession $session
    ): WifiSessionCredential {
        if ($integration->provider !== 'mikrotik') {
            throw new InvalidArgumentException(
                'HotSpot credentials require a MikroTik integration.'
            );
        }

        if (
            (int) $integration->site_id !== (int) $session->site_id ||
            empty($integration->router_device_id) ||
            empty($session->device_id) ||
            (int) $integration->router_device_id !== (int) $session->device_id
        ) {
            throw new InvalidArgumentException(
                'Router integration and WiFi session do not match.'
            );
        }

        return DB::transaction(function () use ($integration, $session) {
            // Serialize provisioning for this integration. This prevents
            // concurrent sessions from claiming the same client MAC.
            $lockedIntegration = NetworkIntegration::query()
                ->whereKey($integration->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSession = WifiSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedIntegration->provider !== 'mikrotik' ||
                (int) $lockedIntegration->site_id !== (int) $lockedSession->site_id ||
                empty($lockedIntegration->router_device_id) ||
                empty($lockedSession->device_id) ||
                (int) $lockedIntegration->router_device_id !== (int) $lockedSession->device_id
            ) {
                throw new InvalidArgumentException(
                    'Router integration and WiFi session do not match.'
                );
            }

            $packageIsActive = $lockedSession->expires_at
                && $lockedSession->expires_at->isFuture();

            $provisioningLeaseIsActive = $lockedSession->provisioning_expires_at
                && $lockedSession->provisioning_expires_at->isFuture();

            if (
                $lockedSession->status !== 'pending' ||
                $lockedSession->ended_at ||
                (! $packageIsActive && ! $provisioningLeaseIsActive)
            ) {
                throw new InvalidArgumentException(
                    'WiFi session is not eligible for HotSpot provisioning.'
                );
            }

            $clientMac = strtoupper(str_replace(
                '-',
                ':',
                trim((string) $lockedSession->client_mac)
            ));

            if (! preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $clientMac)) {
                throw new InvalidArgumentException(
                    'WiFi session does not have a valid client MAC address.'
                );
            }

            if (
                empty($lockedSession->client_ip) ||
                ! filter_var($lockedSession->client_ip, FILTER_VALIDATE_IP)
            ) {
                throw new InvalidArgumentException(
                    'WiFi session does not have a valid client IP address.'
                );
            }

            $context = WifiPortalContext::query()
                ->where('wifi_session_id', $lockedSession->id)
                ->where('site_id', $lockedIntegration->site_id)
                ->where('network_integration_id', $lockedIntegration->id)
                ->where('provider', 'mikrotik')
                ->whereNotNull('identity_verified_at')
                ->whereNotNull('session_hash')
                ->where('context_status', 'attached')
                ->where('authorization_status', 'queued')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $context) {
                throw new InvalidArgumentException(
                    'A verified and attached MikroTik portal context is required.'
                );
            }

            $credential = WifiSessionCredential::query()
                ->where('wifi_session_id', $lockedSession->id)
                ->lockForUpdate()
                ->first();

            if ($credential) {
                if (
                    (int) $credential->site_id !== (int) $lockedIntegration->site_id ||
                    (int) $credential->network_integration_id !== (int) $lockedIntegration->id
                ) {
                    throw new InvalidArgumentException(
                        'Existing HotSpot credentials cannot be reused by this integration.'
                    );
                }

                if ($credential->username !== $clientMac) {
                    throw new InvalidArgumentException(
                        'Existing HotSpot credential does not match the client MAC address.'
                    );
                }

                if (
                    $credential->status === 'failed' &&
                    $credential->revoked_at &&
                    ! $credential->provisioned_at &&
                    ! $credential->consumed_at
                ) {
                    $oldContext = WifiPortalContext::query()
                        ->where('wifi_session_id', $lockedSession->id)
                        ->where('site_id', $lockedIntegration->site_id)
                        ->where('network_integration_id', $lockedIntegration->id)
                        ->where('provider', 'mikrotik')
                        ->where('authorization_status', 'failed')
                        ->where('session_hash', $credential->browser_session_hash)
                        ->first();

                    $failedProvision = DB::table('network_commands')
                        ->where('wifi_session_id', $lockedSession->id)
                        ->where('network_integration_id', $lockedIntegration->id)
                        ->where('site_id', $lockedIntegration->site_id)
                        ->where('command_type', 'provision_hotspot_user')
                        ->where('status', 'failed')
                        ->where('attempts', 0)
                        ->whereNull('claimed_at')
                        ->whereNull('claim_token')
                        ->whereNull('claim_expires_at')
                        ->where('response->reason', 'fastlipa_provisioning_lease_expired')
                        ->first();

                    $otherCommands = DB::table('network_commands')
                        ->where('wifi_session_id', $lockedSession->id)
                        ->whereIn('command_type', ['authorize_client', 'disconnect_client'])
                        ->exists();

                    if (
                        ! $oldContext ||
                        ! $failedProvision ||
                        $otherCommands
                    ) {
                        throw new InvalidArgumentException(
                            'Existing HotSpot credentials cannot be safely recovered.'
                        );
                    }

                    $credential->update([
                        'status' => 'pending',
                        'revoked_at' => null,
                        'browser_session_hash' => $context->session_hash,
                        'provisioned_at' => null,
                        'consumed_at' => null,
                        'handoff_token_hash' => null,
                        'handoff_expires_at' => null,
                    ]);

                    return $credential->fresh();
                }

                if ($credential->status === 'revoked' || $credential->revoked_at) {
                    throw new InvalidArgumentException(
                        'Existing HotSpot credentials cannot be reused by this integration.'
                    );
                }

                if ($credential->browser_session_hash !== $context->session_hash) {
                    throw new InvalidArgumentException(
                        'Existing HotSpot credentials belong to another browser session.'
                    );
                }

                return $credential;
            }

            // A previous credential may only release this MAC after the
            // router has confirmed disconnection and HotSpot-user removal.
            $previousCredential = WifiSessionCredential::query()
                ->where('network_integration_id', $lockedIntegration->id)
                ->where('username', $clientMac)
                ->where('wifi_session_id', '!=', $lockedSession->id)
                ->where(function ($query) {
                    $query->where('status', '!=', 'revoked')
                        ->orWhereNull('revoked_at');
                })
                ->lockForUpdate()
                ->first();

            if ($previousCredential) {
                throw new InvalidArgumentException(
                    'This device already has an unresolved MikroTik HotSpot session. Reconcile or disconnect the previous session first.'
                );
            }

            return WifiSessionCredential::create([
                'site_id' => $lockedIntegration->site_id,
                'network_integration_id' => $lockedIntegration->id,
                'wifi_session_id' => $lockedSession->id,
                'username' => $clientMac,
                'password' => null,
                'status' => 'pending',
                'browser_session_hash' => $context->session_hash,
            ]);
        }, 3);
    }
}
