<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\NetworkCredential;
use App\Models\NetworkIntegration;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MikrotikHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefg';

    private function createRouter(): array
    {
        $user = User::factory()->create();

        $organization = Organization::create([
            'owner_user_id' => $user->id,
            'name' => 'MikroTik Test Organization',
            'slug' => 'mikrotik-test-organization',
            'code' => 'MIK-ORG-001',
            'timezone' => 'Africa/Dar_es_Salaam',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'created_by' => $user->id,
            'name' => 'MikroTik Test Site',
            'code' => 'MIK-SITE-001',
            'slug' => 'mikrotik-test-site',
            'status' => 'active',
        ]);

        $device = Device::create([
            'site_id' => $site->id,
            'name' => 'Test MikroTik Router',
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

        $credential = NetworkCredential::create([
            'site_id' => $site->id,
            'device_id' => $device->id,
            'provider' => 'mikrotik',
            'credential_type' => 'router_api_token',
            'username' => $device->name,
            'secret' => $tokenHash,
            'token_hash' => $tokenHash,
            'status' => 'active',
        ]);

        return compact(
            'user',
            'organization',
            'site',
            'device',
            'integration',
            'credential',
            'token'
        );
    }

    public function test_valid_router_token_activates_integration_and_updates_heartbeat(): void
    {
        $fixture = $this->createRouter();

        $response = $this
            ->withToken($fixture['token'])
            ->postJson('/api/mikrotik/heartbeat', [
                'firmware_version' => '7.20',
                'router_model' => 'hEX S',
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('router.status', 'online')
            ->assertJsonPath('integration.status', 'active');

        $this->assertDatabaseHas('devices', [
            'id' => $fixture['device']->id,
            'status' => 'online',
            'firmware_version' => '7.20',
            'model' => 'hEX S',
        ]);

        $this->assertDatabaseHas('network_integrations', [
            'id' => $fixture['integration']->id,
            'status' => 'active',
        ]);

        $this->assertNotNull(
            $fixture['device']->fresh()->last_seen_at
        );

        $this->assertNotNull(
            $fixture['integration']->fresh()->last_connected_at
        );
    }

    public function test_invalid_router_token_is_rejected(): void
    {
        $fixture = $this->createRouter();

        $this->withToken('invalid-token')
            ->postJson('/api/mikrotik/heartbeat')
            ->assertUnauthorized();

        $this->assertSame(
            'offline',
            $fixture['device']->fresh()->status
        );

        $this->assertSame(
            'pending',
            $fixture['integration']->fresh()->status
        );
    }

    public function test_missing_router_token_is_rejected(): void
    {
        $this->createRouter();

        $this->postJson('/api/mikrotik/heartbeat')
            ->assertUnauthorized();
    }

    public function test_inactive_credential_is_rejected(): void
    {
        $fixture = $this->createRouter();

        $fixture['credential']->update([
            'status' => 'inactive',
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/heartbeat')
            ->assertUnauthorized();

        $this->assertSame(
            'offline',
            $fixture['device']->fresh()->status
        );
    }

    public function test_disabled_router_device_is_rejected(): void
    {
        $fixture = $this->createRouter();

        $fixture['device']->update([
            'status' => 'disabled',
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/heartbeat')
            ->assertForbidden();
    }

    public function test_router_without_matching_integration_is_rejected(): void
    {
        $fixture = $this->createRouter();

        $fixture['integration']->update([
            'status' => 'inactive',
        ]);

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/heartbeat')
            ->assertForbidden();

        $this->assertSame(
            'offline',
            $fixture['device']->fresh()->status
        );
    }

    public function test_invalid_heartbeat_payload_is_rejected(): void
    {
        $fixture = $this->createRouter();

        $this->withToken($fixture['token'])
            ->postJson('/api/mikrotik/heartbeat', [
                'firmware_version' => str_repeat('x', 101),
            ])
            ->assertUnprocessable();

        $this->assertSame(
            'offline',
            $fixture['device']->fresh()->status
        );
    }
}