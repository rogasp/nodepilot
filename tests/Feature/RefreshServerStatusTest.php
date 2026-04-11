<?php

namespace Tests\Feature;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\Exceptions\DockerContainerSnapshotCollectionException;
use App\Domain\Ssh\DockerContainerSnapshotStore;
use App\Domain\Ssh\ReadOnlyServerStatusCollector;
use App\Domain\Ssh\RefreshDockerContainerSnapshotsService;
use App\Domain\Ssh\RefreshServerStatusService;
use App\Domain\Ssh\ServerStatusData;
use App\Domain\Ssh\ServerStatusSnapshotStore;
use App\Domain\Ssh\TransientSshFailureDetector;
use App\Jobs\RefreshRuntimeTelemetryJob;
use App\Jobs\RefreshServerStatusJob;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

class RefreshServerStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_service_stores_a_snapshot_and_updates_observed_server_fields(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $server = $this->createServerWithSshKey('service-status-host');
        $user = User::factory()->admin()->create();
        $collector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($user))
            ->andReturn($this->sampleStatusData());
        $dockerSnapshots = \Mockery::mock(RefreshDockerContainerSnapshotsService::class);
        $dockerSnapshots->shouldReceive('refresh')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($user));

        $service = new RefreshServerStatusService(
            $collector,
            app(ServerStatusSnapshotStore::class),
            $dockerSnapshots,
            app(DockerContainerSnapshotStore::class),
        );

        $snapshot = $service->refresh($server, $user);

        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $snapshot->os_name);

        $server->refresh();

        $this->assertSame('online', $server->last_status);
        $this->assertTrue($server->has_docker);
        $this->assertSame('2026-04-06 12:00:00', $server->last_seen_at?->toDateTimeString());
        $this->assertDatabaseHas('server_statuses', [
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'kernel_version' => '6.1.0-21-amd64',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
        ]);
    }

    public function test_service_marks_servers_without_docker_as_not_docker_enabled(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $server = $this->createServerWithSshKey('no-docker-status-host');
        $server->forceFill(['has_docker' => true])->save();
        ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'stale-container',
            'container_id' => 'sha256:stale',
            'image' => 'alpine:3.20',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => [],
            'collected_at' => now(),
        ]);
        $collector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->andReturn($this->sampleStatusData(dockerVersion: null, dockerComposeVersion: null));
        $dockerSnapshots = \Mockery::mock(RefreshDockerContainerSnapshotsService::class);
        $dockerSnapshots->shouldNotReceive('refresh');

        $service = new RefreshServerStatusService(
            $collector,
            app(ServerStatusSnapshotStore::class),
            $dockerSnapshots,
            app(DockerContainerSnapshotStore::class),
        );

        $service->refresh($server);

        $server->refresh();

        $this->assertFalse($server->has_docker);
        $this->assertSame(0, $server->containerSnapshots()->count());
        $this->assertDatabaseHas('server_statuses', [
            'server_id' => $server->id,
            'docker_version' => null,
            'docker_compose_version' => null,
        ]);
    }

    public function test_service_promotes_awaiting_ssh_servers_to_managed_after_a_successful_refresh(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $server = $this->createServerWithSshKey('awaiting-ssh-status-host');
        $server->forceFill([
            'provisioning_state' => 'awaiting_ssh',
            'managed_at' => null,
        ])->save();

        $collector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->andReturn($this->sampleStatusData());

        $dockerSnapshots = \Mockery::mock(RefreshDockerContainerSnapshotsService::class);
        $dockerSnapshots->shouldReceive('refresh')->once();

        $service = new RefreshServerStatusService(
            $collector,
            app(ServerStatusSnapshotStore::class),
            $dockerSnapshots,
            app(DockerContainerSnapshotStore::class),
        );

        $service->refresh($server);

        $server->refresh();

        $this->assertSame('managed', $server->provisioning_state);
        $this->assertSame('2026-04-06 12:00:00', $server->managed_at?->toDateTimeString());
    }

    public function test_service_marks_connection_failures_on_the_server_record(): void
    {
        $server = $this->createServerWithSshKey('failed-status-host');
        $user = User::factory()->admin()->create();
        $collector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->andThrow(new ServerStatusCollectionException('Host unreachable'));
        $dockerSnapshots = \Mockery::mock(RefreshDockerContainerSnapshotsService::class);
        $dockerSnapshots->shouldNotReceive('refresh');

        $service = new RefreshServerStatusService(
            $collector,
            app(ServerStatusSnapshotStore::class),
            $dockerSnapshots,
            app(DockerContainerSnapshotStore::class),
        );

        $this->expectException(ServerStatusCollectionException::class);
        $this->expectExceptionMessage('Host unreachable');

        try {
            $service->refresh($server, $user);
        } finally {
            $server->refresh();

            $this->assertSame('connection_failed', $server->last_status);
            $this->assertNull($server->last_seen_at);
            $this->assertDatabaseCount('server_statuses', 0);
        }
    }

    public function test_service_tolerates_transient_docker_snapshot_ssh_failures_after_a_successful_status_refresh(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $server = $this->createServerWithSshKey('transient-docker-snapshot-host');
        $server->forceFill(['has_docker' => true])->save();

        ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'existing-container',
            'container_id' => 'sha256:existing',
            'image' => 'nginx:latest',
            'state' => 'running',
            'status_text' => 'Up 10 minutes',
            'ports_json' => [],
            'collected_at' => now()->subMinute(),
        ]);

        $collector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->andReturn($this->sampleStatusData());

        $dockerSnapshots = \Mockery::mock(RefreshDockerContainerSnapshotsService::class);
        $dockerSnapshots->shouldReceive('refresh')
            ->once()
            ->andThrow(new DockerContainerSnapshotCollectionException('Connection closed by 184.174.38.217 port 22'));

        $service = new RefreshServerStatusService(
            $collector,
            app(ServerStatusSnapshotStore::class),
            $dockerSnapshots,
            app(DockerContainerSnapshotStore::class),
        );

        $snapshot = $service->refresh($server);

        $server->refresh();

        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $snapshot->os_name);
        $this->assertSame('online', $server->last_status);
        $this->assertTrue($server->has_docker);
        $this->assertSame('2026-04-06 12:00:00', $server->last_seen_at?->toDateTimeString());
        $this->assertSame(1, $server->containerSnapshots()->count());
        $this->assertDatabaseHas('container_snapshots', [
            'server_id' => $server->id,
            'container_name' => 'existing-container',
        ]);
        $this->assertDatabaseHas('server_statuses', [
            'server_id' => $server->id,
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
        ]);
    }

    public function test_service_still_throws_non_transient_docker_snapshot_failures(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $server = $this->createServerWithSshKey('permanent-docker-snapshot-host');

        $collector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $collector->shouldReceive('collect')
            ->once()
            ->andReturn($this->sampleStatusData());

        $dockerSnapshots = \Mockery::mock(RefreshDockerContainerSnapshotsService::class);
        $dockerSnapshots->shouldReceive('refresh')
            ->once()
            ->andThrow(new DockerContainerSnapshotCollectionException('The Docker container inventory probe returned invalid JSON.'));

        $service = new RefreshServerStatusService(
            $collector,
            app(ServerStatusSnapshotStore::class),
            $dockerSnapshots,
            app(DockerContainerSnapshotStore::class),
        );

        $this->expectException(DockerContainerSnapshotCollectionException::class);
        $this->expectExceptionMessage('The Docker container inventory probe returned invalid JSON.');

        try {
            $service->refresh($server);
        } finally {
            $server->refresh();

            $this->assertSame('online', $server->last_status);
            $this->assertTrue($server->has_docker);
            $this->assertDatabaseCount('server_statuses', 1);
        }
    }

    public function test_refresh_job_delegates_to_the_refresh_service(): void
    {
        $server = $this->createServerWithSshKey('job-status-host');
        $user = User::factory()->admin()->create();
        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($user));

        $job = new RefreshServerStatusJob($server, $user);

        $job->handle($service);
    }

    public function test_refresh_job_is_unique_per_server(): void
    {
        $server = $this->createServerWithSshKey('unique-status-host');
        $job = new RefreshServerStatusJob($server);

        $this->assertSame(sprintf('server-status-refresh:%d', $server->id), $job->uniqueId());
        $this->assertSame(600, $job->uniqueFor);
        $this->assertSame(3, $job->tries);
        $this->assertTrue($job->deleteWhenMissingModels);
    }

    public function test_status_refresh_job_skips_inactive_servers(): void
    {
        $server = $this->createServerWithSshKey('inactive-status-host');
        $server->forceFill(['is_active' => false])->save();

        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldNotReceive('refresh');

        $job = new RefreshServerStatusJob($server);

        $job->handle($service);
    }

    public function test_status_refresh_job_skips_servers_marked_as_deleted_at_the_provider(): void
    {
        $server = $this->createServerWithSshKey('deleted-provider-status-host');
        $server->forceFill([
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'provisioning_state' => 'deleted',
            'is_active' => true,
        ])->save();

        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldNotReceive('refresh');

        $job = new RefreshServerStatusJob($server);

        $job->handle($service);
    }

    public function test_status_and_runtime_refresh_jobs_share_a_server_scoped_overlap_lock(): void
    {
        $server = $this->createServerWithSshKey('shared-refresh-lock-host');
        $statusJob = new RefreshServerStatusJob($server);
        $runtimeJob = new RefreshRuntimeTelemetryJob($server);

        $statusMiddleware = $statusJob->middleware();
        $runtimeMiddleware = $runtimeJob->middleware();

        $this->assertCount(1, $statusMiddleware);
        $this->assertCount(1, $runtimeMiddleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $statusMiddleware[0]);
        $this->assertInstanceOf(WithoutOverlapping::class, $runtimeMiddleware[0]);
        $this->assertTrue($statusMiddleware[0]->shareKey);
        $this->assertTrue($runtimeMiddleware[0]->shareKey);
        $this->assertSame(15, $statusMiddleware[0]->releaseAfter);
        $this->assertSame(15, $runtimeMiddleware[0]->releaseAfter);
        $this->assertSame(120, $statusMiddleware[0]->expiresAfter);
        $this->assertSame(120, $runtimeMiddleware[0]->expiresAfter);
        $this->assertSame(
            $statusMiddleware[0]->getLockKey($statusJob),
            $runtimeMiddleware[0]->getLockKey($runtimeJob),
        );
    }

    public function test_status_refresh_job_releases_transient_ssh_failures_with_bounded_backoff(): void
    {
        $server = $this->createServerWithSshKey('transient-status-host');
        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('kex_exchange_identification: read: Connection reset by peer'));

        $job = (new RefreshServerStatusJob($server))->withFakeQueueInteractions();

        $job->handle($service);

        $job->assertReleased(30);
        $job->assertNotFailed();
    }

    public function test_status_refresh_job_uses_the_second_backoff_delay_on_the_second_attempt(): void
    {
        $server = $this->createServerWithSshKey('second-attempt-status-host');
        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('Connection timed out during banner exchange'));

        $queueJob = new FakeJob();
        $queueJob->attempts = 2;

        $job = (new RefreshServerStatusJob($server))->setJob($queueJob);

        $job->handle($service);

        $job->assertReleased(120);
        $job->assertNotFailed();
    }

    public function test_status_refresh_job_fails_after_exhausting_transient_retry_budget(): void
    {
        $server = $this->createServerWithSshKey('exhausted-status-host');
        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('client_loop: send disconnect: Broken pipe'));

        $queueJob = new FakeJob();
        $queueJob->attempts = 3;

        $job = (new RefreshServerStatusJob($server))->setJob($queueJob);

        $job->handle($service);

        $job->assertNotReleased();
        $job->assertFailedWith(new ServerStatusCollectionException('client_loop: send disconnect: Broken pipe'));

        $server->refresh();

        $this->assertSame('active', $server->status_refresh_state);
        $this->assertSame(1, $server->status_refresh_failures);
        $this->assertNull($server->status_refresh_paused_until);
        $this->assertSame('client_loop: send disconnect: Broken pipe', $server->status_refresh_last_error);
    }

    public function test_status_refresh_job_fails_non_transient_errors_without_retry(): void
    {
        $server = $this->createServerWithSshKey('permanent-status-host');
        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new RuntimeException('The assigned SSH private key file does not exist.'));

        $job = (new RefreshServerStatusJob($server))->withFakeQueueInteractions();

        $job->handle($service);

        $job->assertNotReleased();
        $job->assertFailedWith(new RuntimeException('The assigned SSH private key file does not exist.'));
    }

    public function test_status_refresh_job_pauses_after_the_second_terminal_failure(): void
    {
        Carbon::setTestNow('2026-04-11 14:00:00');

        $server = $this->createServerWithSshKey('paused-lifecycle-status-host');
        $server->forceFill([
            'status_refresh_state' => 'active',
            'status_refresh_failures' => 1,
        ])->save();

        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('Connection timed out during banner exchange'));

        $queueJob = new FakeJob();
        $queueJob->attempts = 3;

        $job = (new RefreshServerStatusJob($server))->setJob($queueJob);

        $job->handle($service);

        $server->refresh();

        $this->assertSame('paused', $server->status_refresh_state);
        $this->assertSame(2, $server->status_refresh_failures);
        $this->assertSame('2026-04-11 14:30:00', $server->status_refresh_paused_until?->toDateTimeString());
        $this->assertSame('Connection timed out during banner exchange', $server->status_refresh_last_error);
    }

    public function test_status_refresh_job_stops_after_the_fourth_terminal_failure(): void
    {
        $server = $this->createServerWithSshKey('stopped-lifecycle-status-host');
        $server->forceFill([
            'status_refresh_state' => 'active',
            'status_refresh_failures' => 3,
        ])->save();

        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andThrow(new ServerStatusCollectionException('Connection reset by peer'));

        $queueJob = new FakeJob();
        $queueJob->attempts = 3;

        $job = (new RefreshServerStatusJob($server))->setJob($queueJob);

        $job->handle($service);

        $server->refresh();

        $this->assertSame('stopped', $server->status_refresh_state);
        $this->assertSame(4, $server->status_refresh_failures);
        $this->assertNull($server->status_refresh_paused_until);
        $this->assertSame('Connection reset by peer', $server->status_refresh_last_error);
    }

    public function test_status_refresh_job_clears_retry_state_after_a_queued_success(): void
    {
        $server = $this->createServerWithSshKey('successful-lifecycle-status-host');
        $server->forceFill([
            'status_refresh_state' => 'paused',
            'status_refresh_failures' => 2,
            'status_refresh_paused_until' => now()->subMinute(),
            'status_refresh_last_error' => 'Connection timed out during banner exchange',
        ])->save();

        $service = \Mockery::mock(RefreshServerStatusService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->andReturn(ServerStatus::make(['server_id' => $server->id]));

        $queueJob = new FakeJob();
        $queueJob->attempts = 1;

        $job = (new RefreshServerStatusJob($server))->setJob($queueJob);

        $job->handle($service);

        $server->refresh();

        $this->assertSame('active', $server->status_refresh_state);
        $this->assertSame(0, $server->status_refresh_failures);
        $this->assertNull($server->status_refresh_paused_until);
        $this->assertNull($server->status_refresh_last_failure_at);
        $this->assertNull($server->status_refresh_last_error);
    }

    public function test_transient_ssh_failure_detector_only_matches_known_transport_failures(): void
    {
        $this->assertTrue(TransientSshFailureDetector::isTransient('kex_exchange_identification: read: Connection reset by peer'));
        $this->assertTrue(TransientSshFailureDetector::isTransient('Connection timed out during banner exchange'));
        $this->assertFalse(TransientSshFailureDetector::isTransient('The assigned SSH private key file does not exist.'));
        $this->assertFalse(TransientSshFailureDetector::isTransient('The server status probe returned an invalid disk payload.'));
    }

    protected function createServerWithSshKey(string $slug): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-refresh-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Refresh key '.$slug,
            'slug' => $slug.'-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.$slug,
            'public_key' => 'ssh-ed25519 AAAAC3NzaRefresh refresh@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Refresh Host '.$slug,
            'slug' => $slug,
            'host' => $slug.'.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => false,
            'is_active' => true,
        ]);
    }

    protected function sampleStatusData(?string $dockerVersion = '28.0.4', ?string $dockerComposeVersion = '2.35.1'): ServerStatusData
    {
        return new ServerStatusData(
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
            dockerVersion: $dockerVersion,
            dockerComposeVersion: $dockerComposeVersion,
        );
    }
}
