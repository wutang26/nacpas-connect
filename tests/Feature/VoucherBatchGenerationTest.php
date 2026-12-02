<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Vouchers\VoucherBatchService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

class VoucherBatchGenerationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_batch_generates_unique_eleven_character_voucher_codes(): void
    {
        $suffix = Str::lower(Str::random(8));

        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => "Generation Test Org {$suffix}",
            'slug' => "generation-test-org-{$suffix}",
            'code' => 'GORG-' . strtoupper($suffix),
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => "Generation Test Site {$suffix}",
            'code' => 'GSITE-' . strtoupper($suffix),
            'slug' => "generation-test-site-{$suffix}",
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => "Generation Test Package {$suffix}",
            'description' => 'Voucher generation test',
            'price' => 500,
            'currency' => 'TZS',
            'duration_minutes' => 60,
            'download_speed_kbps' => 5000,
            'upload_speed_kbps' => 2000,
            'device_limit' => 2,
            'is_active' => true,
        ]);

        $result = app(VoucherBatchService::class)->createBatch(
            $user,
            $organization,
            $site,
            $package,
            [
                'quantity' => 3,
                'wholesale_unit_price' => 400,
                'retail_unit_price' => 500,
            ]
        );

        $codes = $result['codes'];

        $this->assertCount(3, $codes);
        $this->assertCount(3, array_unique($codes));

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression(
                '/^NCP[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}$/',
                $code
            );

            $voucher = Voucher::query()
                ->where('code_hash', hash('sha256', $code))
                ->firstOrFail();

            $this->assertSame(
                $code,
                Crypt::decryptString($voucher->encrypted_code)
            );

            $this->assertSame(
                hash('sha256', $code),
                $voucher->code_hash
            );

            $this->assertSame('available', $voucher->status);
        }

        $this->assertSame(3, $result['batch']->generated_count);
    }
}
