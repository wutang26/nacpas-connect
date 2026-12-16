<?php

namespace Tests\Feature;

use App\Jobs\ProcessNetworkCommand;
use App\Models\Customer;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Models\WifiSessionCredential;
use App\Models\WifiPortalContext;
use App\Models\Device;
use App\Models\NetworkCommand;
use App\Models\NetworkIntegration;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WifiSession;
use App\Services\Network\NetworkCommandService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class NetworkCommandServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that authorization creates only one command
     * and dispatches only one queued job for duplicate requests.
     */
    public function test_authorize_client_creates_one_command_and_dispatches_one_job(): void
    {
        Queue::fake();

        $fixture = $this->createFixture();

        $service = app(NetworkCommandService::class);

        $firstCommand = $service->authorizeClient(
            $fixture['integration'],
            $fixture['session']
        );

        $secondCommand = $service->authorizeClient(
            $fixture['integration'],
            $fixture['session']
        );

        $this->assertSame($firstCommand->id, $secondCommand->id);

        $this->assertDatabaseCount('network_commands', 1);

        $this->assertDatabaseHas('network_commands', [
            'id' => $firstCommand->id,
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'authorize_client',
            'status' => 'pending',
        ]);

        Queue::assertPushed(ProcessNetworkCommand::class, 1);

        Queue::assertPushed(
            ProcessNetworkCommand::class,
            fn (ProcessNetworkCommand $job) =>
                $job->commandId === $firstCommand->id
        );
    }

    /**
     * Test that one WiFi session can have separate
     * authorization and disconnection commands.
     */
    public function test_authorize_and_disconnect_commands_are_separate(): void
    {
        Queue::fake();

        $fixture = $this->createFixture();

        $service = app(NetworkCommandService::class);

        $authorizeCommand = $service->authorizeClient(
            $fixture['integration'],
            $fixture['session']
        );

        $disconnectCommand = $service->disconnectClient(
            $fixture['integration'],
            $fixture['session']
        );

        $this->assertNotSame(
            $authorizeCommand->id,
            $disconnectCommand->id
        );

        $this->assertDatabaseCount('network_commands', 2);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'authorize_client',
        ]);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'disconnect_client',
        ]);

        Queue::assertPushed(ProcessNetworkCommand::class, 2);
    }

    /**
     * Test that an integration cannot control
     * a WiFi session belonging to another site.
     */
    public function test_it_rejects_integration_from_another_site(): void
    {
        Queue::fake();

        $fixture = $this->createFixture();

        $otherSite = Site::create([
            'organization_id' => $fixture['organization']->id,
            'created_by' => $fixture['user']->id,
            'name' => 'Temporary Test Site Two',
            'code' => 'TEST-SITE-002',
            'slug' => 'temporary-test-site-two',
            'status' => 'active',
        ]);

        $otherIntegration = NetworkIntegration::create([
            'organization_id' => $fixture['organization']->id,
            'site_id' => $otherSite->id,
            'provider' => 'omada',
            'name' => 'Temporary Omada Integration Two',
            'controller_url' => 'http://127.0.0.1:8043',
            'status' => 'pending',
        ]);

        try {
            app(NetworkCommandService::class)->authorizeClient(
                $otherIntegration,
                $fixture['session']
            );

            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Network integration and WiFi session must belong to the same site.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('network_commands', 0);

        Queue::assertNothingPushed();
    }

    /**
     * Test that a WiFi session without a client MAC
     * cannot create a network command.
     */
    public function test_it_rejects_session_without_client_mac(): void
    {
        Queue::fake();

        $fixture = $this->createFixture();

        $fixture['session']->update([
            'client_mac' => '',
        ]);

        try {
            app(NetworkCommandService::class)->authorizeClient(
                $fixture['integration'],
                $fixture['session']->fresh()
            );

            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'WiFi session does not have a client MAC address.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('network_commands', 0);

        Queue::assertNothingPushed();
    }

    public function test_mikrotik_commands_remain_pending_without_dispatching_laravel_jobs(): void
    {
        Queue::fake();

        $fixture = $this->prepareMikrotikProvisioningFixture();

        $integration = $fixture['integration'];

        $service = app(NetworkCommandService::class);

        $authorizeCommand = $service->authorizeClient(
            $integration->fresh(),
            $fixture['session']
        );

        $duplicateAuthorizeCommand = $service->authorizeClient(
            $integration->fresh(),
            $fixture['session']
        );

        $disconnectCommand = $service->disconnectClient(
            $integration->fresh(),
            $fixture['session']
        );

        $this->assertSame($authorizeCommand->id, $duplicateAuthorizeCommand->id);

        $this->assertDatabaseCount('network_commands', 2);

        $this->assertDatabaseHas('network_commands', [
            'id' => $authorizeCommand->id,
            'network_integration_id' => $integration->id,
            'command_type' => 'authorize_client',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $this->assertDatabaseHas('network_commands', [
            'id' => $disconnectCommand->id,
            'network_integration_id' => $integration->id,
            'command_type' => 'disconnect_client',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Queue::assertNothingPushed();
    }

    public function test_authorize_payload_contains_package_limits_and_preserves_them_on_retry(): void
    {
        Queue::fake();

        $fixture = $this->createFixture();

        $fixture['subscription']->update([
            'package_snapshot' => [
                'name' => 'Test 5 Mbps Package',
                'duration_minutes' => 60,
                'download_speed_kbps' => 5000,
                'upload_speed_kbps' => 2000,
                'data_limit_bytes' => 1073741824,
                'device_limit' => 1,
            ],
        ]);

        $service = app(NetworkCommandService::class);

        $command = $service->authorizeClient(
            $fixture['integration'],
            $fixture['session']->fresh()
        );

        $expected = [
            'package_name' => 'Test 5 Mbps Package',
            'duration_minutes' => 60,
            'download_speed_kbps' => 5000,
            'upload_speed_kbps' => 2000,
            'data_limit_bytes' => 1073741824,
            'device_limit' => 1,
        ];

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $command->fresh()->payload[$key]);
        }

        $command->update(['status' => 'failed']);

        $retried = $service->authorizeClient(
            $fixture['integration'],
            $fixture['session']->fresh()
        );

        $this->assertSame($command->id, $retried->id);

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $retried->fresh()->payload[$key]);
        }
    }

    /**
     * Create temporary records required by the tests.
     *
     * @return array<string, mixed>
     */

    public function test_mikrotik_provisioning_creates_mac_bound_credential_without_storing_password_in_command(): void
    {
        Queue::fake();

        $fixture = $this->prepareMikrotikProvisioningFixture();

        $fixture['subscription']->update([
            'package_snapshot' => [
                'name' => 'MikroTik Test Package',
                'duration_minutes' => 60,
                'download_speed_kbps' => 5000,
                'upload_speed_kbps' => 2000,
                'data_limit_bytes' => 1073741824,
                'device_limit' => 1,
            ],
        ]);

        $service = app(NetworkCommandService::class);

        $command = $service->provisionHotspotUser(
            $fixture['integration'],
            $fixture['session']
        );

        $credential = WifiSessionCredential::query()
            ->where('wifi_session_id', $fixture['session']->id)
            ->firstOrFail();

        $this->assertSame('pending', $credential->status);
        $this->assertSame($fixture['integration']->id, $credential->network_integration_id);
        $this->assertSame($fixture['site']->id, $credential->site_id);
        $this->assertSame($fixture['context']->session_hash, $credential->browser_session_hash);

        $this->assertDatabaseHas('network_commands', [
            'id' => $command->id,
            'network_integration_id' => $fixture['integration']->id,
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'provision_hotspot_user',
            'status' => 'pending',
        ]);

        $payload = $command->fresh()->payload;

        $this->assertSame($credential->id, $payload['credential_id']);
        $this->assertSame('AA:BB:CC:DD:EE:01', $credential->username);
        $this->assertSame($credential->username, $payload['username']);
        $this->assertSame('AA:BB:CC:DD:EE:01', $payload['mac_address']);
        $this->assertSame('AA:BB:CC:DD:EE:01', $payload['client_mac']);
        $this->assertSame('192.168.10.100', $payload['client_ip']);
        $this->assertSame($fixture['session']->id, $payload['wifi_session_id']);
        foreach ([
            'package_name',
            'duration_minutes',
            'download_speed_kbps',
            'upload_speed_kbps',
            'data_limit_bytes',
            'device_limit',
        ] as $packageField) {
            $this->assertArrayNotHasKey(
                $packageField,
                $payload,
                "Provisioning payload must not contain {$packageField}."
            );
        }

        $this->assertArrayNotHasKey('password', $payload);
        $this->assertNull($credential->password);

        $storedPassword = DB::table('wifi_session_credentials')
            ->where('id', $credential->id)
            ->value('password');

        $this->assertNull($storedPassword);
        $this->assertNull($credential->fresh()->password);

        Queue::assertNothingPushed();
    }

    public function test_mikrotik_provisioning_reuses_the_same_credential_and_command(): void
    {
        Queue::fake();

        $fixture = $this->prepareMikrotikProvisioningFixture();

        $service = app(NetworkCommandService::class);

        $first = $service->provisionHotspotUser(
            $fixture['integration'],
            $fixture['session']
        );

        $credential = WifiSessionCredential::query()
            ->where('wifi_session_id', $fixture['session']->id)
            ->firstOrFail();

        $second = $service->provisionHotspotUser(
            $fixture['integration'],
            $fixture['session']->fresh()
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(
            $credential->id,
            WifiSessionCredential::query()
                ->where('wifi_session_id', $fixture['session']->id)
                ->value('id')
        );

        $this->assertDatabaseCount('wifi_session_credentials', 1);
        $this->assertDatabaseCount('network_commands', 1);

        Queue::assertNothingPushed();
    }

    public function test_mikrotik_provisioning_rejects_a_credential_bound_to_another_browser_session(): void
    {
        Queue::fake();

        $fixture = $this->prepareMikrotikProvisioningFixture();

        app(NetworkCommandService::class)->provisionHotspotUser(
            $fixture['integration'],
            $fixture['session']
        );

        $fixture['context']->update([
            'session_hash' => hash('sha256', 'different-browser-session'),
        ]);

        try {
            app(NetworkCommandService::class)->provisionHotspotUser(
                $fixture['integration'],
                $fixture['session']->fresh()
            );

            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Existing HotSpot credentials belong to another browser session.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('network_commands', 1);
        Queue::assertNothingPushed();
    }

    public function test_mikrotik_provisioning_rejects_an_unverified_portal_context(): void
    {
        Queue::fake();

        $fixture = $this->prepareMikrotikProvisioningFixture();

        $fixture['context']->update([
            'identity_verified_at' => null,
        ]);

        try {
            app(NetworkCommandService::class)->provisionHotspotUser(
                $fixture['integration'],
                $fixture['session']
            );

            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'A verified and attached MikroTik portal context is required.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('wifi_session_credentials', 0);
        $this->assertDatabaseCount('network_commands', 0);
        Queue::assertNothingPushed();
    }

    public function test_mikrotik_rejects_mac_reuse_until_previous_credential_is_revoked(): void
    {
        $fixture = $this->prepareMikrotikProvisioningFixture();

        $credentialService = app(
            \App\Services\Network\WifiSessionCredentialService::class
        );

        $firstCredential = $credentialService->ensureForSession(
            $fixture['integration'],
            $fixture['session']
        );

        $secondSession = WifiSession::create([
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'customer_id' => $fixture['customer']->id,
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.101',
            'device_id' => $fixture['router']->id,
            'started_at' => now(),
            'expires_at' => now()->addHour(),
            'status' => 'pending',
        ]);

        WifiPortalContext::create([
            'context_token' => (string) Str::uuid(),
            'session_hash' => hash('sha256', 'second-mac-session'),
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'wifi_session_id' => $secondSession->id,
            'provider' => 'mikrotik',
            'network_integration_id' => $fixture['integration']->id,
            'device_id' => $fixture['router']->id,
            'identity_verified_at' => now(),
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.101',
            'context_status' => 'attached',
            'authorization_status' => 'queued',
            'expires_at' => now()->addHour(),
        ]);

        try {
            $credentialService->ensureForSession(
                $fixture['integration'],
                $secondSession
            );

            $this->fail('Expected unresolved MAC reuse to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'This device already has an unresolved MikroTik HotSpot session. Reconcile or disconnect the previous session first.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('wifi_session_credentials', 1);

        // A revoked status without its timestamp is not sufficient proof.
        $firstCredential->update([
            'status' => 'revoked',
            'revoked_at' => null,
        ]);

        try {
            $credentialService->ensureForSession(
                $fixture['integration'],
                $secondSession
            );

            $this->fail('MAC reuse must remain blocked without revoked_at.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'This device already has an unresolved MikroTik HotSpot session. Reconcile or disconnect the previous session first.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('wifi_session_credentials', 1);

        // Only a fully finalized revocation releases the MAC.
        $firstCredential->update([
            'status' => 'revoked',
            'revoked_at' => now(),
        ]);

        $secondCredential = $credentialService->ensureForSession(
            $fixture['integration'],
            $secondSession
        );

        $this->assertSame('AA:BB:CC:DD:EE:01', $secondCredential->username);
        $this->assertNotSame($firstCredential->id, $secondCredential->id);
        $this->assertDatabaseCount('wifi_session_credentials', 2);
    }

    private function prepareMikrotikProvisioningFixture(): array
    {
        $fixture = $this->createFixture();

        $router = Device::create([
            'site_id' => $fixture['site']->id,
            'name' => 'Provisioning Test hEX S',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $integration = $fixture['integration'];
        $integration->update([
            'provider' => 'mikrotik',
            'router_device_id' => $router->id,
        ]);

        $fixture['session']->update([
            'device_id' => $router->id,
        ]);
        $fixture['session'] = $fixture['session']->fresh();

        $sessionHash = hash('sha256', 'mikrotik-provisioning-test-session');

        $context = WifiPortalContext::create([
            'context_token' => (string) Str::uuid(),
            'session_hash' => $sessionHash,
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'wifi_session_id' => $fixture['session']->id,
            'provider' => 'mikrotik',
            'network_integration_id' => $integration->id,
            'device_id' => $router->id,
            'identity_verified_at' => now(),
            'client_mac' => $fixture['session']->client_mac,
            'client_ip' => $fixture['session']->client_ip,
            'context_status' => 'attached',
            'authorization_status' => 'queued',
            'expires_at' => now()->addHour(),
        ]);

        return array_merge($fixture, [
            'router' => $router,
            'integration' => $integration->fresh(),
            'context' => $context,
        ]);
    }

    private function createFixture(): array
    {
        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => 'Temporary Network Test Organization',
            'slug' => 'temporary-network-test-organization',
            'code' => 'TEST-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => 'Temporary Network Test Site',
            'code' => 'TEST-SITE-001',
            'slug' => 'temporary-network-test-site',
            'status' => 'active',
        ]);

        $customer = Customer::create([
            'site_id' => $site->id,
            'name' => 'Temporary Test Customer',
            'phone' => '255700000001',
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => 'Temporary Test Package',
            'description' => 'Automated test package',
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
            'reference' => 'TEST-SUB-' . uniqid(),
            'package_name' => $package->name,
            'amount' => 500,
            'duration_minutes' => 60,
            'status' => 'active',
            'starts_at' => now(),
            'expires_at' => now()->addHour(),
            'activated_at' => now(),
        ]);

        $session = WifiSession::create([
            'site_id' => $site->id,
            'subscription_id' => $subscription->id,
            'customer_id' => $customer->id,
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.100',
            'started_at' => now(),
            'expires_at' => now()->addHour(),
            'status' => 'pending',
        ]);

        $integration = NetworkIntegration::create([
            'organization_id' => $organization->id,
            'site_id' => $site->id,
            'provider' => 'omada',
            'name' => 'Temporary Omada Integration',
            'controller_url' => 'http://127.0.0.1:8043',
            'status' => 'pending',
        ]);

        return compact(
            'user',
            'organization',
            'site',
            'customer',
            'package',
            'subscription',
            'session',
            'integration'
        );
    }
}
