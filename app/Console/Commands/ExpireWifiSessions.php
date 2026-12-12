<?php

namespace App\Console\Commands;

use App\Models\NetworkCommand;
use App\Models\WifiSession;
use App\Services\Network\NetworkCommandService;
use Illuminate\Console\Command;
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

        $this->info("Disconnect commands pending/processing: {$queued}");
        $this->line("Skipped or already finalized: {$skipped}");
        $this->line("Errors: {$errors}");

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
