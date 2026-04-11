<?php

namespace Tests\Feature;

use App\Domain\Actions\AuditLogService;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\ReadOnlyRuntimeTelemetryCollector;
use App\Domain\Ssh\ReadOnlyRuntimeTelemetryParser;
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

class ReadOnlyRuntimeTelemetryCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_parser_extracts_runtime_telemetry_data(): void
    {
        $parser = new ReadOnlyRuntimeTelemetryParser;

        $telemetry = $parser->parse($this->sampleProbeOutput());

        $this->assertSame(7123, $telemetry->uptimeSeconds);
        $this->assertSame(0.15, $telemetry->cpuLoad1);
        $this->assertSame(0.22, $telemetry->cpuLoad5);
        $this->assertSame(0.31, $telemetry->cpuLoad15);
        $this->assertSame(15926, $telemetry->memoryTotalMb);
        $this->assertSame(2483, $telemetry->memoryUsedMb);
        $this->assertSame(51475008, $telemetry->diskTotalKb);
        $this->assertSame(12538880, $telemetry->diskUsedKb);
        $this->assertSame('/dev/vda1', $telemetry->filesystem);
        $this->assertSame('/', $telemetry->mountPoint);
    }

    public function test_collector_returns_runtime_telemetry_and_records_a_successful_audit_entry(): void
    {
        $server = $this->createServerWithSshKey();
        $user = User::factory()->admin()->create();
        $collector = new ReadOnlyRuntimeTelemetryCollector(
            new SshExecutionService(
                new RuntimeTelemetryFakeRunner(new SshExecutionResult(0, $this->sampleProbeOutput(), '')),
                app(AuditLogService::class),
            ),
            new ReadOnlyRuntimeTelemetryParser,
        );

        $telemetry = $collector->collect($server, $user);

        $this->assertSame(2483, $telemetry->memoryUsedMb);

        $action = ServerAction::query()->sole();

        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertSame('server.refresh_runtime_telemetry', $action->action_type);
        $this->assertSame('runtime_telemetry', $action->parameters_json['profile']);
    }

    public function test_collector_raises_explicit_errors_for_invalid_runtime_telemetry(): void
    {
        $server = $this->createServerWithSshKey();
        $collector = new ReadOnlyRuntimeTelemetryCollector(
            new SshExecutionService(
                new RuntimeTelemetryFakeRunner(new SshExecutionResult(1, '', 'Host unreachable')),
                app(AuditLogService::class),
            ),
            new ReadOnlyRuntimeTelemetryParser,
        );

        $this->expectException(ServerStatusCollectionException::class);
        $this->expectExceptionMessage('Host unreachable');

        $collector->collect($server);
    }

    protected function sampleProbeOutput(): string
    {
        return <<<'OUTPUT'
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
OUTPUT;
    }

    protected function createServerWithSshKey(): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-runtime-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Runtime key',
            'slug' => 'runtime-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaRuntime runtime@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Runtime Host',
            'slug' => 'runtime-host-'.uniqid(),
            'host' => 'runtime.example.internal',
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

final readonly class RuntimeTelemetryFakeRunner implements SshCommandRunner
{
    public function __construct(private SshExecutionResult $result) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }
}
