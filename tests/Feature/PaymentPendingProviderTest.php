<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PaymentPendingProviderTest extends TestCase
{
    use RefreshDatabase;

    private function createPaymentFixture(string $networkProvider): array
    {
        $now = now();
        $user = User::factory()->create();

        $organizationId = DB::table('organizations')->insertGetId([
            'owner_user_id' => $user->id,
            'name' => 'Payment Provider Test Organization',
            'slug' => 'payment-provider-test-organization',
            'code' => 'PPT-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $siteId = DB::table('sites')->insertGetId([
            'organization_id' => $organizationId,
            'created_by' => $user->id,
            'name' => 'Payment Provider Test Site',
            'code' => 'PPT-SITE-001',
            'slug' => 'payment-provider-test-site',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $customerId = DB::table('customers')->insertGetId([
            'site_id' => $siteId,
            'name' => 'Payment Test Customer',
            'phone' => '255700000001',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $packageId = DB::table('packages')->insertGetId([
            'site_id' => $siteId,
            'name' => 'Payment Test Package',
            'description' => 'Payment pending provider test',
            'price' => 1000,
            'currency' => 'TZS',
            'duration_minutes' => 60,
            'download_speed_kbps' => 2048,
            'upload_speed_kbps' => 1024,
            'device_limit' => 1,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $subscriptionId = DB::table('subscriptions')->insertGetId([
            'site_id' => $siteId,
            'customer_id' => $customerId,
            'package_id' => $packageId,
            'reference' => 'PPT-SUB-001',
            'package_name' => 'Payment Test Package',
            'amount' => 1000,
            'duration_minutes' => 60,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $reference = 'PPT-PAY-' . strtoupper($networkProvider);

        $paymentId = DB::table('payments')->insertGetId([
            'subscription_id' => $subscriptionId,
            'customer_id' => $customerId,
            'provider' => 'fastlipa',
            'provider_reference' => 'FL-TEST-001',
            'internal_reference' => $reference,
            'phone' => '255700000001',
            'amount' => 1000,
            'currency' => 'TZS',
            'status' => 'pending',
            'metadata' => json_encode([
                'initiation_state' => 'initiated',
                'payment_initiated' => true,
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('wifi_portal_contexts')->insert([
            'context_token' => (string) str()->uuid(),
            'session_hash' => hash('sha256', 'payment-provider-test-session'),
            'site_id' => $siteId,
            'payment_id' => $paymentId,
            'subscription_id' => $subscriptionId,
            'provider' => $networkProvider,
            'context_status' => 'attached',
            'authorization_status' => 'queued',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'site' => 'payment-provider-test-site',
            'reference' => $reference,
        ];
    }

    public function test_pending_payment_reports_mikrotik_as_network_provider(): void
    {
        $fixture = $this->createPaymentFixture('mikrotik');

        $this->get(route('portal.payment.pending', $fixture))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Portal/PaymentPending')
                ->where('payment.provider', 'fastlipa')
                ->where('payment.network_provider', 'mikrotik')
                ->where('payment.reference', $fixture['reference'])
            );
    }

    public function test_pending_payment_reports_omada_as_network_provider(): void
    {
        $fixture = $this->createPaymentFixture('omada');

        $this->get(route('portal.payment.pending', $fixture))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Portal/PaymentPending')
                ->where('payment.provider', 'fastlipa')
                ->where('payment.network_provider', 'omada')
                ->where('payment.reference', $fixture['reference'])
            );
    }

    public function test_pending_payment_uses_latest_portal_context(): void
    {
        $fixture = $this->createPaymentFixture('mikrotik');

        $siteId = DB::table('sites')
            ->where('slug', $fixture['site'])
            ->value('id');

        $paymentId = DB::table('payments')
            ->where('internal_reference', $fixture['reference'])
            ->value('id');

        $subscriptionId = DB::table('subscriptions')
            ->where('reference', 'PPT-SUB-001')
            ->value('id');

        $latestContextId = DB::table('wifi_portal_contexts')->insertGetId([
            'context_token' => (string) str()->uuid(),
            'session_hash' => hash('sha256', 'payment-provider-latest-session'),
            'site_id' => $siteId,
            'payment_id' => $paymentId,
            'subscription_id' => $subscriptionId,
            'provider' => 'omada',
            'context_status' => 'attached',
            'authorization_status' => 'failed',
            'created_at' => now()->addSecond(),
            'updated_at' => now()->addSecond(),
        ]);

        $this->get(route('portal.payment.pending', $fixture))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Portal/PaymentPending')
                ->where('payment.network_provider', 'omada')
                ->where('payment.network_authorization_status', 'failed')
                ->where('payment.recovery_available', false)
            );

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $latestContextId,
            'payment_id' => $paymentId,
            'authorization_status' => 'failed',
        ]);
    }

}
