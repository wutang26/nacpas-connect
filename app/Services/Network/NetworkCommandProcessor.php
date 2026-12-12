<?php

namespace App\Services\Network;

use App\Jobs\ProcessNetworkCommand;
use App\Models\NetworkCommand;
use App\Models\WifiPortalContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class NetworkCommandProcessor
{
    public function process(
        int $commandId,
        ProcessNetworkCommand $job
    ): void {
        $lock = Cache::lock("network-command:{$commandId}", 120);

        if (!$lock->get()) {
            $job->release(10);
            return;
        }

        try {
            $command = NetworkCommand::with([
                'integration',
                'wifiSession',
            ])->findOrFail($commandId);

            // Never execute a terminal command again.
            if (in_array($command->status, [
                'succeeded',
                'failed',
                'unknown',
            ], true)) {
                return;
            }

            if (!$command->integration || !$command->wifiSession) {
                $this->failBeforeExecution(
                    $commandId,
                    'Network integration or WiFi session could not be found.'
                );

                return;
            }

                            /*
                * This queue processor is exclusively for Omada.
                * MikroTik commands are executed by the router through
                * its authenticated HTTPS polling and acknowledgement API.
                */
                if ($command->integration->provider !== 'omada') {
                    return;
                }

            if (!in_array($command->command_type, [
                'authorize_client',
                'disconnect_client',
            ], true)) {
                $this->failBeforeExecution(
                    $commandId,
                    'Unsupported network command type.'
                );

                return;
            }

            /*
             * Claim the command exactly once.
             * A previously processing command has an uncertain outcome
             * and must never be sent to Omada again automatically.
             */
            $claimed = DB::transaction(function () use ($commandId) {
                $lockedCommand = NetworkCommand::query()
                    ->lockForUpdate()
                    ->findOrFail($commandId);

                if (in_array($lockedCommand->status, [
                    'succeeded',
                    'failed',
                    'unknown',
                ], true)) {
                    return false;
                }

                if ($lockedCommand->status === 'processing') {
                    $lockedCommand->update([
                        'status' => 'unknown',
                        'response' => [
                            'success' => false,
                            'outcome' => 'unknown',
                            'message' =>
                                'Previous execution was interrupted. Controller outcome could not be confirmed.',
                        ],
                        'error_message' =>
                            'Previous execution was interrupted. Manual reconciliation is required.',
                        'executed_at' => now(),
                    ]);

                    if ($lockedCommand->command_type === 'authorize_client') {
                        $this->updateAuthorizationContext(
                            $lockedCommand->wifi_session_id,
                            'unknown',
                            'Previous execution was interrupted. Manual reconciliation is required.'
                        );
                    }

                    return false;
                }

                if ($lockedCommand->status !== 'pending') {
                    return false;
                }

                $lockedCommand->update([
                    'status' => 'processing',
                    'attempts' => $lockedCommand->attempts + 1,
                    'last_attempt_at' => now(),
                    'error_message' => null,
                ]);

                if ($lockedCommand->command_type === 'authorize_client') {
                    $context = $this->findContext(
                        $lockedCommand->wifi_session_id,
                        true
                    );

                    if ($context) {
                        $context->update([
                            'authorization_status' => 'authorizing',
                            'authorization_attempts' =>
                                $context->authorization_attempts + 1,
                            'last_error' => null,
                        ]);
                    }
                }

                return true;
            });

            if (!$claimed) {
                return;
            }

            /*
             * The controller request may reach Omada from this point.
             * Exceptions therefore produce an unknown outcome, not a retry.
             */
            try {
                $manager = app(NetworkManager::class);

                $response = match ($command->command_type) {
                    'authorize_client' => $manager->authorizeClient(
                        $command->integration,
                        $command->wifiSession
                    ),

                    'disconnect_client' => $manager->disconnectClient(
                        $command->integration,
                        $command->wifiSession
                    ),
                };
            } catch (Throwable $exception) {
                report($exception);

                $this->finishCommand(
                    $commandId,
                    'unknown',
                    [
                        'success' => false,
                        'outcome' => 'unknown',
                        'message' =>
                            'Controller response could not be confirmed.',
                    ],
                    'Controller request outcome is unknown. Manual reconciliation is required.'
                );

                return;
            }

            $success = ($response['success'] ?? false) === true;
            $explicitRejection =
                ($response['outcome'] ?? null) === 'rejected';

            if ($success) {
                $status = 'succeeded';
                $errorMessage = null;
            } elseif ($explicitRejection) {
                $status = 'failed';
                $errorMessage = $response['message']
                    ?? 'Network command was rejected by the controller.';
            } else {
                $status = 'unknown';
                $errorMessage =
                    'Controller outcome could not be confirmed. Manual reconciliation is required.';

                $response['outcome'] = 'unknown';
            }

            $this->finishCommand(
                $commandId,
                $status,
                $response,
                $errorMessage
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Save the final command result and synchronize the local WiFi session.
     */
    private function finishCommand(
        int $commandId,
        string $status,
        array $response,
        ?string $errorMessage
    ): void {
        DB::transaction(function () use (
            $commandId,
            $status,
            $response,
            $errorMessage
        ) {
            $command = NetworkCommand::query()
                ->lockForUpdate()
                ->findOrFail($commandId);

            // Do not overwrite a command that another process finalized.
            if ($command->status !== 'processing') {
                return;
            }

            $command->update([
                'status' => $status,
                'response' => $response,
                'executed_at' => now(),
                'error_message' => $errorMessage,
            ]);

            $session = $command->wifiSession()
                ->lockForUpdate()
                ->first();

            if (!$session) {
                return;
            }

            if (
                $command->command_type === 'authorize_client'
                && $status === 'succeeded'
            ) {
                $session->update([
                    'status' => 'active',
                    'started_at' => $session->started_at ?? now(),
                    'ended_at' => null,
                ]);

                $context = $this->findContext($session->id, true);

                if ($context) {
                    $context->update([
                        'authorization_status' => 'authorized',
                        'context_status' => 'consumed',
                        'authorized_at' => now(),
                        'last_error' => null,
                    ]);
                }

                return;
            }

            if ($command->command_type === 'authorize_client') {
                // A rejection or uncertain result must not activate the session.
                $authorizationStatus = $status === 'failed'
                    ? 'failed'
                    : 'unknown';

                $this->updateAuthorizationContext(
                    $session->id,
                    $authorizationStatus,
                    $errorMessage
                );

                return;
            }

            if (
                $command->command_type === 'disconnect_client'
                && $status === 'succeeded'
            ) {
                $session->update([
                    'status' => 'disconnected',
                    'ended_at' => now(),
                ]);
            }
        });
    }

    /**
     * Mark a command that failed before contacting the controller.
     */
    private function failBeforeExecution(
        int $commandId,
        string $message
    ): void {
        DB::transaction(function () use ($commandId, $message) {
            $command = NetworkCommand::query()
                ->lockForUpdate()
                ->findOrFail($commandId);

            if ($command->status !== 'pending') {
                return;
            }

            $command->update([
                'status' => 'failed',
                'error_message' => $message,
                'executed_at' => now(),
            ]);

            if ($command->command_type === 'authorize_client') {
                $this->updateAuthorizationContext(
                    $command->wifi_session_id,
                    'failed',
                    $message
                );
            }
        });
    }

    /**
     * Find the portal context associated with a WiFi session.
     */
    private function findContext(
        ?int $wifiSessionId,
        bool $lock = false
    ): ?WifiPortalContext {
        if (!$wifiSessionId) {
            return null;
        }

        $query = WifiPortalContext::query()
            ->where('wifi_session_id', $wifiSessionId)
            ->latest('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Update authorization state without changing context_status.
     * The context_status enum does not contain failed or unknown.
     */
    private function updateAuthorizationContext(
        ?int $wifiSessionId,
        string $authorizationStatus,
        ?string $error
    ): void {
        $context = $this->findContext($wifiSessionId, true);

        if (!$context) {
            return;
        }

        $context->update([
            'authorization_status' => $authorizationStatus,
            'last_error' => $error,
        ]);
    }
}
