<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

class UpCloudProjectService implements ProviderProjectService
{
    public function __construct(
        private readonly UpCloudApiClient $client,
        private readonly UpCloudLabelBuilder $labelBuilder,
    ) {}

    public function key(): string
    {
        return 'upcloud';
    }

    /**
     * @return list<AdoptableServerData>
     */
    public function listServers(): array
    {
        $response = $this->client->get('/server');

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server inventory sync'));
        }

        return array_map(
            fn (array $server): AdoptableServerData => $this->normalizeInventoryServer($this->enrichListedServer($server)),
            $this->arrayItems(Arr::get($this->payload($response), 'servers.server', [])),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchServerMetadata(string $serverId): array
    {
        return $this->hydrateServerMetadata($this->server($serverId));
    }

    public function startServer(string $serverId): void
    {
        $response = $this->client->post(sprintf('/server/%s/start', rawurlencode($serverId)), [
            'server' => [
                'start_type' => 'async',
            ],
        ]);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server start'));
        }
    }

    public function stopServer(string $serverId): void
    {
        $response = $this->client->post(sprintf('/server/%s/stop', rawurlencode($serverId)), [
            'stop_server' => [
                'stop_type' => 'soft',
                'timeout' => '60',
            ],
        ]);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server stop'));
        }
    }

    public function restartServer(string $serverId): void
    {
        $response = $this->client->post(sprintf('/server/%s/restart', rawurlencode($serverId)), [
            'restart_server' => [
                'stop_type' => 'soft',
                'timeout' => '60',
                'timeout_action' => 'ignore',
            ],
        ]);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server restart'));
        }
    }

    public function deleteServer(string $serverId): void
    {
        $server = $this->server($serverId);
        $state = $this->normalizeState($server['state'] ?? '');

        if ($state === 'started') {
            $response = $this->client->post(sprintf('/server/%s/stop', rawurlencode($serverId)), [
                'stop_server' => [
                    'stop_type' => 'soft',
                    'timeout' => '60',
                ],
            ]);

            if ($response->failed()) {
                throw new ProvisioningException($this->failureMessage($response, 'server stop before deletion'));
            }

            $this->waitUntilStopped($serverId);
        } elseif ($state !== 'stopped') {
            $this->waitUntilStopped($serverId);
        }

        $response = $this->client->delete(sprintf('/server/%s?storages=1&backups=delete', rawurlencode($serverId)));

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
        $labels = $this->labelsToMap(Arr::get($server, 'labels.label', []));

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
        $existingServer = $this->server($serverId);

        $response = $this->client->put(sprintf('/server/%s', rawurlencode($serverId)), [
            'server' => [
                'labels' => [
                    'label' => $this->labelBuilder->labelBlocks($labels),
                ],
            ],
        ]);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server label sync'));
        }

        $server = Arr::get($this->payload($response), 'server');

        if (! is_array($server)) {
            $server = array_replace_recursive($existingServer, [
                'labels' => [
                    'label' => $this->labelBuilder->labelBlocks($labels),
                ],
            ]);

            return $this->hydrateServerMetadata($server);
        }

        return $this->hydrateServerMetadata(array_replace_recursive($existingServer, $server));
    }

    /**
     * @return array<string, mixed>
     */
    private function server(string $serverId): array
    {
        $response = $this->client->get(sprintf('/server/%s', rawurlencode($serverId)));

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server lookup'));
        }

        $server = Arr::get($this->payload($response), 'server');

        if (! is_array($server)) {
            throw new ProvisioningException('UpCloud server lookup did not return a valid server payload.');
        }

        return $server;
    }

    private function normalizeInventoryServer(array $server): AdoptableServerData
    {
        $server = $this->hydrateServerMetadata($server);
        $publicIpv4 = $this->ipAddress($server, 'public', 'IPv4');
        $publicIpv6 = $this->ipAddress($server, 'public', 'IPv6');
        $region = Arr::get($server, 'zone');

        return new AdoptableServerData(
            providerKey: $this->key(),
            providerServerId: (string) Arr::get($server, 'uuid'),
            serverName: (string) Arr::get($server, 'title', 'Unnamed server'),
            preferredHost: $publicIpv4 ?? $publicIpv6,
            publicIpv4: $publicIpv4,
            publicIpv6: $publicIpv6,
            privateNetworks: $this->privateNetworks($server),
            region: is_string($region) && trim($region) !== '' ? trim($region) : null,
            image: is_string(Arr::get($server, 'nodepilot.image_name')) ? Arr::get($server, 'nodepilot.image_name') : null,
            instanceType: is_string(Arr::get($server, 'plan')) ? Arr::get($server, 'plan') : null,
            status: is_string(Arr::get($server, 'state')) ? Arr::get($server, 'state') : null,
            providerMetadata: $server,
        );
    }

    /**
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>
     */
    private function enrichListedServer(array $server): array
    {
        $serverId = trim((string) Arr::get($server, 'uuid'));

        if ($serverId === '') {
            return $server;
        }

        try {
            return array_replace_recursive($server, $this->server($serverId));
        } catch (ProvisioningException $exception) {
            Log::warning('UpCloud server inventory detail lookup failed; falling back to list payload.', [
                'provider' => $this->key(),
                'provider_server_id' => $serverId,
                'exception_message' => $exception->getMessage(),
            ]);

            return $server;
        }
    }

    /**
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>
     */
    private function hydrateServerMetadata(array $server): array
    {
        $imageName = $this->imageName($server);

        $server['nodepilot'] = [
            'image_description' => Arr::get($server, 'nodepilot.image_description') ?? $imageName,
            'image_name' => $imageName,
            'labels' => $this->labelsToMap(Arr::get($server, 'labels.label', [])),
            'location_code' => Arr::get($server, 'zone'),
            'public_ipv4' => $this->ipAddress($server, 'public', 'IPv4'),
            'public_ipv6' => $this->ipAddress($server, 'public', 'IPv6'),
        ];

        return $server;
    }

    private function ipAddress(array $server, string $interfaceType, string $family): ?string
    {
        $networkingInterface = collect($this->networkingInterfaces($server))
            ->first(fn (array $interface): bool => ($interface['type'] ?? null) === $interfaceType && $this->extractInterfaceAddress($interface, $family) !== null);

        if (is_array($networkingInterface)) {
            return $this->extractInterfaceAddress($networkingInterface, $family);
        }

        $ipAddress = collect($this->ipAddresses($server))
            ->first(fn (array $ip): bool => ($ip['access'] ?? null) === strtolower($interfaceType) && ($ip['family'] ?? null) === $family);

        if (! is_array($ipAddress)) {
            return null;
        }

        $address = $ipAddress['address'] ?? null;

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }

    private function imageName(array $server): ?string
    {
        $candidates = [
            Arr::get($server, 'nodepilot.image_name'),
            Arr::get($server, 'nodepilot.image_description'),
            Arr::get($server, 'storage_devices.storage_device.0.title'),
            Arr::get($server, 'storage_devices.storage_device.title'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function privateNetworks(array $server): array
    {
        return collect($this->networkingInterfaces($server))
            ->filter(fn (array $interface): bool => ($interface['type'] ?? null) === 'private')
            ->map(fn (array $interface): ?string => $this->extractInterfaceAddress($interface, 'IPv4'))
            ->filter(fn (?string $address): bool => is_string($address) && $address !== '')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function networkingInterfaces(array $server): array
    {
        return $this->arrayItems(Arr::get($server, 'networking.interfaces.interface', []));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ipAddresses(array $server): array
    {
        return $this->arrayItems(Arr::get($server, 'ip_addresses.ip_address', Arr::get($server, 'ip_addresses', [])));
    }

    private function extractInterfaceAddress(array $interface, string $family): ?string
    {
        $ipAddress = collect($this->arrayItems(Arr::get($interface, 'ip_addresses.ip_address', [])))
            ->first(fn (array $ip): bool => ($ip['family'] ?? null) === $family);

        if (! is_array($ipAddress)) {
            return null;
        }

        $address = $ipAddress['address'] ?? null;

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }

    private function waitUntilStopped(string $serverId): void
    {
        $waitSeconds = max(10, (int) config('services.upcloud.delete_wait_timeout', 120));
        $pollIntervalMicroseconds = 2_000_000;
        $maxAttempts = max(1, (int) ceil($waitSeconds / 2));
        $lastState = 'unknown';

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $state = $this->normalizeState($this->server($serverId)['state'] ?? '');
            $lastState = $state !== '' ? $state : 'unknown';

            if ($state === 'stopped') {
                return;
            }

            usleep($pollIntervalMicroseconds);
        }

        throw new ProvisioningException(sprintf(
            'UpCloud server deletion requires the server to stop first, but it did not reach stopped state in time. Last known state: %s.',
            $lastState,
        ));
    }

    private function normalizeState(mixed $state): string
    {
        return strtolower(trim((string) $state));
    }

    /**
     * @param  list<array<string, mixed>>|array<string, mixed>  $labels
     * @return array<string, string>
     */
    private function labelsToMap(array $labels): array
    {
        $normalized = [];

        foreach ($this->arrayItems($labels) as $label) {
            $key = trim((string) ($label['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $normalized[$key] = trim((string) ($label['value'] ?? ''));
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function arrayItems(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        if (Arr::isAssoc($value)) {
            return [$value];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    private function failureMessage($response, string $action): string
    {
        $payload = $this->payload($response);
        $message = Arr::get($payload, 'error.error_message')
            ?? Arr::get($payload, 'error.message')
            ?? Arr::get($payload, 'error_message');

        if (is_string($message) && trim($message) !== '') {
            return sprintf('UpCloud %s failed: %s', $action, trim($message));
        }

        $body = trim((string) $response->body());

        if ($body !== '') {
            $body = preg_replace('/\s+/', ' ', $body) ?? $body;
            $body = mb_substr($body, 0, 200);

            return sprintf('UpCloud %s failed with HTTP %d. Response body: %s', $action, $response->status(), $body);
        }

        return sprintf('UpCloud %s failed with HTTP %d.', $action, $response->status());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload($response): array
    {
        try {
            $payload = $response->json();
        } catch (Throwable) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }
}
