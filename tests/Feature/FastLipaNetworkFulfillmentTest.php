<?php

namespace Tests\Feature;

use App\Jobs\ProcessNetworkCommand;
use App\Models\Customer;
use App\Models\Device;
use App\Models\NetworkCommand;
use App\Models\NetworkCredential;
use App\Models\NetworkIntegration;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Models\WifiSessionCredential;
use App\Services\Network\DeviceClaimService;
use App\Services\Network\NetworkCommandService;
use App\Services\Payments\FastLipaNetworkFulfillment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class FastLipaNetworkFulfillmentTest extends TestCase
{
    use RefreshDatabase;

    private function createFixture(string $provider = 'mikrotik'): array
    {
        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => 'FastLipa Fulfillment Test Organization',
            'slug' => 'fastlipa-fulfillment-test-organization',
            'code' => 'FFT-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => 'FastLipa Fulfillment Test Site',
            'code' => 'FFT-SITE-001',
            'slug' => 'fastlipa-fulfillment-test-site',
            'status' => 'active',
        ]);

        $device = Device::create([
            'site_id' => $site->id,
            'name' => 'FastLipa Test hEX S',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $integration = NetworkIntegration::create([
            'organization_id' => $organization->id,
            'site_id' => $site->id,
            'router_device_id' => $provider === 'mikrotik' ? $device->id : null,
            'provider' => $provider,
            'name' => 'FastLipa Test '.ucfirst($provider),
            'controller_url' => 'https://controller.example.test',
            'controller_site_id' => $provider === 'omada'
                ? 'omada-test-site'
                : null,
            'status' => 'active',
            'settings' => $provider === 'omada'
                ? ['controller_id' => 'test-controller-id']
                : [
                    'transport' => 'https',
                    'authentication' => 'bearer_token',
                ],
        ]);

        $customer = Customer::create([
            'site_id' => $site->id,
            'name' => 'FastLipa Test Customer',
            'phone' => '255700000099',
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => 'FastLipa Test Package',
            'description' => 'Automated fulfillment test',
            'price' => 500,
            'currency' => 'TZS',
            'duration_minutes' => 60,
            'download_speed_kbps' => 5000,
            'upload_speed_kbps' => 2000,
            'device_limit' => 1,
            'is_active' => true,
        ]);

        $subscription = Subscription::create([
            'site_id' => $site->id,
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'reference' => 'FFT-SUB-'.uniqid(),
            'package_name' => $package->name,
            'amount' => 500,
            'duration_minutes' => 60,
            'package_snapshot' => [
                'package_id' => $package->id,
                'name' => $package->name,
                'device_limit' => 1,
                'duration_minutes' => 60,
                'download_speed_kbps' => 5000,
                'upload_speed_kbps' => 2000,
            ],
            'status' => 'active',
            'starts_at' => now(),
            'expires_at' => now()->addHour(),
            'activated_at' => now(),
        ]);

        $payment = Payment::create([
            'subscription_id' => $subscription->id,
            'customer_id' => $customer->id,
            'provider' => 'fastlipa',
            'provider_reference' => 'FFT-PROVIDER-'.uniqid(),
            'internal_reference' => 'FFT-PAY-'.uniqid(),
            'phone' => $customer->phone,
            'amount' => 500,
            'currency' => 'TZS',
            'status' => 'successful',
            'paid_at' => now(),
            'metadata' => [
                'verified_by_fastlipa' => true,
            ],
        ]);

        $context = WifiPortalContext::create([
            'context_token' => (string) str()->uuid(),
            'session_hash' => hash('sha256', 'fastlipa-test-session'),
            'site_id' => $site->id,
            'payment_id' => $payment->id,
            'subscription_id' => $subscription->id,
            'provider' => $provider,
            'network_integration_id' => $integration->id,
            'device_id' => $provider === 'mikrotik' ? $device->id : null,
            'identity_verified_at' => $provider === 'mikrotik' ? now() : null,
            'client_mac' => 'AA:BB:CC:DD:EE:91',
            'client_ip' => '192.168.10.191',
            'ap_mac' => $provider === 'omada' ? 'AA:BB:CC:DD:EE:92' : null,
            'ssid_name' => $provider === 'omada' ? 'NACPASI CONNECT' : null,
            'radio_id' => $provider === 'omada' ? '0' : null,
            'controller_site_id' => $provider === 'omada' ? 'omada-test-site' : null,
            'redirect_url' => $provider === 'omada'
                ? 'https://portal.example.test/return'
                : null,
            'context_status' => 'attached',
            'authorization_status' => 'not_started',
            'expires_at' => now()->addMinutes(30),
        ]);

        if ($provider === 'omada') {
            NetworkCredential::create([
                'site_id' => $site->id,
                'provider' => 'omada',
                'credential_type' => 'hotspot_operator',
                'username' => 'test-hotspot-operator',
                'secret' => 'test-only-secret',
                'status' => 'active',
            ]);
        }

        return compact(
            'user',
            'organization',
            'site',
            'device',
            'integration',
            'customer',
            'package',
            'subscription',
            'payment',
            'context'
        );
    }

    public function test_mikrotik_fulfillment_creates_pending_command_without_dispatching_omada_job(): void
    {
        Queue::fake();

        $fixture = $this->createFixture('mikrotik');

        $result = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertTrue($result['success']);
        $this->assertSame('queued', $result['status']);
        $this->assertSame('pending', $result['network_command_status']);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $fixture['context']->id,
            'authorization_status' => 'queued',
            'context_status' => 'attached',
        ]);

        $command = NetworkCommand::query()
            ->where('wifi_session_id', $result['wifi_session_id'])
            ->where('command_type', 'provision_hotspot_user')
            ->firstOrFail();

        $credential = WifiSessionCredential::query()
            ->where('wifi_session_id', $result['wifi_session_id'])
            ->firstOrFail();

        $wifiSession = WifiSession::query()
            ->findOrFail($result['wifi_session_id']);

        $this->assertSame(
            $fixture['integration']->router_device_id,
            $wifiSession->device_id
        );

        $this->assertSame('pending', $credential->status);
        $this->assertSame($fixture['integration']->id, $credential->network_integration_id);
        $this->assertSame($fixture['site']->id, $credential->site_id);
        $this->assertSame($fixture['context']->session_hash, $credential->browser_session_hash);

        $payload = $command->payload;

        $this->assertSame($credential->id, $payload['credential_id']);
        $this->assertSame($credential->username, $payload['username']);
        $this->assertSame('AA:BB:CC:DD:EE:91', $payload['client_mac']);
        $this->assertSame('192.168.10.191', $payload['client_ip']);
        $this->assertArrayNotHasKey('password', $payload);

        $this->assertNull($credential->password);

        $storedPassword = DB::table('wifi_session_credentials')
            ->where('id', $credential->id)
            ->value('password');

        $this->assertNull($storedPassword);
        $this->assertArrayNotHasKey('password', $payload);

        $this->assertSame($fixture['integration']->id, $command->network_integration_id);
        $this->assertSame('pending', $command->status);
        $this->assertSame('AA:BB:CC:DD:EE:91', $command->target_mac);

        Queue::assertNothingPushed();

        $this->assertDatabaseHas('payments', [
            'id' => $fixture['payment']->id,
            'status' => 'successful',
        ]);
    }

    public function test_mikrotik_fulfillment_rejects_unverified_client_identity(): void
    {
        Queue::fake();

        $fixture = $this->createFixture('mikrotik');

        $fixture['context']->update([
            'identity_verified_at' => null,
        ]);

        $result = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertFalse($result['success']);
        $this->assertSame('mikrotik_identity_not_verified', $result['status']);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $fixture['context']->id,
            'authorization_status' => 'failed',
        ]);

        $this->assertDatabaseCount('wifi_sessions', 0);
        $this->assertDatabaseCount('network_commands', 0);
        Queue::assertNothingPushed();

        $this->assertDatabaseHas('payments', [
            'id' => $fixture['payment']->id,
            'status' => 'successful',
        ]);
    }

    public function test_mikrotik_fulfillment_rejects_router_device_binding_mismatch(): void
    {
        Queue::fake();

        $fixture = $this->createFixture('mikrotik');

        $otherDevice = Device::create([
            'site_id' => $fixture['site']->id,
            'name' => 'Different Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $fixture['integration']->update([
            'router_device_id' => $otherDevice->id,
        ]);

        $result = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertFalse($result['success']);
        $this->assertSame('mikrotik_identity_not_verified', $result['status']);

        $this->assertDatabaseCount('wifi_sessions', 0);
        $this->assertDatabaseCount('network_commands', 0);
        Queue::assertNothingPushed();
    }

    public function test_duplicate_fastlipa_callback_does_not_create_a_second_mikrotik_command(): void
    {
        Queue::fake();

        $fixture = $this->createFixture('mikrotik');

        $service = app(FastLipaNetworkFulfillment::class);

        $first = $service->fulfill($fixture['payment']);
        $second = $service->fulfill($fixture['payment']->fresh());

        $this->assertTrue($first['success']);
        $this->assertSame('queued', $first['status']);
        $this->assertTrue($second['success']);
        $this->assertSame('queued', $second['status']);

        $this->assertDatabaseCount('wifi_sessions', 1);
        $this->assertDatabaseCount('network_commands', 1);
        $this->assertDatabaseCount('wifi_session_credentials', 1);
        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $first['wifi_session_id'],
            'command_type' => 'provision_hotspot_user',
            'status' => 'pending',
        ]);

        Queue::assertNothingPushed();
    }

    public function test_omada_fulfillment_still_dispatches_existing_queue_job(): void
    {
        Queue::fake();

        $fixture = $this->createFixture('omada');

        $result = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertTrue($result['success']);
        $this->assertSame('queued', $result['status']);
        $this->assertSame('pending', $result['network_command_status']);

        $this->assertDatabaseHas('network_commands', [
            'network_integration_id' => $fixture['integration']->id,
            'command_type' => 'authorize_client',
            'status' => 'pending',
        ]);

        Queue::assertPushed(ProcessNetworkCommand::class);

        $this->assertDatabaseHas('payments', [
            'id' => $fixture['payment']->id,
            'status' => 'successful',
        ]);
    }

    public function test_network_command_failure_does_not_change_verified_payment_status(): void
    {
        $fixture = $this->createFixture('mikrotik');

        $networkCommandService = $this->mock(NetworkCommandService::class);

        $networkCommandService
            ->shouldReceive('provisionHotspotUser')
            ->once()
            ->andThrow(new RuntimeException('Simulated router command persistence failure.'));

        $result = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertFalse($result['success']);
        $this->assertSame('network_fulfillment_error', $result['status']);

        $this->assertDatabaseHas('payments', [
            'id' => $fixture['payment']->id,
            'status' => 'successful',
        ]);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $fixture['context']->id,
            'authorization_status' => 'failed',
        ]);

        $this->assertDatabaseCount('wifi_sessions', 0);
    }

    public function test_already_queued_context_is_idempotent(): void
    {
        $fixture = $this->createFixture('mikrotik');

        $fixture['context']->update([
            'authorization_status' => 'queued',
        ]);

        $this->mock(DeviceClaimService::class)
            ->shouldNotReceive('claimForVerifiedPayment');

        $this->mock(NetworkCommandService::class)
            ->shouldNotReceive('authorizeClient')
            ->shouldNotReceive('provisionHotspotUser');

        $result = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertTrue($result['success']);
        $this->assertSame('queued', $result['status']);
        $this->assertNull($result['wifi_session_id']);
        $this->assertDatabaseCount('wifi_sessions', 0);
        $this->assertDatabaseCount('network_commands', 0);
    }

    public function test_fastlipa_recovery_can_resume_when_payment_failed_before_wifi_session_creation(): void
    {
        Queue::fake();

        $this->startSession();

        $sessionHash = hash(
            'sha256',
            $this->app['session']->getId()
        );

        $fixture = $this->createFixture('mikrotik');

        // The payment is verified, but fulfillment never created a session.
        $fixture['subscription']->update([
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $fixture['context']->update([
            'session_hash' => $sessionHash,
            'context_status' => 'attached',
            'authorization_status' => 'failed',
            'wifi_session_id' => null,
            'expires_at' => now()->subMinutes(5),
            'last_error' => 'Attached portal context is incomplete or expired.',
        ]);

        $freshContext = WifiPortalContext::create([
            'context_token' => (string) str()->uuid(),
            'session_hash' => $sessionHash,
            'site_id' => $fixture['site']->id,
            'payment_id' => null,
            'subscription_id' => null,
            'wifi_session_id' => null,
            'provider' => 'mikrotik',
            'network_integration_id' => $fixture['integration']->id,
            'device_id' => $fixture['device']->id,
            'identity_verified_at' => now(),
            'client_mac' => 'AA:BB:CC:DD:EE:91',
            'client_ip' => '192.168.10.192',
            'context_status' => 'captured',
            'authorization_status' => 'not_started',
            'expires_at' => now()->addMinutes(30),
        ]);

        $response = $this
            ->withCookie(
                config('session.cookie'),
                $this->app['session']->getId()
            )
            ->post(route('portal.payment.recover', [
                'site' => $fixture['site']->slug,
                'reference' => $fixture['payment']->internal_reference,
            ]));

        $this->assertSame(
            302,
            $response->getStatusCode(),
            'Pre-session recovery response: '.$response->getContent()
        );

        $this->assertDatabaseHas('payments', [
            'id' => $fixture['payment']->id,
            'status' => 'successful',
        ]);

        // The package remains pending until MikroTik confirms authorization.
        $this->assertDatabaseHas('subscriptions', [
            'id' => $fixture['subscription']->id,
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $this->assertDatabaseCount('wifi_sessions', 1);

        $wifiSession = WifiSession::query()
            ->where('subscription_id', $fixture['subscription']->id)
            ->firstOrFail();

        $this->assertSame('pending', $wifiSession->status);
        $this->assertSame($fixture['device']->id, (int) $wifiSession->device_id);
        $this->assertSame('192.168.10.192', $wifiSession->client_ip);
        $this->assertSame(
            strtoupper('AA:BB:CC:DD:EE:91'),
            strtoupper(str_replace('-', ':', $wifiSession->client_mac))
        );
        $this->assertNull($wifiSession->ended_at);

        $this->assertDatabaseCount('wifi_session_credentials', 1);

        $this->assertDatabaseHas('wifi_session_credentials', [
            'wifi_session_id' => $wifiSession->id,
            'status' => 'pending',
            'revoked_at' => null,
            'browser_session_hash' => $sessionHash,
        ]);

        $this->assertDatabaseCount('network_commands', 1);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $wifiSession->id,
            'network_integration_id' => $fixture['integration']->id,
            'device_id' => $fixture['device']->id,
            'command_type' => 'provision_hotspot_user',
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $freshContext->id,
            'payment_id' => $fixture['payment']->id,
            'subscription_id' => $fixture['subscription']->id,
            'wifi_session_id' => $wifiSession->id,
            'context_status' => 'attached',
            'authorization_status' => 'queued',
        ]);

        // The expired original context remains as the audit record.
        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $fixture['context']->id,
            'payment_id' => $fixture['payment']->id,
            'authorization_status' => 'failed',
            'wifi_session_id' => null,
        ]);

        Queue::assertNothingPushed();
    }

    private function attemptPreSessionRecovery(array $options = []): array
    {
        Queue::fake();

        $this->startSession();

        $sessionHash = hash('sha256', $this->app['session']->getId());
        $fixture = $this->createFixture('mikrotik');

        $fixture['subscription']->update(
            ! empty($options['expired_subscription'])
                ? [
                    'status' => 'active',
                    'starts_at' => now()->subHours(4),
                    'expires_at' => now()->subHour(),
                    'activated_at' => now()->subHours(4),
                ]
                : [
                    'status' => 'pending',
                    'starts_at' => null,
                    'expires_at' => null,
                    'activated_at' => null,
                ]
        );

        $fixture['context']->update([
            'session_hash' => $options['old_session_hash'] ?? $sessionHash,
            'context_status' => 'attached',
            'authorization_status' => 'failed',
            'wifi_session_id' => null,
            'expires_at' => now()->subMinutes(5),
            'last_error' => 'Attached portal context is incomplete or expired.',
        ]);

        WifiPortalContext::create([
            'context_token' => (string) str()->uuid(),
            'session_hash' => $sessionHash,
            'site_id' => $fixture['site']->id,
            'payment_id' => null,
            'subscription_id' => null,
            'wifi_session_id' => null,
            'provider' => 'mikrotik',
            'network_integration_id' => $fixture['integration']->id,
            'device_id' => $fixture['device']->id,
            'identity_verified_at' => now(),
            'client_mac' => $options['fresh_mac'] ?? 'AA:BB:CC:DD:EE:91',
            'client_ip' => '192.168.10.192',
            'context_status' => 'captured',
            'authorization_status' => 'not_started',
            'expires_at' => now()->addMinutes(30),
        ]);

        if (! empty($options['previous_session'])) {
            WifiSession::create([
                'site_id' => $fixture['site']->id,
                'subscription_id' => $fixture['subscription']->id,
                'customer_id' => $fixture['customer']->id,
                'device_id' => $fixture['device']->id,
                'client_mac' => 'AA:BB:CC:DD:EE:91',
                'client_ip' => '192.168.10.191',
                'started_at' => now()->subHours(2),
                'expires_at' => now()->subHour(),
                'ended_at' => now()->subHour(),
                'status' => 'expired',
            ]);
        }

        $response = $this
            ->withCookie(
                config('session.cookie'),
                $this->app['session']->getId()
            )
            ->post(route('portal.payment.recover', [
                'site' => $fixture['site']->slug,
                'reference' => $fixture['payment']->internal_reference,
            ]));

        return compact('fixture', 'response');
    }

    private function assertPreSessionRecoveryWasRejected(
        array $attempt,
        int $expectedExistingSessions = 0
    ): void {
        $this->assertSame(
            409,
            $attempt['response']->getStatusCode(),
            'Recovery should be rejected with HTTP 409.'
        );

        $this->assertDatabaseHas('payments', [
            'id' => $attempt['fixture']['payment']->id,
            'status' => 'successful',
        ]);

        $this->assertDatabaseCount(
            'wifi_sessions',
            $expectedExistingSessions
        );

        $this->assertDatabaseCount('wifi_session_credentials', 0);
        $this->assertDatabaseCount('network_commands', 0);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $attempt['fixture']['context']->id,
            'authorization_status' => 'failed',
            'wifi_session_id' => null,
        ]);

        Queue::assertNothingPushed();
    }

    public function test_pre_session_recovery_rejects_a_different_browser_session(): void
    {
        $attempt = $this->attemptPreSessionRecovery([
            'old_session_hash' => hash('sha256', 'different-browser-session'),
        ]);

        $this->assertPreSessionRecoveryWasRejected($attempt);
    }

    public function test_pre_session_recovery_rejects_a_different_mac_address(): void
    {
        $attempt = $this->attemptPreSessionRecovery([
            'fresh_mac' => 'AA:BB:CC:DD:EE:92',
        ]);

        $this->assertPreSessionRecoveryWasRejected($attempt);
    }

    public function test_pre_session_recovery_rejects_an_expired_subscription(): void
    {
        $attempt = $this->attemptPreSessionRecovery([
            'expired_subscription' => true,
        ]);

        $this->assertPreSessionRecoveryWasRejected($attempt);
    }

    public function test_pre_session_recovery_rejects_when_an_old_wifi_session_exists(): void
    {
        $attempt = $this->attemptPreSessionRecovery([
            'previous_session' => true,
        ]);

        $this->assertPreSessionRecoveryWasRejected($attempt, 1);
    }

    public function test_pre_session_recovery_accepts_same_mac_with_hyphen_format(): void
    {
        $attempt = $this->attemptPreSessionRecovery([
            'fresh_mac' => 'aa-bb-cc-dd-ee-91',
        ]);

        $this->assertSame(302, $attempt['response']->getStatusCode());

        $this->assertDatabaseCount('wifi_sessions', 1);

        $wifiSession = WifiSession::query()
            ->where('subscription_id', $attempt['fixture']['subscription']->id)
            ->firstOrFail();

        // DeviceClaimService normalizes the MAC before storing the session.
        $this->assertSame('AA:BB:CC:DD:EE:91', $wifiSession->client_mac);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $wifiSession->id,
            'device_id' => $attempt['fixture']['device']->id,
            'command_type' => 'provision_hotspot_user',
            'status' => 'pending',
        ]);

        Queue::assertNothingPushed();
    }

    public function test_fastlipa_recovery_reuses_the_original_session_credential_and_command(): void
    {
        Queue::fake();

        $this->startSession();

        $sessionHash = hash(
            'sha256',
            $this->app['session']->getId()
        );

        $fixture = $this->createFixture('mikrotik');

        // Bind the original payment context to this browser session.
        $fixture['context']->update([
            'session_hash' => $sessionHash,
        ]);

        $firstResult = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertTrue($firstResult['success']);

        $wifiSession = WifiSession::query()
            ->findOrFail($firstResult['wifi_session_id']);

        $credential = WifiSessionCredential::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->firstOrFail();

        $command = NetworkCommand::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->where('command_type', 'provision_hotspot_user')
            ->firstOrFail();

        // Simulate a provisioning lease expiring before the command
        // was ever claimed or sent to the router.
        $fixture['context']->update([
            'authorization_status' => 'failed',
            'last_error' => 'Provisioning lease expired.',
        ]);

        $fixture['subscription']->update([
            'status' => 'active',
            'starts_at' => now()->subHours(2),
            'expires_at' => now()->subMinute(),
            'activated_at' => now()->subHours(2),
        ]);

        $credential->update([
            'status' => 'failed',
            'revoked_at' => now(),
            'provisioned_at' => null,
            'consumed_at' => null,
        ]);

        $command->update([
            'status' => 'failed',
            'response' => [
                'reason' => 'fastlipa_provisioning_lease_expired',
            ],
            'attempts' => 0,
            'claimed_at' => null,
            'claim_token' => null,
            'claim_expires_at' => null,
            'executed_at' => null,
            'last_attempt_at' => null,
        ]);

        $freshContext = WifiPortalContext::create([
            'context_token' => (string) str()->uuid(),
            'session_hash' => $sessionHash,
            'site_id' => $fixture['site']->id,
            'payment_id' => null,
            'subscription_id' => null,
            'wifi_session_id' => null,
            'provider' => 'mikrotik',
            'network_integration_id' => $fixture['integration']->id,
            'device_id' => $fixture['device']->id,
            'identity_verified_at' => now(),
            'client_mac' => 'AA:BB:CC:DD:EE:91',
            'client_ip' => '192.168.10.192',
            'context_status' => 'captured',
            'authorization_status' => 'not_started',
            'expires_at' => now()->addMinutes(30),
        ]);

        $response = $this
            ->withCookie(
                config('session.cookie'),
                $this->app['session']->getId()
            )
            ->post(route('portal.payment.recover', [
                'site' => $fixture['site']->slug,
                'reference' => $fixture['payment']->internal_reference,
            ]));

        $this->assertSame(
            302,
            $response->getStatusCode(),
            'Recovery response: '.$response->getContent()
        );

        $this->assertDatabaseHas('payments', [
            'id' => $fixture['payment']->id,
            'status' => 'successful',
        ]);

        $this->assertDatabaseHas('subscriptions', [
            'id' => $fixture['subscription']->id,
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $this->assertDatabaseHas('wifi_sessions', [
            'id' => $wifiSession->id,
            'device_id' => $fixture['device']->id,
            'client_ip' => '192.168.10.192',
            'status' => 'pending',
            'ended_at' => null,
        ]);

        $this->assertDatabaseHas('wifi_session_credentials', [
            'id' => $credential->id,
            'wifi_session_id' => $wifiSession->id,
            'status' => 'pending',
            'revoked_at' => null,
            'browser_session_hash' => $sessionHash,
        ]);

        $this->assertDatabaseHas('network_commands', [
            'id' => $command->id,
            'wifi_session_id' => $wifiSession->id,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $freshContext->id,
            'payment_id' => $fixture['payment']->id,
            'subscription_id' => $fixture['subscription']->id,
            'wifi_session_id' => $wifiSession->id,
            'context_status' => 'attached',
            'authorization_status' => 'queued',
        ]);

        $this->assertSame(
            $fixture['integration']->router_device_id,
            $wifiSession->fresh()->device_id
        );

        $this->assertSame(1, WifiPortalContext::query()
            ->where('payment_id', $fixture['payment']->id)
            ->where('authorization_status', 'queued')
            ->count());

        $this->assertSame(1, NetworkCommand::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->where('command_type', 'provision_hotspot_user')
            ->count());

        $this->assertSame(1, WifiSessionCredential::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->count());
    }

    public function test_fastlipa_recovery_does_not_retry_uncertain_failed_authorization_after_provision_ack(): void
    {
        Queue::fake();

        $this->startSession();

        $sessionHash = hash(
            'sha256',
            $this->app['session']->getId()
        );

        $fixture = $this->createFixture('mikrotik');

        $fixture['subscription']->update([
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $fixture['context']->update([
            'session_hash' => $sessionHash,
        ]);

        $firstResult = app(FastLipaNetworkFulfillment::class)
            ->fulfill($fixture['payment']);

        $this->assertTrue($firstResult['success']);

        $wifiSession = WifiSession::query()
            ->findOrFail($firstResult['wifi_session_id']);

        $credential = WifiSessionCredential::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->firstOrFail();

        $provisionCommand = NetworkCommand::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->where('command_type', 'provision_hotspot_user')
            ->firstOrFail();

        // Simulate a verified successful MikroTik provisioning ACK.
        $credential->update([
            'status' => 'provisioned',
            'provisioned_at' => now(),
        ]);

        $provisionCommand->update([
            'status' => 'succeeded',
            'response' => [
                'outcome' => 'succeeded',
                'provisioned' => true,
                'username' => $credential->username,
                'client_mac' => 'AA:BB:CC:DD:EE:91',
            ],
            'error_message' => null,
            'executed_at' => now(),
        ]);

        // The real provisioning ACK handler creates this authorization command.
        $authorizationCommand = app(NetworkCommandService::class)
            ->authorizeClient(
                $fixture['integration'],
                $wifiSession->fresh()
            );

        $authorizationCommand->update([
            'status' => 'failed',
            'attempts' => 1,
            'response' => [
                'outcome' => 'failed',
                'reason' => 'router_authorization_failed',
            ],
            'error_message' => 'Exact MAC/IP is not present in HotSpot host table.',
            'executed_at' => now(),
        ]);

        // A repeated request must not re-arm uncertain authorization.
        $existingAuthorization = app(NetworkCommandService::class)
            ->authorizeClient($fixture['integration'], $wifiSession->fresh());

        $this->assertSame($authorizationCommand->id, $existingAuthorization->id);
        $this->assertSame('failed', $existingAuthorization->status);
        $this->assertSame(1, $existingAuthorization->attempts);

        $fixture['context']->update([
            'authorization_status' => 'failed',
            'last_error' => 'Exact MAC/IP is not present in HotSpot host table.',
        ]);

        // The short lease has expired, but the purchased package has not started.
        $wifiSession->update([
            'provisioning_expires_at' => now()->subMinute(),
        ]);

        $freshContext = WifiPortalContext::create([
            'context_token' => (string) str()->uuid(),
            'session_hash' => $sessionHash,
            'site_id' => $fixture['site']->id,
            'payment_id' => null,
            'subscription_id' => null,
            'wifi_session_id' => null,
            'provider' => 'mikrotik',
            'network_integration_id' => $fixture['integration']->id,
            'device_id' => $fixture['device']->id,
            'identity_verified_at' => now(),
            'client_mac' => 'AA:BB:CC:DD:EE:91',
            'client_ip' => '192.168.10.192',
            'context_status' => 'captured',
            'authorization_status' => 'not_started',
            'expires_at' => now()->addMinutes(30),
        ]);

        $paymentStatusBeforeRecovery = $fixture['payment']->fresh()->status;
        $originalClientIp = $wifiSession->fresh()->client_ip;
        $originalProvisioningExpiry = $wifiSession->fresh()
            ->provisioning_expires_at?->toISOString();

        $response = $this
            ->withCookie(
                config('session.cookie'),
                $this->app['session']->getId()
            )
            ->post(route('portal.payment.recover', [
                'site' => $fixture['site']->slug,
                'reference' => $fixture['payment']->internal_reference,
            ]));

        $this->assertSame(
            409,
            $response->getStatusCode(),
            'Authorization recovery response: '.$response->getContent()
        );

        $paymentAfterRecovery = $fixture['payment']->fresh();

        $this->assertSame($paymentStatusBeforeRecovery, $paymentAfterRecovery->status);
        $this->assertNotNull($paymentAfterRecovery->paid_at);

        $this->assertDatabaseHas('subscriptions', [
            'id' => $fixture['subscription']->id,
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $this->assertDatabaseHas('wifi_sessions', [
            'id' => $wifiSession->id,
            'status' => 'pending',
            'client_ip' => $originalClientIp,
            'ended_at' => null,
        ]);

        $this->assertSame(
            $originalProvisioningExpiry,
            $wifiSession->fresh()->provisioning_expires_at?->toISOString()
        );

        $this->assertDatabaseHas('wifi_session_credentials', [
            'id' => $credential->id,
            'status' => 'provisioned',
            'revoked_at' => null,
            'consumed_at' => null,
            'browser_session_hash' => $sessionHash,
        ]);

        $this->assertDatabaseHas('network_commands', [
            'id' => $provisionCommand->id,
            'status' => 'succeeded',
        ]);

        $this->assertDatabaseHas('network_commands', [
            'id' => $authorizationCommand->id,
            'status' => 'failed',
            'attempts' => 1,
        ]);

        $unchangedAuthorization = $authorizationCommand->fresh();

        $this->assertSame(
            'router_authorization_failed',
            $unchangedAuthorization->response['reason']
        );
        $this->assertSame('failed', $unchangedAuthorization->response['outcome']);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $freshContext->id,
            'payment_id' => null,
            'subscription_id' => null,
            'wifi_session_id' => null,
            'context_status' => 'captured',
            'authorization_status' => 'not_started',
        ]);

        $this->assertSame(1, WifiSession::query()
            ->where('subscription_id', $fixture['subscription']->id)
            ->count());

        $this->assertSame(1, WifiSessionCredential::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->count());

        $this->assertSame(1, NetworkCommand::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->where('command_type', 'provision_hotspot_user')
            ->count());

        $this->assertSame(1, NetworkCommand::query()
            ->where('wifi_session_id', $wifiSession->id)
            ->where('command_type', 'authorize_client')
            ->count());

        Queue::assertNothingPushed();
    }
}
