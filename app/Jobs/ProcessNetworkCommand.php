<?php

namespace App\Jobs;

use App\Models\NetworkCommand;
use App\Services\Network\NetworkCommandProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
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

        /*
         * Pending means the processor did not claim the command.
         * It is safe to mark it failed.
         */
        NetworkCommand::query()
            ->whereKey($this->commandId)
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'error_message' =>
                    'Queue job failed before network command execution: ' . $message,
            ]);

        /*
         * Processing means the controller request may have been sent.
         * Never automatically resend an uncertain command.
         */
        NetworkCommand::query()
            ->whereKey($this->commandId)
            ->where('status', 'processing')
            ->update([
                'status' => 'unknown',
                'response' => [
                    'success' => false,
                    'outcome' => 'unknown',
                    'message' =>
                        'Queue worker failed after execution started. Controller outcome could not be confirmed.',
                ],
                'error_message' =>
                    'Queue worker failed after execution started. Manual reconciliation is required. ' . $message,
                'executed_at' => now(),
            ]);
    }
}