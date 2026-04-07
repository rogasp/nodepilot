<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Models\SshKey;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

class HetznerCloudProjectService
{
    public function __construct(private ProviderCredentialResolver $credentialResolver) {}

    public function ensureSshKeyExists(SshKey $sshKey): void
    {
        $publicKey = trim((string) $sshKey->public_key);

        if ($publicKey === '') {
            throw new ProvisioningException('The selected Nodepilot SSH key does not contain a public key, so Nodepilot cannot sync it to Hetzner.');
        }

        $existingKey = collect($this->sshKeys())
            ->first(fn (array $remoteKey): bool => $this->matchesRemoteSshKey($remoteKey, $sshKey));

        if (is_array($existingKey)) {
            return;
        }

        $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
            ->acceptJson()
            ->withToken($this->apiToken())
            ->asJson()
            ->post('/ssh_keys', [
                'name' => $this->remoteSshKeyName($sshKey),
                'public_key' => $publicKey,
            ]);

        if ($response->failed()) {
            if ($this->isUniquenessConflict($response) && $this->remoteKeyExists($sshKey)) {
                return;
            }

            throw new ProvisioningException($this->failureMessage($response, 'SSH key sync'));
        }

        if (! is_array($response->json('ssh_key'))) {
            throw new ProvisioningException('Hetzner SSH key sync did not return a valid SSH key payload.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function sshKeys(): array
    {
        $sshKeys = [];
        $page = 1;

        do {
            $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
                ->acceptJson()
                ->withToken($this->apiToken())
                ->get('/ssh_keys', [
                    'page' => $page,
                    'per_page' => 50,
                ]);

            if ($response->failed()) {
                throw new ProvisioningException($this->failureMessage($response, 'SSH key lookup'));
            }

            $payload = $response->json();
            $sshKeys = [
                ...$sshKeys,
                ...array_values(array_filter(Arr::get($payload, 'ssh_keys', []), 'is_array')),
            ];

            $page = Arr::get($payload, 'meta.pagination.next_page');
        } while (is_int($page));

        return $sshKeys;
    }

    /**
     * @param  array<string, mixed>  $remoteKey
     */
    protected function matchesRemoteSshKey(array $remoteKey, SshKey $sshKey): bool
    {
        $remoteFingerprint = strtolower(trim((string) ($remoteKey['fingerprint'] ?? '')));
        $localFingerprint = strtolower(trim((string) $sshKey->fingerprint));

        if ($remoteFingerprint !== '' && $localFingerprint !== '' && $remoteFingerprint === $localFingerprint) {
            return true;
        }

        return $this->normalizePublicKey((string) ($remoteKey['public_key'] ?? '')) === $this->normalizePublicKey((string) $sshKey->public_key);
    }

    protected function normalizePublicKey(string $publicKey): string
    {
        $normalized = preg_replace('/\s+/', ' ', trim($publicKey)) ?? '';
        $parts = explode(' ', $normalized);

        if (count($parts) < 2) {
            return $normalized;
        }

        return sprintf('%s %s', $parts[0], $parts[1]);
    }

    protected function remoteKeyExists(SshKey $sshKey): bool
    {
        return collect($this->sshKeys())
            ->contains(fn (array $remoteKey): bool => $this->matchesRemoteSshKey($remoteKey, $sshKey));
    }

    protected function isUniquenessConflict($response): bool
    {
        $message = strtolower(trim((string) Arr::get($response->json(), 'error.message')));

        return $message !== '' && str_contains($message, 'not unique');
    }

    protected function remoteSshKeyName(SshKey $sshKey): string
    {
        $slug = trim((string) $sshKey->slug);

        if ($slug === '') {
            $slug = trim((string) $sshKey->name);
        }

        return substr(sprintf('nodepilot-%s', $slug), 0, 255);
    }

    protected function apiToken(): string
    {
        $token = trim((string) ($this->credentialResolver->credentials('hetzner_cloud')['token'] ?? ''));

        if ($token === '') {
            throw new ProvisioningException('The active Hetzner Cloud credential does not contain an API token.');
        }

        return $token;
    }

    protected function failureMessage($response, string $action): string
    {
        $message = Arr::get($response->json(), 'error.message');

        if (is_string($message) && trim($message) !== '') {
            return sprintf('Hetzner %s failed: %s', $action, trim($message));
        }

        return sprintf('Hetzner %s failed with HTTP %d.', $action, $response->status());
    }
}