<?php

namespace Tests\Feature;

use App\Domain\Actions\AuditLogService;
use App\Domain\Ssh\Exceptions\DockerContainerLogException;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsCommand;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsService;
use App\Domain\Ssh\SshCommand;
use App\Domain\Ssh\SshCommandRunner;
use App\Domain\Ssh\SshExecutionResult;
use App\Domain\Ssh\SshExecutionService;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DockerContainerLogViewingTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_uses_bounded_tail_and_output_limits(): void
    {
        $server = $this->createServerWithSnapshot();
        $snapshot = $server->containerSnapshots()->sole();
        $command = new ReadOnlyDockerContainerLogsCommand($server, $snapshot);

        $this->assertSame('docker.container.view_logs', $command->actionType());
        $this->assertSame(ReadOnlyDockerContainerLogsCommand::TAIL_LINES, $command->parameters()['tail_lines']);
        $this->assertSame(ReadOnlyDockerContainerLogsCommand::MAX_OUTPUT_BYTES, $command->parameters()['max_output_bytes']);
        $this->assertSame('sh', $command->command()[0]);
        $this->assertStringContainsString('docker logs --tail "$2" --timestamps "$1"', $command->command()[2]);
        $this->assertStringContainsString('head -c "$3"', $command->command()[2]);
    }

    public function test_service_returns_logs_and_records_a_successful_audit_entry(): void
    {
        $server = $this->createServerWithSnapshot();
        $snapshot = $server->containerSnapshots()->sole();
        $user = User::factory()->admin()->create();
        $service = new ReadOnlyDockerContainerLogsService(
            new SshExecutionService(
                new DockerContainerLogFakeRunner(new SshExecutionResult(0, "line 1\nline 2\n", '')),
                app(AuditLogService::class),
            ),
        );

        $output = $service->view($server, $snapshot->id, $user);

        $this->assertSame("line 1\nline 2\n", $output);

        $action = ServerAction::query()->sole();

        $this->assertSame('docker.container.view_logs', $action->action_type);
        $this->assertSame('container', $action->target_type);
        $this->assertSame('nodepilot-web-1', $action->target_name);
        $this->assertSame($snapshot->id, $action->parameters_json['container_snapshot_id']);
        $this->assertSame(ReadOnlyDockerContainerLogsCommand::TAIL_LINES, $action->parameters_json['tail_lines']);
    }

    public function test_service_rejects_unknown_container_snapshots(): void
    {
        $server = $this->createServerWithSnapshot();
        $service = new ReadOnlyDockerContainerLogsService(app(SshExecutionService::class));

        $this->expectException(DockerContainerLogException::class);
        $this->expectExceptionMessage('Only known container snapshots can be targeted.');

        $service->view($server, 999999);
    }

    public function test_service_rejects_non_docker_servers(): void
    {
        $server = $this->createServerWithSnapshot(hasDocker: false);
        $snapshot = $server->containerSnapshots()->sole();
        $service = new ReadOnlyDockerContainerLogsService(app(SshExecutionService::class));

        $this->expectException(DockerContainerLogException::class);
        $this->expectExceptionMessage('Docker container logs can only be viewed for Docker-enabled servers.');

        $service->view($server, $snapshot->id);
    }

    public function test_service_raises_explicit_errors_for_non_zero_probe_results(): void
    {
        $server = $this->createServerWithSnapshot();
        $snapshot = $server->containerSnapshots()->sole();
        $service = new ReadOnlyDockerContainerLogsService(
            new SshExecutionService(
                new DockerContainerLogFakeRunner(new SshExecutionResult(1, '', 'docker: no such container')),
                app(AuditLogService::class),
            ),
        );

        $this->expectException(DockerContainerLogException::class);
        $this->expectExceptionMessage('docker: no such container');

        try {
            $service->view($server, $snapshot->id);
        } finally {
            $action = ServerAction::query()->sole();

            $this->assertSame(ServerAction::STATUS_FAILED, $action->status);
            $this->assertSame('docker: no such container', $action->error_text);
        }
    }

    protected function createServerWithSnapshot(bool $hasDocker = true): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-docker-logs-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Docker log key',
            'slug' => 'docker-log-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaLogs logs@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Docker Log Host',
            'slug' => 'docker-log-host-'.uniqid(),
            'host' => 'docker-log.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => $hasDocker,
            'is_active' => true,
        ]);

        ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        return $server;
    }
}

final readonly class DockerContainerLogFakeRunner implements SshCommandRunner
{
    public function __construct(private SshExecutionResult $result) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }
}
