<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Process as SymfonyProcess;

class ProcessSshCommandRunner implements CommandTransportDriver, ProgressAwareSshCommandRunner
{
    public function __construct(
        private readonly string $sshBinary = 'ssh',
        private readonly int $connectTimeoutSeconds = 10,
    ) {}

    public function transportName(): string
    {
        return 'ssh';
    }

    public function supports(Server $server, SshCommand $command): bool
    {
        return $server->connection_type === 'ssh'
            && $server->auth_method === 'ssh_key';
    }

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->runProcess($server, $command);
    }

    public function runWithProgress(Server $server, SshCommand $command, callable $onProgress): SshExecutionResult
    {
        return $this->runProcess($server, $command, $onProgress);
    }

    /**
     * @param  null|callable(string, string): void  $onProgress
     */
    private function runProcess(Server $server, SshCommand $command, ?callable $onProgress = null): SshExecutionResult
    {
        $process = new Process($this->buildProcessCommand($server, $command), $this->basePath());
        $process->setTimeout($command->timeoutSeconds());
        $process->run(function (string $type, string $buffer) use ($onProgress): void {
            if ($onProgress === null || $buffer === '') {
                return;
            }

            $onProgress($type === SymfonyProcess::ERR ? 'stderr' : 'stdout', $buffer);
        });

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
        $directory = $this->storagePath('app/private/ssh');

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

        $resolvedPrivateKeyPath = $this->resolveStoredPrivateKeyPath($privateKeyPath);

        if ($resolvedPrivateKeyPath === null) {
            throw new RuntimeException('The assigned SSH private key file does not exist.');
        }

        if (! is_readable($resolvedPrivateKeyPath)) {
            throw new RuntimeException('The assigned SSH private key file is not readable.');
        }

        return $resolvedPrivateKeyPath;
    }

    protected function resolveStoredPrivateKeyPath(string $privateKeyReference): ?string
    {
        $candidates = [trim($privateKeyReference)];

        if (str_starts_with($privateKeyReference, 'app'.DIRECTORY_SEPARATOR) || str_starts_with($privateKeyReference, 'app/')) {
            $candidates[] = $this->storagePath($privateKeyReference);
        }

        if (str_starts_with($privateKeyReference, 'storage'.DIRECTORY_SEPARATOR) || str_starts_with($privateKeyReference, 'storage/')) {
            $candidates[] = $this->basePath($privateKeyReference);
        }

        $storageMarker = DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR;
        $normalizedReference = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $privateKeyReference);
        $storagePosition = strpos($normalizedReference, $storageMarker);

        if ($storagePosition !== false) {
            $storageSuffix = substr($normalizedReference, $storagePosition + strlen($storageMarker));

            if (is_string($storageSuffix) && $storageSuffix !== '') {
                $candidates[] = $this->storagePath($storageSuffix);
            }
        }

        $managedKeyMarker = implode(DIRECTORY_SEPARATOR, ['app', 'private', 'managed-ssh-keys']).DIRECTORY_SEPARATOR;
        $managedKeyPosition = strpos($normalizedReference, $managedKeyMarker);

        if ($managedKeyPosition !== false) {
            $managedKeySuffix = substr($normalizedReference, $managedKeyPosition + strlen($managedKeyMarker));

            if (is_string($managedKeySuffix) && $managedKeySuffix !== '') {
                $candidates[] = $this->storagePath('app/private/managed-ssh-keys'.DIRECTORY_SEPARATOR.$managedKeySuffix);
            }
        }

        foreach (array_values(array_unique($candidates)) as $candidatePath) {
            if (is_string($candidatePath) && $candidatePath !== '' && is_file($candidatePath)) {
                return $candidatePath;
            }
        }

        return null;
    }

    protected function storagePath(string $path = ''): string
    {
        return storage_path($path);
    }

    protected function basePath(string $path = ''): string
    {
        return base_path($path);
    }
}
