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
        $directory = storage_path('app/private/ssh-key-staging');

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create SSH key staging directory.');
        }

        $privateKeyPath = $directory . DIRECTORY_SEPARATOR . sprintf('%s-%s', $slug, bin2hex(random_bytes(8)));
        $publicKeyPath = $privateKeyPath . '.pub';

        $comment = sprintf('nodepilot:%s', $slug);
        $command = match ($algorithm) {
            'rsa' => ['ssh-keygen', '-t', 'rsa', '-b', '4096', '-N', '', '-C', $comment, '-f', $privateKeyPath],
            'ecdsa' => ['ssh-keygen', '-t', 'ecdsa', '-b', '521', '-N', '', '-C', $comment, '-f', $privateKeyPath],
            default => ['ssh-keygen', '-t', 'ed25519', '-N', '', '-C', $comment, '-f', $privateKeyPath],
        };

        try {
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
            $privateKey = trim((string) file_get_contents($privateKeyPath));

            if ($publicKey === '') {
                throw new RuntimeException('Unable to read the generated public SSH key.');
            }

            if ($privateKey === '') {
                throw new RuntimeException('Unable to read the generated private SSH key.');
            }

            return [
                'fingerprint' => $fingerprint,
                'public_key' => $publicKey,
                'private_key' => $privateKey,
                'generated_by_system' => true,
            ];
        } finally {
            @unlink($privateKeyPath);
            @unlink($publicKeyPath);
        }
    }
}
