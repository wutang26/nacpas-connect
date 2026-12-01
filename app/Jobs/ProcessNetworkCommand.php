<?php

namespace App\Jobs;

use App\Models\NetworkCommand;
use App\Models\WifiPortalContext;
use App\Services\Network\NetworkCommandProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessNetworkCommand implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60];

    public int $timeout = 90;

    public function __construct(
        public int $commandId
    ) {
    }

    public function handle(
        NetworkCommandProcessor $processor
    ): void {
        $processor->process($this->commandId, $this);
    }

    public function failed(Throwable $exception): void
    {
        $message = $exception->getMessage();

        DB::transaction(function () use ($message) {
            $command = NetworkCommand::query()
                ->lockForUpdate()
                ->find($this->commandId);

            if (!$command) {
                return;
            }

            /*
             * Pending means execution did not start.
             * It is safe to mark the command failed.
             */
            if ($command->status === 'pending') {
                $command->update([
                    'status' => 'failed',
                    'error_message' =>
                        'Queue job failed before network command execution: '
                        . $message,
                    'executed_at' => now(),
                ]);

                if ($command->command_type === 'authorize_client') {
                    $this->updateAuthorizationContext(
                        $command->wifi_session_id,
                        'failed',
                        'Queue job failed before network command execution: '
                        . $message
                    );
                }

                return;
            }

            /*
             * Processing means the controller request may have been sent.
             * Mark it unknown and never automatically resend it.
             */
            if ($command->status === 'processing') {
                $error =
                    'Queue worker failed after execution started. Manual reconciliation is required. '
                    . $message;

                $command->update([
                    'status' => 'unknown',
                    'response' => [
                        'success' => false,
                        'outcome' => 'unknown',
                        'message' =>
                            'Queue worker failed after execution started. Controller outcome could not be confirmed.',
                    ],
                    'error_message' => $error,
                    'executed_at' => now(),
                ]);

                if ($command->command_type === 'authorize_client') {
                    $this->updateAuthorizationContext(
                        $command->wifi_session_id,
                        'unknown',
                        $error
                    );
                }
            }
        });
    }

    private function updateAuthorizationContext(
        ?int $wifiSessionId,
        string $authorizationStatus,
        string $error
    ): void {
        if (!$wifiSessionId) {
            return;
        }

        $context = WifiPortalContext::query()
            ->where('wifi_session_id', $wifiSessionId)
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if (!$context) {
            return;
        }

        $context->update([
            'authorization_status' => $authorizationStatus,
            'last_error' => $error,
        ]);
    }
}
