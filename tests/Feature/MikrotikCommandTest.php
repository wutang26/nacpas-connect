<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Device;
use App\Models\NetworkCommand;
use App\Models\NetworkCredential;
use App\Models\NetworkIntegration;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WifiPortalContext;
use App\Models\WifiSession;
use App\Models\WifiSessionCredential;
use App\Services\Network\NetworkCommandService;
use App\Services\Network\WifiSessionCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MikrotikCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefg';

    private function createRouterFixture(): array
    {
        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => 'MikroTik Command Test Organization',
            'slug' => 'mikrotik-command-test-organization',
            'code' => 'MCT-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => 'MikroTik Command Test Site',
            'code' => 'MCT-SITE-001',
            'slug' => 'mikrotik-command-test-site',
            'status' => 'active',
        ]);

        $device = Device::create([
            'site_id' => $site->id,
            'name' => 'Test hEX S Router',
            'vendor' => 'MikroTik',
            'model' => 'hEX S',
            'device_type' => 'router',
            'status' => 'offline',
        ]);

        $integration = NetworkIntegration::create([
            'organization_id' => $organization->id,
            'site_id' => $site->id,
            'router_device_id' => $device->id,
            'provider' => 'mikrotik',
            'name' => 'Test MikroTik Integration',
            'controller_url' => null,
            'status' => 'pending',
            'settings' => [
                'transport' => 'https',
                'authentication' => 'bearer_token',
            ],
        ]);

        $token = self::TOKEN;
        $tokenHash = hash('sha256', $token);

        NetworkCredential::create([
            'site_id' => $site->id,
            'device_id' => $device->id,
            'provider' => 'mikrotik',
            'credential_type' => 'router_api_token',
            'username' => $device->name,
            'secret' => $tokenHash,
            'token_hash' => $tokenHash,
            'status' => 'active',
        ]);

        $customer = Customer::create([
            'site_id' => $site->id,
            'name' => 'Test Customer',
            'phone' => '255700000002',
            'status' => 'active',
        ]);

        $package = Package::create([
            'site_id' => $site->id,
            'name' => 'Test Package',
            'description' => 'MikroTik command test',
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
            'reference' => 'MCT-SUB-'.uniqid(),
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
            'device_id' => $device->id,
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.100',
            'status' => 'pending',
            'expires_at' => now()->addHour(),
        ]);

        return compact(
            'user',
            'organization',
            'site',
            'device',
            'integration',
            'token',
            'customer',
            'package',
            'subscription',
            'session'
        );
    }

    private function createProvisioningFixture(): array
    {
        $fixture = $this->createRouterFixture();

        $context = WifiPortalContext::create([
            'context_token' => (string) Str::uuid(),
            'session_hash' => hash('sha256', 'provisioning-test-browser-session'),
            'site_id' => $fixture['site']->id,
            'network_integration_id' => $fixture['integration']->id,
            'device_id' => $fixture['device']->id,
            'provider' => 'mikrotik',
            'wifi_session_id' => $fixture['session']->id,
            'subscription_id' => $fixture['subscription']->id,
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.100',
            'context_status' => 'attached',
            'authorization_status' => 'queued',
            'identity_verified_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);

        $credential = app(WifiSessionCredentialService::class)
            ->ensureForSession($fixture['integration'], $fixture['session']);

        $command = app(NetworkCommandService::class)->provisionHotspotUser(
            $fixture['integration'],
            $fixture['session']
        );

        return array_merge($fixture, compact(
            'context',
            'credential',
            'command'
        ));
    }

    public function test_expired_fastlipa_provisioning_lease_is_not_sent_to_router(): void
    {
        $fixture = $this->createProvisioningFixture();

        $fixture['subscription']->update([
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $fixture['session']->update([
            'provisioning_expires_at' => now()->subMinute(),
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command', null);

        $this->assertSame('failed', $fixture['command']->fresh()->status);
        $this->assertSame(0, $fixture['command']->fresh()->attempts);
        $this->assertSame('failed', $fixture['credential']->fresh()->status);
        $this->assertNotNull($fixture['credential']->fresh()->revoked_at);
        $this->assertSame(
            'failed',
            $fixture['context']->fresh()->authorization_status
        );
    }

    public function test_provisioning_poll_uses_mac_auth_without_delivering_a_password(): void
    {
        $fixture = $this->createProvisioningFixture();

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command.command_type', 'provision_hotspot_user')
            ->assertJsonPath(
                'command.payload.username',
                $fixture['credential']->username
            )
            ->assertJsonPath(
                'command.payload.mac_address',
                'AA:BB:CC:DD:EE:01'
            )
            ->assertJsonPath(
                'command.payload.client_mac',
                'AA:BB:CC:DD:EE:01'
            );

        $storedCommand = $fixture['command']->fresh();

        $this->assertArrayNotHasKey('password', $storedCommand->payload);
        $this->assertArrayNotHasKey('password', $poll->json('command.payload'));
        $this->assertNull($fixture['credential']->fresh()->password);
        $this->assertSame('AA:BB:CC:DD:EE:01', $fixture['credential']->username);
        $this->assertSame('processing', $storedCommand->status);
        $this->assertSame('pending', $fixture['credential']->fresh()->status);
        $this->assertNotEmpty($poll->json('command.claim_token'));
    }

    public function test_provisioning_ack_queues_authorization_and_consumes_credential_only_after_authorization_ack(): void
    {
        $fixture = $this->createProvisioningFixture();

        $provisionPoll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $fixture['command']->command_uuid,
                'claim_token' => $provisionPoll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'provisioned' => true,
                    'username' => $fixture['credential']->username,
                    'mac_address' => 'AA:BB:CC:DD:EE:01',
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('provisioned', true);

        $fixture['credential']->refresh();
        $fixture['command']->refresh();

        $this->assertSame('provisioned', $fixture['credential']->status);
        $this->assertSame('succeeded', $fixture['command']->status);

        $authorizationCommand = NetworkCommand::query()
            ->where('wifi_session_id', $fixture['session']->id)
            ->where('command_type', 'authorize_client')
            ->first();

        $this->assertNotNull($authorizationCommand);
        $this->assertSame('pending', $authorizationCommand->status);
        $this->assertSame('pending', $fixture['session']->fresh()->status);

        // Provisioning alone must never consume credentials or activate WiFi.
        $this->assertNull($fixture['credential']->consumed_at);

        $authorizationPoll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command.command_type', 'authorize_client');

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $authorizationCommand->command_uuid,
                'claim_token' => $authorizationPoll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'active' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-provision-test-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('wifi_session_status', 'active');

        $fixture['credential']->refresh();

        $this->assertSame('consumed', $fixture['credential']->status);
        $this->assertNotNull($fixture['credential']->consumed_at);
        $this->assertSame('active', $fixture['session']->fresh()->status);
    }

    public function test_provisioning_ack_is_committed_when_authorization_command_creation_fails(): void
    {
        $fixture = $this->createProvisioningFixture();

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command.command_type', 'provision_hotspot_user');

        $this->mock(NetworkCommandService::class, function ($mock) {
            $mock->shouldReceive('authorizeClient')
                ->once()
                ->andThrow(new \RuntimeException(
                    'Simulated authorization command creation failure.'
                ));
        });

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $fixture['command']->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'provisioned' => true,
                    'username' => $fixture['credential']->username,
                    'mac_address' => 'AA:BB:CC:DD:EE:01',
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'succeeded')
            ->assertJsonPath('provisioned', true)
            ->assertJsonPath('authorization_queued', false);

        $fixture['command']->refresh();
        $fixture['credential']->refresh();
        $fixture['context']->refresh();

        $this->assertSame('succeeded', $fixture['command']->status);
        $this->assertSame('provisioned', $fixture['credential']->status);
        $this->assertNull($fixture['credential']->consumed_at);

        $this->assertSame('failed', $fixture['context']->authorization_status);
        $this->assertStringContainsString(
            'authorization command creation failed',
            strtolower($fixture['context']->last_error)
        );

        $this->assertDatabaseMissing('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'authorize_client',
        ]);

        $this->assertSame('pending', $fixture['session']->fresh()->status);
    }

    public function test_provisioning_ack_rejects_a_mismatched_client_mac(): void
    {
        $fixture = $this->createProvisioningFixture();

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $fixture['command']->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'provisioned' => true,
                    'username' => $fixture['credential']->username,
                    'client_mac' => 'AA:BB:CC:DD:EE:99',
                    'client_ip' => '192.168.10.100',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame('failed', $fixture['command']->fresh()->status);
        $this->assertSame('failed', $fixture['credential']->fresh()->status);
        $this->assertSame('pending', $fixture['session']->fresh()->status);

        $this->assertDatabaseMissing('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'authorize_client',
        ]);
    }

    private function createAuthorizeCommand(array $fixture): NetworkCommand
    {
        return app(NetworkCommandService::class)->authorizeClient(
            $fixture['integration'],
            $fixture['session']
        );
    }

    public function test_router_polls_and_claims_pending_command_once(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['subscription']->update([
            'package_snapshot' => [
                'name' => 'Router Test Package',
                'duration_minutes' => 60,
                'download_speed_kbps' => 5000,
                'upload_speed_kbps' => 2000,
                'data_limit_bytes' => 1073741824,
                'device_limit' => 1,
            ],
        ]);

        $command = $this->createAuthorizeCommand($fixture);

        $response = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('command.command_uuid', $command->command_uuid)
            ->assertJsonPath('command.command_type', 'authorize_client')
            ->assertJsonPath('command.target_mac', 'AA:BB:CC:DD:EE:01')
            ->assertJsonPath('command.payload.package_name', 'Router Test Package')
            ->assertJsonPath('command.payload.duration_minutes', 60)
            ->assertJsonPath('command.payload.download_speed_kbps', 5000)
            ->assertJsonPath('command.payload.upload_speed_kbps', 2000)
            ->assertJsonPath('command.payload.data_limit_bytes', 1073741824)
            ->assertJsonPath('command.payload.device_limit', 1)
            ->assertJsonPath(
                'command.payload.expires_at_epoch',
                min(
                    $fixture['session']->expires_at->timestamp,
                    $fixture['subscription']->expires_at->timestamp
                )
            );

        $remainingSeconds = $response->json('command.payload.remaining_seconds');
        $this->assertIsInt($remainingSeconds);
        $this->assertGreaterThan(0, $remainingSeconds);

        $effectiveExpiry = min(
            $fixture['session']->expires_at->timestamp,
            $fixture['subscription']->expires_at->timestamp
        );

        $this->assertLessThanOrEqual(
            $effectiveExpiry - now()->timestamp,
            $remainingSeconds
        );

        $claimToken = $response->json('command.claim_token');

        $this->assertIsString($claimToken);
        $this->assertSame(64, strlen($claimToken));

        $this->assertDatabaseHas('network_commands', [
            'id' => $command->id,
            'status' => 'processing',
            'claim_token' => $claimToken,
            'attempts' => 1,
        ]);

        $secondPoll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll');

        $secondPoll->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('command', null);

        $this->assertSame(
            1,
            $command->fresh()->attempts
        );
    }

    public function test_acknowledgement_rejects_invalid_claim_token(): void
    {
        $fixture = $this->createRouterFixture();
        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => str_repeat('a', 64),
                'outcome' => 'succeeded',
            ])
            ->assertForbidden();

        $this->assertSame('processing', $command->fresh()->status);
        $this->assertSame('pending', $fixture['session']->fresh()->status);
    }

    public function test_successful_authorization_ack_activates_session_and_consumes_context(): void
    {
        $fixture = $this->createRouterFixture();

        $context = WifiPortalContext::create([
            'context_token' => (string) Str::uuid(),
            'session_hash' => hash('sha256', 'mikrotik-command-test-session'),
            'site_id' => $fixture['site']->id,
            'subscription_id' => $fixture['subscription']->id,
            'wifi_session_id' => $fixture['session']->id,
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.100',
            'context_status' => 'attached',
            'authorization_status' => 'queued',
            'expires_at' => now()->addHour(),
        ]);

        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'active' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-auth-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'succeeded')
            ->assertJsonPath('wifi_session_status', 'active');

        $this->assertSame('active', $fixture['session']->fresh()->status);

        $this->assertDatabaseHas('wifi_portal_contexts', [
            'id' => $context->id,
            'context_status' => 'consumed',
            'authorization_status' => 'authorized',
        ]);

        $this->assertNotNull($context->fresh()->authorized_at);
    }

    public function test_authorization_ack_accepts_valid_subscription_when_session_expiry_is_null(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['session']->update([
            'expires_at' => null,
        ]);

        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'active' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-auth-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('wifi_session_status', 'active');

        $this->assertSame('active', $fixture['session']->fresh()->status);
    }

    public function test_authorization_ack_accepts_valid_session_when_subscription_expiry_is_null(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['subscription']->update([
            'expires_at' => null,
        ]);

        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'active' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-auth-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('wifi_session_status', 'active');

        $this->assertSame('active', $fixture['session']->fresh()->status);
    }

    public function test_authorization_ack_rejects_when_both_expiries_are_null_and_queues_disconnect(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['session']->update([
            'expires_at' => null,
        ]);

        $fixture['subscription']->update([
            'expires_at' => null,
        ]);

        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'active' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-auth-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('wifi_session_status', 'pending');

        $this->assertSame('pending', $fixture['session']->fresh()->status);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'disconnect_client',
            'status' => 'pending',
        ]);
    }

    public function test_authorization_ack_rejects_expired_subscription_even_when_session_is_valid(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['session']->update([
            'expires_at' => now()->addHour(),
        ]);

        $fixture['subscription']->update([
            'expires_at' => now()->subMinute(),
        ]);

        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'active' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-auth-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('wifi_session_status', 'pending');

        $this->assertSame('pending', $fixture['session']->fresh()->status);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'disconnect_client',
            'status' => 'pending',
        ]);
    }

    public function test_late_acknowledgement_is_marked_unknown_and_does_not_activate_session(): void
    {
        $fixture = $this->createRouterFixture();
        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $command->update([
            'claim_expires_at' => now()->subSecond(),
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
            ])
            ->assertStatus(409)
            ->assertJsonPath('status', 'unknown');

        $this->assertSame('unknown', $command->fresh()->status);
        $this->assertSame('pending', $fixture['session']->fresh()->status);
    }

    public function test_successful_disconnect_ack_marks_session_disconnected(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['session']->update([
            'external_session_id' => 'hotspot-session-disconnect-001',
        ]);

        $command = app(NetworkCommandService::class)->disconnectClient(
            $fixture['integration'],
            $fixture['session']
        );

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'disconnected' => true,
                    'session_active' => false,
                    'hotspot_user_removed' => true,
                    'mac_cookie_removed' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-disconnect-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', 'succeeded')
            ->assertJsonPath('wifi_session_status', 'disconnected');

        $this->assertSame('disconnected', $fixture['session']->fresh()->status);
        $this->assertNotNull($fixture['session']->fresh()->ended_at);
    }

    public function test_disconnect_ack_rejects_when_hotspot_user_was_not_removed(): void
    {
        $this->assertDisconnectAckCannotRevokeCredential([
            'hotspot_user_removed' => false,
        ]);
    }

    public function test_disconnect_ack_rejects_when_hotspot_user_removal_is_not_reported(): void
    {
        $this->assertDisconnectAckCannotRevokeCredential([
            'hotspot_user_removed' => null,
        ]);
    }

    public function test_disconnect_ack_rejects_when_mac_cookie_was_not_removed(): void
    {
        $this->assertDisconnectAckCannotRevokeCredential([
            'mac_cookie_removed' => false,
        ]);
    }

    public function test_disconnect_ack_rejects_when_mac_cookie_removal_is_not_reported(): void
    {
        $this->assertDisconnectAckCannotRevokeCredential([
            'mac_cookie_removed' => null,
        ]);
    }

    public function test_disconnect_ack_rejects_when_router_session_id_does_not_match_stored_session(): void
    {
        $this->assertDisconnectAckCannotRevokeCredential([
            'router_session_id' => 'different-router-session-id',
        ]);
    }

    private function assertDisconnectAckCannotRevokeCredential(array $extraResponse): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['session']->update([
            'status' => 'active',
            'external_session_id' => 'hotspot-session-disconnect-negative',
        ]);

        $credential = WifiSessionCredential::create([
            'site_id' => $fixture['site']->id,
            'network_integration_id' => $fixture['integration']->id,
            'wifi_session_id' => $fixture['session']->id,
            'username' => 'AA:BB:CC:DD:EE:01',
            'password' => null,
            'status' => 'consumed',
        ]);

        $command = app(NetworkCommandService::class)->disconnectClient(
            $fixture['integration'],
            $fixture['session']
        );

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $response = array_merge([
            'disconnected' => true,
            'session_active' => false,
            'hotspot_user_removed' => true,
            'mac_cookie_removed' => true,
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.100',
            'router_session_id' => 'hotspot-session-disconnect-negative',
        ], $extraResponse);

        foreach (['hotspot_user_removed', 'mac_cookie_removed'] as $proofKey) {
            if (array_key_exists($proofKey, $extraResponse) && $extraResponse[$proofKey] === null) {
                unset($response[$proofKey]);
            }
        }

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => $response,
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed');

        $this->assertSame('failed', $command->fresh()->status);
        $this->assertSame('active', $fixture['session']->fresh()->status);
        $this->assertNull($fixture['session']->fresh()->ended_at);

        $credential->refresh();

        $this->assertSame('consumed', $credential->status);
        $this->assertNull($credential->revoked_at);
    }

    public function test_successful_disconnect_ack_marks_expired_session_expired(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['session']->update([
            'external_session_id' => 'hotspot-session-disconnect-001',
        ]);

        $fixture['session']->update([
            'expires_at' => now()->subMinute(),
            'status' => 'active',
        ]);

        $command = app(NetworkCommandService::class)->disconnectClient(
            $fixture['integration'],
            $fixture['session']
        );

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'disconnected' => true,
                    'session_active' => false,
                    'hotspot_user_removed' => true,
                    'mac_cookie_removed' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-disconnect-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', 'succeeded')
            ->assertJsonPath('wifi_session_status', 'expired');

        $this->assertSame('expired', $fixture['session']->fresh()->status);
        $this->assertNotNull($fixture['session']->fresh()->ended_at);
    }

    public function test_duplicate_acknowledgement_is_idempotent_and_conflicting_ack_is_rejected(): void
    {
        $fixture = $this->createRouterFixture();
        $command = $this->createAuthorizeCommand($fixture);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $ackPayload = [
            'command_uuid' => $command->command_uuid,
            'claim_token' => $poll->json('command.claim_token'),
            'outcome' => 'succeeded',
            'response' => [
                'active' => true,
                'client_mac' => 'AA:BB:CC:DD:EE:01',
                'client_ip' => '192.168.10.100',
                'router_session_id' => 'hotspot-session-auth-duplicate',
            ],
        ];

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', $ackPayload)
            ->assertOk()
            ->assertJsonPath('status', 'succeeded');

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', $ackPayload)
            ->assertOk()
            ->assertJsonPath('already_acknowledged', true);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', array_merge(
                $ackPayload,
                ['outcome' => 'failed']
            ))
            ->assertStatus(409);

        $this->assertSame('succeeded', $command->fresh()->status);
        $this->assertSame('active', $fixture['session']->fresh()->status);
    }

    public function test_poll_marks_expired_claim_unknown_without_resending_it(): void
    {
        $fixture = $this->createRouterFixture();
        $command = $this->createAuthorizeCommand($fixture);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command.command_uuid', $command->command_uuid);

        $command->update([
            'claim_expires_at' => now()->subSecond(),
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command', null);

        $command->refresh();

        $this->assertSame('unknown', $command->status);
        $this->assertSame('claim_lease_expired', $command->response['reason']);
        $this->assertSame(1, $command->attempts);
        $this->assertSame('pending', $fixture['session']->fresh()->status);
    }

    public function test_expired_pending_provisioning_session_is_cleaned_up_by_scheduler(): void
    {
        $fixture = $this->createProvisioningFixture();

        $fixture['subscription']->update([
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $fixture['session']->update([
            'status' => 'pending',
            'expires_at' => null,
            'provisioning_expires_at' => now()->subMinute(),
            'ended_at' => null,
        ]);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertSame('expired', $fixture['session']->fresh()->status);
        $this->assertNotNull($fixture['session']->fresh()->ended_at);

        $this->assertSame('failed', $fixture['command']->fresh()->status);
        $this->assertSame('failed', $fixture['credential']->fresh()->status);
        $this->assertNotNull($fixture['credential']->fresh()->revoked_at);
        $this->assertSame(
            'failed',
            $fixture['context']->fresh()->authorization_status
        );
    }

    public function test_expired_pending_session_with_provisioned_credential_is_not_cleaned_up(): void
    {
        $fixture = $this->createProvisioningFixture();

        $fixture['subscription']->update([
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $fixture['session']->update([
            'status' => 'pending',
            'expires_at' => null,
            'provisioning_expires_at' => now()->subMinute(),
            'ended_at' => null,
        ]);

        // The router has provisioned the HotSpot user, but authorization
        // has not yet been reconciled. Do not revoke or expire this session.
        $fixture['credential']->update([
            'status' => 'provisioned',
            'provisioned_at' => now(),
        ]);

        $fixture['command']->update([
            'status' => 'succeeded',
            'response' => [
                'outcome' => 'succeeded',
                'provisioned' => true,
                'client_mac' => 'AA:BB:CC:DD:EE:01',
            ],
            'executed_at' => now(),
        ]);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertSame('pending', $fixture['session']->fresh()->status);
        $this->assertNull($fixture['session']->fresh()->ended_at);

        $this->assertSame('provisioned', $fixture['credential']->fresh()->status);
        $this->assertNull($fixture['credential']->fresh()->revoked_at);

        $this->assertSame('succeeded', $fixture['command']->fresh()->status);
        $this->assertSame(
            'queued',
            $fixture['context']->fresh()->authorization_status
        );
    }

    private function assertClaimedProvisioningCommandPreventsPendingExpiry(
        string $commandStatus
    ): void {
        $fixture = $this->createProvisioningFixture();

        $fixture['subscription']->update([
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $fixture['session']->update([
            'status' => 'pending',
            'expires_at' => null,
            'provisioning_expires_at' => now()->subMinute(),
            'ended_at' => null,
        ]);

        $commandUpdates = [
            'status' => $commandStatus,
            'attempts' => 1,
            'claim_token' => null,
            'claimed_at' => null,
            'claim_expires_at' => null,
        ];

        if ($commandStatus === 'processing') {
            $commandUpdates['claim_token'] = Str::random(64);
            $commandUpdates['claimed_at'] = now();
            $commandUpdates['claim_expires_at'] = now()->addMinute();
        }

        $fixture['command']->update($commandUpdates);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertSame('pending', $fixture['session']->fresh()->status);
        $this->assertNull($fixture['session']->fresh()->ended_at);

        $this->assertSame('pending', $fixture['credential']->fresh()->status);
        $this->assertNull($fixture['credential']->fresh()->revoked_at);

        $this->assertSame($commandStatus, $fixture['command']->fresh()->status);
        $this->assertSame(1, $fixture['command']->fresh()->attempts);

        $this->assertSame(
            'queued',
            $fixture['context']->fresh()->authorization_status
        );
    }

    public function test_expired_pending_session_is_not_cleaned_when_provisioning_command_is_processing(): void
    {
        $this->assertClaimedProvisioningCommandPreventsPendingExpiry('processing');
    }

    public function test_expired_pending_session_is_not_cleaned_when_provisioning_command_is_unknown(): void
    {
        $this->assertClaimedProvisioningCommandPreventsPendingExpiry('unknown');
    }

    public function test_expired_pending_session_is_not_cleaned_when_provisioning_command_failed_after_claim(): void
    {
        $this->assertClaimedProvisioningCommandPreventsPendingExpiry('failed');
    }

    public function test_expired_pending_session_is_not_cleaned_when_authorization_outcome_is_unknown(): void
    {
        $fixture = $this->createProvisioningFixture();

        $fixture['subscription']->update([
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
            'activated_at' => null,
        ]);

        $fixture['session']->update([
            'status' => 'pending',
            'expires_at' => null,
            'provisioning_expires_at' => now()->addMinutes(10),
            'ended_at' => null,
        ]);

        // Create the authorization command while the provisioning lease is valid.
        $authorization = $this->createAuthorizeCommand($fixture);

        // Simulate the lease expiring after the authorization outcome becomes unknown.
        $fixture['session']->update([
            'provisioning_expires_at' => now()->subMinute(),
        ]);

        $authorization->update(['status' => 'unknown']);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertSame('pending', $fixture['session']->fresh()->status);
        $this->assertNull($fixture['session']->fresh()->ended_at);
        $this->assertSame('pending', $fixture['credential']->fresh()->status);
        $this->assertNull($fixture['credential']->fresh()->revoked_at);
        $this->assertSame(
            'queued',
            $fixture['context']->fresh()->authorization_status
        );
        $this->assertSame('unknown', $authorization->fresh()->status);
    }

    public function test_expired_mikrotik_session_queues_disconnect_and_is_idempotent(): void
    {
        $fixture = $this->createRouterFixture();

        $authorization = $this->createAuthorizeCommand($fixture);
        $authorization->update(['status' => 'succeeded']);

        $fixture['session']->update([
            'status' => 'active',
            'started_at' => now()->subHour(),
            'expires_at' => now()->subMinute(),
            'ended_at' => null,
        ]);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'network_integration_id' => $fixture['integration']->id,
            'command_type' => 'disconnect_client',
            'status' => 'pending',
        ]);

        // The router has not acknowledged disconnection yet.
        $this->assertSame('active', $fixture['session']->fresh()->status);
        $this->assertNull($fixture['session']->fresh()->ended_at);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertSame(
            1,
            NetworkCommand::query()
                ->where('wifi_session_id', $fixture['session']->id)
                ->where('command_type', 'disconnect_client')
                ->count()
        );
    }

    public function test_expired_subscription_queues_disconnect_even_if_session_expiry_is_future(): void
    {
        $fixture = $this->createRouterFixture();

        $authorization = $this->createAuthorizeCommand($fixture);
        $authorization->update(['status' => 'succeeded']);

        $fixture['subscription']->update([
            'status' => 'expired',
            'expires_at' => now()->subMinute(),
        ]);

        $fixture['session']->update([
            'status' => 'active',
            'expires_at' => now()->addHour(),
            'ended_at' => null,
        ]);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertDatabaseHas('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'disconnect_client',
            'status' => 'pending',
        ]);

        $this->assertSame('active', $fixture['session']->fresh()->status);
    }

    public function test_unexpired_session_does_not_queue_disconnect(): void
    {
        $fixture = $this->createRouterFixture();

        $authorization = $this->createAuthorizeCommand($fixture);
        $authorization->update(['status' => 'succeeded']);

        $fixture['session']->update([
            'status' => 'active',
            'expires_at' => now()->addHour(),
            'ended_at' => null,
        ]);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertDatabaseMissing('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'disconnect_client',
        ]);
    }

    public function test_session_without_successful_mikrotik_authorization_is_ignored(): void
    {
        $fixture = $this->createRouterFixture();

        // Authorization remains pending, not succeeded.
        $this->createAuthorizeCommand($fixture);

        $fixture['session']->update([
            'status' => 'active',
            'expires_at' => now()->subMinute(),
            'ended_at' => null,
        ]);

        $this->artisan('wifi-sessions:expire', ['--limit' => 10])
            ->assertExitCode(0);

        $this->assertDatabaseMissing('network_commands', [
            'wifi_session_id' => $fixture['session']->id,
            'command_type' => 'disconnect_client',
        ]);

        $this->assertSame('active', $fixture['session']->fresh()->status);
    }

    public function test_authorization_payload_uses_earliest_session_or_subscription_expiry(): void
    {
        $fixture = $this->createRouterFixture();

        $fixture['subscription']->update([
            'expires_at' => now()->addMinutes(20),
        ]);

        $fixture['session']->update([
            'expires_at' => now()->addMinutes(40),
        ]);

        $command = $this->createAuthorizeCommand($fixture);

        $this->assertSame(
            $fixture['subscription']->fresh()->expires_at->timestamp,
            $command->fresh()->payload['expires_at_epoch']
        );
    }

    private function createVerificationContext(array $fixture): WifiPortalContext
    {
        return WifiPortalContext::create([
            'context_token' => (string) Str::uuid(),
            'session_hash' => hash('sha256', 'mikrotik-verification-test-session'),
            'site_id' => $fixture['site']->id,
            'provider' => 'mikrotik',
            'client_mac' => 'AA:BB:CC:DD:EE:01',
            'client_ip' => '192.168.10.100',
            'context_status' => 'captured',
            'authorization_status' => 'not_started',
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    public function test_poll_retires_expired_pending_verification_and_claims_new_context(): void
    {
        $fixture = $this->createRouterFixture();
        $service = app(NetworkCommandService::class);

        $oldContext = $this->createVerificationContext($fixture);
        $oldCommand = $service->verifyPortalClient(
            $fixture['integration'],
            $oldContext
        );

        $oldContext->update([
            'expires_at' => now()->subSecond(),
        ]);

        $newContext = $this->createVerificationContext($fixture);
        $newContext->update([
            'session_hash' => hash('sha256', 'new-mikrotik-verification-session'),
        ]);

        $newCommand = $service->verifyPortalClient(
            $fixture['integration'],
            $newContext
        );

        $this->assertNotSame($oldCommand->id, $newCommand->id);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command.command_uuid', $newCommand->command_uuid)
            ->assertJsonPath('command.command_type', 'verify_portal_client');

        $this->assertNotEmpty($poll->json('command.claim_token'));

        $oldCommand->refresh();
        $oldContext->refresh();

        $this->assertSame('failed', $oldCommand->status);
        $this->assertSame(
            'portal_context_not_eligible',
            $oldCommand->response['reason']
        );
        $this->assertNotNull($oldCommand->executed_at);
        $this->assertNull($oldCommand->claim_token);
        $this->assertNull($oldCommand->claimed_at);
        $this->assertNull($oldCommand->claim_expires_at);
        $this->assertNotNull($oldContext->last_error);
        $this->assertNull($oldContext->identity_verified_at);

        $this->assertSame('processing', $newCommand->fresh()->status);
        $this->assertNull($newContext->fresh()->last_error);
        $this->assertNull($newContext->fresh()->identity_verified_at);
    }

    public function test_expired_verification_claim_is_retried_with_a_new_claim_token(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $command = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $firstPoll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $oldClaimToken = $firstPoll->json('command.claim_token');

        $command->update([
            'claim_expires_at' => now()->subSecond(),
        ]);

        $secondPoll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command.command_uuid', $command->command_uuid)
            ->assertJsonPath('command.command_type', 'verify_portal_client');

        $newClaimToken = $secondPoll->json('command.claim_token');

        $this->assertNotSame($oldClaimToken, $newClaimToken);
        $this->assertSame('processing', $command->fresh()->status);
        $this->assertSame(2, $command->fresh()->attempts);
        $this->assertNull($context->fresh()->identity_verified_at);
        $this->assertNull($context->fresh()->last_error);

        // An ACK using the expired claim token must not verify the device.
        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $oldClaimToken,
                'outcome' => 'succeeded',
                'response' => [
                    'verified' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                ],
            ])
            ->assertStatus(403);

        $this->assertNull($context->fresh()->identity_verified_at);
    }

    public function test_verification_claim_exhaustion_marks_portal_context_failed(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $command = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $command->update([
            'status' => 'processing',
            'attempts' => 3,
            'claim_token' => str_repeat('a', 64),
            'claimed_at' => now()->subMinutes(2),
            'claim_expires_at' => now()->subSecond(),
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk()
            ->assertJsonPath('command', null);

        $this->assertSame('failed', $command->fresh()->status);
        $this->assertSame(
            'verification_attempts_exhausted',
            $command->fresh()->response['reason']
        );
        $this->assertNotNull($context->fresh()->last_error);
        $this->assertNull($context->fresh()->identity_verified_at);
    }

    public function test_unrecoverable_unknown_verification_persists_context_error(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $command = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $command->update([
            'status' => 'unknown',
            'attempts' => 1,
            'response' => [
                'outcome' => 'unknown',
                'reason' => 'router_reported_unknown',
            ],
        ]);

        $result = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context->fresh()
        );

        $this->assertSame($command->id, $result->id);
        $this->assertSame('failed', $result->fresh()->status);
        $this->assertSame(
            'verification_not_recoverable',
            $result->fresh()->response['reason']
        );
        $this->assertNotNull($context->fresh()->last_error);
        $this->assertNull($context->fresh()->identity_verified_at);
    }

    public function test_mikrotik_verification_ack_confirms_portal_identity(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $command = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $this->assertNull($command->wifi_session_id);
        $this->assertSame('verify_portal_client', $command->command_type);

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'verified' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-001',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'succeeded')
            ->assertJsonPath('identity_verified', true)
            ->assertJsonPath('context_id', $context->id);

        $context->refresh();

        $this->assertNotNull($context->identity_verified_at);
        $this->assertNull($context->router_session_id);
        $this->assertSame($fixture['device']->id, $context->device_id);
        $this->assertNull($command->fresh()->wifi_session_id);
    }

    public function test_mikrotik_verification_rejects_a_mismatched_client_mac(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $command = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'verified' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:99',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-002',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame('failed', $command->fresh()->status);
        $this->assertNull($context->fresh()->identity_verified_at);
        $this->assertNull($context->fresh()->router_session_id);
    }

    public function test_mikrotik_verification_rejects_a_mismatched_client_ip(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $command = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'verified' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.199',
                    'router_session_id' => 'hotspot-session-003',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame('failed', $command->fresh()->status);
        $this->assertNull($context->fresh()->identity_verified_at);
    }

    public function test_mikrotik_verification_ack_rejects_an_expired_portal_context(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $command = app(NetworkCommandService::class)->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $poll = $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/poll')
            ->assertOk();

        $context->update([
            'expires_at' => now()->subSecond(),
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/commands/ack', [
                'command_uuid' => $command->command_uuid,
                'claim_token' => $poll->json('command.claim_token'),
                'outcome' => 'succeeded',
                'response' => [
                    'verified' => true,
                    'client_mac' => 'AA:BB:CC:DD:EE:01',
                    'client_ip' => '192.168.10.100',
                    'router_session_id' => 'hotspot-session-004',
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertSame('failed', $command->fresh()->status);
        $this->assertNull($context->fresh()->identity_verified_at);
    }

    public function test_mikrotik_verification_command_is_reused_for_the_same_context(): void
    {
        $fixture = $this->createRouterFixture();
        $context = $this->createVerificationContext($fixture);

        $service = app(NetworkCommandService::class);

        $first = $service->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $second = $service->verifyPortalClient(
            $fixture['integration'],
            $context
        );

        $this->assertSame($first->id, $second->id);

        $this->assertSame(
            1,
            NetworkCommand::query()
                ->where('network_integration_id', $fixture['integration']->id)
                ->where('command_type', 'verify_portal_client')
                ->count()
        );

        $this->assertNull($first->wifi_session_id);
    }
}
