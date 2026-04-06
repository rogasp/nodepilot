<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

class ProcessSshCommandRunner implements SshCommandRunner
{
    public function __construct(
        private readonly string $sshBinary = 'ssh',
        private readonly int $connectTimeoutSeconds = 10,
    ) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        $process = new Process($this->buildProcessCommand($server, $command), base_path());
        $process->setTimeout($command->timeoutSeconds());
        $process->run();

        return new SshExecutionResult(
            exitCode: $process->getExitCode() ?? 1,
            output: $process->getOutput(),
            errorOutput: $process->getErrorOutput(),
        );
    }

    /**
     * @return list<string>
     */
    protected function buildProcessCommand(Server $server, SshCommand $command): array
    {
        $privateKeyPath = $this->resolvePrivateKeyPath($server);
        $knownHostsPath = $this->resolveKnownHostsPath();
        $connectionTarget = sprintf('%s@%s', $server->ssh_user, $server->host);
        $remoteCommand = $this->buildRemoteCommand($command);

        return [
            $this->sshBinary,
            '-i',
            $privateKeyPath,
            '-p',
            (string) $server->port,
            '-o',
            'BatchMode=yes',
            '-o',
            'IdentitiesOnly=yes',
            '-o',
            'StrictHostKeyChecking=accept-new',
            '-o',
            sprintf('UserKnownHostsFile=%s', $knownHostsPath),
            '-o',
            sprintf('ConnectTimeout=%d', $this->connectTimeoutSeconds),
            $connectionTarget,
            $remoteCommand,
        ];
    }

    protected function buildRemoteCommand(SshCommand $command): string
    {
        return implode(' ', array_map(
            static fn (string $argument): string => escapeshellarg($argument),
            $command->command(),
        ));
    }

    protected function resolveKnownHostsPath(): string
    {
        $directory = storage_path('app/private/ssh');

        if (! is_dir($directory)) {
            File::ensureDirectoryExists($directory, 0700, true);
        }

        $knownHostsPath = $directory.DIRECTORY_SEPARATOR.'known_hosts';

        if (! is_file($knownHostsPath)) {
            File::put($knownHostsPath, '');
            @chmod($knownHostsPath, 0600);
        }

        if (! is_writable($knownHostsPath)) {
            throw new RuntimeException('The SSH known_hosts file is not writable.');
        }

        return $knownHostsPath;
    }

    protected function resolvePrivateKeyPath(Server $server): string
    {
        if ($server->connection_type !== 'ssh') {
            throw new RuntimeException('Only SSH server connections are supported by the SSH command runner.');
        }

        if ($server->auth_method !== 'ssh_key') {
            throw new RuntimeException('Only ssh_key authentication is supported by the SSH command runner.');
        }

        $sshKey = $server->sshKey;

        if ($sshKey === null) {
            throw new RuntimeException('The server does not have an SSH key assigned.');
        }

        if (! $sshKey->is_active) {
            throw new RuntimeException('The assigned SSH key is inactive.');
        }

        if ($sshKey->storage_driver !== 'system_path') {
            throw new RuntimeException('Only system_path SSH key storage is supported by the current SSH runner.');
        }

        $privateKeyPath = $sshKey->private_key_reference;

        if (! is_string($privateKeyPath) || trim($privateKeyPath) === '') {
            throw new RuntimeException('The assigned SSH key does not define a private key path.');
        }

        if (! is_file($privateKeyPath)) {
            throw new RuntimeException('The assigned SSH private key file does not exist.');
        }

        if (! is_readable($privateKeyPath)) {
            throw new RuntimeException('The assigned SSH private key file is not readable.');
        }

        return $privateKeyPath;
    }
}
