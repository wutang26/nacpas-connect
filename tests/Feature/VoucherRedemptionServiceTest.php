<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Models\Customer;
use App\Models\Voucher;
use App\Models\VoucherAgent;
use App\Models\VoucherAgentPurchase;
use App\Models\VoucherBatch;
use App\Models\VoucherRedemption;
use App\Models\Subscription;
use App\Services\Vouchers\VoucherRedemptionService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VoucherRedemptionServiceTest extends TestCase
{
    use DatabaseMigrations;

    private const CODE = 'NCP-ABCD-EFGH-JKLM-NPQR';

    public function test_available_voucher_creates_subscription_without_wifi_session_or_payment(): void
    {
        $fixture = $this->createFixture();

        $result = app(VoucherRedemptionService::class)->redeem(
            $fixture['site'],
            'abcdefghjklmnpqr',
            '0712345678'
        );

        $subscription = $result['subscription'];

        $this->assertInstanceOf(Subscription::class, $subscription);
        $this->assertSame('active', $subscription->status);
        $this->assertSame($fixture['package']->id, $subscription->package_id);
        $this->assertSame($fixture['site']->id, $subscription->site_id);
        $this->assertSame('+255712345678', $subscription->customer->phone);

        $this->assertSame(64, strlen($result['access_token']));
        $this->assertSame(
            hash('sha256', $result['access_token']),
            $subscription->access_token_hash
        );

        $this->assertSame('voucher', $subscription->package_snapshot['purchase_method']);

        $this->assertDatabaseHas('vouchers', [
            'id' => $fixture['voucher']->id,
            'status' => 'redeemed',
        ]);

        $this->assertDatabaseHas('voucher_redemptions', [
            'voucher_id' => $fixture['voucher']->id,
            'subscription_id' => $subscription->id,
            'wifi_session_id' => null,
            'client_mac' => null,
            'client_ip' => null,
        ]);

        $this->assertDatabaseCount('voucher_redemptions', 1);
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('wifi_sessions', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_redeemed_voucher_cannot_be_used_again(): void
    {
        $fixture = $this->createFixture();

        $service = app(VoucherRedemptionService::class);

        $service->redeem(
            $fixture['site'],
            self::CODE,
            '0712345678'
        );

        try {
            $service->redeem(
                $fixture['site'],
                self::CODE,
                '0712345679'
            );

            $this->fail('A redeemed voucher must not be accepted again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'voucher_code',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('voucher_redemptions', 1);
    }

    public function test_invalid_voucher_code_is_rejected(): void
    {
        $fixture = $this->createFixture();

        $this->expectException(ValidationException::class);

        app(VoucherRedemptionService::class)->redeem(
            $fixture['site'],
            'INVALID-CODE',
            '0712345678'
        );
    }

    public function test_expired_voucher_is_rejected(): void
    {
        $fixture = $this->createFixture();

        $fixture['voucher']->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->expectException(ValidationException::class);

        app(VoucherRedemptionService::class)->redeem(
            $fixture['site'],
            self::CODE,
            '0712345678'
        );
    }

    public function test_closed_batch_is_rejected(): void
    {
        $fixture = $this->createFixture();

        $fixture['batch']->update([
            'status' => 'closed',
        ]);

        $this->expectException(ValidationException::class);

        app(VoucherRedemptionService::class)->redeem(
            $fixture['site'],
            self::CODE,
            '0712345678'
        );
    }

    public function test_blocked_customer_cannot_redeem_voucher(): void
    {
        $fixture = $this->createFixture();

        Customer::create([
            'site_id' => $fixture['site']->id,
            'name' => 'Blocked Customer',
            'phone' => '+255712345678',
            'status' => 'blocked',
        ]);

        $this->expectException(ValidationException::class);

        app(VoucherRedemptionService::class)->redeem(
            $fixture['site'],
            self::CODE,
            '0712345678'
        );

        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_unpaid_agent_voucher_is_rejected(): void
    {
        $fixture = $this->createFixture();

        $agent = VoucherAgent::create([
            'user_id' => $fixture['user']->id,
            'site_id' => $fixture['site']->id,
            'agent_code' => 'AGENT-TEST-001',
            'status' => 'active',
        ]);

        $purchase = VoucherAgentPurchase::create([
            'voucher_agent_id' => $agent->id,
            'voucher_batch_id' => $fixture['batch']->id,
            'site_id' => $fixture['site']->id,
            'reference' => 'AGENT-PURCHASE-TEST-001',
            'quantity' => 1,
            'wholesale_unit_price' => 400,
            'retail_unit_price' => 500,
            'total_amount' => 400,
            'currency' => 'TZS',
            'status' => 'pending',
        ]);

        $fixture['voucher']->update([
            'status' => 'assigned',
            'voucher_agent_id' => $agent->id,
            'voucher_agent_purchase_id' => $purchase->id,
            'assigned_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        app(VoucherRedemptionService::class)->redeem(
            $fixture['site'],
            self::CODE,
            '0712345678'
        );
    }

    public function test_paid_agent_voucher_can_be_redeemed(): void
    {
        $fixture = $this->createFixture();

        $agent = VoucherAgent::create([
            'user_id' => $fixture['user']->id,
            'site_id' => $fixture['site']->id,
            'agent_code' => 'AGENT-TEST-002',
            'status' => 'active',
        ]);

        $purchase = VoucherAgentPurchase::create([
            'voucher_agent_id' => $agent->id,
            'voucher_batch_id' => $fixture['batch']->id,
            'site_id' => $fixture['site']->id,
            'reference' => 'AGENT-PURCHASE-TEST-002',
            'quantity' => 1,
            'wholesale_unit_price' => 400,
            'retail_unit_price' => 500,
            'total_amount' => 400,
            'currency' => 'TZS',
            'status' => 'paid',
            'payment_method' => 'cash',
            'confirmed_by' => $fixture['user']->id,
            'paid_at' => now(),
        ]);

        $fixture['voucher']->update([
            'status' => 'assigned',
            'voucher_agent_id' => $agent->id,
            'voucher_agent_purchase_id' => $purchase->id,
            'assigned_at' => now(),
        ]);

        $result = app(VoucherRedemptionService::class)->redeem(
            $fixture['site'],
            self::CODE,
            '0712345678'
        );

        $this->assertSame('active', $result['subscription']->status);

        $this->assertDatabaseHas('voucher_redemptions', [
            'voucher_id' => $fixture['voucher']->id,
            'voucher_agent_id' => $agent->id,
            'subscription_id' => $result['subscription']->id,
        ]);
    }

    public function test_voucher_from_another_site_is_rejected(): void
    {
        $fixture = $this->createFixture();

        $otherSite = Site::create([
            'organization_id' => $fixture['organization']->id,
            'created_by' => $fixture['user']->id,
            'name' => 'Another Test Site',
            'code' => 'VOUCHER-OTHER-001',
            'slug' => 'voucher-other-site',
            'status' => 'active',
        ]);

        $this->expectException(ValidationException::class);

        app(VoucherRedemptionService::class)->redeem(
            $otherSite,
            self::CODE,
            '0712345678'
        );
    }

    private function createFixture(): array
    {
        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => 'Voucher Test Organization',
            'slug' => 'voucher-test-organization',
            'code' => 'VOUCHER-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => 'Voucher Test Site',
            'code' => 'VOUCHER-SITE-001',
            'slug' => 'voucher-test-site',
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => 'Voucher Test Package',
            'description' => 'Automated voucher test',
            'price' => 500,
            'currency' => 'TZS',
            'duration_minutes' => 60,
            'download_speed_kbps' => 5000,
            'upload_speed_kbps' => 2000,
            'device_limit' => 2,
            'is_active' => true,
        ]);

        $batch = VoucherBatch::create([
            'organization_id' => $organization->id,
            'site_id' => $site->id,
            'package_id' => $package->id,
            'created_by' => $user->id,
            'batch_number' => 'VOUCHER-BATCH-001',
            'quantity' => 1,
            'generated_count' => 1,
            'wholesale_unit_price' => 400,
            'retail_unit_price' => 500,
            'currency' => 'TZS',
            'status' => 'active',
        ]);

        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'site_id' => $site->id,
            'package_id' => $package->id,
            'code_hash' => hash('sha256', self::CODE),
            'encrypted_code' => encrypt(self::CODE),
            'code_suffix' => 'NPQR',
            'retail_price' => 500,
            'currency' => 'TZS',
            'status' => 'available',
        ]);

        return compact(
            'user',
            'organization',
            'site',
            'package',
            'batch',
            'voucher'
        );
    }
}
