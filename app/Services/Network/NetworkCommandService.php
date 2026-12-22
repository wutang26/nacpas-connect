<?php

namespace App\Services\Network;

use App\Jobs\ProcessNetworkCommand;
use App\Models\NetworkCommand;
use App\Models\NetworkIntegration;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Models\WifiSessionCredential;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class NetworkCommandService
{
    public function authorizeClient(
        NetworkIntegration $integration,
        WifiSession $session
    ): NetworkCommand {
        return $this->createCommand(
            $integration,
            $session,
            'authorize_client'
        );
    }

    public function disconnectClient(
        NetworkIntegration $integration,
        WifiSession $session
    ): NetworkCommand {
        return $this->createCommand(
            $integration,
            $session,
            'disconnect_client'
        );
    }

    /**
     * Queue creation of a MAC-bound MikroTik HotSpot user.
     * The password is deliberately excluded from the command payload.
     */
    public function provisionHotspotUser(
        NetworkIntegration $integration,
        WifiSession $session
    ): NetworkCommand {
        if (
            $integration->provider !== 'mikrotik' ||
            empty($integration->router_device_id) ||
            empty($session->device_id) ||
            (int) $session->device_id !== (int) $integration->router_device_id
        ) {
            throw new InvalidArgumentException(
                'HotSpot provisioning requires a session bound to this MikroTik router.'
            );
        }

        app(WifiSessionCredentialService::class)
            ->ensureForSession($integration, $session);

        return DB::transaction(function () use ($integration, $session) {
            $lockedSession = WifiSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                empty($lockedSession->device_id) ||
                (int) $lockedSession->device_id !== (int) $integration->router_device_id
            ) {
                throw new InvalidArgumentException(
                    'Locked WiFi session belongs to a different router device.'
                );
            }

            $commands = NetworkCommand::query()
                ->where('wifi_session_id', $lockedSession->id)
                ->where('command_type', 'provision_hotspot_user')
                ->lockForUpdate()
                ->get();

            if ($commands->count() > 1) {
                throw new InvalidArgumentException(
                    'Multiple provisioning commands exist. Manual reconciliation is required.'
                );
            }

            $existing = $commands->first();

            if ($existing) {
                if (
                    (int) $existing->network_integration_id !== (int) $integration->id ||
                    (int) $existing->site_id !== (int) $integration->site_id ||
                    (int) $existing->device_id !== (int) $lockedSession->device_id ||
                    strtoupper($existing->target_mac) !== strtoupper($lockedSession->client_mac)
                ) {
                    throw new InvalidArgumentException(
                        'Existing provisioning command does not match this router session.'
                    );
                }

                if (in_array($existing->status, [
                    'pending',
                    'processing',
                    'succeeded',
                    'unknown',
                ], true)) {
                    return $existing;
                }

                $response = is_array($existing->response)
                    ? $existing->response
                    : [];

                $safeToRearm =
                    $existing->status === 'failed' &&
                    ($response['reason'] ?? null) === 'fastlipa_provisioning_lease_expired' &&
                    (int) $existing->attempts === 0 &&
                    ! $existing->claimed_at &&
                    ! $existing->claim_token &&
                    ! $existing->claim_expires_at;

                $otherCommands = NetworkCommand::query()
                    ->where('wifi_session_id', $lockedSession->id)
                    ->whereIn('command_type', [
                        'authorize_client',
                        'disconnect_client',
                    ])
                    ->exists();

                $credential = WifiSessionCredential::query()
                    ->where('wifi_session_id', $lockedSession->id)
                    ->where('network_integration_id', $integration->id)
                    ->where('site_id', $integration->site_id)
                    ->where('username', strtoupper($lockedSession->client_mac))
                    ->where('status', 'pending')
                    ->whereNull('revoked_at')
                    ->first();

                if (! $safeToRearm || $otherCommands || ! $credential) {
                    throw new InvalidArgumentException(
                        'Failed provisioning command requires reconciliation before retry.'
                    );
                }

                $lockedSession->load('subscription');

                $existing->update([
                    'device_id' => $lockedSession->device_id,
                    'target_mac' => strtoupper($lockedSession->client_mac),
                    'payload' => $this->buildPayload(
                        $integration,
                        $lockedSession,
                        'provision_hotspot_user'
                    ),
                    'response' => null,
                    'status' => 'pending',
                    'attempts' => 0,
                    'last_attempt_at' => null,
                    'executed_at' => null,
                    'error_message' => null,
                    'claim_token' => null,
                    'claimed_at' => null,
                    'claim_expires_at' => null,
                ]);

                return $existing->fresh();
            }

            return $this->createCommand(
                $integration,
                $lockedSession,
                'provision_hotspot_user'
            );
        }, 3);
    }

    private function createCommand(
        NetworkIntegration $integration,
        WifiSession $session,
        string $commandType
    ): NetworkCommand {
        if (! in_array($integration->provider, ['omada', 'mikrotik'], true)) {
            throw new InvalidArgumentException(
                'Unsupported network provider.'
            );
        }

        if ((int) $integration->site_id !== (int) $session->site_id) {
            throw new InvalidArgumentException(
                'Network integration and WiFi session must belong to the same site.'
            );
        }

        if (
            $integration->provider === 'mikrotik' &&
            (
                empty($integration->router_device_id) ||
                empty($session->device_id) ||
                (int) $session->device_id !== (int) $integration->router_device_id
            )
        ) {
            throw new InvalidArgumentException(
                'MikroTik command requires a session bound to this router device.'
            );
        }

        if (empty($session->client_mac)) {
            throw new InvalidArgumentException(
                'WiFi session does not have a client MAC address.'
            );
        }

        try {
            [$command, $shouldQueue] = DB::transaction(function () use (
                $integration,
                $session,
                $commandType
            ) {
                $existing = NetworkCommand::query()
                    ->where('wifi_session_id', $session->id)
                    ->where('command_type', $commandType)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    if (
                        (int) $existing->network_integration_id !== (int) $integration->id ||
                        (
                            $integration->provider === 'mikrotik' &&
                            (int) $existing->device_id !== (int) $session->device_id
                        )
                    ) {
                        throw new InvalidArgumentException(
                            'An existing command for this WiFi session belongs to another integration or router device.'
                        );
                    }

                    /*
                     * Unknown means the router/controller may already
                     * have processed the request. Never automatically resend.
                     */
                    if (in_array($existing->status, [
                        'pending',
                        'processing',
                        'succeeded',
                        'unknown',
                    ], true)) {
                        return [$existing, false];
                    }

                    if ($existing->status !== 'failed') {
                        return [$existing, false];
                    }

                    // A failed MikroTik authorization ACK does not prove
                    // that the router did not log in the client. Require
                    // explicit router reconciliation before retrying.
                    if (
                        $integration->provider === 'mikrotik' &&
                        $commandType === 'authorize_client'
                    ) {
                        return [$existing, false];
                    }

                    $existing->update([
                        'site_id' => $session->site_id,
                        'device_id' => $session->device_id,
                        'target_mac' => strtoupper($session->client_mac),
                        'payload' => $this->buildPayload($integration, $session, $commandType),
                        'response' => null,
                        'status' => 'pending',
                        'attempts' => 0,
                        'last_attempt_at' => null,
                        'executed_at' => null,
                        'error_message' => null,
                        'claim_token' => null,
                        'claimed_at' => null,
                        'claim_expires_at' => null,
                    ]);

                    return [
                        $existing->fresh(),
                        $integration->provider === 'omada',
                    ];
                }

                $command = NetworkCommand::create([
                    'network_integration_id' => $integration->id,
                    'site_id' => $session->site_id,
                    'device_id' => $session->device_id,
                    'wifi_session_id' => $session->id,
                    'command_uuid' => (string) Str::uuid(),
                    'command_type' => $commandType,
                    'target_mac' => strtoupper($session->client_mac),
                    'payload' => $this->buildPayload($integration, $session, $commandType),
                    'status' => 'pending',
                    'attempts' => 0,
                ]);

                return [
                    $command,
                    $integration->provider === 'omada',
                ];
            });
        } catch (QueryException $exception) {
            // MySQL duplicate key error.
            $isDuplicateKey = (int) ($exception->errorInfo[1] ?? 0) === 1062;

            if (! $isDuplicateKey) {
                throw $exception;
            }

            // Another request may have created the command first.
            $command = NetworkCommand::query()
                ->where('wifi_session_id', $session->id)
                ->where('command_type', $commandType)
                ->first();

            if (! $command) {
                throw $exception;
            }

            if (
                (int) $command->network_integration_id !== (int) $integration->id ||
                (
                    $integration->provider === 'mikrotik' &&
                    (int) $command->device_id !== (int) $session->device_id
                )
            ) {
                throw new InvalidArgumentException(
                    'An existing command for this WiFi session belongs to another integration or router device.'
                );
            }

            $shouldQueue = false;
        }

        /*
         * Omada keeps its existing Laravel queue execution.
         * MikroTik commands remain pending for router-initiated HTTPS polling.
         */
        if ($shouldQueue) {
            ProcessNetworkCommand::dispatch($command->id)
                ->afterCommit();
        }

        return $command;
    }

    /**
     * Ask the registered MikroTik router to verify a captive-portal client.
     *
     * This command deliberately has no wifi_session_id: a session must not
     * be created until the router confirms the client's actual identity.
     */
    public function verifyPortalClient(
        NetworkIntegration $integration,
        WifiPortalContext $context
    ): NetworkCommand {
        if ($integration->provider !== 'mikrotik') {
            throw new InvalidArgumentException(
                'Portal identity verification requires a MikroTik integration.'
            );
        }

        if (
            (int) $integration->site_id !== (int) $context->site_id ||
            $context->provider !== 'mikrotik'
        ) {
            throw new InvalidArgumentException(
                'Portal context and MikroTik integration must belong to the same site and provider.'
            );
        }

        if (
            $context->context_status !== 'captured' ||
            ! $context->expires_at ||
            ! $context->expires_at->isFuture() ||
            $context->identity_verified_at ||
            empty($context->client_mac) ||
            empty($context->client_ip) ||
            empty($integration->router_device_id)
        ) {
            throw new InvalidArgumentException(
                'Portal context is not eligible for router identity verification.'
            );
        }

        $clientMac = strtoupper(str_replace('-', ':', $context->client_mac));

        if (
            ! preg_match('/\A(?:[0-9A-F]{2}:){5}[0-9A-F]{2}\z/', $clientMac) ||
            ! filter_var($context->client_ip, FILTER_VALIDATE_IP)
        ) {
            throw new InvalidArgumentException(
                'Portal context contains an invalid client identity.'
            );
        }

        return DB::transaction(function () use (
            $integration,
            $context,
            $clientMac
        ) {
            $lockedContext = WifiPortalContext::query()
                ->whereKey($context->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                (int) $lockedContext->site_id !== (int) $integration->site_id ||
                $lockedContext->provider !== 'mikrotik' ||
                $lockedContext->context_status !== 'captured' ||
                ! $lockedContext->expires_at ||
                ! $lockedContext->expires_at->isFuture() ||
                $lockedContext->identity_verified_at
            ) {
                throw new InvalidArgumentException(
                    'Portal context is no longer eligible for verification.'
                );
            }

            // Reuse an existing verification command. Never duplicate a
            // command whose router execution may already be in progress.
            $existing = NetworkCommand::query()
                ->where('network_integration_id', $integration->id)
                ->where('site_id', $integration->site_id)
                ->where('command_type', 'verify_portal_client')
                ->whereNull('wifi_session_id')
                ->orderByDesc('id')
                ->get()
                ->first(
                    fn (NetworkCommand $command) => (int) ($command->payload['context_id'] ?? 0)
                            === (int) $lockedContext->id
                );

            if ($existing) {
                if (in_array($existing->status, [
                    'pending',
                    'processing',
                    'succeeded',
                ], true)) {
                    return $existing;
                }

                if ($existing->status === 'unknown') {
                    $reason = $existing->response['reason'] ?? null;

                    if (
                        in_array($reason, [
                            'claim_lease_expired',
                            'late_acknowledgement',
                        ], true) &&
                        $existing->attempts < 3
                    ) {
                        $existing->update([
                            'status' => 'pending',
                            'claim_token' => null,
                            'claimed_at' => null,
                            'claim_expires_at' => null,
                            'error_message' => 'Identity verification retry scheduled.',
                            'response' => [
                                'outcome' => 'pending',
                                'reason' => 'verification_retry_scheduled',
                            ],
                        ]);

                        $lockedContext->update(['last_error' => null]);

                        return $existing->fresh();
                    }

                    $message = 'The previous router identity verification could not be safely recovered. Reconnect to WiFi and try again.';

                    // Persist the terminal failure inside this transaction.
                    // Throwing here would roll back the context last_error.
                    $existing->update([
                        'status' => 'failed',
                        'claim_token' => null,
                        'error_message' => $message,
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'verification_not_recoverable',
                        ],
                    ]);

                    $lockedContext->update(['last_error' => $message]);

                    return $existing->fresh();
                }

                // A failed verification is not automatically retried.
                // A new captive redirect should create a new context.
                throw new InvalidArgumentException(
                    'This portal context already has a failed verification command.'
                );
            }

            $lockedContext->update([
                'network_integration_id' => $integration->id,
                'device_id' => $integration->router_device_id,
                'last_error' => null,
            ]);

            return NetworkCommand::create([
                'network_integration_id' => $integration->id,
                'site_id' => $integration->site_id,
                'device_id' => $integration->router_device_id,
                'wifi_session_id' => null,
                'command_uuid' => (string) Str::uuid(),
                'command_type' => 'verify_portal_client',
                'target_mac' => $clientMac,
                'payload' => [
                    'context_id' => $lockedContext->id,
                    'client_mac' => $clientMac,
                    'client_ip' => $lockedContext->client_ip,
                    'verify_hotspot_host' => true,
                ],
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }, 3);
    }

    /**
     * Build the router command payload from the session and its purchased package.
     *
     * Package limits are sent only for authorization. Disconnect commands
     * need only the client/session identity.
     *
     * @return array<string, mixed>
     */
    private function buildPayload(
        NetworkIntegration $integration,
        WifiSession $session,
        string $commandType
    ): array {
        $subscription = $session->subscription;
        $expiresAt = $session->expires_at;
        $subscriptionExpiresAt = $subscription?->expires_at;

        // A newly paid FastLipa subscription remains pending until
        // the router confirms authorization. Give RouterOS the purchased
        // package duration, never the shorter provisioning lease.
        if (
            $commandType === 'authorize_client' &&
            ! $expiresAt &&
            $subscription &&
            $subscription->status === 'pending'
        ) {
            if (
                ! $session->provisioning_expires_at ||
                ! $session->provisioning_expires_at->isFuture() ||
                (int) $subscription->duration_minutes <= 0
            ) {
                throw new InvalidArgumentException(
                    'Pending FastLipa session has no valid provisioning lease or package duration.'
                );
            }

            $expiresAt = now()->addMinutes(
                (int) $subscription->duration_minutes
            );
        }

        // Never grant access beyond either the WiFi session or subscription.
        if (
            $subscriptionExpiresAt &&
            (! $expiresAt || $subscriptionExpiresAt->lt($expiresAt))
        ) {
            $expiresAt = $subscriptionExpiresAt;
        }

        $payload = [
            'client_mac' => strtoupper($session->client_mac),
            'client_ip' => $session->client_ip,
            'wifi_session_id' => $session->id,
            'expires_at' => $expiresAt?->toISOString(),
            'expires_at_epoch' => $expiresAt?->timestamp,
        ];

        if ($commandType === 'disconnect_client') {
            $payload['router_session_id'] = $session->external_session_id;

            return $payload;
        }

        if ($commandType === 'provision_hotspot_user') {
            if (
                $integration->provider !== 'mikrotik' ||
                (int) $integration->site_id !== (int) $session->site_id ||
                empty($integration->router_device_id) ||
                empty($session->device_id) ||
                (int) $session->device_id !== (int) $integration->router_device_id
            ) {
                throw new InvalidArgumentException(
                    'A valid MikroTik router integration is required for HotSpot provisioning.'
                );
            }

            $credential = WifiSessionCredential::query()
                ->where('wifi_session_id', $session->id)
                ->where('site_id', $integration->site_id)
                ->where('network_integration_id', $integration->id)
                ->where('status', 'pending')
                ->whereNull('revoked_at')
                ->first();

            if (! $credential) {
                throw new InvalidArgumentException(
                    'A pending HotSpot credential for this exact integration is required.'
                );
            }

            // Provisioning contains identity and credential reference only.
            // MAC authentication does not use or transmit a password.
            $payload['credential_id'] = $credential->id;
            $payload['username'] = $credential->username;
            $payload['mac_address'] = strtoupper(str_replace(
                '-',
                ':',
                (string) $session->client_mac
            ));

            return $payload;
        } elseif ($commandType !== 'authorize_client') {
            return $payload;
        }

        $snapshot = $subscription?->package_snapshot ?? [];

        $payload['package_name'] = $snapshot['name']
            ?? $subscription?->package_name;

        $payload['duration_minutes'] = is_numeric($snapshot['duration_minutes'] ?? null)
            ? (int) $snapshot['duration_minutes']
            : ($subscription?->duration_minutes !== null
                ? (int) $subscription->duration_minutes
                : null);

        foreach ([
            'download_speed_kbps',
            'upload_speed_kbps',
            'data_limit_bytes',
            'device_limit',
        ] as $field) {
            $value = $snapshot[$field] ?? null;

            $payload[$field] = is_numeric($value)
                ? (int) $value
                : null;
        }

        return $payload;
    }
}
