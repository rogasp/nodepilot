<?php

namespace Tests\Feature;

use App\Domain\Ssh\ServerStatusData;
use App\Domain\Ssh\ServerStatusSnapshotStore;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\SshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ServerStatusSnapshotPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_server_statuses_table_contains_the_expected_snapshot_columns(): void
    {
        $this->assertTrue(Schema::hasTable('server_statuses'));

        $this->assertTrue(Schema::hasColumns('server_statuses', [
            'server_id',
            'os_name',
            'os_version',
            'kernel_version',
            'uptime_seconds',
            'cpu_load_1',
            'cpu_load_5',
            'cpu_load_15',
            'memory_total_mb',
            'memory_used_mb',
            'disk_total_kb',
            'disk_used_kb',
            'filesystem',
            'mount_point',
            'docker_version',
            'docker_compose_version',
            'collected_at',
        ]));
    }

    public function test_status_snapshots_can_be_persisted_for_a_server(): void
    {
        Carbon::setTestNow('2026-04-06 11:00:00');

        $server = $this->createServerWithSshKey();
        $store = app(ServerStatusSnapshotStore::class);

        $snapshot = $store->store($server, new ServerStatusData(
            osName: 'Debian GNU/Linux 12 (bookworm)',
            osVersion: '12',
            kernelVersion: '6.1.0-21-amd64',
            uptimeSeconds: 7123,
            cpuLoad1: 0.15,
            cpuLoad5: 0.22,
            cpuLoad15: 0.31,
            memoryTotalMb: 15926,
            memoryUsedMb: 2483,
            diskTotalKb: 51475008,
            diskUsedKb: 12538880,
            filesystem: '/dev/vda1',
            mountPoint: '/',
        ));

        $this->assertInstanceOf(ServerStatus::class, $snapshot);
        $this->assertTrue($snapshot->server->is($server));
        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $snapshot->os_name);
        $this->assertSame('12', $snapshot->os_version);
        $this->assertSame(7123, $snapshot->uptime_seconds);
        $this->assertSame(15926, $snapshot->memory_total_mb);
        $this->assertTrue($server->statuses()->whereKey($snapshot->id)->exists());

        $this->assertDatabaseHas('server_statuses', [
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'kernel_version' => '6.1.0-21-amd64',
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
        ]);
    }

    public function test_server_exposes_the_latest_status_snapshot_relationship(): void
    {
        Carbon::setTestNow('2026-04-06 11:00:00');

        $server = $this->createServerWithSshKey();
        $store = app(ServerStatusSnapshotStore::class);

        $older = $store->store($server, new ServerStatusData(
            osName: 'Debian GNU/Linux 12 (bookworm)',
            osVersion: '12',
            kernelVersion: '6.1.0-20-amd64',
            uptimeSeconds: 3600,
            cpuLoad1: 0.10,
            cpuLoad5: 0.12,
            cpuLoad15: 0.18,
            memoryTotalMb: 15926,
            memoryUsedMb: 2000,
            diskTotalKb: 51475008,
            diskUsedKb: 12000000,
            filesystem: '/dev/vda1',
            mountPoint: '/',
        ));

        Carbon::setTestNow('2026-04-06 11:05:00');

        $latest = $store->store($server, new ServerStatusData(
            osName: 'Debian GNU/Linux 12 (bookworm)',
            osVersion: '12',
            kernelVersion: '6.1.0-21-amd64',
            uptimeSeconds: 7200,
            cpuLoad1: 0.25,
            cpuLoad5: 0.30,
            cpuLoad15: 0.40,
            memoryTotalMb: 15926,
            memoryUsedMb: 2600,
            diskTotalKb: 51475008,
            diskUsedKb: 12600000,
            filesystem: '/dev/vda1',
            mountPoint: '/',
        ));

        $server->refresh();

        $this->assertTrue($server->latestStatusSnapshot->is($latest));
        $this->assertFalse($server->latestStatusSnapshot->is($older));
        $this->assertSame('6.1.0-21-amd64', $server->latestStatusSnapshot->kernel_version);
    }

    protected function createServerWithSshKey(): Server
    {
        $privateKeyPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('nodepilot-persist-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Persistence key',
            'slug' => 'persistence-key-' . uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:' . uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaPersistence persistence@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Persistence Host',
            'slug' => 'persistence-host-' . uniqid(),
            'host' => 'persist.example.internal',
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