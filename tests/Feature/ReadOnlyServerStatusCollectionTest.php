<?php

namespace Tests\Feature;

use App\Domain\Actions\AuditLogService;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\ReadOnlyServerStatusCollector;
use App\Domain\Ssh\ReadOnlyServerStatusParser;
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

class ReadOnlyServerStatusCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_parser_extracts_structured_status_data(): void
    {
        $parser = new ReadOnlyServerStatusParser;

        $status = $parser->parse($this->sampleProbeOutput());

        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $status->osName);
        $this->assertSame('12', $status->osVersion);
        $this->assertSame('6.1.0-21-amd64', $status->kernelVersion);
        $this->assertSame(7123, $status->uptimeSeconds);
        $this->assertSame(0.15, $status->cpuLoad1);
        $this->assertSame(0.22, $status->cpuLoad5);
        $this->assertSame(0.31, $status->cpuLoad15);
        $this->assertSame(15926, $status->memoryTotalMb);
        $this->assertSame(2483, $status->memoryUsedMb);
        $this->assertSame(51475008, $status->diskTotalKb);
        $this->assertSame(12538880, $status->diskUsedKb);
        $this->assertSame('/dev/vda1', $status->filesystem);
        $this->assertSame('/', $status->mountPoint);
        $this->assertSame('28.0.4', $status->dockerVersion);
        $this->assertSame('2.35.1', $status->dockerComposeVersion);
    }

    public function test_parser_rejects_invalid_memory_output(): void
    {
        $parser = new ReadOnlyServerStatusParser;

        $this->expectException(ServerStatusCollectionException::class);
        $this->expectExceptionMessage('The server status probe returned an invalid memory payload.');

        $parser->parse(str_replace('Mem:           15926        2483        9135           9        4307       13443', 'BROKEN', $this->sampleProbeOutput()));
    }

    public function test_collector_returns_status_data_and_records_a_successful_audit_entry(): void
    {
        $server = $this->createServerWithSshKey();
        $user = User::factory()->admin()->create();
        $collector = new ReadOnlyServerStatusCollector(
            new SshExecutionService(
                new ReadOnlyStatusFakeRunner(new SshExecutionResult(0, $this->sampleProbeOutput(), '')),
                app(AuditLogService::class),
            ),
            new ReadOnlyServerStatusParser,
        );

        $status = $collector->collect($server, $user);

        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $status->osName);

        $action = ServerAction::query()->sole();

        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertSame('server.refresh_status', $action->action_type);
        $this->assertSame('server', $action->target_type);
        $this->assertSame($server->slug, $action->target_name);
        $this->assertSame('read_only_status', $action->parameters_json['profile']);
    }

    public function test_collector_raises_explicit_errors_for_non_zero_probe_results(): void
    {
        $server = $this->createServerWithSshKey();
        $collector = new ReadOnlyServerStatusCollector(
            new SshExecutionService(
                new ReadOnlyStatusFakeRunner(new SshExecutionResult(1, '', 'Host unreachable')),
                app(AuditLogService::class),
            ),
            new ReadOnlyServerStatusParser,
        );

        $this->expectException(ServerStatusCollectionException::class);
        $this->expectExceptionMessage('Host unreachable');

        try {
            $collector->collect($server);
        } finally {
            $action = ServerAction::query()->sole();

            $this->assertSame(ServerAction::STATUS_FAILED, $action->status);
            $this->assertSame('Host unreachable', $action->error_text);
        }
    }

    protected function sampleProbeOutput(): string
    {
        return <<<'OUTPUT'
__NODEPILOT_SECTION__:os_release
PRETTY_NAME="Debian GNU/Linux 12 (bookworm)"
NAME="Debian GNU/Linux"
VERSION_ID="12"
VERSION="12 (bookworm)"
__NODEPILOT_SECTION__:kernel
6.1.0-21-amd64
__NODEPILOT_SECTION__:uptime
7123.44 19222.10
__NODEPILOT_SECTION__:loadavg
0.15 0.22 0.31 1/212 1024
__NODEPILOT_SECTION__:memory
               total        used        free      shared  buff/cache   available
Mem:           15926        2483        9135           9        4307       13443
Swap:           2047           0        2047
__NODEPILOT_SECTION__:disk
Filesystem     1024-blocks     Used Available Capacity Mounted on
/dev/vda1         51475008 12538880  36257792      26% /
__NODEPILOT_SECTION__:docker_version
28.0.4
__NODEPILOT_SECTION__:docker_compose_version
2.35.1
OUTPUT;
    }

    protected function createServerWithSshKey(): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-status-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Status key',
            'slug' => 'status-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaStatus status@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Status Host',
            'slug' => 'status-host-'.uniqid(),
            'host' => 'status.example.internal',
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

final readonly class ReadOnlyStatusFakeRunner implements SshCommandRunner
{
    public function __construct(private SshExecutionResult $result) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }
}
