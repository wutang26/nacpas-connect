<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Device;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WifiSession;
use App\Services\Network\DeviceClaimService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use InvalidArgumentException;
use Tests\TestCase;

class DeviceClaimServiceTest extends TestCase
{
    use DatabaseMigrations;

    private const ACCESS_TOKEN = 'test-subscription-access-token-123456789';

    public function test_it_registers_a_device_for_a_paid_active_subscription(): void
    {
        $fixture = $this->createFixture();

        $session = app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'aa:bb:cc:dd:ee:01',
            '192.168.10.100'
        );

        $this->assertDatabaseCount('wifi_sessions', 1);

        $this->assertSame($fixture['subscription']->id, $session->subscription_id);
        $this->assertSame($fixture['site']->id, $session->site_id);
        $this->assertSame($fixture['customer']->id, $session->customer_id);
        $this->assertSame('AA:BB:CC:DD:EE:01', $session->client_mac);
        $this->assertSame('192.168.10.100', $session->client_ip);
        $this->assertSame('pending', $session->status);
        $this->assertNull($session->started_at);

        $this->assertEquals(
            $fixture['subscription']->expires_at->toDateTimeString(),
            $session->expires_at->toDateTimeString()
        );
    }

    public function test_same_mac_returns_existing_session_without_creating_duplicate(): void
    {
        $fixture = $this->createFixture();

        $service = app(DeviceClaimService::class);

        $first = $service->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:02',
            '192.168.10.101'
        );

        $second = $service->claim(
            self::ACCESS_TOKEN,
            'aa-bb-cc-dd-ee-02',
            '192.168.10.102'
        );

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_it_rejects_an_invalid_access_token(): void
    {
        $this->createFixture();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Invalid subscription access token.'
        );

        app(DeviceClaimService::class)->claim(
            'incorrect-token',
            'AA:BB:CC:DD:EE:03'
        );
    }

    public function test_it_rejects_a_pending_subscription(): void
    {
        $fixture = $this->createFixture();

        $fixture['subscription']->update([
            'status' => 'pending',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The subscription is not active.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:04'
        );
    }

    public function test_it_rejects_a_subscription_without_confirmed_payment(): void
    {
        $fixture = $this->createFixture();

        $fixture['payment']->update([
            'status' => 'pending',
            'paid_at' => null,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The subscription does not have a confirmed successful payment.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:05'
        );
    }

    public function test_it_rejects_an_expired_subscription(): void
    {
        $fixture = $this->createFixture();

        $fixture['subscription']->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The subscription has expired.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:06'
        );
    }

    public function test_it_enforces_the_device_limit_from_purchase_snapshot(): void
    {
        $fixture = $this->createFixture(deviceLimit: 1);

        WifiSession::create([
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'customer_id' => $fixture['customer']->id,
            'client_mac' => 'AA:BB:CC:DD:EE:07',
            'client_ip' => '192.168.10.107',
            'expires_at' => $fixture['subscription']->expires_at,
            'status' => 'disconnected',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The subscription has reached its device limit.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:08'
        );
    }

    public function test_it_rejects_a_second_device_even_when_snapshot_limit_is_two(): void
    {
        $this->createFixture(deviceLimit: 2);

        $service = app(DeviceClaimService::class);

        $first = $service->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:09'
        );

        try {
            $service->claim(
                self::ACCESS_TOKEN,
                'AA:BB:CC:DD:EE:10'
            );

            $this->fail('A second physical device must not use the same subscription.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'The subscription has reached its device limit.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('wifi_sessions', 1);
        $this->assertSame('AA:BB:CC:DD:EE:09', $first->client_mac);
    }

    public function test_it_rejects_invalid_mac_addresses(): void
    {
        $this->createFixture();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'A valid client MAC address is required.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'NOT-A-MAC'
        );
    }

    public function test_it_rejects_invalid_ip_addresses(): void
    {
        $this->createFixture();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The client IP address is invalid.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:11',
            '999.999.999.999'
        );
    }


    public function test_fastlipa_verified_payment_creates_pending_wifi_session(): void
    {
        $fixture = $this->createFixture();

        $payment = $fixture['payment'];
        $payment->update(['provider' => 'fastlipa']);

        $device = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'Verified MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $session = app(DeviceClaimService::class)->claimForVerifiedPayment(
            $payment,
            $fixture['subscription'],
            'aa:bb:cc:dd:ee:20',
            '192.168.10.120',
            $device->id
        );

        $this->assertSame($device->id, $session->device_id);
        $this->assertSame('AA:BB:CC:DD:EE:20', $session->client_mac);
        $this->assertSame('192.168.10.120', $session->client_ip);
        $this->assertSame('pending', $session->status);
        $this->assertNull($session->started_at);
        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_fastlipa_claim_binds_an_existing_unbound_session_to_verified_router(): void
    {
        $fixture = $this->createFixture();
        $fixture['payment']->update(['provider' => 'fastlipa']);

        $service = app(DeviceClaimService::class);

        $session = $service->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:26'
        );

        $this->assertNull($session->device_id);

        $device = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'Verified MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $reused = $service->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:26',
            null,
            $device->id
        );

        $this->assertSame($session->id, $reused->id);
        $this->assertSame($device->id, $reused->device_id);
        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_fastlipa_claim_rejects_session_bound_to_another_router(): void
    {
        $fixture = $this->createFixture();
        $fixture['payment']->update(['provider' => 'fastlipa']);

        $firstDevice = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'First MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $secondDevice = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'Second MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $service = app(DeviceClaimService::class);

        $original = $service->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:27',
            null,
            $firstDevice->id
        );

        try {
            $service->claimForVerifiedPayment(
                $fixture['payment'],
                $fixture['subscription'],
                'AA:BB:CC:DD:EE:27',
                null,
                $secondDevice->id
            );

            $this->fail('A session bound to another router must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'The WiFi session is already bound to a different router device.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $firstDevice->id,
            $original->fresh()->device_id
        );

        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_fastlipa_claim_returns_existing_session_for_same_mac(): void
    {
        $fixture = $this->createFixture();
        $fixture['payment']->update(['provider' => 'fastlipa']);

        $service = app(DeviceClaimService::class);

        $first = $service->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:21'
        );

        $second = $service->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'aa-bb-cc-dd-ee-21'
        );

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_fastlipa_claim_rejects_a_second_device_when_snapshot_limit_is_two(): void
    {
        $fixture = $this->createFixture(deviceLimit: 2);
        $fixture['payment']->update(['provider' => 'fastlipa']);

        $service = app(DeviceClaimService::class);

        $service->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:24'
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The subscription has reached its device limit.'
        );

        $service->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:25'
        );
    }

    public function test_fastlipa_claim_rejects_unconfirmed_payment(): void
    {
        $fixture = $this->createFixture();

        $fixture['payment']->update([
            'provider' => 'fastlipa',
            'status' => 'pending',
            'paid_at' => null,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'A verified successful FastLipa payment is required.'
        );

        app(DeviceClaimService::class)->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:22'
        );
    }

    public function test_fastlipa_claim_rejects_payment_from_another_provider(): void
    {
        $fixture = $this->createFixture();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'A verified successful FastLipa payment is required.'
        );

        app(DeviceClaimService::class)->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:23'
        );
    }

    public function test_it_creates_a_new_session_when_previous_session_was_disconnected(): void
    {
        $fixture = $this->createFixture();

        $previousSession = WifiSession::create([
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'customer_id' => $fixture['customer']->id,
            'client_mac' => 'AA:BB:CC:DD:EE:41',
            'client_ip' => '192.168.10.101',
            'started_at' => now()->subMinutes(30),
            'expires_at' => now()->addMinutes(30),
            'ended_at' => now()->subMinute(),
            'bytes_in' => 0,
            'bytes_out' => 0,
            'status' => 'disconnected',
        ]);

        $newSession = app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'aa:bb:cc:dd:ee:41',
            '192.168.10.102'
        );

        $this->assertNotSame($previousSession->id, $newSession->id);
        $this->assertSame('pending', $newSession->status);
        $this->assertSame('AA:BB:CC:DD:EE:41', $newSession->client_mac);
        $this->assertDatabaseCount('wifi_sessions', 2);
    }

    public function test_it_creates_a_new_session_when_previous_session_expired(): void
    {
        $fixture = $this->createFixture();

        $previousSession = WifiSession::create([
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'customer_id' => $fixture['customer']->id,
            'client_mac' => 'AA:BB:CC:DD:EE:42',
            'client_ip' => '192.168.10.103',
            'started_at' => now()->subHours(2),
            'expires_at' => now()->subMinute(),
            'ended_at' => now()->subMinute(),
            'bytes_in' => 0,
            'bytes_out' => 0,
            'status' => 'expired',
        ]);

        $newSession = app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:42',
            '192.168.10.104'
        );

        $this->assertNotSame($previousSession->id, $newSession->id);
        $this->assertSame('pending', $newSession->status);
        $this->assertDatabaseCount('wifi_sessions', 2);
    }

    public function test_a_different_mac_stays_blocked_after_old_session_ends_even_when_limit_is_two(): void
    {
        $fixture = $this->createFixture(deviceLimit: 2);

        WifiSession::create([
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'customer_id' => $fixture['customer']->id,
            'client_mac' => 'AA:BB:CC:DD:EE:43',
            'client_ip' => '192.168.10.105',
            'started_at' => now()->subMinutes(30),
            'expires_at' => now()->addMinutes(30),
            'ended_at' => now()->subMinute(),
            'bytes_in' => 0,
            'bytes_out' => 0,
            'status' => 'disconnected',
        ]);

        try {
            app(DeviceClaimService::class)->claim(
                self::ACCESS_TOKEN,
                'AA:BB:CC:DD:EE:44',
                '192.168.10.106'
            );

            $this->fail('A different MAC should not bypass the device limit.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'The subscription has reached its device limit.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_mikrotik_claim_stores_the_verified_router_device_id(): void
    {
        $fixture = $this->createFixture();

        $device = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $session = app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:51',
            '192.168.10.151',
            $device->id
        );

        $this->assertSame($device->id, $session->device_id);
        $this->assertDatabaseHas('wifi_sessions', [
            'id' => $session->id,
            'device_id' => $device->id,
        ]);
    }

    public function test_mikrotik_claim_binds_an_existing_unbound_session(): void
    {
        $fixture = $this->createFixture();

        $service = app(DeviceClaimService::class);

        $original = $service->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:52'
        );

        $this->assertNull($original->device_id);

        $device = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $reused = $service->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:52',
            null,
            $device->id
        );

        $this->assertSame($original->id, $reused->id);
        $this->assertSame($device->id, $reused->device_id);
        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_claim_rejects_rebinding_a_session_to_another_router(): void
    {
        $fixture = $this->createFixture();

        $firstDevice = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'First MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $secondDevice = Device::create([
            'organization_id' => $fixture['site']->organization_id,
            'site_id' => $fixture['site']->id,
            'name' => 'Second MikroTik Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $service = app(DeviceClaimService::class);

        $original = $service->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:53',
            null,
            $firstDevice->id
        );

        try {
            $service->claim(
                self::ACCESS_TOKEN,
                'AA:BB:CC:DD:EE:53',
                null,
                $secondDevice->id
            );

            $this->fail('A session must not be rebound to another router.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'The WiFi session is already bound to a different router device.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $firstDevice->id,
            $original->fresh()->device_id
        );

        $this->assertDatabaseCount('wifi_sessions', 1);
    }

    public function test_claim_rejects_a_device_that_is_not_a_router(): void
    {
        $fixture = $this->createFixture();

        $device = Device::create([
            'site_id' => $fixture['site']->id,
            'name' => 'Test Access Point',
            'vendor' => 'TP-Link',
            'model' => 'EAP650',
            'device_type' => 'access_point',
            'status' => 'offline',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The router device is invalid or does not belong to this site.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:54',
            null,
            $device->id
        );
    }

    public function test_claim_rejects_a_router_from_another_site(): void
    {
        $fixture = $this->createFixture();

        $otherSite = Site::create([
            'organization_id' => $fixture['organization']->id,
            'created_by' => $fixture['user']->id,
            'name' => 'Another Test Site',
            'code' => 'CLAIM-SITE-002',
            'slug' => 'claim-site-002',
            'status' => 'active',
        ]);

        $device = Device::create([
            'site_id' => $otherSite->id,
            'name' => 'Router At Another Site',
            'vendor' => 'MikroTik',
            'model' => 'hEX',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The router device is invalid or does not belong to this site.'
        );

        app(DeviceClaimService::class)->claim(
            self::ACCESS_TOKEN,
            'AA:BB:CC:DD:EE:55',
            null,
            $device->id
        );
    }

    public function test_fastlipa_claim_rejects_a_device_that_is_not_a_router(): void
    {
        $fixture = $this->createFixture();

        $fixture['payment']->update([
            'provider' => 'fastlipa',
        ]);

        $device = Device::create([
            'site_id' => $fixture['site']->id,
            'name' => 'Test Access Point',
            'vendor' => 'TP-Link',
            'model' => 'EAP650',
            'device_type' => 'access_point',
            'status' => 'offline',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The router device is invalid or does not belong to this site.'
        );

        app(DeviceClaimService::class)->claimForVerifiedPayment(
            $fixture['payment'],
            $fixture['subscription'],
            'AA:BB:CC:DD:EE:56',
            null,
            $device->id
        );
    }

    private function createFixture(int $deviceLimit = 1): array
    {
        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => 'Device Claim Test Organization',
            'slug' => 'device-claim-test-organization',
            'code' => 'CLAIM-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => 'Device Claim Test Site',
            'code' => 'CLAIM-SITE-001',
            'slug' => 'device-claim-test-site',
            'status' => 'active',
        ]);

        $customer = Customer::create([
            'site_id' => $site->id,
            'name' => 'Device Claim Test Customer',
            'phone' => '255700000099',
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => 'Device Claim Test Package',
            'description' => 'Automated test package',
            'price' => 500,
            'currency' => 'TZS',
            'duration_minutes' => 60,
            'download_speed_kbps' => 5000,
            'upload_speed_kbps' => 2000,
            'device_limit' => $deviceLimit,
            'is_active' => true,
        ]);

        $expiresAt = now()->addHour();

        $subscription = Subscription::create([
            'site_id' => $site->id,
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'reference' => 'CLAIM-SUB-' . uniqid(),
            'package_name' => $package->name,
            'amount' => 500,
            'duration_minutes' => 60,
            'package_snapshot' => [
                'package_id' => $package->id,
                'name' => $package->name,
                'device_limit' => $deviceLimit,
                'duration_minutes' => 60,
            ],
            'access_token_hash' => hash(
                'sha256',
                self::ACCESS_TOKEN
            ),
            'status' => 'active',
            'starts_at' => now(),
            'expires_at' => $expiresAt,
            'activated_at' => now(),
        ]);

        $payment = Payment::create([
            'subscription_id' => $subscription->id,
            'customer_id' => $customer->id,
            'provider' => 'other',
            'provider_reference' => 'CLAIM-PROVIDER-' . uniqid(),
            'internal_reference' => 'CLAIM-PAY-' . uniqid(),
            'phone' => $customer->phone,
            'amount' => 500,
            'currency' => 'TZS',
            'status' => 'successful',
            'paid_at' => now(),
            'metadata' => [
                'verified_by_fastlipa' => true,
            ],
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
}
