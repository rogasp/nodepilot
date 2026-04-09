<?php

namespace Tests\Feature;

use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\SshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ServerInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_servers_table_contains_the_expected_core_inventory_columns(): void
    {
        $this->assertTrue(Schema::hasTable('servers'));

        $this->assertTrue(Schema::hasColumns('servers', [
            'name',
            'slug',
            'description',
            'provisioning_source',
            'provider_server_id',
            'provisioning_state',
            'provider_metadata_json',
            'host',
            'port',
            'connection_type',
            'ssh_user',
            'auth_method',
            'ssh_key_id',
            'environment',
            'has_docker',
            'is_active',
            'provisioned_at',
            'managed_at',
            'last_seen_at',
            'last_status',
            'tags',
        ]));
    }

    public function test_the_server_model_casts_inventory_metadata(): void
    {
        $sshKey = SshKey::create([
            'name' => 'Default key',
            'slug' => 'default-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:default-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBDefault default@example',
            'private_key_reference' => '/secure/keys/default',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Mail Gateway',
            'slug' => 'mail-gateway',
            'description' => 'Primary inbound mail relay',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '1234567',
            'provisioning_state' => 'awaiting_ssh',
            'provider_metadata_json' => ['region' => 'fsn1', 'server_type' => 'cx22'],
            'host' => 'mail.internal.example',
            'port' => '2222',
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'prod',
            'has_docker' => 1,
            'is_active' => 1,
            'provisioned_at' => '2026-04-06 10:00:00',
            'managed_at' => '2026-04-06 10:20:00',
            'last_seen_at' => '2026-04-06 10:30:00',
            'last_status' => 'online',
            'tags' => ['mail', 'docker'],
        ]);

        $server->refresh();

        $this->assertSame(2222, $server->port);
        $this->assertTrue($server->has_docker);
        $this->assertTrue($server->is_active);
        $this->assertSame('hetzner_cloud', $server->provisioning_source);
        $this->assertSame('1234567', $server->provider_server_id);
        $this->assertSame('awaiting_ssh', $server->provisioning_state);
        $this->assertSame(['region' => 'fsn1', 'server_type' => 'cx22'], $server->provider_metadata_json);
        $this->assertSame('2026-04-06 10:00:00', $server->provisioned_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-06 10:20:00', $server->managed_at?->format('Y-m-d H:i:s'));
        $this->assertSame(['mail', 'docker'], $server->tags);
        $this->assertSame('2026-04-06 10:30:00', $server->last_seen_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($server->sshKey->is($sshKey));
    }

    public function test_server_resource_provisioning_source_options_include_provider_candidates(): void
    {
        $this->assertSame([
            'manual' => 'Manual inventory',
            'hetzner_cloud' => 'Hetzner Cloud',
            'upcloud' => 'UpCloud',
            'linode' => 'Linode',
            'contabo' => 'Contabo',
        ], ServerResource::provisioningSourceOptions());
    }
}

