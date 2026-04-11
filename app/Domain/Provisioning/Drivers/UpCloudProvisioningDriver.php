<?php

namespace App\Domain\Provisioning\Drivers;

use App\Domain\Provisioning\AdoptableServerData;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ExistingServerAdoptionDriver;
use App\Domain\Provisioning\ProviderDriver;
use App\Domain\Provisioning\ProvisionedServerData;
use App\Domain\Provisioning\UpCloudApiClient;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class UpCloudProvisioningDriver implements ExistingServerAdoptionDriver, ProviderDriver
{
    public function __construct(private readonly UpCloudApiClient $client) {}

    public function key(): string
    {
        return 'upcloud';
    }

    public function capabilities(): array
    {
        return [
            'create_server',
            'adopt_existing_server',
            'list_servers',
            'delete_server',
            'list_regions',
            'list_instance_types',
            'list_images',
            'inject_ssh_key',
            'set_user_data',
        ];
    }

    /**
     * @return list<AdoptableServerData>
     */
    public function listServers(): array
    {
        $response = $this->client->get('/server');

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'existing server lookup'));
        }

        return array_map(
            fn (array $server): AdoptableServerData => $this->normalizeExistingServer($this->enrichListedServer($server)),
            $this->arrayItems(Arr::get($this->payload($response), 'servers.server', [])),
        );
    }

    public function adoptServer(string $providerServerId): ProvisionedServerData
    {
        return $this->normalizeExistingServer(
            $this->server($providerServerId, 'existing server adoption'),
        )->toProvisionedServerData('root');
    }

    public function createServer(array $input): ProvisionedServerData
    {
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'hostname' => ['required', 'string', 'max:128', 'regex:/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/'],
            'zone' => ['required', 'string', 'max:255'],
            'zone_label' => ['nullable', 'string', 'max:255'],
            'plan' => ['required', 'string', 'max:255'],
            'template' => ['required', 'string', 'max:255'],
            'image_name' => ['nullable', 'string', 'max:255'],
            'image_description' => ['nullable', 'string', 'max:255'],
            'ssh_user' => ['nullable', 'string', 'max:255'],
            'ssh_public_keys' => ['required', 'array', 'min:1'],
            'ssh_public_keys.*' => ['string', 'max:4096'],
            'labels' => ['nullable', 'array'],
            'user_data' => ['nullable', 'string'],
        ])->validate();

        $payload = [
            'server' => array_filter([
                'zone' => $validated['zone'],
                'title' => $validated['name'],
                'hostname' => Str::lower($validated['hostname']),
                'metadata' => 'yes',
                'plan' => $validated['plan'],
                'labels' => ($validated['labels'] ?? []) === [] ? null : [
                    'label' => array_values($validated['labels']),
                ],
                'storage_devices' => [
                    'storage_device' => [[
                        'action' => 'clone',
                        'storage' => $validated['template'],
                        'title' => sprintf('%s root disk', $validated['name']),
                    ]],
                ],
                'networking' => [
                    'interfaces' => [
                        'interface' => [
                            [
                                'type' => 'public',
                                'ip_addresses' => [
                                    'ip_address' => [[
                                        'family' => 'IPv4',
                                    ]],
                                ],
                            ],
                            [
                                'type' => 'utility',
                                'ip_addresses' => [
                                    'ip_address' => [[
                                        'family' => 'IPv4',
                                    ]],
                                ],
                            ],
                            [
                                'type' => 'public',
                                'ip_addresses' => [
                                    'ip_address' => [[
                                        'family' => 'IPv6',
                                    ]],
                                ],
                            ],
                        ],
                    ],
                ],
                'login_user' => [
                    'username' => $validated['ssh_user'] ?? 'root',
                    'ssh_keys' => [
                        'ssh_key' => array_values($validated['ssh_public_keys']),
                    ],
                ],
                'user_data' => $validated['user_data'] ?? null,
            ], fn (mixed $value): bool => $value !== null),
        ];

        $response = $this->client->post('/server', $payload);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'provisioning'));
        }

        $server = $response->json('server');

        if (! is_array($server)) {
            throw new ProvisioningException('UpCloud response did not include a valid server payload.');
        }

        $publicIpv4 = $this->ipAddress($server, 'public', 'IPv4');
        $publicIpv6 = $this->ipAddress($server, 'public', 'IPv6');
        $privateNetworks = $this->privateNetworks($server);
        $normalizedLabels = $this->labelsToMap(Arr::get($server, 'labels.label', []));

        $server['nodepilot'] = [
            'image_description' => $validated['image_description'] ?? $validated['image_name'] ?? null,
            'image_name' => $validated['image_name'] ?? null,
            'labels' => $normalizedLabels,
            'location_code' => $validated['zone'],
            'location_label' => $validated['zone_label'] ?? null,
            'public_ipv4' => $publicIpv4,
            'public_ipv6' => $publicIpv6,
        ];

        return new ProvisionedServerData(
            providerKey: $this->key(),
            providerServerId: (string) Arr::get($server, 'uuid'),
            serverName: (string) Arr::get($server, 'title', $validated['name']),
            preferredHost: $publicIpv4 ?? $publicIpv6,
            publicIpv4: $publicIpv4,
            publicIpv6: $publicIpv6,
            privateNetworks: $privateNetworks,
            defaultSshUser: $validated['ssh_user'] ?? 'root',
            region: $validated['zone'],
            image: $validated['image_name'] ?? $validated['image_description'] ?? null,
            instanceType: (string) Arr::get($server, 'plan', $validated['plan']),
            provisioningState: 'provisioned',
            providerMetadata: $server,
        );
    }

    private function normalizeExistingServer(array $server): AdoptableServerData
    {
        $server = $this->normalizeServerMetadata($server);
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
            return array_replace_recursive($server, $this->server($serverId, 'existing server inventory detail lookup'));
        } catch (ProvisioningException $exception) {
            Log::warning('UpCloud server adoption inventory detail lookup failed; falling back to list payload.', [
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
    private function normalizeServerMetadata(array $server): array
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
     * @return array<string, mixed>
     */
    private function server(string $providerServerId, string $action): array
    {
        $response = $this->client->get(sprintf('/server/%s', rawurlencode($providerServerId)));

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, $action));
        }

        $server = Arr::get($this->payload($response), 'server');

        if (! is_array($server)) {
            throw new ProvisioningException('UpCloud response did not include a valid existing server payload.');
        }

        return $server;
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

    /**
     * @param  list<array<string, mixed>>|array<string, mixed>  $labels
     * @return array<string, string>
     */
    private function labelsToMap(array $labels): array
    {
        $normalized = [];

        foreach ($this->arrayItems($labels) as $label) {
            $key = trim((string) ($label['key'] ?? ''));
            $value = trim((string) ($label['value'] ?? ''));

            if ($key === '') {
                continue;
            }

            $normalized[$key] = $value;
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
