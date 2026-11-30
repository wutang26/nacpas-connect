<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherAgent;
use App\Models\VoucherAgentPurchase;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class VoucherManagementSecurityTest extends TestCase
{
    use DatabaseMigrations;

    private function createFixture(): array
    {
        $suffix = Str::lower(Str::random(8));

        $user = User::factory()->create();
        $user->forceFill(['email_verified_at' => now()])->save();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => "Voucher Test Org {$suffix}",
            'slug' => "voucher-test-org-{$suffix}",
            'code' => 'VORG-' . strtoupper($suffix),
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => "Voucher Test Site {$suffix}",
            'code' => 'VSITE-' . strtoupper($suffix),
            'slug' => "voucher-test-site-{$suffix}",
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => "Voucher Package {$suffix}",
            'description' => 'Voucher security test package',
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
            'batch_number' => 'VB-' . strtoupper($suffix),
            'quantity' => 5,
            'generated_count' => 5,
            'wholesale_unit_price' => 400,
            'retail_unit_price' => 500,
            'currency' => 'TZS',
            'status' => 'active',
        ]);

        return compact(
            'user',
            'organization',
            'site',
            'package',
            'batch'
        );
    }

    private function grantPermission(User $user, string $permission): void
    {
        $permissionModel = Permission::findOrCreate($permission, 'web');

        $user->givePermissionTo($permissionModel);
    }

    private function createAgent(User $user, Site $site, string $code): VoucherAgent
    {
        return VoucherAgent::create([
            'user_id' => $user->id,
            'site_id' => $site->id,
            'agent_code' => $code,
            'status' => 'active',
        ]);
    }

    private function createPurchase(
        VoucherAgent $agent,
        VoucherBatch $batch,
        string $status,
        int $quantity = 1
    ): VoucherAgentPurchase {
        return VoucherAgentPurchase::create([
            'voucher_agent_id' => $agent->id,
            'voucher_batch_id' => $batch->id,
            'site_id' => $batch->site_id,
            'reference' => 'NCP-TEST-' . Str::upper(Str::random(12)),
            'quantity' => $quantity,
            'wholesale_unit_price' => 400,
            'retail_unit_price' => 500,
            'total_amount' => 400 * $quantity,
            'currency' => 'TZS',
            'status' => $status,
            'payment_method' => $status === 'paid' ? 'cash' : null,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);
    }

    private function createVoucher(
        VoucherBatch $batch,
        string $code,
        string $status = 'available',
        ?VoucherAgent $agent = null,
        ?VoucherAgentPurchase $purchase = null
    ): Voucher {
        return Voucher::create([
            'voucher_batch_id' => $batch->id,
            'site_id' => $batch->site_id,
            'package_id' => $batch->package_id,
            'voucher_agent_purchase_id' => $purchase?->id,
            'voucher_agent_id' => $agent?->id,
            'code_hash' => hash('sha256', $code),
            'encrypted_code' => encrypt($code),
            'code_suffix' => substr($code, -4),
            'retail_price' => 500,
            'currency' => 'TZS',
            'status' => $status,
        ]);
    }

    public function test_user_cannot_open_another_organizations_voucher_batch(): void
    {
        $ownerA = $this->createFixture();
        $ownerB = $this->createFixture();

        $this->grantPermission($ownerA['user'], 'voucher.management.view');

        $this->actingAs($ownerA['user'])
            ->get(route('vouchers.batches.show', $ownerB['batch']->id))
            ->assertNotFound();
    }

    public function test_user_cannot_print_another_organizations_vouchers(): void
    {
        $ownerA = $this->createFixture();
        $ownerB = $this->createFixture();

        $this->grantPermission($ownerA['user'], 'voucher.management.manage');

        $this->createVoucher(
            $ownerB['batch'],
            'NCP-OTHER-ORG-VOUCHER'
        );

        $this->actingAs($ownerA['user'])
            ->get(route('vouchers.batches.print', $ownerB['batch']->id))
            ->assertNotFound();
    }

    public function test_batch_cannot_be_closed_while_agent_purchase_is_pending(): void
    {
        $fixture = $this->createFixture();

        $this->grantPermission($fixture['user'], 'voucher.management.manage');

        $agentUser = User::factory()->create();
        $agent = $this->createAgent(
            $agentUser,
            $fixture['site'],
            'AGENT-PENDING-001'
        );

        $purchase = $this->createPurchase(
            $agent,
            $fixture['batch'],
            'pending',
            2
        );

        $this->actingAs($fixture['user'])
            ->patch(route('vouchers.batches.close', $fixture['batch']->id))
            ->assertStatus(422);

        $this->assertDatabaseHas('voucher_batches', [
            'id' => $fixture['batch']->id,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('voucher_agent_purchases', [
            'id' => $purchase->id,
            'status' => 'pending',
        ]);
    }

    public function test_agent_available_stock_excludes_pending_purchase_reservations(): void
    {
        $fixture = $this->createFixture();

        $agentUser = User::factory()->create();
        $agentUser->forceFill(['email_verified_at' => now()])->save();

        $this->grantPermission(
            $agentUser,
            'voucher.agent.dashboard'
        );

        $agent = $this->createAgent(
            $agentUser,
            $fixture['site'],
            'AGENT-STOCK-001'
        );

        for ($i = 1; $i <= 5; $i++) {
            $this->createVoucher(
                $fixture['batch'],
                'NCP-STOCK-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT)
            );
        }

        $this->createPurchase(
            $agent,
            $fixture['batch'],
            'pending',
            2
        );

        $this->actingAs($agentUser)
            ->get(route('voucher-agent.batches'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VoucherAgent/Batches')
                ->where('batches.0.available_stock', 3)
            );
    }

    public function test_agent_cannot_print_another_agents_paid_vouchers(): void
    {
        $fixture = $this->createFixture();

        $agentAUser = User::factory()->create();
        $agentAUser->forceFill(['email_verified_at' => now()])->save();

        $agentBUser = User::factory()->create();
        $agentBUser->forceFill(['email_verified_at' => now()])->save();

        $this->grantPermission(
            $agentAUser,
            'voucher.agent.dashboard'
        );

        $agentA = $this->createAgent(
            $agentAUser,
            $fixture['site'],
            'AGENT-PRINT-A'
        );

        $agentB = $this->createAgent(
            $agentBUser,
            $fixture['site'],
            'AGENT-PRINT-B'
        );

        $purchaseB = $this->createPurchase(
            $agentB,
            $fixture['batch'],
            'paid'
        );

        $this->createVoucher(
            $fixture['batch'],
            'NCP-AGENT-B-ONLY',
            'assigned',
            $agentB,
            $purchaseB
        );

        $this->actingAs($agentAUser)
            ->get(route('voucher-agent.print'))
            ->assertNotFound();
    }
}
