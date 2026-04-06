<?php

namespace App\Domain\Ssh;

use RuntimeException;
use Symfony\Component\Process\Process;

class SshKeyProvisioner
{
    /**
     * @return array<string, mixed>
     */
    public function generate(string $slug, string $algorithm): array
    {
        $directory = storage_path('app/private/managed-ssh-keys');

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create managed SSH key directory.');
        }

        $privateKeyPath = $directory . DIRECTORY_SEPARATOR . $slug;
        $publicKeyPath = $privateKeyPath . '.pub';

        if (file_exists($privateKeyPath) || file_exists($publicKeyPath)) {
            throw new RuntimeException('A managed SSH key already exists for this slug.');
        }

        $comment = sprintf('nodepilot:%s', $slug);
        $command = match ($algorithm) {
            'rsa' => ['ssh-keygen', '-t', 'rsa', '-b', '4096', '-N', '', '-C', $comment, '-f', $privateKeyPath],
            'ecdsa' => ['ssh-keygen', '-t', 'ecdsa', '-b', '521', '-N', '', '-C', $comment, '-f', $privateKeyPath],
            default => ['ssh-keygen', '-t', 'ed25519', '-N', '', '-C', $comment, '-f', $privateKeyPath],
        };

        $process = new Process($command, base_path());
        $process->mustRun();

        @chmod($privateKeyPath, 0600);
        @chmod($publicKeyPath, 0644);

        $fingerprintProcess = new Process(['ssh-keygen', '-lf', $publicKeyPath, '-E', 'sha256'], base_path());
        $fingerprintProcess->mustRun();

        $fingerprintOutput = trim($fingerprintProcess->getOutput());
        $fingerprintParts = preg_split('/\s+/', $fingerprintOutput) ?: [];
        $fingerprint = $fingerprintParts[1] ?? null;

        if (! $fingerprint) {
            throw new RuntimeException('Unable to determine the generated SSH key fingerprint.');
        }

        $publicKey = trim((string) file_get_contents($publicKeyPath));

        if ($publicKey === '') {
            throw new RuntimeException('Unable to read the generated public SSH key.');
        }

        return [
            'fingerprint' => $fingerprint,
            'public_key' => $publicKey,
            'private_key_reference' => 'app/private/managed-ssh-keys/'.$slug,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
        ];
    }
}
