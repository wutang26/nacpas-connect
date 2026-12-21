<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Payments\FastLipaPaymentConfirmationService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Mockery;
use Tests\TestCase;

class ReconcileFastLipaPaymentsTest extends TestCase
{
    use DatabaseMigrations;

    private function createPendingPayment(
        string $reference = 'NCP-PAY-TEST-001',
        string $providerReference = 'FASTLIPA-TEST-001',
        array $metadata = []
    ): array {
        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => 'Reconciliation Test Organization',
            'slug' => 'reconciliation-test-organization',
            'code' => 'RECON-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => 'Reconciliation Test Site',
            'code' => 'RECON-SITE-001',
            'slug' => 'reconciliation-test-site',
            'status' => 'active',
        ]);

        $customer = Customer::create([
            'site_id' => $site->id,
            'name' => 'Reconciliation Test Customer',
            'phone' => '255700000099',
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => 'Reconciliation Test Package',
            'price' => 500,
            'currency' => 'TZS',
            'duration_minutes' => 360,
            'download_speed_kbps' => 2048,
            'upload_speed_kbps' => 1024,
            'device_limit' => 1,
            'is_active' => true,
        ]);

        $subscription = Subscription::create([
            'site_id' => $site->id,
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'reference' => 'RECON-SUB-'.uniqid(),
            'package_name' => $package->name,
            'amount' => 500,
            'duration_minutes' => 360,
            'package_snapshot' => [
                'package_id' => $package->id,
                'name' => $package->name,
                'device_limit' => 1,
                'duration_minutes' => 360,
            ],
            'status' => 'pending',
        ]);

        $payment = Payment::create([
            'subscription_id' => $subscription->id,
            'customer_id' => $customer->id,
            'provider' => 'fastlipa',
            'provider_reference' => $providerReference,
            'internal_reference' => $reference,
            'phone' => $customer->phone,
            'amount' => 500,
            'currency' => 'TZS',
            'status' => 'pending',
            'metadata' => $metadata,
        ]);

        return compact(
            'user',
            'organization',
            'site',
            'customer',
            'package',
            'subscription',
            'payment'
        );
    }

    public function test_dry_run_does_not_call_confirmation_or_modify_payment(): void
    {
        $fixture = $this->createPendingPayment();

        $confirmation = Mockery::mock(
            FastLipaPaymentConfirmationService::class
        );

        $confirmation->shouldNotReceive('confirm');

        $this->app->instance(
            FastLipaPaymentConfirmationService::class,
            $confirmation
        );

        $this->artisan('payments:reconcile-fastlipa', [
            '--reference' => 'NCP-PAY-TEST-001',
        ])
            ->expectsOutput('FastLipa reconciliation mode: DRY-RUN')
            ->expectsOutput('DRY-RUN: no database changes made.')
            ->assertExitCode(0);

        $payment = $fixture['payment']->fresh();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->metadata['fastlipa_reconciliation'] ?? null);

        $this->assertSame(
            'pending',
            $fixture['subscription']->fresh()->status
        );
    }

    public function test_exact_reference_can_select_payment_with_future_created_at(): void
    {
        $fixture = $this->createPendingPayment();

        // Simulate a legacy timestamp stored three hours ahead of UTC.
        Payment::whereKey($fixture['payment']->id)->update([
            'created_at' => now()->addHours(3),
        ]);

        $confirmation = Mockery::mock(
            FastLipaPaymentConfirmationService::class
        );

        $confirmation->shouldReceive('confirm')
            ->once()
            ->with(
                Mockery::on(
                    fn ($payment) => $payment instanceof Payment
                        && $payment->id === $fixture['payment']->id
                ),
                'FASTLIPA-TEST-001'
            )
            ->andReturn([
                'success' => true,
                'payment_confirmed' => false,
                'payment_status' => 'pending',
                'status' => 'gateway_still_pending',
            ]);

        $this->app->instance(
            FastLipaPaymentConfirmationService::class,
            $confirmation
        );

        $this->artisan('payments:reconcile-fastlipa', [
            '--apply' => true,
            '--reference' => 'NCP-PAY-TEST-001',
        ])
            ->expectsOutput('FastLipa reconciliation mode: APPLY')
            ->expectsOutput('Result: gateway_still_pending')
            ->assertExitCode(0);

        $payment = $fixture['payment']->fresh();

        $this->assertSame('pending', $payment->status);
        $this->assertSame(
            1,
            $payment->metadata['fastlipa_reconciliation']['attempts']
        );

        $this->assertSame(
            'pending',
            $fixture['subscription']->fresh()->status
        );
    }

    public function test_recent_reconciliation_attempt_is_skipped_during_cooldown(): void
    {
        $fixture = $this->createPendingPayment(
            metadata: [
                'fastlipa_reconciliation' => [
                    'checked_at' => now()->subMinute()->toISOString(),
                    'attempts' => 1,
                ],
            ]
        );

        $confirmation = Mockery::mock(
            FastLipaPaymentConfirmationService::class
        );

        $confirmation->shouldNotReceive('confirm');

        $this->app->instance(
            FastLipaPaymentConfirmationService::class,
            $confirmation
        );

        $this->artisan('payments:reconcile-fastlipa', [
            '--apply' => true,
            '--reference' => 'NCP-PAY-TEST-001',
        ])
            ->expectsOutput('FastLipa reconciliation mode: APPLY')
            ->expectsOutputToContain('Skipped (cooldown): 1')
            ->assertExitCode(0);

        $payment = $fixture['payment']->fresh();

        $this->assertSame(
            1,
            $payment->metadata['fastlipa_reconciliation']['attempts']
        );

        $this->assertSame('pending', $payment->status);
        $this->assertSame(
            'pending',
            $fixture['subscription']->fresh()->status
        );
    }

    public function test_cooldown_payments_do_not_consume_the_reconciliation_limit(): void
    {
        $cooldownMetadata = [
            'fastlipa_reconciliation' => [
                'checked_at' => now()->subMinute()->toISOString(),
                'attempts' => 1,
            ],
        ];

        $fixture = $this->createPendingPayment(
            reference: 'NCP-PAY-COOLDOWN-001',
            providerReference: 'FASTLIPA-COOLDOWN-001',
            metadata: $cooldownMetadata
        );

        for ($i = 2; $i <= 26; $i++) {
            $suffix = str_pad((string) $i, 3, '0', STR_PAD_LEFT);

            Payment::create([
                'subscription_id' => $fixture['subscription']->id,
                'customer_id' => $fixture['customer']->id,
                'provider' => 'fastlipa',
                'provider_reference' => "FASTLIPA-COOLDOWN-{$suffix}",
                'internal_reference' => "NCP-PAY-COOLDOWN-{$suffix}",
                'phone' => $fixture['customer']->phone,
                'amount' => 500,
                'currency' => 'TZS',
                'status' => 'pending',
                'metadata' => $cooldownMetadata,
            ]);
        }

        $eligiblePayment = Payment::create([
            'subscription_id' => $fixture['subscription']->id,
            'customer_id' => $fixture['customer']->id,
            'provider' => 'fastlipa',
            'provider_reference' => 'FASTLIPA-ELIGIBLE-027',
            'internal_reference' => 'NCP-PAY-ELIGIBLE-027',
            'phone' => $fixture['customer']->phone,
            'amount' => 500,
            'currency' => 'TZS',
            'status' => 'pending',
            'metadata' => [],
        ]);

        $confirmation = Mockery::mock(
            FastLipaPaymentConfirmationService::class
        );

        $confirmation->shouldReceive('confirm')
            ->once()
            ->with(
                Mockery::on(
                    fn ($payment) => $payment instanceof Payment
                        && $payment->id === $eligiblePayment->id
                ),
                'FASTLIPA-ELIGIBLE-027'
            )
            ->andReturn([
                'success' => true,
                'payment_confirmed' => false,
                'payment_status' => 'pending',
                'status' => 'gateway_still_pending',
            ]);

        $this->app->instance(
            FastLipaPaymentConfirmationService::class,
            $confirmation
        );

        $this->artisan('payments:reconcile-fastlipa', [
            '--apply' => true,
            '--limit' => 1,
            '--min-age' => 0,
        ])
            ->expectsOutput('FastLipa reconciliation mode: APPLY')
            ->expectsOutput('Result: gateway_still_pending')
            ->expectsOutputToContain('Skipped (cooldown): 26')
            ->assertExitCode(0);

        $this->assertSame(
            1,
            $eligiblePayment->fresh()->metadata['fastlipa_reconciliation']['attempts']
        );

        $this->assertSame('pending', $eligiblePayment->fresh()->status);
    }

    public function test_regular_reconciliation_respects_minimum_payment_age(): void
    {
        $fixture = $this->createPendingPayment();

        $confirmation = Mockery::mock(
            FastLipaPaymentConfirmationService::class
        );

        $confirmation->shouldNotReceive('confirm');

        $this->app->instance(
            FastLipaPaymentConfirmationService::class,
            $confirmation
        );

        $this->artisan('payments:reconcile-fastlipa', [
            '--apply' => true,
            '--min-age' => 10,
        ])
            ->expectsOutput('FastLipa reconciliation mode: APPLY')
            ->expectsOutput('No eligible pending FastLipa payments found.')
            ->assertExitCode(0);

        $this->assertSame('pending', $fixture['payment']->fresh()->status);
    }

    public function test_wrong_reference_does_not_select_another_payment(): void
    {
        $fixture = $this->createPendingPayment();

        $confirmation = Mockery::mock(
            FastLipaPaymentConfirmationService::class
        );

        $confirmation->shouldNotReceive('confirm');

        $this->app->instance(
            FastLipaPaymentConfirmationService::class,
            $confirmation
        );

        $this->artisan('payments:reconcile-fastlipa', [
            '--apply' => true,
            '--reference' => 'NCP-PAY-DOES-NOT-EXIST',
        ])
            ->expectsOutput('No eligible pending FastLipa payments found.')
            ->assertExitCode(0);

        $this->assertSame('pending', $fixture['payment']->fresh()->status);
    }
}
