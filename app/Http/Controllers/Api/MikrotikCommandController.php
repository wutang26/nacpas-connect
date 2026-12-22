<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NetworkCommand;
use App\Models\NetworkIntegration;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Models\WifiSessionCredential;
use App\Services\Network\NetworkCommandService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MikrotikCommandController extends Controller
{
    public function poll(Request $request): JsonResponse
    {
        /** @var NetworkIntegration $integration */
        $integration = $request->attributes->get('mikrotik_integration');

        $result = DB::transaction(function () use ($integration) {
            // Identity verification is read-only and safe to retry.
            // All other expired commands remain unknown until reconciled.
            NetworkCommand::query()
                ->where('network_integration_id', $integration->id)
                ->where('status', 'processing')
                ->whereNotNull('claim_expires_at')
                ->where('claim_expires_at', '<=', now())
                ->lockForUpdate()
                ->get()
                ->each(function (NetworkCommand $command) use ($integration) {
                    if ($command->command_type === 'verify_portal_client') {
                        $context = $this->findVerificationContext($command, $integration);

                        if (! $this->isVerificationContextEligible($context, $integration)) {
                            $message = 'Portal context expired or is no longer eligible. Reconnect to WiFi and try again.';

                            $command->update([
                                'status' => 'failed',
                                'claim_token' => null,
                                'claimed_at' => null,
                                'claim_expires_at' => null,
                                'error_message' => $message,
                                'response' => [
                                    'outcome' => 'failed',
                                    'reason' => 'portal_context_not_eligible',
                                ],
                                'executed_at' => now(),
                            ]);

                            if ($context && ! $context->identity_verified_at) {
                                $context->update(['last_error' => $message]);
                            }

                            return;
                        }

                        if ($command->attempts < 3) {
                            $command->update([
                                'status' => 'pending',
                                'claim_token' => null,
                                'claimed_at' => null,
                                'claim_expires_at' => null,
                                'error_message' => 'Identity verification claim expired; retry scheduled.',
                                'response' => [
                                    'outcome' => 'pending',
                                    'reason' => 'claim_lease_expired_retry',
                                ],
                            ]);

                            return;
                        }

                        $message = 'Router identity verification could not be confirmed after 3 attempts. Reconnect to WiFi and try again.';

                        $command->update([
                            'status' => 'failed',
                            'claim_token' => null,
                            'claimed_at' => null,
                            'claim_expires_at' => null,
                            'error_message' => $message,
                            'response' => [
                                'outcome' => 'failed',
                                'reason' => 'verification_attempts_exhausted',
                            ],
                            'executed_at' => now(),
                        ]);

                        if ($context && ! $context->identity_verified_at) {
                            $context->update(['last_error' => $message]);
                        }

                        return;
                    }

                    $command->update([
                        'status' => 'unknown',
                        'error_message' => 'Router command claim lease expired before acknowledgement.',
                        'response' => [
                            'outcome' => 'unknown',
                            'reason' => 'claim_lease_expired',
                        ],
                    ]);
                });

            // Remove stale verification commands so they cannot block
            // a newer portal context in the command queue.
            NetworkCommand::query()
                ->where('network_integration_id', $integration->id)
                ->where('site_id', $integration->site_id)
                ->where('command_type', 'verify_portal_client')
                ->where('status', 'pending')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(function (NetworkCommand $pendingCommand) use ($integration) {
                    $context = $this->findVerificationContext($pendingCommand, $integration);

                    if ($this->isVerificationContextEligible($context, $integration)) {
                        return;
                    }

                    $message = 'Portal context expired or is no longer eligible. Reconnect to WiFi and try again.';

                    $pendingCommand->update([
                        'status' => 'failed',
                        'claim_token' => null,
                        'claimed_at' => null,
                        'claim_expires_at' => null,
                        'error_message' => $message,
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'portal_context_not_eligible',
                        ],
                        'executed_at' => now(),
                    ]);

                    if ($context && ! $context->identity_verified_at) {
                        $context->update(['last_error' => $message]);
                    }
                });

            $command = NetworkCommand::query()
                ->where('network_integration_id', $integration->id)
                ->where('site_id', $integration->site_id)
                ->where('status', 'pending')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $command) {
                return null;
            }

            // FastLipa subscriptions remain pending until the router
            // confirms authorization. Never send their commands after
            // the temporary provisioning lease has expired.
            if (in_array($command->command_type, [
                'provision_hotspot_user',
                'authorize_client',
            ], true)) {
                $session = WifiSession::query()
                    ->whereKey($command->wifi_session_id)
                    ->lockForUpdate()
                    ->first();

                $subscription = $session
                    ? Subscription::query()
                        ->whereKey($session->subscription_id)
                        ->lockForUpdate()
                        ->first()
                    : null;

                $awaitingFastLipaAuthorization = $session
                    && $subscription
                    && $session->status === 'pending'
                    && $subscription->status === 'pending'
                    && ! $subscription->starts_at
                    && ! $subscription->expires_at;

                if (
                    $awaitingFastLipaAuthorization
                    && (
                        ! $session->provisioning_expires_at
                        || ! $session->provisioning_expires_at->isFuture()
                        || $session->ended_at !== null
                    )
                ) {
                    $now = now();
                    $message = 'FastLipa provisioning lease expired before router delivery. Customer must reconnect and complete a fresh verified portal flow.';

                    $command->update([
                        'status' => 'failed',
                        'claim_token' => null,
                        'claimed_at' => null,
                        'claim_expires_at' => null,
                        'error_message' => $message,
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'fastlipa_provisioning_lease_expired',
                        ],
                        'executed_at' => $now,
                    ]);

                    WifiSessionCredential::query()
                        ->where('wifi_session_id', $session->id)
                        ->where('network_integration_id', $integration->id)
                        ->where('status', 'pending')
                        ->whereNull('revoked_at')
                        ->update([
                            'status' => 'failed',
                            'revoked_at' => $now,
                            'updated_at' => $now,
                        ]);

                    WifiPortalContext::query()
                        ->where('wifi_session_id', $session->id)
                        ->where('authorization_status', 'queued')
                        ->update([
                            'authorization_status' => 'failed',
                            'last_error' => $message,
                            'updated_at' => $now,
                        ]);

                    return null;
                }
            }

            $claimToken = bin2hex(random_bytes(32));
            $leaseExpiresAt = now()->addSeconds(90);

            $command->update([
                'status' => 'processing',
                'claim_token' => $claimToken,
                'claimed_at' => now(),
                'claim_expires_at' => $leaseExpiresAt,
                'attempts' => $command->attempts + 1,
                'last_attempt_at' => now(),
                'error_message' => null,
            ]);

            $payload = $command->payload ?? [];

            // Send a server-calculated remaining lifetime to RouterOS.
            // The absolute expiry remains authoritative in Laravel.
            if ($command->command_type === 'authorize_client') {
                $expiresAtEpoch = $payload['expires_at_epoch'] ?? null;

                $payload['remaining_seconds'] = is_numeric($expiresAtEpoch)
                    ? max(0, (int) $expiresAtEpoch - now()->timestamp)
                    : 0;
            }

            if ($command->command_type === 'provision_hotspot_user') {
                $credential = WifiSessionCredential::query()
                    ->whereKey($payload['credential_id'] ?? null)
                    ->where('wifi_session_id', $command->wifi_session_id)
                    ->where('site_id', $integration->site_id)
                    ->where('network_integration_id', $integration->id)
                    ->where('status', 'pending')
                    ->whereNull('revoked_at')
                    ->lockForUpdate()
                    ->first();

                $expectedMac = strtoupper(str_replace(
                    '-',
                    ':',
                    (string) ($payload['client_mac'] ?? '')
                ));

                if (
                    ! $credential ||
                    $credential->username !== $expectedMac ||
                    $credential->username !== ($payload['username'] ?? null) ||
                    strtoupper((string) ($payload['mac_address'] ?? '')) !== $expectedMac
                ) {
                    $command->update([
                        'status' => 'failed',
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'hotspot_credential_not_eligible',
                        ],
                        'error_message' => 'Matching pending HotSpot credential was not found.',
                        'executed_at' => now(),
                    ]);

                    return null;
                }

            }

            return [
                'command_uuid' => $command->command_uuid,
                'command_type' => $command->command_type,
                'target_mac' => $command->target_mac,
                'payload' => $payload,
                'claim_token' => $claimToken,
                'lease_expires_at' => $leaseExpiresAt->toISOString(),
            ];
        }, 3);

        return response()->json([
            'success' => true,
            'command' => $result,
            'server_time' => now()->toISOString(),
        ]);
    }

    /**
     * Retrieve the portal context belonging to this exact router command.
     */
    private function findVerificationContext(
        NetworkCommand $command,
        NetworkIntegration $integration
    ): ?WifiPortalContext {
        $contextId = $command->payload['context_id'] ?? null;

        if (! $contextId) {
            return null;
        }

        return WifiPortalContext::query()
            ->whereKey($contextId)
            ->where('site_id', $integration->site_id)
            ->where('network_integration_id', $integration->id)
            ->where('provider', 'mikrotik')
            ->lockForUpdate()
            ->first();
    }

    /**
     * A verification retry is safe only while its original portal context
     * is valid and belongs to this router.
     */
    private function isVerificationContextEligible(
        ?WifiPortalContext $context,
        NetworkIntegration $integration
    ): bool {
        return $context !== null
            && $context->context_status === 'captured'
            && $context->expires_at !== null
            && $context->expires_at->isFuture()
            && $context->identity_verified_at === null
            && (int) $context->device_id === (int) $integration->router_device_id;
    }

    public function acknowledge(
        Request $request,
        NetworkCommandService $networkCommandService
    ): JsonResponse {
        $validated = $request->validate([
            'command_uuid' => ['required', 'uuid'],
            'claim_token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'outcome' => ['required', 'in:succeeded,failed,unknown'],
            'message' => ['nullable', 'string', 'max:1000'],
            'response' => ['nullable', 'array'],
        ]);

        /** @var NetworkIntegration $integration */
        $integration = $request->attributes->get('mikrotik_integration');

        $result = DB::transaction(function () use (
            $integration,
            $validated,
            $networkCommandService
        ) {
            $command = NetworkCommand::query()
                ->where('network_integration_id', $integration->id)
                ->where('site_id', $integration->site_id)
                ->where('command_uuid', $validated['command_uuid'])
                ->lockForUpdate()
                ->first();

            if (! $command) {
                return ['http_status' => 404, 'body' => [
                    'success' => false,
                    'message' => 'Command was not found for this router.',
                ]];
            }

            if (
                ! $command->claim_token ||
                ! hash_equals($command->claim_token, $validated['claim_token'])
            ) {
                return ['http_status' => 403, 'body' => [
                    'success' => false,
                    'message' => 'Invalid command claim token.',
                ]];
            }

            // A repeated identical ACK is safe and idempotent.
            if (in_array($command->status, ['succeeded', 'failed', 'unknown'], true)) {
                $previousOutcome = $command->response['outcome'] ?? $command->status;

                if ($previousOutcome === $validated['outcome']) {
                    return ['http_status' => 200, 'body' => [
                        'success' => true,
                        'status' => $command->status,
                        'already_acknowledged' => true,
                    ]];
                }

                return ['http_status' => 409, 'body' => [
                    'success' => false,
                    'message' => 'Command has already been finalized with another outcome.',
                ]];
            }

            if ($command->status !== 'processing') {
                return ['http_status' => 409, 'body' => [
                    'success' => false,
                    'message' => 'Command is not currently claimed by this router.',
                ]];
            }

            if (
                $command->claim_expires_at &&
                $command->claim_expires_at->lessThanOrEqualTo(now())
            ) {
                if ($command->command_type === 'verify_portal_client') {
                    $context = $this->findVerificationContext($command, $integration);

                    if (! $this->isVerificationContextEligible($context, $integration)) {
                        $message = 'Portal context expired or is no longer eligible. Reconnect to WiFi and try again.';

                        $command->update([
                            'status' => 'failed',
                            'claim_token' => null,
                            'claimed_at' => null,
                            'claim_expires_at' => null,
                            'error_message' => $message,
                            'response' => [
                                'outcome' => 'failed',
                                'reason' => 'portal_context_not_eligible',
                            ],
                            'executed_at' => now(),
                        ]);

                        if ($context && ! $context->identity_verified_at) {
                            $context->update(['last_error' => $message]);
                        }

                        return ['http_status' => 409, 'body' => [
                            'success' => false,
                            'status' => 'failed',
                            'message' => $message,
                        ]];
                    }

                    if ($command->attempts < 3) {
                        $command->update([
                            'status' => 'pending',
                            'claim_token' => null,
                            'claimed_at' => null,
                            'claim_expires_at' => null,
                            'error_message' => 'Late identity acknowledgement; retry scheduled.',
                            'response' => [
                                'outcome' => 'pending',
                                'reason' => 'late_acknowledgement_retry',
                            ],
                        ]);

                        return ['http_status' => 409, 'body' => [
                            'success' => false,
                            'status' => 'pending',
                            'message' => 'Identity verification will be retried.',
                        ]];
                    }

                    $message = 'Router identity verification could not be confirmed after 3 attempts. Reconnect to WiFi and try again.';

                    $command->update([
                        'status' => 'failed',
                        'claim_token' => null,
                        'claimed_at' => null,
                        'claim_expires_at' => null,
                        'error_message' => $message,
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'verification_attempts_exhausted',
                        ],
                        'executed_at' => now(),
                    ]);

                    if ($context && ! $context->identity_verified_at) {
                        $context->update(['last_error' => $message]);
                    }

                    return ['http_status' => 409, 'body' => [
                        'success' => false,
                        'status' => 'failed',
                        'message' => $message,
                    ]];
                }

                $command->update([
                    'status' => 'unknown',
                    'error_message' => 'Acknowledgement arrived after the command claim lease expired.',
                    'response' => [
                        'outcome' => 'unknown',
                        'reason' => 'late_acknowledgement',
                    ],
                ]);

                return ['http_status' => 409, 'body' => [
                    'success' => false,
                    'status' => 'unknown',
                    'message' => 'Claim lease expired. Command requires reconciliation.',
                ]];
            }

            $outcome = $validated['outcome'];

            /*
             * Portal identity verification is handled separately from
             * WiFi authorization because it has no WiFi session yet.
             */
            if ($command->command_type === 'verify_portal_client') {
                $contextId = $command->payload['context_id'] ?? null;

                $context = $contextId
                    ? WifiPortalContext::query()
                        ->whereKey($contextId)
                        ->where('site_id', $integration->site_id)
                        ->where('network_integration_id', $integration->id)
                        ->where('provider', 'mikrotik')
                        ->lockForUpdate()
                        ->first()
                    : null;

                $contextIsEligible = $context
                    && $context->context_status === 'captured'
                    && $context->expires_at
                    && $context->expires_at->isFuture()
                    && ! $context->identity_verified_at
                    && (int) $context->device_id === (int) $integration->router_device_id;

                $response = $validated['response'] ?? [];
                $verifiedMac = strtoupper(str_replace(
                    '-',
                    ':',
                    (string) ($response['client_mac'] ?? '')
                ));

                $expectedMac = strtoupper(str_replace(
                    '-',
                    ':',
                    (string) ($command->payload['client_mac'] ?? '')
                ));

                $expectedIp = (string) ($command->payload['client_ip'] ?? '');
                $verifiedIp = (string) ($response['client_ip'] ?? '');

                $identityMatches = $outcome === 'succeeded'
                    && ($response['verified'] ?? false) === true
                    && $verifiedMac !== ''
                    && hash_equals($expectedMac, $verifiedMac)
                    && $verifiedIp !== ''
                    && hash_equals($expectedIp, $verifiedIp);

                if (! $contextIsEligible) {
                    $command->update([
                        'status' => 'failed',
                        'claim_token' => null,
                        'claimed_at' => null,
                        'claim_expires_at' => null,
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'portal_context_not_eligible',
                        ],
                        'error_message' => 'Portal context is missing, expired, or does not belong to this router.',
                        'executed_at' => now(),
                    ]);

                    return ['http_status' => 409, 'body' => [
                        'success' => false,
                        'status' => 'failed',
                        'message' => 'Portal context is no longer eligible for verification.',
                    ]];
                }

                if ($outcome === 'succeeded' && ! $identityMatches) {
                    $command->update([
                        'status' => 'failed',
                        'claim_token' => null,
                        'claimed_at' => null,
                        'claim_expires_at' => null,
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'router_identity_mismatch',
                        ],
                        'error_message' => 'Router verification response did not match the captured client identity.',
                        'executed_at' => now(),
                    ]);

                    $context->update([
                        'last_error' => 'Router identity verification failed: client identity mismatch.',
                    ]);

                    return ['http_status' => 422, 'body' => [
                        'success' => false,
                        'status' => 'failed',
                        'message' => 'Router identity verification did not match the captured client.',
                    ]];
                }

                $command->update([
                    'status' => $outcome,
                    'claim_token' => null,
                    'claimed_at' => null,
                    'claim_expires_at' => null,
                    'response' => array_merge(
                        $response,
                        ['outcome' => $outcome]
                    ),
                    'error_message' => $outcome === 'succeeded'
                        ? null
                        : ($validated['message'] ?? 'Router could not verify the portal client.'),
                    'executed_at' => now(),
                ]);

                if ($outcome === 'succeeded') {
                    $context->update([
                        'identity_verified_at' => now(),
                        'device_id' => $integration->router_device_id,
                        'last_error' => null,
                    ]);
                } else {
                    $context->update([
                        'last_error' => $validated['message']
                            ?? 'MikroTik did not confirm the portal client identity.',
                    ]);
                }

                return ['http_status' => 200, 'body' => [
                    'success' => true,
                    'status' => $command->status,
                    'identity_verified' => $outcome === 'succeeded',
                    'context_id' => $context->id,
                ]];
            }

            $session = WifiSession::query()
                ->whereKey($command->wifi_session_id)
                ->lockForUpdate()
                ->first();

            $response = $validated['response'] ?? [];

            if ($command->command_type === 'provision_hotspot_user') {
                $credentialId = $command->payload['credential_id'] ?? null;

                $credential = WifiSessionCredential::query()
                    ->whereKey($credentialId)
                    ->where('wifi_session_id', $command->wifi_session_id)
                    ->where('site_id', $integration->site_id)
                    ->where('network_integration_id', $integration->id)
                    ->lockForUpdate()
                    ->first();

                $expectedMac = strtoupper(str_replace(
                    '-',
                    ':',
                    (string) $command->target_mac
                ));

                $actualMac = strtoupper(str_replace(
                    '-',
                    ':',
                    (string) ($response['client_mac'] ?? '')
                ));

                $expectedUsername = (string) ($command->payload['username'] ?? '');
                $actualUsername = (string) ($response['username'] ?? '');
                $actualBoundMac = strtoupper(str_replace(
                    '-',
                    ':',
                    (string) ($response['mac_address'] ?? '')
                ));

                if ($outcome === 'succeeded') {
                    $proofIsValid = $session
                        && $credential
                        && $credential->status === 'pending'
                        && ! $credential->revoked_at
                        && $credential->username === $expectedUsername
                        && ($response['provisioned'] ?? false) === true
                        && $expectedUsername !== ''
                        && hash_equals($expectedUsername, $actualUsername)
                        && hash_equals($expectedMac, $expectedUsername)
                        && $actualMac !== ''
                        && hash_equals($expectedMac, $actualMac)
                        && hash_equals($expectedMac, $actualBoundMac)
                        && (string) ($response['client_ip'] ?? '') ===
                            (string) ($command->payload['client_ip'] ?? '');

                    if (! $proofIsValid) {
                        $command->update([
                            'status' => 'failed',
                            'response' => [
                                'outcome' => 'failed',
                                'reason' => 'hotspot_provisioning_not_verified',
                            ],
                            'error_message' => 'Router did not prove creation of the expected MAC-bound HotSpot user.',
                            'executed_at' => now(),
                        ]);

                        if ($credential && $credential->status === 'pending') {
                            $credential->update([
                                'status' => 'failed',
                            ]);
                        }

                        return ['http_status' => 422, 'body' => [
                            'success' => false,
                            'status' => 'failed',
                            'message' => 'HotSpot provisioning verification failed.',
                        ]];
                    }

                    $credential->update([
                        'status' => 'provisioned',
                        'provisioned_at' => now(),
                    ]);

                    $command->update([
                        'status' => 'succeeded',
                        'response' => [
                            'outcome' => 'succeeded',
                            'provisioned' => true,
                            'username' => $expectedUsername,
                            'client_mac' => $expectedMac,
                        ],
                        'error_message' => null,
                        'executed_at' => now(),
                    ]);

                    // Commit the verified provisioning ACK before creating
                    // the next command. Authorization creation must never roll
                    // back proof that the router already provisioned the user.
                    return [
                        'http_status' => 200,
                        'body' => [
                            'success' => true,
                            'status' => 'succeeded',
                            'provisioned' => true,
                            'wifi_session_status' => $session->fresh()->status,
                        ],
                        'queue_authorization' => [
                            'integration_id' => $integration->id,
                            'session_id' => $session->id,
                        ],
                    ];
                }

                if ($outcome === 'failed' && $credential && $credential->status === 'pending') {
                    $credential->update([
                        'status' => 'failed',
                    ]);
                }

                $command->update([
                    'status' => $outcome,
                    'response' => [
                        'outcome' => $outcome,
                        'reason' => 'router_provisioning_'.$outcome,
                    ],
                    'error_message' => $validated['message']
                        ?? 'Router did not confirm HotSpot provisioning.',
                    'executed_at' => now(),
                ]);

                return ['http_status' => 200, 'body' => [
                    'success' => true,
                    'status' => $command->status,
                    'wifi_session_status' => $session?->fresh()->status,
                ]];
            }

            if ($command->command_type === 'authorize_client' && $outcome === 'succeeded') {
                $expectedMac = strtoupper(str_replace('-', ':', (string) $command->target_mac));
                $actualMac = strtoupper(str_replace('-', ':', (string) ($response['client_mac'] ?? '')));
                $expectedIp = (string) ($command->payload['client_ip'] ?? '');
                $actualIp = (string) ($response['client_ip'] ?? '');
                $routerSessionId = $response['router_session_id'] ?? null;

                $proofIsValid = $session
                    && ($response['active'] ?? false) === true
                    && $actualMac !== ''
                    && hash_equals($expectedMac, $actualMac)
                    && $expectedIp !== ''
                    && hash_equals($expectedIp, $actualIp)
                    && is_string($routerSessionId)
                    && $routerSessionId !== ''
                    && strlen($routerSessionId) <= 191;

                if (! $proofIsValid) {
                    $command->update([
                        'status' => 'failed',
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'router_active_session_not_verified',
                        ],
                        'error_message' => 'Router did not prove that the expected client has an active HotSpot session.',
                        'executed_at' => now(),
                    ]);

                    if ($session) {
                        WifiPortalContext::query()
                            ->where('wifi_session_id', $session->id)
                            ->where('authorization_status', 'queued')
                            ->update([
                                'authorization_status' => 'failed',
                                'last_error' => 'MikroTik active session could not be verified.',
                                'updated_at' => now(),
                            ]);
                    }

                    return ['http_status' => 422, 'body' => [
                        'success' => false,
                        'status' => 'failed',
                        'message' => 'Router active-session verification failed.',
                    ]];
                }
            }

            if ($command->command_type === 'disconnect_client' && $outcome === 'succeeded') {
                $expectedSessionId = (string) ($session?->external_session_id ?? '');
                $actualSessionId = (string) ($response['router_session_id'] ?? '');
                $expectedMac = strtoupper(str_replace('-', ':', (string) $command->target_mac));
                $actualMac = strtoupper(str_replace('-', ':', (string) ($response['client_mac'] ?? '')));
                $expectedIp = (string) ($command->payload['client_ip'] ?? '');
                $actualIp = (string) ($response['client_ip'] ?? '');

                $proofIsValid = $session
                    && $expectedSessionId !== ''
                    && $actualSessionId !== ''
                    && hash_equals($expectedSessionId, $actualSessionId)
                    && ($response['disconnected'] ?? false) === true
                    && ($response['session_active'] ?? true) === false
                    && ($response['hotspot_user_removed'] ?? false) === true
                    && ($response['mac_cookie_removed'] ?? false) === true
                    && $actualMac !== ''
                    && hash_equals($expectedMac, $actualMac)
                    && $expectedIp !== ''
                    && hash_equals($expectedIp, $actualIp);

                if (! $proofIsValid) {
                    $command->update([
                        'status' => 'failed',
                        'response' => [
                            'outcome' => 'failed',
                            'reason' => 'router_disconnect_not_verified',
                        ],
                        'error_message' => 'Router did not prove that the exact stored HotSpot session was disconnected.',
                        'executed_at' => now(),
                    ]);

                    return ['http_status' => 422, 'body' => [
                        'success' => false,
                        'status' => 'failed',
                        'message' => 'Router disconnect verification failed.',
                        'wifi_session_status' => $session?->status,
                    ]];
                }
            }

            $command->update([
                'status' => $outcome,
                'response' => array_merge(
                    $response,
                    ['outcome' => $outcome]
                ),
                'error_message' => $outcome === 'succeeded'
                    ? null
                    : ($validated['message'] ?? 'Router reported an uncertain or failed command.'),
                'executed_at' => now(),
            ]);

            if ($session && $outcome === 'succeeded') {
                if ($command->command_type === 'authorize_client') {
                    $subscription = Subscription::query()
                        ->whereKey($session->subscription_id)
                        ->lockForUpdate()
                        ->first();

                    $now = now();

                    $pendingFastLipa = $session->status === 'pending'
                        && $subscription
                        && $subscription->status === 'pending'
                        && ! $subscription->starts_at
                        && ! $subscription->expires_at
                        && $session->provisioning_expires_at
                        && $session->provisioning_expires_at->isFuture()
                        && (int) $subscription->duration_minutes > 0;

                    if ($pendingFastLipa) {
                        $payment = Payment::query()
                            ->where('subscription_id', $subscription->id)
                            ->where('provider', 'fastlipa')
                            ->where('status', 'successful')
                            ->whereNotNull('paid_at')
                            ->lockForUpdate()
                            ->first();

                        $paymentMetadata = $payment?->metadata ?? [];

                        $pendingFastLipa = $payment
                            && ($paymentMetadata['verified_by_fastlipa'] ?? false) === true;
                    }

                    if ($pendingFastLipa) {
                        $packageExpiry = $now->copy()->addMinutes(
                            (int) $subscription->duration_minutes
                        );

                        $subscription->update([
                            'status' => 'active',
                            'starts_at' => $now,
                            'expires_at' => $packageExpiry,
                            'activated_at' => $now,
                        ]);

                        $subscription->refresh();
                    }

                    $effectiveExpiry = $session->expires_at;
                    $subscriptionExpiry = $subscription?->expires_at;

                    if (
                        $subscriptionExpiry &&
                        (! $effectiveExpiry || $subscriptionExpiry->lt($effectiveExpiry))
                    ) {
                        $effectiveExpiry = $subscriptionExpiry;
                    }

                    $stillEligible = $session->status === 'pending'
                        && $subscription
                        && $subscription->status === 'active'
                        && $effectiveExpiry
                        && $effectiveExpiry->isFuture();

                    if ($stillEligible) {
                        $session->update([
                            'external_session_id' => $response['router_session_id'],
                            'status' => 'active',
                            'started_at' => $now,
                            'expires_at' => $effectiveExpiry,
                            'provisioning_expires_at' => null,
                            'ended_at' => null,
                        ]);

                        WifiSessionCredential::query()
                            ->where('wifi_session_id', $session->id)
                            ->where('network_integration_id', $integration->id)
                            ->where('status', 'provisioned')
                            ->whereNull('revoked_at')
                            ->update([
                                'status' => 'consumed',
                                'consumed_at' => now(),
                            ]);

                        WifiPortalContext::query()
                            ->where('wifi_session_id', $session->id)
                            ->where('authorization_status', 'queued')
                            ->update([
                                'authorization_status' => 'authorized',
                                'context_status' => 'consumed',
                                'router_session_id' => $response['router_session_id'],
                                'authorized_at' => now(),
                                'last_error' => null,
                                'updated_at' => now(),
                            ]);
                    } else {
                        // Router created a session, but subscription eligibility
                        // changed before ACK. Keep its ID for compensating disconnect.
                        $session->update([
                            'external_session_id' => $response['router_session_id'],
                        ]);

                        $networkCommandService->disconnectClient(
                            $integration,
                            $session
                        );
                    }
                } elseif ($command->command_type === 'disconnect_client') {
                    $subscription = Subscription::query()
                        ->whereKey($session->subscription_id)
                        ->first();

                    $expired = (
                        $session->expires_at &&
                        $session->expires_at->lessThanOrEqualTo(now())
                    ) || (
                        $subscription &&
                        $subscription->expires_at &&
                        $subscription->expires_at->lessThanOrEqualTo(now())
                    );

                    $session->update([
                        'status' => $expired ? 'expired' : 'disconnected',
                        'ended_at' => now(),
                    ]);

                    // Release the MAC for a future purchase only after the
                    // router has confirmed session disconnection and user removal.
                    WifiSessionCredential::query()
                        ->where('wifi_session_id', $session->id)
                        ->where('network_integration_id', $integration->id)
                        ->whereNull('revoked_at')
                        ->update([
                            'status' => 'revoked',
                            'revoked_at' => now(),
                            'updated_at' => now(),
                        ]);
                }
            }

            if (
                $outcome !== 'succeeded' &&
                $command->command_type === 'authorize_client' &&
                $session
            ) {
                WifiPortalContext::query()
                    ->where('wifi_session_id', $session->id)
                    ->where('authorization_status', 'queued')
                    ->update([
                        'authorization_status' => $outcome === 'failed' ? 'failed' : 'unknown',
                        'last_error' => $validated['message'] ?? 'MikroTik authorization was not confirmed.',
                        'updated_at' => now(),
                    ]);
            }

            return ['http_status' => 200, 'body' => [
                'success' => true,
                'status' => $command->status,
                'wifi_session_status' => $session?->fresh()->status,
            ]];
        }, 3);

        /*
         * Provisioning ACK is now committed. Create authorization separately
         * so a failure here cannot roll back the router's verified work.
         */
        if (! empty($result['queue_authorization'])) {
            $authorization = $result['queue_authorization'];

            try {
                $authorizationCommand = $networkCommandService->authorizeClient(
                    NetworkIntegration::query()->findOrFail($authorization['integration_id']),
                    WifiSession::query()->findOrFail($authorization['session_id'])
                );

                $result['body']['authorization_command_uuid'] =
                    $authorizationCommand->command_uuid;
                $result['body']['authorization_queued'] = true;
            } catch (\Throwable $exception) {
                report($exception);

                WifiPortalContext::query()
                    ->where('wifi_session_id', $authorization['session_id'])
                    ->where('authorization_status', 'queued')
                    ->update([
                        'authorization_status' => 'failed',
                        'last_error' => 'Provisioning succeeded, but authorization command creation failed. Reconciliation is required.',
                        'updated_at' => now(),
                    ]);

                // Return HTTP 200: the router's provisioning ACK was accepted
                // and committed. Do not ask the router to repeat that operation.
                $result['body']['authorization_queued'] = false;
                $result['body']['authorization_error'] =
                    'Authorization command creation failed. Reconciliation is required.';
            }
        }

        return response()->json(
            $result['body'],
            $result['http_status']
        );
    }
}
