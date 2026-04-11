<?php

namespace Tests\Feature;

use App\Domain\Actions\AuditLogService;
use App\Domain\Ssh\Exceptions\DockerContainerSnapshotCollectionException;
use App\Domain\Ssh\ReadOnlyDockerContainerSnapshotCollector;
use App\Domain\Ssh\ReadOnlyDockerContainerSnapshotCommand;
use App\Domain\Ssh\ReadOnlyDockerContainerSnapshotParser;
use App\Domain\Ssh\SshCommand;
use App\Domain\Ssh\SshCommandRunner;
use App\Domain\Ssh\SshExecutionResult;
use App\Domain\Ssh\SshExecutionService;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DockerContainerSnapshotCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_parser_extracts_structured_container_snapshots(): void
    {
        $parser = new ReadOnlyDockerContainerSnapshotParser;

        $snapshots = $parser->parse($this->sampleDockerPsOutput());

        $this->assertCount(2, $snapshots);
        $this->assertSame('nodepilot-web-1', $snapshots[0]->containerName);
        $this->assertSame('sha256:container-web', $snapshots[0]->containerId);
        $this->assertSame('nginx:1.27', $snapshots[0]->image);
        $this->assertSame('running', $snapshots[0]->state);
        $this->assertSame('Up 2 hours', $snapshots[0]->statusText);
        $this->assertSame(['0.0.0.0:80->80/tcp', '[::]:80->80/tcp'], $snapshots[0]->ports);
        $this->assertSame('exited', $snapshots[1]->state);
        $this->assertSame('Exited (0) 10 minutes ago', $snapshots[1]->statusText);
        $this->assertSame([], $snapshots[1]->ports);
    }

    public function test_parser_accepts_empty_docker_output(): void
    {
        $parser = new ReadOnlyDockerContainerSnapshotParser;

        $this->assertSame([], $parser->parse(''));
    }

    public function test_parser_rejects_invalid_json_payloads(): void
    {
        $parser = new ReadOnlyDockerContainerSnapshotParser;

        $this->expectException(DockerContainerSnapshotCollectionException::class);
        $this->expectExceptionMessage('The Docker container inventory probe returned invalid JSON.');

        $parser->parse('{broken json');
    }

    public function test_command_uses_a_direct_docker_ps_a_invocation(): void
    {
        $server = $this->createServerWithSshKey();
        $command = new ReadOnlyDockerContainerSnapshotCommand($server);

        $this->assertSame(['docker', 'ps', '-a', '--no-trunc', '--format', '{{json .}}'], $command->command());
        $this->assertSame(
            'docker ps -a --no-trunc --format {{json .}}',
            $command->parameters()['commands'][0],
        );
    }

    public function test_collector_returns_snapshots_and_records_a_successful_audit_entry(): void
    {
        $server = $this->createServerWithSshKey();
        $user = User::factory()->admin()->create();
        $collector = new ReadOnlyDockerContainerSnapshotCollector(
            new SshExecutionService(
                new DockerSnapshotFakeRunner(new SshExecutionResult(0, $this->sampleDockerPsOutput(), '')),
                app(AuditLogService::class),
            ),
            new ReadOnlyDockerContainerSnapshotParser,
        );

        $snapshots = $collector->collect($server, $user);

        $this->assertCount(2, $snapshots);

        $action = ServerAction::query()->sole();

        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertSame('docker.refresh_container_snapshots', $action->action_type);
        $this->assertSame('docker_container_inventory', $action->parameters_json['profile']);
    }

    public function test_collector_rejects_non_docker_servers(): void
    {
        $server = $this->createServerWithSshKey([
            'has_docker' => false,
        ]);
        $collector = new ReadOnlyDockerContainerSnapshotCollector(
            app(SshExecutionService::class),
            new ReadOnlyDockerContainerSnapshotParser,
        );

        $this->expectException(DockerContainerSnapshotCollectionException::class);
        $this->expectExceptionMessage('Docker container inventory can only be collected for Docker-enabled servers.');

        $collector->collect($server);
    }

    public function test_collector_raises_explicit_errors_for_non_zero_probe_results(): void
    {
        $server = $this->createServerWithSshKey();
        $collector = new ReadOnlyDockerContainerSnapshotCollector(
            new SshExecutionService(
                new DockerSnapshotFakeRunner(new SshExecutionResult(1, '', 'docker: command not found')),
                app(AuditLogService::class),
            ),
            new ReadOnlyDockerContainerSnapshotParser,
        );

        $this->expectException(DockerContainerSnapshotCollectionException::class);
        $this->expectExceptionMessage('docker: command not found');

        try {
            $collector->collect($server);
        } finally {
            $action = ServerAction::query()->sole();

            $this->assertSame(ServerAction::STATUS_FAILED, $action->status);
            $this->assertSame('docker: command not found', $action->error_text);
        }
    }

    protected function sampleDockerPsOutput(): string
    {
        return <<<'OUTPUT'
{"ID":"sha256:container-web","Image":"nginx:1.27","Command":"nginx -g 'daemon off;'","CreatedAt":"2026-04-06 12:00:00 +0000 UTC","RunningFor":"2 hours ago","Ports":"0.0.0.0:80->80/tcp, [::]:80->80/tcp","Status":"Up 2 hours","Size":"0B","Names":"nodepilot-web-1","Labels":"","Mounts":"","Networks":"bridge","State":"running"}
{"ID":"sha256:container-worker","Image":"nodepilot/worker:latest","Command":"php artisan queue:work","CreatedAt":"2026-04-06 11:00:00 +0000 UTC","RunningFor":"3 hours ago","Ports":"","Status":"Exited (0) 10 minutes ago","Size":"0B","Names":"nodepilot-worker-1","Labels":"","Mounts":"","Networks":"bridge","State":"exited"}
OUTPUT;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createServerWithSshKey(array $overrides = []): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-docker-snapshots-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Docker key',
            'slug' => 'docker-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaDocker docker@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create(array_merge([
            'name' => 'Docker Host',
            'slug' => 'docker-host-'.uniqid(),
            'host' => 'docker.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ], $overrides));
    }
}

final readonly class DockerSnapshotFakeRunner implements SshCommandRunner
{
    public function __construct(private SshExecutionResult $result) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }
}
