<?php

namespace Tests\Feature;

use App\Domain\Actions\AuditLogService;
use App\Domain\Ssh\CommandTransportDriver;
use App\Domain\Ssh\CommandTransportResolver;
use App\Domain\Ssh\HybridSshCommandRunner;
use App\Domain\Ssh\ManagedKnownHostsService;
use App\Domain\Ssh\ProcessSshCommandRunner;
use App\Domain\Ssh\ProgressAwareSshCommandRunner;
use App\Domain\Ssh\SshCommand;
use App\Domain\Ssh\SshCommandRunner;
use App\Domain\Ssh\SshExecutionResult;
use App\Domain\Ssh\SshExecutionService;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class SshExecutionAbstractionTest extends TestCase
{
    use RefreshDatabase;

    public function test_execution_service_marks_successful_commands_as_succeeded(): void
    {
        $server = $this->createServerWithSshKey();
        $user = User::factory()->admin()->create();
        $service = new SshExecutionService(
            new FakeSshCommandRunner(new SshExecutionResult(0, "linux-host\n", '')),
            app(AuditLogService::class),
        );

        $result = $service->execute($user, $server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['uname', '-n'],
            parameters: ['probe' => 'hostname'],
        ));

        $this->assertTrue($result->succeeded());

        $action = ServerAction::query()->sole();

        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertSame('server.refresh_status', $action->action_type);
        $this->assertSame(['probe' => 'hostname'], $action->parameters_json);
        $this->assertSame("linux-host\n", $action->output_text);
        $this->assertNull($action->error_text);
    }

    public function test_execution_service_marks_non_zero_exit_codes_as_failed(): void
    {
        $server = $this->createServerWithSshKey();
        $service = new SshExecutionService(
            new FakeSshCommandRunner(new SshExecutionResult(2, 'partial output', 'Permission denied')),
            app(AuditLogService::class),
        );

        $result = $service->execute(null, $server, new FakeSshCommand(
            transportCapability: 'docker_container_action',
            actionType: 'docker.container.restart',
            targetType: 'container',
            targetName: 'nginx',
            command: ['docker', 'restart', 'nginx'],
            parameters: ['container' => 'nginx'],
        ));

        $this->assertFalse($result->succeeded());

        $action = ServerAction::query()->sole();

        $this->assertSame(ServerAction::STATUS_FAILED, $action->status);
        $this->assertSame('Permission denied', $action->error_text);
        $this->assertSame('partial output', $action->output_text);
    }

    public function test_execution_service_marks_runner_exceptions_as_failed(): void
    {
        $server = $this->createServerWithSshKey();
        $service = new SshExecutionService(
            new ThrowingSshCommandRunner('The assigned SSH private key file does not exist.'),
            app(AuditLogService::class),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The assigned SSH private key file does not exist.');

        try {
            $service->execute(null, $server, new FakeSshCommand(
                transportCapability: 'server_status',
                actionType: 'server.refresh_status',
                targetType: 'server',
                targetName: $server->slug,
                command: ['uname', '-a'],
            ));
        } finally {
            $action = ServerAction::query()->sole();

            $this->assertSame(ServerAction::STATUS_FAILED, $action->status);
            $this->assertSame('The assigned SSH private key file does not exist.', $action->error_text);
        }
    }

    public function test_execution_service_marks_transient_bootstrap_install_failures_as_pending(): void
    {
        $server = $this->createServerWithSshKey(serverOverrides: [
            'provisioning_state' => 'awaiting_ssh',
        ]);

        $service = new SshExecutionService(
            new FakeSshCommandRunner(new SshExecutionResult(255, '', 'Connection timed out during banner exchange')),
            app(AuditLogService::class),
        );

        $result = $service->execute(null, $server, new FakeSshCommand(
            transportCapability: 'server_mutation',
            actionType: 'server.install_runtime_telemetry_agent',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));

        $this->assertFalse($result->succeeded());

        $action = ServerAction::query()->sole();

        $this->assertSame(ServerAction::STATUS_PENDING, $action->status);
        $this->assertSame('Connection timed out during banner exchange', $action->error_text);
    }

    public function test_execution_service_appends_progress_output_while_commands_are_running(): void
    {
        $server = $this->createServerWithSshKey();
        $service = new SshExecutionService(
            new StreamingFakeSshCommandRunner([
                ['stdout', "Preparing installer...\n"],
                ['stderr', "apt mirrors not ready yet\n"],
                ['stdout', "Retrying package cache...\n"],
            ], new SshExecutionResult(0, "Preparing installer...\nRetrying package cache...\n", 'apt mirrors not ready yet\n')),
            app(AuditLogService::class),
        );

        $result = $service->execute(null, $server, new FakeSshCommand(
            transportCapability: 'server_mutation',
            actionType: 'server.install_runtime_telemetry_agent',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));

        $this->assertTrue($result->succeeded());

        $action = ServerAction::query()->sole();

        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertSame("Preparing installer...\nRetrying package cache...\n", $action->output_text);
        $this->assertSame("apt mirrors not ready yet\n", $action->error_text);
    }

    public function test_process_runner_builds_the_expected_ssh_invocation(): void
    {
        $temporaryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nodepilot-ssh-tests';

        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0700, true);
        }

        $fakeSshBinary = $temporaryDirectory.DIRECTORY_SEPARATOR.'fake-ssh.sh';
        file_put_contents($fakeSshBinary, "#!/bin/sh\nprintf '%s\\n' \"$@\"\n");
        chmod($fakeSshBinary, 0700);

        $privateKeyPath = $temporaryDirectory.DIRECTORY_SEPARATOR.'runner-key';
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $server = $this->createServerWithSshKey(
            sshKeyOverrides: [
                'private_key_reference' => $privateKeyPath,
            ],
            serverOverrides: [
                'host' => 'runner.example.internal',
                'port' => 2202,
                'ssh_user' => 'nodepilot',
            ],
        );

        $runner = new ProcessSshCommandRunner($fakeSshBinary, 15);
        $result = $runner->run($server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['uname', '-a'],
            timeoutSeconds: 25,
        ));

        $this->assertTrue($result->succeeded());
        $this->assertStringContainsString('-i', $result->output);
        $this->assertStringContainsString($privateKeyPath, $result->output);
        $this->assertStringContainsString('2202', $result->output);
        $this->assertStringContainsString('StrictHostKeyChecking=accept-new', $result->output);
        $this->assertMatchesRegularExpression('/UserKnownHostsFile=.*known_hosts/', $result->output);
        $this->assertStringContainsString('ConnectTimeout=15', $result->output);
        $this->assertStringContainsString('nodepilot@runner.example.internal', $result->output);
        $this->assertStringContainsString('uname', $result->output);
        $this->assertStringContainsString('-a', $result->output);
        $this->assertStringContainsString("'uname' '-a'", $result->output);
    }

    public function test_process_runner_shell_escapes_remote_command_arguments(): void
    {
        $temporaryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nodepilot-ssh-tests';

        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0700, true);
        }

        $fakeSshBinary = $temporaryDirectory.DIRECTORY_SEPARATOR.'fake-ssh.sh';
        file_put_contents($fakeSshBinary, "#!/bin/sh\nprintf '%s\\n' \"$@\"\n");
        chmod($fakeSshBinary, 0700);

        $privateKeyPath = $temporaryDirectory.DIRECTORY_SEPARATOR.'runner-key-format';
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $server = $this->createServerWithSshKey(
            sshKeyOverrides: [
                'private_key_reference' => $privateKeyPath,
            ],
        );

        $runner = new ProcessSshCommandRunner($fakeSshBinary, 15);
        $result = $runner->run($server, new FakeSshCommand(
            transportCapability: 'docker_container_inventory',
            actionType: 'docker.refresh_container_snapshots',
            targetType: 'server',
            targetName: $server->slug,
            command: ['docker', 'ps', '--no-trunc', '--format', '{{json .}}'],
        ));

        $this->assertTrue($result->succeeded());
        $this->assertStringContainsString("'docker' 'ps' '--no-trunc' '--format' '{{json .}}'", $result->output);
    }

    public function test_process_runner_resolves_storage_relative_private_key_references(): void
    {
        $storageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nodepilot-relative-storage';
        $temporaryDirectory = $storageRoot.DIRECTORY_SEPARATOR.'app/private/managed-ssh-keys';

        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0700, true);
        }

        $privateKeyPath = $temporaryDirectory.DIRECTORY_SEPARATOR.'relative-key';
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $runner = new class('/bin/true', 10, $storageRoot) extends ProcessSshCommandRunner
        {
            public function __construct(string $sshBinary, int $connectTimeoutSeconds, private readonly string $storageRoot)
            {
                parent::__construct($sshBinary, $connectTimeoutSeconds);
            }

            public function resolveReference(string $path): ?string
            {
                return $this->resolveStoredPrivateKeyPath($path);
            }

            protected function storagePath(string $path = ''): string
            {
                return rtrim($this->storageRoot, DIRECTORY_SEPARATOR).($path !== '' ? DIRECTORY_SEPARATOR.ltrim($path, DIRECTORY_SEPARATOR) : '');
            }
        };

        $this->assertSame(
            $privateKeyPath,
            $runner->resolveReference('app/private/managed-ssh-keys/relative-key'),
        );
    }

    public function test_process_runner_resolves_legacy_container_private_key_paths(): void
    {
        $storageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nodepilot-legacy-storage';
        $temporaryDirectory = $storageRoot.DIRECTORY_SEPARATOR.'app/private/managed-ssh-keys';

        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0700, true);
        }

        $privateKeyPath = $temporaryDirectory.DIRECTORY_SEPARATOR.'legacy-key';
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $runner = new class('/bin/true', 10, $storageRoot) extends ProcessSshCommandRunner
        {
            public function __construct(string $sshBinary, int $connectTimeoutSeconds, private readonly string $storageRoot)
            {
                parent::__construct($sshBinary, $connectTimeoutSeconds);
            }

            public function resolveReference(string $path): ?string
            {
                return $this->resolveStoredPrivateKeyPath($path);
            }

            protected function storagePath(string $path = ''): string
            {
                return rtrim($this->storageRoot, DIRECTORY_SEPARATOR).($path !== '' ? DIRECTORY_SEPARATOR.ltrim($path, DIRECTORY_SEPARATOR) : '');
            }
        };

        $this->assertSame(
            $privateKeyPath,
            $runner->resolveReference('/var/www/html/storage/app/private/managed-ssh-keys/legacy-key'),
        );
    }

    public function test_managed_known_hosts_service_removes_a_host_entry_with_ssh_keygen(): void
    {
        $temporaryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nodepilot-known-hosts-tests';

        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0700, true);
        }

        $knownHostsPath = $temporaryDirectory.DIRECTORY_SEPARATOR.'known_hosts';
        $argumentsPath = $temporaryDirectory.DIRECTORY_SEPARATOR.'ssh-keygen-args';
        $fakeSshKeygenBinary = $temporaryDirectory.DIRECTORY_SEPARATOR.'fake-ssh-keygen.sh';

        file_put_contents($knownHostsPath, "198.51.100.20 ssh-ed25519 AAAATEST\n");
        chmod($knownHostsPath, 0600);

        file_put_contents($fakeSshKeygenBinary, sprintf("#!/bin/sh\nprintf '%%s\\n' \"$@\" > %s\nexit 0\n", escapeshellarg($argumentsPath)));
        chmod($fakeSshKeygenBinary, 0700);

        $service = new class($knownHostsPath, $temporaryDirectory, $fakeSshKeygenBinary) extends ManagedKnownHostsService
        {
            public function __construct(
                private readonly string $knownHostsPath,
                private readonly string $workingDirectory,
                private readonly string $sshKeygenBinary,
            ) {}

            protected function knownHostsPath(): string
            {
                return $this->knownHostsPath;
            }

            protected function basePath(): string
            {
                return $this->workingDirectory;
            }

            protected function sshKeygenBinary(): string
            {
                return $this->sshKeygenBinary;
            }
        };

        $service->removeHost('198.51.100.20');

        $arguments = file($argumentsPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertSame(['-f', $knownHostsPath, '-R', '198.51.100.20'], $arguments);
    }

    public function test_managed_known_hosts_service_ignores_missing_known_hosts_files(): void
    {
        $temporaryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nodepilot-known-hosts-missing-tests';

        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0700, true);
        }

        $service = new class($temporaryDirectory.DIRECTORY_SEPARATOR.'missing-known_hosts') extends ManagedKnownHostsService
        {
            public function __construct(private readonly string $knownHostsPath) {}

            protected function knownHostsPath(): string
            {
                return $this->knownHostsPath;
            }
        };

        $service->removeHost('198.51.100.21');

        $this->assertFileDoesNotExist($temporaryDirectory.DIRECTORY_SEPARATOR.'missing-known_hosts');
    }

    public function test_process_runner_rejects_non_system_path_storage_drivers(): void
    {
        $server = $this->createServerWithSshKey([
            'storage_driver' => 'external_secret',
        ]);

        $runner = new ProcessSshCommandRunner('/bin/true');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Only system_path SSH key storage is supported by the current SSH runner.');

        $runner->run($server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));
    }

    public function test_transport_resolver_always_appends_ssh_as_fallback(): void
    {
        $server = $this->createServerWithSshKey();
        $resolver = new CommandTransportResolver([
            'server_status' => ['runtime-agent'],
        ], 'ssh');

        $transports = $resolver->preferredTransports($server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));

        $this->assertSame(['runtime-agent', 'ssh'], $transports);
    }

    public function test_hybrid_runner_uses_the_first_supported_transport(): void
    {
        $server = $this->createServerWithSshKey();
        $runner = new HybridSshCommandRunner([
            new FakeCommandTransportDriver('runtime-agent', true, new SshExecutionResult(0, 'agent', '')),
            new FakeCommandTransportDriver('ssh', true, new SshExecutionResult(0, 'ssh', '')),
        ], new CommandTransportResolver([
            'server_status' => ['runtime-agent'],
        ]));

        $result = $runner->run($server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));

        $this->assertSame('agent', $result->output);
    }

    public function test_hybrid_runner_falls_back_to_ssh_when_preferred_transport_is_unavailable(): void
    {
        $server = $this->createServerWithSshKey();
        $runner = new HybridSshCommandRunner([
            new FakeCommandTransportDriver('runtime-agent', false, new SshExecutionResult(0, 'agent', '')),
            new FakeCommandTransportDriver('ssh', true, new SshExecutionResult(0, 'ssh', '')),
        ], new CommandTransportResolver([
            'server_status' => ['runtime-agent'],
        ]));

        $result = $runner->run($server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));

        $this->assertSame('ssh', $result->output);
    }

    public function test_hybrid_runner_falls_back_to_ssh_when_preferred_transport_returns_failure(): void
    {
        $server = $this->createServerWithSshKey();
        $runner = new HybridSshCommandRunner([
            new FakeCommandTransportDriver('runtime-agent', true, new SshExecutionResult(503, '', 'agent unavailable')),
            new FakeCommandTransportDriver('ssh', true, new SshExecutionResult(0, 'ssh', '')),
        ], new CommandTransportResolver([
            'server_status' => ['runtime-agent'],
        ]));

        $result = $runner->run($server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));

        $this->assertSame('ssh', $result->output);
    }

    public function test_hybrid_runner_falls_back_to_ssh_when_preferred_transport_throws(): void
    {
        $server = $this->createServerWithSshKey();
        $runner = new HybridSshCommandRunner([
            new ThrowingCommandTransportDriver('runtime-agent', 'agent timeout'),
            new FakeCommandTransportDriver('ssh', true, new SshExecutionResult(0, 'ssh', '')),
        ], new CommandTransportResolver([
            'server_status' => ['runtime-agent'],
        ]));

        $result = $runner->run($server, new FakeSshCommand(
            transportCapability: 'server_status',
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: $server->slug,
            command: ['true'],
        ));

        $this->assertSame('ssh', $result->output);
    }

    /**
     * @param  array<string, mixed>  $sshKeyOverrides
     * @param  array<string, mixed>  $serverOverrides
     */
    protected function createServerWithSshKey(array $sshKeyOverrides = [], array $serverOverrides = []): Server
    {
        $temporaryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nodepilot-ssh-tests';

        if (! is_dir($temporaryDirectory)) {
            mkdir($temporaryDirectory, 0700, true);
        }

        $privateKeyPath = $temporaryDirectory.DIRECTORY_SEPARATOR.uniqid('key-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create(array_merge([
            'name' => 'Runner key',
            'slug' => 'runner-key-'.uniqid(),
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.uniqid(),
            'public_key' => 'ssh-ed25519 AAAAC3NzaRunner runner@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ], $sshKeyOverrides));

        return Server::create(array_merge([
            'name' => 'Runner Host',
            'slug' => 'runner-host-'.uniqid(),
            'host' => 'runner.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ], $serverOverrides));
    }
}

final readonly class FakeSshCommand implements SshCommand
{
    /**
     * @param  list<string>  $command
     * @param  array<string, mixed>  $parameters
     */
    public function __construct(
        private string $transportCapability,
        private string $actionType,
        private string $targetType,
        private string $targetName,
        private array $command,
        private array $parameters = [],
        private int $timeoutSeconds = 30,
    ) {}

    public function transportCapability(): string
    {
        return $this->transportCapability;
    }

    public function actionType(): string
    {
        return $this->actionType;
    }

    public function targetType(): string
    {
        return $this->targetType;
    }

    public function targetName(): string
    {
        return $this->targetName;
    }

    public function command(): array
    {
        return $this->command;
    }

    public function parameters(): array
    {
        return $this->parameters;
    }

    public function timeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }
}

final readonly class StreamingFakeSshCommandRunner implements ProgressAwareSshCommandRunner, SshCommandRunner
{
    /**
     * @param  list<array{0:string,1:string}>  $chunks
     */
    public function __construct(
        private array $chunks,
        private SshExecutionResult $result,
    ) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }

    public function runWithProgress(Server $server, SshCommand $command, callable $onProgress): SshExecutionResult
    {
        foreach ($this->chunks as [$stream, $chunk]) {
            $onProgress($stream, $chunk);
        }

        return $this->result;
    }
}

final readonly class FakeSshCommandRunner implements SshCommandRunner
{
    public function __construct(private SshExecutionResult $result) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }
}

final readonly class ThrowingSshCommandRunner implements SshCommandRunner
{
    public function __construct(private string $message) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        throw new RuntimeException($this->message);
    }
}

final readonly class FakeCommandTransportDriver implements CommandTransportDriver
{
    public function __construct(
        private string $transportName,
        private bool $supports,
        private SshExecutionResult $result,
    ) {}

    public function transportName(): string
    {
        return $this->transportName;
    }

    public function supports(Server $server, SshCommand $command): bool
    {
        return $this->supports;
    }

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->result;
    }
}

final readonly class ThrowingCommandTransportDriver implements CommandTransportDriver
{
    public function __construct(
        private string $transportName,
        private string $message,
    ) {}

    public function transportName(): string
    {
        return $this->transportName;
    }

    public function supports(Server $server, SshCommand $command): bool
    {
        return true;
    }

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        throw new RuntimeException($this->message);
    }
}
