<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Payments\FastLipaPaymentConfirmationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class ReconcileFastLipaPayments extends Command
{
    protected $signature = 'payments:reconcile-fastlipa
        {--apply : Apply verified payment results}
        {--limit=25 : Maximum payments to inspect}
        {--min-age=1 : Ignore payments newer than this many minutes}
        {--reference= : Restrict reconciliation to one internal payment reference}';

    protected $description =
        'Reconcile pending NACPASI payments against FastLipa transaction status';

    public function handle(
        FastLipaPaymentConfirmationService $confirmation
    ): int {
        $apply = (bool) $this->option('apply');
        $limit = max(1, min(100, (int) $this->option('limit')));
        $minAge = max(0, (int) $this->option('min-age'));
        $reference = trim((string) $this->option('reference'));

        $this->info(
            'FastLipa reconciliation mode: '.
            ($apply ? 'APPLY' : 'DRY-RUN')
        );

        $query = Payment::query()
            ->where('provider', 'fastlipa')
            ->where('status', 'pending')
            ->whereNotNull('provider_reference')
            ->where('provider_reference', '!=', '');

        if ($reference !== '') {
            // Exact-reference reconciliation may inspect legacy records whose
            // created_at was stored using the former platform-local timezone.
            $query->where('internal_reference', $reference);
        } else {
            $query->where(
                'created_at',
                '<=',
                now()->subMinutes($minAge)
            );
        }

        $payments = collect();
        $checked = 0;
        $skipped = 0;
        $errors = 0;
        $confirmed = 0;
        $fulfillmentPending = 0;

        // Filter cooldown records before applying the processing limit.
        // This prevents recently checked payments from starving later payments.
        $query->chunkById(100, function ($batch) use (
            &$payments,
            &$skipped,
            $limit
        ) {
            foreach ($batch as $payment) {
                $metadata = $payment->metadata ?? [];
                $reconciliation = $metadata['fastlipa_reconciliation'] ?? [];
                $lastChecked = $reconciliation['checked_at'] ?? null;

                if ($lastChecked) {
                    try {
                        if (Carbon::parse($lastChecked)->greaterThan(
                            now()->subMinutes(2)
                        )) {
                            $skipped++;

                            continue;
                        }
                    } catch (Throwable) {
                        // Invalid cooldown metadata must not permanently block reconciliation.
                    }
                }

                $payments->push($payment);

                if ($payments->count() >= $limit) {
                    return false;
                }
            }

            return true;
        });

        if ($payments->isEmpty()) {
            $this->info('No eligible pending FastLipa payments found.');

            if ($skipped === 0) {
                return self::SUCCESS;
            }
        }

        foreach ($payments as $payment) {
            $metadata = $payment->metadata ?? [];
            $reconciliation = $metadata['fastlipa_reconciliation'] ?? [];

            $this->line(
                "Payment #{$payment->id} | {$payment->internal_reference} | ".
                "Transaction {$payment->provider_reference} | TZS {$payment->amount}"
            );

            if (! $apply) {
                $this->comment('DRY-RUN: no database changes made.');
                $checked++;

                continue;
            }

            $metadata['fastlipa_reconciliation'] = array_merge(
                $reconciliation,
                [
                    'checked_at' => now()->toISOString(),
                    'attempts' => ((int) ($reconciliation['attempts'] ?? 0)) + 1,
                ]
            );

            $payment->update(['metadata' => $metadata]);

            try {
                $result = $confirmation->confirm(
                    $payment->fresh(),
                    (string) $payment->provider_reference
                );

                $status = $result['status'] ?? 'unknown';

                $this->line("Result: {$status}");

                if (! ($result['success'] ?? false)) {
                    $errors++;
                    $this->warn(
                        'Gateway verification failed; payment was not activated.'
                    );
                } elseif ($result['payment_confirmed'] ?? false) {
                    $confirmed++;

                    if (! ($result['fulfillment_success'] ?? false)) {
                        $fulfillmentPending++;
                        $this->warn(
                            'Payment is confirmed. Network fulfillment remains pending.'
                        );
                    }
                } elseif (($result['payment_status'] ?? null) === 'pending') {
                    $this->comment(
                        'FastLipa still reports PENDING. No activation performed.'
                    );
                }

                $checked++;
            } catch (Throwable $exception) {
                $errors++;
                report($exception);

                $this->error(
                    "Payment #{$payment->id}: reconciliation failed. Check application logs."
                );
            }
        }

        $this->newLine();

        $this->info(
            "Checked: {$checked} | Confirmed: {$confirmed} | ".
            "Fulfillment pending: {$fulfillmentPending} | ".
            "Skipped (cooldown): {$skipped} | Verification errors: {$errors}"
        );

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
