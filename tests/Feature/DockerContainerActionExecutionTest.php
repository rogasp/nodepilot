<?php

namespace Tests\Feature;

use App\Domain\Actions\AuditLogService;
use App\Domain\Ssh\DockerContainerActionCommand;
use App\Domain\Ssh\Exceptions\DockerContainerActionException;
use App\Domain\Ssh\ExecuteDockerContainerActionService;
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

class DockerContainerActionExecutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_executes_whitelisted_container_actions_for_known_snapshots(): void
    {
        $server = $this->createServerWithSnapshot();
        $snapshot = $server->containerSnapshots()->sole();
        $user = User::factory()->admin()->create();
        $service = new ExecuteDockerContainerActionService(
            new SshExecutionService(
                new DockerContainerActionFakeRunner(new SshExecutionResult(0, 'nodepilot-web-1', '')),
                app(AuditLogService::class),
            ),
        );

        $result = $service->execute($server, $snapshot->id, DockerContainerActionCommand::ACTION_RESTART, $user);

        $this->assertTrue($result->succeeded());

        $action = ServerAction::query()->sole();

        $this->assertSame('docker.container.restart', $action->action_type);
        $this->assertSame('container', $action->target_type);
        $this->assertSame('nodepilot-web-1', $action->target_name);
        $this->assertSame($snapshot->id, $action->parameters_json['container_snapshot_id']);
        $this->assertSame('restart', $action->parameters_json['operation']);
    }

    public function test_service_can_start_a_stopped_known_container_snapshot(): void
    {
        $server = $this->createServerWithSnapshot(state: 'exited', statusText: 'Exited (0) 10 minutes ago');
        $snapshot = $server->containerSnapshots()->sole();
        $user = User::factory()->admin()->create();
        $service = new ExecuteDockerContainerActionService(
            new SshExecutionService(
                new DockerContainerActionFakeRunner(new SshExecutionResult(0, 'nodepilot-web-1', '')),
                app(AuditLogService::class),
            ),
        );

        $result = $service->execute($server, $snapshot->id, DockerContainerActionCommand::ACTION_START, $user);

        $this->assertTrue($result->succeeded());

        $action = ServerAction::query()->sole();

        $this->assertSame('docker.container.start', $action->action_type);
        $this->assertSame($snapshot->id, $action->parameters_json['container_snapshot_id']);
        $this->assertSame('start', $action->parameters_json['operation']);
    }

    public function test_service_rejects_unknown_container_snapshots(): void
    {
        $server = $this->createServerWithSnapshot();
        $service = new ExecuteDockerContainerActionService(app(SshExecutionService::class));

        $this->expectException(DockerContainerActionException::class);
        $this->expectExceptionMessage('Only known container snapshots can be targeted.');

        $service->execute($server, 999999, DockerContainerActionCommand::ACTION_RESTART);
    }

    public function test_service_rejects_non_docker_servers(): void
    {
        $server = $this->createServerWithSnapshot(hasDocker: false);
        $snapshot = $server->containerSnapshots()->sole();
        $service = new ExecuteDockerContainerActionService(app(SshExecutionService::class));

        $this->expectException(DockerContainerActionException::class);
        $this->expectExceptionMessage('Docker container actions can only be run for Docker-enabled servers.');

        $service->execute($server, $snapshot->id, DockerContainerActionCommand::ACTION_STOP);
    }

    public function test_service_rejects_non_whitelisted_operations(): void
    {
        $server = $this->createServerWithSnapshot();
        $snapshot = $server->containerSnapshots()->sole();
        $service = new ExecuteDockerContainerActionService(app(SshExecutionService::class));

        $this->expectException(DockerContainerActionException::class);
        $this->expectExceptionMessage('Unsupported Docker container action [kill].');

        $service->execute($server, $snapshot->id, 'kill');
    }

    protected function createServerWithSnapshot(bool $hasDocker = true, string $state = 'running', string $statusText = 'Up 1 hour'): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-docker-actions-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Docker action key',
            'slug' => 'docker-action-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaActions actions@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Docker Action Host',
            'slug' => 'docker-action-host-'.uniqid(),
            'host' => 'docker-action.example.internal',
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
            'state' => $state,
            'status_text' => $statusText,
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        return $server;
    }
}

final readonly class DockerContainerActionFakeRunner implements SshCommandRunner
{
    public function __construct(private SshExecutionResult $result) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }
}
