<?php

namespace App\Domain\Provisioning\Drivers;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ProviderDriver;
use App\Domain\Provisioning\ProvisionedServerData;
use App\Domain\Provisioning\UpCloudApiClient;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Throwable;

class UpCloudProvisioningDriver implements ProviderDriver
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
            'delete_server',
            'list_regions',
            'list_instance_types',
            'list_images',
            'inject_ssh_key',
            'set_user_data',
        ];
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