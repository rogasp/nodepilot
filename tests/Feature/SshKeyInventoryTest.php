<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\SshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SshKeyInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_ssh_keys_table_contains_the_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('ssh_keys'));

        $this->assertTrue(Schema::hasColumns('ssh_keys', [
            'name',
            'slug',
            'algorithm',
            'fingerprint',
            'public_key',
            'private_key_reference',
            'storage_driver',
            'generated_by_system',
            'is_active',
            'notes',
        ]));
    }

    public function test_server_can_reference_a_stored_ssh_key(): void
    {
        $sshKey = SshKey::create([
            'name' => 'Lab key',
            'slug' => 'lab-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:lab-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAILabKey lab@example',
            'private_key_reference' => '/secure/keys/lab',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Lab Node',
            'slug' => 'lab-node',
            'host' => 'lab-node.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $server->refresh();

        $this->assertTrue($server->sshKey->is($sshKey));
        $this->assertTrue($sshKey->servers()->whereKey($server->id)->exists());
    }
}
