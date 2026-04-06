<?php

namespace Tests\Feature;

use App\Domain\Ssh\DockerContainerSnapshotData;
use App\Domain\Ssh\DockerContainerSnapshotStore;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\SshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DockerContainerSnapshotPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_container_snapshots_table_contains_the_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('container_snapshots'));

        $this->assertTrue(Schema::hasColumns('container_snapshots', [
            'server_id',
            'docker_project_id',
            'container_name',
            'container_id',
            'image',
            'state',
            'status_text',
            'ports_json',
            'collected_at',
        ]));
    }

    public function test_container_snapshots_can_be_replaced_for_a_server(): void
    {
        Carbon::setTestNow('2026-04-06 11:00:00');

        $server = $this->createServerWithSshKey();
        $store = app(DockerContainerSnapshotStore::class);

        $snapshots = $store->replace($server, [
            new DockerContainerSnapshotData(
                containerName: 'nodepilot-web-1',
                containerId: 'sha256:web',
                image: 'nginx:1.27',
                state: 'running',
                statusText: 'Up 2 hours',
                ports: ['0.0.0.0:80->80/tcp'],
            ),
            new DockerContainerSnapshotData(
                containerName: 'nodepilot-worker-1',
                containerId: 'sha256:worker',
                image: 'nodepilot/worker:latest',
                state: 'running',
                statusText: 'Up 2 hours',
            ),
        ]);

        $this->assertCount(2, $snapshots);
        $this->assertContainsOnlyInstancesOf(ContainerSnapshot::class, $snapshots);
        $this->assertSame(['0.0.0.0:80->80/tcp'], $snapshots->first()->ports_json);
        $this->assertDatabaseHas('container_snapshots', [
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
        ]);

        Carbon::setTestNow('2026-04-06 11:05:00');

        $replacement = $store->replace($server, [
            new DockerContainerSnapshotData(
                containerName: 'nodepilot-api-1',
                containerId: 'sha256:api',
                image: 'nodepilot/api:latest',
                state: 'running',
                statusText: 'Up 5 minutes',
                ports: ['127.0.0.1:8080->8080/tcp'],
            ),
        ]);

        $this->assertCount(1, $replacement);
        $this->assertDatabaseCount('container_snapshots', 1);
        $this->assertDatabaseHas('container_snapshots', [
            'server_id' => $server->id,
            'container_name' => 'nodepilot-api-1',
            'container_id' => 'sha256:api',
        ]);
        $this->assertDatabaseMissing('container_snapshots', [
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
        ]);
    }

    public function test_replacing_with_an_empty_snapshot_set_clears_stale_rows(): void
    {
        $server = $this->createServerWithSshKey();
        $store = app(DockerContainerSnapshotStore::class);

        $store->replace($server, [
            new DockerContainerSnapshotData(
                containerName: 'nodepilot-web-1',
                containerId: 'sha256:web',
                image: 'nginx:1.27',
                state: 'running',
                statusText: 'Up 2 hours',
            ),
        ]);

        $replacement = $store->replace($server, []);

        $this->assertCount(0, $replacement);
        $this->assertDatabaseCount('container_snapshots', 0);
        $this->assertCount(0, $server->fresh()->containerSnapshots);
    }

    protected function createServerWithSshKey(): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-container-persist-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Container persistence key',
            'slug' => 'container-persistence-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaContainer container@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Container Persistence Host',
            'slug' => 'container-persistence-host-'.uniqid(),
            'host' => 'containers.example.internal',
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
