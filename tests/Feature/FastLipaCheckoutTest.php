<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class FastLipaCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function createCheckoutFixture(int $amount): array
    {
        $now = now();
        $user = User::factory()->create();

        $organizationId = DB::table('organizations')->insertGetId([
            'owner_user_id' => $user->id,
            'name' => 'FastLipa Checkout Test Organization',
            'slug' => 'fastlipa-checkout-test-organization',
            'code' => 'FCT-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $siteId = DB::table('sites')->insertGetId([
            'organization_id' => $organizationId,
            'created_by' => $user->id,
            'name' => 'FastLipa Checkout Test Site',
            'code' => 'FCT-SITE-001',
            'slug' => 'fastlipa-checkout-test-site',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $packageId = DB::table('packages')->insertGetId([
            'site_id' => $siteId,
            'name' => "Test Package TZS {$amount}",
            'description' => 'Low-price checkout test',
            'price' => $amount,
            'currency' => 'TZS',
            'duration_minutes' => 180,
            'download_speed_kbps' => 2048,
            'upload_speed_kbps' => 1024,
            'device_limit' => 1,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'site' => 'fastlipa-checkout-test-site',
            'package_id' => $packageId,
        ];
    }

    private function assertCheckoutWorksForAmount(int $amount): void
    {
        RateLimiter::clear('fastlipa-create-transactions-global');

        config([
            'services.fastlipa.base_url' => 'https://api.fastlipa.test/v1',
            'services.fastlipa.api_key' => 'test-api-key',
            'app.url' => 'http://localhost',
        ]);

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'message' => 'Payment request accepted',
                'data' => [
                    'tranID' => "FL-TEST-{$amount}",
                    'payment_status' => 'PENDING',
                ],
            ], 200),
        ]);

        $fixture = $this->createCheckoutFixture($amount);

        $response = $this->post(
            route('portal.checkout', ['site' => $fixture['site']]),
            [
                'package_id' => $fixture['package_id'],
                'phone' => '0712345678',
            ]
        );

        $response->assertRedirect();

        $payment = DB::table('payments')
            ->where('phone', '+255712345678')
            ->where('amount', $amount)
            ->first();

        $this->assertNotNull($payment);
        $this->assertSame('fastlipa', $payment->provider);
        $this->assertSame('pending', $payment->status);
        $this->assertSame("FL-TEST-{$amount}", $payment->provider_reference);

        $subscription = DB::table('subscriptions')
            ->where('id', $payment->subscription_id)
            ->first();

        $this->assertNotNull($subscription);
        $this->assertSame('pending', $subscription->status);
        $this->assertEquals($amount, $subscription->amount);

        $metadata = json_decode($payment->metadata, true);

        $this->assertTrue($metadata['payment_initiated']);
        $this->assertSame('initiated', $metadata['initiation_state']);

        Http::assertSent(function (Request $request) use ($amount) {
            return str_ends_with(
                $request->url(),
                '/transaction/create'
            )
                && (float) $request['amount'] === (float) $amount
                && $request['number'] === '255712345678'
                && str_starts_with(
                    (string) $request['reference'],
                    'NCP-PAY-'
                );
        });
    }

    public function test_checkout_accepts_and_sends_tzs_300_to_fastlipa(): void
    {
        $this->assertCheckoutWorksForAmount(300);
    }

    public function test_checkout_accepts_and_sends_tzs_500_to_fastlipa(): void
    {
        $this->assertCheckoutWorksForAmount(500);
    }

    public function test_checkout_rejects_inactive_package(): void
    {
        $fixture = $this->createCheckoutFixture(300);

        DB::table('packages')
            ->where('id', $fixture['package_id'])
            ->update(['is_active' => false]);

        Http::fake();

        $response = $this->from('/portal/fastlipa-checkout-test-site')
            ->post(
                route('portal.checkout', ['site' => $fixture['site']]),
                [
                    'package_id' => $fixture['package_id'],
                    'phone' => '0712345678',
                ]
            );

        $response->assertSessionHasErrors('package_id');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('subscriptions', 0);

        Http::assertNothingSent();
    }
}
