<?php

namespace Tests\Feature;

use App\Domain\Ssh\DockerContainerSnapshotData;
use App\Domain\Ssh\ProbeMeasurementService;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsService;
use App\Domain\Ssh\ReadOnlyDockerContainerSnapshotCollector;
use App\Domain\Ssh\ReadOnlyServerStatusCollector;
use App\Domain\Ssh\ServerStatusData;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\SshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProbeMeasurementServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_measures_status_container_inventory_and_logs(): void
    {
        $server = $this->createServerWithSnapshot();

        $statusCollector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $statusCollector->shouldReceive('collect')
            ->times(2)
            ->andReturnUsing(function (Server $passedServer): ServerStatusData {
                $this->createMeasuredAction($passedServer, 'server.refresh_status', ServerAction::STATUS_SUCCEEDED, 1000);

                return new ServerStatusData(
                    osName: 'Debian GNU/Linux 13 (trixie)',
                    osVersion: '13',
                    kernelVersion: '6.12.74+deb13-1+cloud-amd64',
                    uptimeSeconds: 3600,
                    cpuLoad1: 0.01,
                    cpuLoad5: 0.02,
                    cpuLoad15: 0.03,
                    memoryTotalMb: 11967,
                    memoryUsedMb: 518,
                    diskTotalKb: 51475008,
                    diskUsedKb: 500000,
                    filesystem: '/dev/vda1',
                    mountPoint: '/',
                    dockerVersion: '28.0.4',
                    dockerComposeVersion: '2.35.1',
                );
            });

        $containerCollector = \Mockery::mock(ReadOnlyDockerContainerSnapshotCollector::class);
        $containerCollector->shouldReceive('collect')
            ->times(2)
            ->andReturnUsing(function (Server $passedServer): array {
                $this->createMeasuredAction($passedServer, 'docker.refresh_container_snapshots', ServerAction::STATUS_SUCCEEDED, 3000);

                return [
                    new DockerContainerSnapshotData(
                        containerName: 'fail2ban-ui',
                        containerId: 'sha256:fail2ban',
                        image: 'swissmakers/fail2ban-ui:latest',
                        state: 'running',
                        statusText: 'Up 19 hours',
                    ),
                ];
            });

        $logService = \Mockery::mock(ReadOnlyDockerContainerLogsService::class);
        $logService->shouldReceive('view')
            ->times(2)
            ->andReturnUsing(function (Server $passedServer): string {
                $this->createMeasuredAction($passedServer, 'docker.container.view_logs', ServerAction::STATUS_SUCCEEDED, 2000);

                return "line 1\nline 2\n";
            });

        $report = (new ProbeMeasurementService($statusCollector, $containerCollector, $logService))
            ->measure($server, 2, true);

        $this->assertSame(2, $report['iterations']);
        $this->assertSame('fail2ban-ui', $report['log_target']);
        $this->assertCount(3, $report['probes']);
        $this->assertSame('audit', $report['probes'][0]['summary']['source']);
        $this->assertSame(1000.0, $report['probes'][0]['summary']['median_ms']);
        $this->assertSame(3000.0, $report['probes'][1]['summary']['median_ms']);
        $this->assertContains('Docker inventory is materially slower than the base status probe, so it should run on a slower cadence than runtime status.', $report['recommendations']);
    }

    public function test_service_skips_logs_when_no_known_container_snapshot_exists(): void
    {
        $server = $this->createServer(hasDocker: true);

        $statusCollector = \Mockery::mock(ReadOnlyServerStatusCollector::class);
        $statusCollector->shouldReceive('collect')
            ->once()
            ->andReturnUsing(function (Server $passedServer): ServerStatusData {
                $this->createMeasuredAction($passedServer, 'server.refresh_status', ServerAction::STATUS_SUCCEEDED, 250);

                return new ServerStatusData('Debian', '13', '6.12', 100, 0.1, 0.1, 0.1, 1000, 200, 1000, 100, '/dev/vda1', '/');
            });

        $containerCollector = \Mockery::mock(ReadOnlyDockerContainerSnapshotCollector::class);
        $containerCollector->shouldReceive('collect')
            ->once()
            ->andReturnUsing(function (Server $passedServer): array {
                $this->createMeasuredAction($passedServer, 'docker.refresh_container_snapshots', ServerAction::STATUS_SUCCEEDED, 600);

                return [];
            });

        $logService = \Mockery::mock(ReadOnlyDockerContainerLogsService::class);
        $logService->shouldNotReceive('view');

        $report = (new ProbeMeasurementService($statusCollector, $containerCollector, $logService))
            ->measure($server, 1, true);

        $this->assertNull($report['log_target']);
        $this->assertCount(2, $report['probes']);
    }

    protected function createMeasuredAction(Server $server, string $actionType, string $status, int $durationMs): void
    {
        $startedAt = now();

        ServerAction::create([
            'server_id' => $server->id,
            'action_type' => $actionType,
            'target_type' => 'server',
            'target_name' => $server->slug,
            'status' => $status,
            'started_at' => $startedAt,
            'finished_at' => $startedAt->copy()->addMilliseconds($durationMs),
        ]);
    }

    protected function createServerWithSnapshot(): Server
    {
        $server = $this->createServer();

        ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'fail2ban-ui',
            'container_id' => 'sha256:fail2ban',
            'image' => 'swissmakers/fail2ban-ui:latest',
            'state' => 'running',
            'status_text' => 'Up 19 hours',
            'ports_json' => [],
            'collected_at' => now(),
        ]);

        return $server;
    }

    protected function createServer(bool $hasDocker = true): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-measurement-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Measurement key',
            'slug' => 'measurement-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaMeasurement measure@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Measurement Host',
            'slug' => 'measurement-host-'.uniqid(),
            'host' => 'measurement.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => $hasDocker,
            'is_active' => true,
        ]);
    }
}
