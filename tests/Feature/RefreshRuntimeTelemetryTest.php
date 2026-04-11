<?php

namespace Tests\Feature;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\ReadOnlyRuntimeTelemetryCollector;
use App\Domain\Ssh\RefreshRuntimeTelemetryService;
use App\Domain\Ssh\RefreshServerStatusService;
use App\Domain\Ssh\RuntimeTelemetryData;
use App\Domain\Ssh\RuntimeTelemetrySnapshotStore;
use App\Jobs\RefreshRuntimeTelemetryJob;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RefreshRuntimeTelemetryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_service_stores_a_merged_runtime_snapshot_and_updates_observed_server_fields(): void
    {
        Carbon::setTestNow('2026-04-06 12:05:00');

        $server = $this->createServerWithSshKey('runtime-merge-host');
        $user = User::factory()->admin()->create();

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7000,
            'cpu_load_1' => 0.10,
            'cpu_load_5' => 0.20,
            'cpu_load_15' => 0.30,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2000,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 12000000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now()->subMinutes(5),
        ]);

        $collector = \Mockery::mock(ReadOnlyRuntimeTelemetryCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($user))
            ->andReturn(new RuntimeTelemetryData(
                uptimeSeconds: 7300,
                cpuLoad1: 0.55,
                cpuLoad5: 0.44,
                cpuLoad15: 0.39,
                memoryTotalMb: 16000,
                memoryUsedMb: 3100,
                diskTotalKb: 50000000,
                diskUsedKb: 13000000,
                filesystem: '/dev/vda1',
                mountPoint: '/',
            ));

        $fullRefresh = \Mockery::mock(RefreshServerStatusService::class);
        $fullRefresh->shouldNotReceive('refresh');

        $service = new RefreshRuntimeTelemetryService(
            $collector,
            app(RuntimeTelemetrySnapshotStore::class),
            $fullRefresh,
        );

        $snapshot = $service->refresh($server, $user);

        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $snapshot->os_name);
        $this->assertSame(0.55, $snapshot->cpu_load_1);
        $this->assertSame(3100, $snapshot->memory_used_mb);
        $this->assertSame('28.0.4', $snapshot->docker_version);

        $server->refresh();

        $this->assertSame('online', $server->last_status);
        $this->assertSame('2026-04-06 12:05:00', $server->last_seen_at?->toDateTimeString());
        $this->assertDatabaseCount('server_statuses', 2);
    }

    public function test_service_falls_back_to_full_refresh_when_no_baseline_snapshot_exists(): void
    {
        $server = $this->createServerWithSshKey('runtime-fallback-host');
        $expectedSnapshot = ServerStatus::make([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7300,
            'cpu_load_1' => 0.55,
            'cpu_load_5' => 0.44,
            'cpu_load_15' => 0.39,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 3100,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 13000000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now(),
        ]);

        $collector = \Mockery::mock(ReadOnlyRuntimeTelemetryCollector::class);
        $collector->shouldNotReceive('collect');

        $fullRefresh = \Mockery::mock(RefreshServerStatusService::class);
        $fullRefresh->shouldReceive('refresh')
            ->once()
            ->withArgs(fn (Server $passedServer, $passedUser): bool => $passedServer->is($server) && $passedUser === null)
            ->andReturn($expectedSnapshot);

        $service = new RefreshRuntimeTelemetryService(
            $collector,
            app(RuntimeTelemetrySnapshotStore::class),
            $fullRefresh,
        );

        $snapshot = $service->refresh($server);

        $this->assertSame($expectedSnapshot, $snapshot);
    }

    public function test_service_marks_connection_failures_on_the_server_record(): void
    {
        $server = $this->createServerWithSshKey('runtime-failure-host');

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7000,
            'cpu_load_1' => 0.10,
            'cpu_load_5' => 0.20,
            'cpu_load_15' => 0.30,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2000,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 12000000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now()->subMinute(),
        ]);

        $collector = \Mockery::mock(ReadOnlyRuntimeTelemetryCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->andThrow(new ServerStatusCollectionException('Host unreachable'));

        $fullRefresh = \Mockery::mock(RefreshServerStatusService::class);
        $fullRefresh->shouldNotReceive('refresh');

        $service = new RefreshRuntimeTelemetryService(
            $collector,
            app(RuntimeTelemetrySnapshotStore::class),
            $fullRefresh,
        );

        $this->expectException(ServerStatusCollectionException::class);
        $this->expectExceptionMessage('Host unreachable');

        try {
            $service->refresh($server);
        } finally {
            $server->refresh();

            $this->assertSame('connection_failed', $server->last_status);
            $this->assertDatabaseCount('server_statuses', 1);
        }
    }

    public function test_refresh_job_delegates_to_the_runtime_telemetry_service(): void
    {
        $server = $this->createServerWithSshKey('runtime-job-host');
        $user = User::factory()->admin()->create();
        $service = \Mockery::mock(RefreshRuntimeTelemetryService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($user));

        $job = new RefreshRuntimeTelemetryJob($server, $user);

        $job->handle($service);
    }

    public function test_refresh_job_is_unique_per_server(): void
    {
        $server = $this->createServerWithSshKey('runtime-unique-host');
        $job = new RefreshRuntimeTelemetryJob($server);

        $this->assertSame(sprintf('server-runtime-telemetry-refresh:%d', $server->id), $job->uniqueId());
        $this->assertSame(120, $job->uniqueFor);
        $this->assertSame(3, $job->tries);
        $this->assertTrue($job->deleteWhenMissingModels);
    }

    public function test_runtime_refresh_job_skips_inactive_servers(): void
    {
        $server = $this->createServerWithSshKey('runtime-inactive-host');
        $server->forceFill(['is_active' => false])->save();

        $service = \Mockery::mock(RefreshRuntimeTelemetryService::class);
        $service->shouldNotReceive('refresh');

        $job = new RefreshRuntimeTelemetryJob($server);

        $job->handle($service);
    }

    public function test_runtime_refresh_job_releases_transient_ssh_failures_with_bounded_backoff(): void
    {
        $server = $this->createServerWithSshKey('runtime-transient-host');
        $service = \Mockery::mock(RefreshRuntimeTelemetryService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('Connection reset by peer'));

        $job = (new RefreshRuntimeTelemetryJob($server))->withFakeQueueInteractions();

        $job->handle($service);

        $job->assertReleased(30);
        $job->assertNotFailed();
    }

    public function test_runtime_refresh_job_fails_non_transient_errors_without_retry(): void
    {
        $server = $this->createServerWithSshKey('runtime-permanent-host');
        $service = \Mockery::mock(RefreshRuntimeTelemetryService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('The runtime telemetry probe returned an invalid disk payload.'));

        $queueJob = new FakeJob();

        $job = (new RefreshRuntimeTelemetryJob($server))->setJob($queueJob);

        $job->handle($service);

        $job->assertNotReleased();
        $job->assertFailedWith(new ServerStatusCollectionException('The runtime telemetry probe returned an invalid disk payload.'));

        $server->refresh();

        $this->assertSame('active', $server->runtime_refresh_state);
        $this->assertSame(1, $server->runtime_refresh_failures);
        $this->assertSame('The runtime telemetry probe returned an invalid disk payload.', $server->runtime_refresh_last_error);
    }

    public function test_runtime_refresh_job_pauses_after_the_second_terminal_failure(): void
    {
        Carbon::setTestNow('2026-04-11 15:00:00');

        $server = $this->createServerWithSshKey('runtime-paused-lifecycle-host');
        $server->forceFill([
            'runtime_refresh_state' => 'active',
            'runtime_refresh_failures' => 1,
        ])->save();

        $service = \Mockery::mock(RefreshRuntimeTelemetryService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('Connection reset by peer'));

        $queueJob = new FakeJob();
        $queueJob->attempts = 3;

        $job = (new RefreshRuntimeTelemetryJob($server))->setJob($queueJob);

        $job->handle($service);

        $server->refresh();

        $this->assertSame('paused', $server->runtime_refresh_state);
        $this->assertSame(2, $server->runtime_refresh_failures);
        $this->assertSame('2026-04-11 15:30:00', $server->runtime_refresh_paused_until?->toDateTimeString());
        $this->assertSame('Connection reset by peer', $server->runtime_refresh_last_error);
    }

    protected function createServerWithSshKey(string $slug): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-runtime-refresh-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Runtime refresh key '.$slug,
            'slug' => $slug.'-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.$slug,
            'public_key' => 'ssh-ed25519 AAAAC3NzaRuntimeRefresh runtime-refresh@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Runtime Refresh Host '.$slug,
            'slug' => $slug,
            'host' => $slug.'.example.internal',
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