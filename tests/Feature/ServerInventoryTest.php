<?php

namespace Tests\Feature;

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
            'host',
            'port',
            'connection_type',
            'ssh_user',
            'auth_method',
            'ssh_key_id',
            'environment',
            'has_docker',
            'is_active',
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
            'host' => 'mail.internal.example',
            'port' => '2222',
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'prod',
            'has_docker' => 1,
            'is_active' => 1,
            'last_seen_at' => '2026-04-06 10:30:00',
            'last_status' => 'online',
            'tags' => ['mail', 'docker'],
        ]);

        $server->refresh();

        $this->assertSame(2222, $server->port);
        $this->assertTrue($server->has_docker);
        $this->assertTrue($server->is_active);
        $this->assertSame(['mail', 'docker'], $server->tags);
        $this->assertSame('2026-04-06 10:30:00', $server->last_seen_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($server->sshKey->is($sshKey));
    }
}

