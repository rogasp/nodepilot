<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Models\SshKey;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Throwable;

class HetznerCloudProjectService implements ProviderProjectService
{
    public function __construct(
        private ProviderCredentialResolver $credentialResolver,
        private readonly HetznerServerLabelBuilder $labelBuilder,
    ) {}

    public function key(): string
    {
        return 'hetzner_cloud';
    }

    /**
     * @return list<AdoptableServerData>
     */
    public function listServers(): array
    {
        $servers = [];
        $page = 1;

        do {
            $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
                ->acceptJson()
                ->withToken($this->apiToken())
                ->get('/servers', [
                    'page' => $page,
                    'per_page' => 50,
                ]);

            if ($response->failed()) {
                throw new ProvisioningException($this->failureMessage($response, 'server inventory sync'));
            }

            $payload = $this->payload($response);

            if ($payload === []) {
                throw new ProvisioningException('Hetzner server inventory sync returned an invalid response payload.');
            }

            $servers = [
                ...$servers,
                ...array_values(array_filter(Arr::get($payload, 'servers', []), 'is_array')),
            ];

            $page = Arr::get($payload, 'meta.pagination.next_page');
        } while (is_int($page));

        return array_map(fn (array $server): AdoptableServerData => $this->normalizeInventoryServer($server), $servers);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchServerMetadata(string $serverId): array
    {
        return $this->server($serverId);
    }

    public function startServer(string $serverId): void
    {
        $this->triggerServerAction($serverId, 'poweron', 'server start');
    }

    public function stopServer(string $serverId): void
    {
        $this->triggerServerAction($serverId, 'shutdown', 'server stop');
    }

    public function restartServer(string $serverId): void
    {
        $this->triggerServerAction($serverId, 'reboot', 'server restart');
    }

    public function deleteServer(string $serverId): void
    {
        $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
            ->acceptJson()
            ->withToken($this->apiToken())
            ->delete(sprintf('/servers/%s', rawurlencode($serverId)));

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server deletion'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function clearNodepilotLabels(string $serverId): array
    {
        $server = $this->server($serverId);
        $labels = $server['labels'] ?? [];

        if (! is_array($labels)) {
            $labels = [];
        }

        return $this->syncServerLabels(
            $serverId,
            $this->labelBuilder->removeNodepilotLabels($labels),
        );
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    public function syncServerLabels(string $serverId, array $labels): array
    {
        $serializedLabels = $labels === [] ? new \stdClass() : $labels;

        $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
            ->acceptJson()
            ->withToken($this->apiToken())
            ->asJson()
            ->put(sprintf('/servers/%s', rawurlencode($serverId)), [
                'labels' => $serializedLabels,
            ]);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server label sync'));
        }

        $server = Arr::get($this->payload($response), 'server');

        if (! is_array($server)) {
            return [
                'id' => $serverId,
                'labels' => $labels,
            ];
        }

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    public function ensureSshKeyExists(SshKey $sshKey): array
    {
        $publicKey = trim((string) $sshKey->public_key);

        if ($publicKey === '') {
            throw new ProvisioningException('The selected Nodepilot SSH key does not contain a public key, so Nodepilot cannot sync it to Hetzner.');
        }

        $existingKey = collect($this->sshKeys())
            ->first(fn (array $remoteKey): bool => $this->matchesRemoteSshKey($remoteKey, $sshKey));

        if (is_array($existingKey)) {
            return $existingKey;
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
            if ($this->isUniquenessConflict($response)) {
                $existingKey = $this->findRemoteKey($sshKey);

                if (is_array($existingKey)) {
                    return $existingKey;
                }
            }

            throw new ProvisioningException($this->failureMessage($response, 'SSH key sync'));
        }

        $createdKey = $response->json('ssh_key');

        if (! is_array($createdKey)) {
            throw new ProvisioningException('Hetzner SSH key sync did not return a valid SSH key payload.');
        }

        return $createdKey;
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

            $payload = $this->payload($response);

            if ($payload === []) {
                throw new ProvisioningException('Hetzner SSH key lookup returned an invalid response payload.');
            }

            $sshKeys = [
                ...$sshKeys,
                ...array_values(array_filter(Arr::get($payload, 'ssh_keys', []), 'is_array')),
            ];

            $page = Arr::get($payload, 'meta.pagination.next_page');
        } while (is_int($page));

        return $sshKeys;
    }

    /**
     * @return array<string, mixed>
     */
    protected function server(string $serverId): array
    {
        $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
            ->acceptJson()
            ->withToken($this->apiToken())
            ->get(sprintf('/servers/%s', rawurlencode($serverId)));

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server lookup'));
        }

        $server = Arr::get($this->payload($response), 'server');

        if (! is_array($server)) {
            throw new ProvisioningException('Hetzner server lookup did not return a valid server payload.');
        }

        return $server;
    }

    private function normalizeInventoryServer(array $server): AdoptableServerData
    {
        $publicIpv4 = Arr::get($server, 'public_net.ipv4.ip');
        $publicIpv6 = Arr::get($server, 'public_net.ipv6.ip');
        $privateNetworks = collect(Arr::get($server, 'private_net', []))
            ->pluck('ip')
            ->filter(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            ->values()
            ->all();

        $region = Arr::get($server, 'datacenter.location.name')
            ?? Arr::get($server, 'location.name')
            ?? Arr::get($server, 'datacenter.name');

        return new AdoptableServerData(
            providerKey: $this->key(),
            providerServerId: (string) Arr::get($server, 'id'),
            serverName: (string) Arr::get($server, 'name', 'Unnamed server'),
            preferredHost: is_string($publicIpv4) && $publicIpv4 !== '' ? $publicIpv4 : (is_string($publicIpv6) && $publicIpv6 !== '' ? $publicIpv6 : null),
            publicIpv4: is_string($publicIpv4) && $publicIpv4 !== '' ? $publicIpv4 : null,
            publicIpv6: is_string($publicIpv6) && $publicIpv6 !== '' ? $publicIpv6 : null,
            privateNetworks: $privateNetworks,
            region: is_string($region) && $region !== '' ? $region : null,
            image: is_string(Arr::get($server, 'image.name')) ? Arr::get($server, 'image.name') : null,
            instanceType: is_string(Arr::get($server, 'server_type.name')) ? Arr::get($server, 'server_type.name') : null,
            status: is_string(Arr::get($server, 'status')) ? Arr::get($server, 'status') : null,
            providerMetadata: $server,
        );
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

    /**
     * @return array<string, mixed>|null
     */
    protected function findRemoteKey(SshKey $sshKey): ?array
    {
        $remoteKey = collect($this->sshKeys())
            ->first(fn (array $remoteKey): bool => $this->matchesRemoteSshKey($remoteKey, $sshKey));

        return is_array($remoteKey) ? $remoteKey : null;
    }

    protected function isUniquenessConflict($response): bool
    {
        $message = strtolower(trim((string) Arr::get($this->payload($response), 'error.message')));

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

    private function triggerServerAction(string $serverId, string $endpoint, string $action): void
    {
        $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
            ->acceptJson()
            ->withToken($this->apiToken())
            ->post(sprintf('/servers/%s/actions/%s', rawurlencode($serverId), $endpoint));

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, $action));
        }
    }

    protected function failureMessage($response, string $action): string
    {
        $payload = $this->payload($response);
        $message = Arr::get($payload, 'error.message');

        if (is_string($message) && trim($message) !== '') {
            return sprintf('Hetzner %s failed: %s', $action, trim($message));
        }

        $body = trim((string) $response->body());

        if ($body !== '') {
            $body = preg_replace('/\s+/', ' ', $body) ?? $body;
            $body = mb_substr($body, 0, 200);

            return sprintf('Hetzner %s failed with HTTP %d. Response body: %s', $action, $response->status(), $body);
        }

        return sprintf('Hetzner %s failed with HTTP %d.', $action, $response->status());
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload($response): array
    {
        try {
            $payload = $response->json();
        } catch (Throwable) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }
}