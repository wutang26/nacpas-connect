<?php

namespace App\Console\Commands;

use App\Models\NetworkCommand;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Models\WifiSessionCredential;
use App\Services\Network\NetworkCommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExpireWifiSessions extends Command
{
    protected $signature = 'wifi-sessions:expire {--limit=500}';

    protected $description =
        'Queue MikroTik disconnection commands for expired active WiFi sessions';

    public function handle(NetworkCommandService $commandService): int
    {
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $now = now();

        $queued = 0;
        $skipped = 0;
        $errors = 0;
        $cleanedPending = 0;

        // Expire pending provisioning sessions only when there is no
        // authorization command whose router outcome is uncertain or
        // already confirmed. Never assume an unknown command did nothing.
        WifiSession::query()
            ->where('status', 'pending')
            ->whereNull('ended_at')
            ->whereNotNull('provisioning_expires_at')
            ->where('provisioning_expires_at', '<=', $now)
            ->whereDoesntHave('networkCommands', function ($query) {
                $query
                    ->where('command_type', 'authorize_client')
                    ->whereIn('status', ['processing', 'unknown', 'succeeded']);
            })
            ->whereDoesntHave('networkCommands', function ($query) {
                $query
                    ->where('command_type', 'provision_hotspot_user')
                    ->where(function ($query) {
                        $query
                            ->whereIn('status', ['processing', 'unknown', 'succeeded'])
                            ->orWhere('attempts', '>', 0)
                            ->orWhereNotNull('claimed_at')
                            ->orWhereNotNull('claim_token')
                            ->orWhereNotNull('claim_expires_at');
                    });
            })
            // A provisioned HotSpot user may still exist on the router.
            // Do not expire it before router-side cleanup is reconciled.
            ->whereDoesntHave('credential', function ($query) {
                $query->where('status', 'provisioned');
            })
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (WifiSession $session) use (&$cleanedPending, &$errors) {
                try {
                    DB::transaction(function () use ($session, &$cleanedPending) {
                        $lockedSession = WifiSession::query()
                            ->whereKey($session->id)
                            ->lockForUpdate()
                            ->first();

                        if (
                            ! $lockedSession
                            || $lockedSession->status !== 'pending'
                            || $lockedSession->ended_at !== null
                            || ! $lockedSession->provisioning_expires_at
                            || $lockedSession->provisioning_expires_at->isFuture()
                        ) {
                            return;
                        }

                        $uncertainAuthorization = NetworkCommand::query()
                            ->where('wifi_session_id', $lockedSession->id)
                            ->where('command_type', 'authorize_client')
                            ->whereIn('status', ['processing', 'unknown', 'succeeded'])
                            ->exists();

                        if ($uncertainAuthorization) {
                            return;
                        }

                        // A claimed provisioning command may already have
                        // created a HotSpot user/profile on the router.
                        $uncertainProvisioning = NetworkCommand::query()
                            ->where('wifi_session_id', $lockedSession->id)
                            ->where('command_type', 'provision_hotspot_user')
                            ->where(function ($query) {
                                $query
                                    ->whereIn('status', ['processing', 'unknown', 'succeeded'])
                                    ->orWhere('attempts', '>', 0)
                                    ->orWhereNotNull('claimed_at')
                                    ->orWhereNotNull('claim_token')
                                    ->orWhereNotNull('claim_expires_at');
                            })
                            ->exists();

                        if ($uncertainProvisioning) {
                            return;
                        }

                        // Recheck under the session lock to close the race
                        // between candidate selection and credential ACK.
                        $hasProvisionedCredential = $lockedSession->credential()
                            ->where('status', 'provisioned')
                            ->exists();

                        if ($hasProvisionedCredential) {
                            return;
                        }

                        $now = now();
                        $message = 'Provisioning lease expired before router authorization. Reconnect and complete a fresh verified portal flow.';

                        NetworkCommand::query()
                            ->where('wifi_session_id', $lockedSession->id)
                            ->whereIn('command_type', [
                                'provision_hotspot_user',
                                'authorize_client',
                            ])
                            ->where('status', 'pending')
                            ->update([
                                'status' => 'failed',
                                'claim_token' => null,
                                'claimed_at' => null,
                                'claim_expires_at' => null,
                                'error_message' => $message,
                                'response' => [
                                    'outcome' => 'failed',
                                    'reason' => 'provisioning_lease_expired',
                                ],
                                'executed_at' => $now,
                                'updated_at' => $now,
                            ]);

                        WifiSessionCredential::query()
                            ->where('wifi_session_id', $lockedSession->id)
                            ->where('status', 'pending')
                            ->whereNull('revoked_at')
                            ->update([
                                'status' => 'failed',
                                'revoked_at' => $now,
                                'updated_at' => $now,
                            ]);

                        WifiPortalContext::query()
                            ->where('wifi_session_id', $lockedSession->id)
                            ->where('authorization_status', 'queued')
                            ->update([
                                'authorization_status' => 'failed',
                                'last_error' => $message,
                                'updated_at' => $now,
                            ]);

                        $lockedSession->update([
                            'status' => 'expired',
                            'ended_at' => $now,
                        ]);

                        $cleanedPending++;
                    });
                } catch (Throwable $exception) {
                    $errors++;
                    report($exception);

                    $this->warn(
                        "Pending session {$session->id}: {$exception->getMessage()}"
                    );
                }
            });

        WifiSession::query()
            ->where('status', 'active')
            ->whereNull('ended_at')
            ->where(function ($query) use ($now) {
                $query->where(function ($sessionQuery) use ($now) {
                    $sessionQuery
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', $now);
                })->orWhereHas('subscription', function ($subscriptionQuery) use ($now) {
                    $subscriptionQuery
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', $now);
                });
            })
            ->whereHas('networkCommands', function ($query) {
                $query
                    ->where('command_type', 'authorize_client')
                    ->where('status', 'succeeded')
                    ->whereHas('integration', function ($integrationQuery) {
                        $integrationQuery->where('provider', 'mikrotik');
                    });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (WifiSession $session) use (
                $commandService,
                &$queued,
                &$skipped,
                &$errors
            ) {
                try {
                    // Use the integration that successfully authorized this session.
                    $authorization = NetworkCommand::query()
                        ->with('integration')
                        ->where('wifi_session_id', $session->id)
                        ->where('command_type', 'authorize_client')
                        ->where('status', 'succeeded')
                        ->whereHas('integration', function ($query) {
                            $query->where('provider', 'mikrotik');
                        })
                        ->latest('id')
                        ->first();

                    if (! $authorization?->integration) {
                        $skipped++;

                        return;
                    }

                    $command = $commandService->disconnectClient(
                        $authorization->integration,
                        $session
                    );

                    if (in_array($command->status, [
                        'pending',
                        'processing',
                    ], true)) {
                        $queued++;
                    } else {
                        $skipped++;
                    }
                } catch (Throwable $exception) {
                    $errors++;
                    report($exception);

                    $this->warn(
                        "Session {$session->id}: {$exception->getMessage()}"
                    );
                }
            });

        $this->info("Pending provisioning sessions expired: {$cleanedPending}");
        $this->info("Disconnect commands pending/processing: {$queued}");
        $this->line("Skipped or already finalized: {$skipped}");
        $this->line("Errors: {$errors}");

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
