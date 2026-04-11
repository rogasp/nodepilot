<?php

namespace App\Domain\Ssh;

use RuntimeException;
use Symfony\Component\Process\Process;

class ManagedKnownHostsService
{
    public function removeHost(?string $host): void
    {
        $normalizedHost = trim((string) $host);

        if ($normalizedHost === '') {
            return;
        }

        $knownHostsPath = $this->knownHostsPath();

        if (! is_file($knownHostsPath)) {
            return;
        }

        if (! is_writable($knownHostsPath)) {
            throw new RuntimeException('The SSH known_hosts file is not writable.');
        }

        $process = new Process([
            $this->sshKeygenBinary(),
            '-f',
            $knownHostsPath,
            '-R',
            $normalizedHost,
        ], $this->basePath());

        $process->run();

        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput()) !== ''
                ? trim($process->getErrorOutput())
                : sprintf('Failed to remove the SSH host key entry for %s from the managed known_hosts file.', $normalizedHost);

            throw new RuntimeException($message);
        }

        @chmod($knownHostsPath, 0600);
    }

    protected function knownHostsPath(): string
    {
        return storage_path('app/private/ssh/known_hosts');
    }

    protected function basePath(): string
    {
        return base_path();
    }

    protected function sshKeygenBinary(): string
    {
        return 'ssh-keygen';
    }
}
