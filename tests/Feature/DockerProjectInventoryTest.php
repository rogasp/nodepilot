<?php

namespace Tests\Feature;

use App\Models\ContainerSnapshot;
use App\Models\DockerProject;
use App\Models\Server;
use App\Models\SshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DockerProjectInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_docker_projects_table_contains_the_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('docker_projects'));

        $this->assertTrue(Schema::hasColumns('docker_projects', [
            'server_id',
            'name',
            'path',
            'compose_file',
            'is_managed',
            'last_deployed_at',
        ]));
    }

    public function test_docker_projects_can_be_registered_for_a_server(): void
    {
        Carbon::setTestNow('2026-04-06 15:00:00');

        $server = $this->createServerWithSshKey();

        $project = DockerProject::create([
            'server_id' => $server->id,
            'name' => 'nodepilot',
            'path' => '/srv/nodepilot',
            'compose_file' => 'compose.yaml',
            'is_managed' => true,
            'last_deployed_at' => now()->subHour(),
        ]);

        $project->refresh();

        $this->assertTrue($project->server->is($server));
        $this->assertTrue($project->is_managed);
        $this->assertSame('/srv/nodepilot', $project->path);
        $this->assertSame('compose.yaml', $project->compose_file);
        $this->assertSame('2026-04-06 14:00:00', $project->last_deployed_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($server->dockerProjects->contains($project));
    }

    public function test_container_snapshots_can_reference_a_registered_docker_project(): void
    {
        $server = $this->createServerWithSshKey();
        $project = DockerProject::create([
            'server_id' => $server->id,
            'name' => 'nodepilot',
            'path' => '/srv/nodepilot',
            'compose_file' => 'compose.yaml',
            'is_managed' => true,
        ]);

        $snapshot = ContainerSnapshot::create([
            'server_id' => $server->id,
            'docker_project_id' => $project->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        $this->assertTrue($snapshot->dockerProject->is($project));
        $this->assertTrue($project->containerSnapshots->contains($snapshot));
        $this->assertDatabaseHas('container_snapshots', [
            'id' => $snapshot->id,
            'docker_project_id' => $project->id,
        ]);
    }

    protected function createServerWithSshKey(): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-docker-projects-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Compose inventory key',
            'slug' => 'compose-inventory-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaCompose compose@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Compose Inventory Host',
            'slug' => 'compose-inventory-host-'.uniqid(),
            'host' => 'compose.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);
    }
}
