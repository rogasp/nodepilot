<?php

namespace App\Domain\Provisioning\Drivers;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ProviderCredentialResolver;
use App\Domain\Provisioning\ProviderDriver;
use App\Domain\Provisioning\ProvisionedServerData;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class HetznerCloudProvisioningDriver implements ProviderDriver
{
    public function __construct(private ProviderCredentialResolver $credentialResolver) {}

    public function key(): string
    {
        return 'hetzner_cloud';
    }

    public function capabilities(): array
    {
        return [
            'create_server',
            'list_regions',
            'list_instance_types',
            'list_images',
            'inject_ssh_key',
            'attach_private_network',
            'set_user_data',
        ];
    }

    public function createServer(array $input): ProvisionedServerData
    {
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'server_type' => ['required', 'string', 'max:255'],
            'image' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'datacenter' => ['nullable', 'string', 'max:255'],
            'ssh_user' => ['nullable', 'string', 'max:255'],
            'ssh_keys' => ['nullable', 'array'],
            'ssh_keys.*' => ['string', 'max:255'],
            'networks' => ['nullable', 'array'],
            'networks.*' => ['integer'],
            'user_data' => ['nullable', 'string'],
            'labels' => ['nullable', 'array'],
        ])->after(function ($validator) use ($input): void {
            $location = trim((string) ($input['location'] ?? ''));
            $datacenter = trim((string) ($input['datacenter'] ?? ''));

            if ($location === '' && $datacenter === '') {
                $validator->errors()->add('location', 'Either a Hetzner location or datacenter is required.');
            }
        })->validate();

        $credentials = $this->credentialResolver->credentials($this->key());
        $token = trim((string) ($credentials['token'] ?? ''));

        if ($token === '') {
            throw new ProvisioningException('The active Hetzner Cloud credential does not contain an API token.');
        }

        $payload = array_filter([
            'name' => $validated['name'],
            'server_type' => $validated['server_type'],
            'image' => $validated['image'],
            'location' => $validated['location'] ?? null,
            'datacenter' => $validated['datacenter'] ?? null,
            'ssh_keys' => $validated['ssh_keys'] ?? null,
            'networks' => $validated['networks'] ?? null,
            'user_data' => $validated['user_data'] ?? null,
            'labels' => $validated['labels'] ?? null,
            'start_after_create' => true,
        ], fn ($value): bool => $value !== null);

        $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
            ->acceptJson()
            ->withToken($token)
            ->asJson()
            ->post('/servers', $payload);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response));
        }

        $server = $response->json('server');

        if (! is_array($server)) {
            throw new ProvisioningException('Hetzner Cloud response did not include a valid server payload.');
        }

        $publicIpv4 = Arr::get($server, 'public_net.ipv4.ip');
        $publicIpv6 = Arr::get($server, 'public_net.ipv6.ip');
        $privateNetworks = collect(Arr::get($server, 'private_net', []))
            ->pluck('ip')
            ->filter(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            ->values()
            ->all();

        $region = Arr::get($server, 'datacenter.location.name')
            ?? Arr::get($server, 'location.name')
            ?? ($validated['location'] ?? null)
            ?? ($validated['datacenter'] ?? null);

        return new ProvisionedServerData(
            providerKey: $this->key(),
            providerServerId: (string) Arr::get($server, 'id'),
            serverName: (string) Arr::get($server, 'name', $validated['name']),
            preferredHost: is_string($publicIpv4) && $publicIpv4 !== '' ? $publicIpv4 : (is_string($publicIpv6) && $publicIpv6 !== '' ? $publicIpv6 : null),
            publicIpv4: is_string($publicIpv4) && $publicIpv4 !== '' ? $publicIpv4 : null,
            publicIpv6: is_string($publicIpv6) && $publicIpv6 !== '' ? $publicIpv6 : null,
            privateNetworks: $privateNetworks,
            defaultSshUser: $validated['ssh_user'] ?? 'root',
            region: is_string($region) && $region !== '' ? $region : null,
            image: is_string(Arr::get($server, 'image.name')) ? Arr::get($server, 'image.name') : $validated['image'],
            instanceType: is_string(Arr::get($server, 'server_type.name')) ? Arr::get($server, 'server_type.name') : $validated['server_type'],
            provisioningState: 'provisioned',
            providerMetadata: $server,
        );
    }

    private function failureMessage($response): string
    {
        $message = Arr::get($response->json(), 'error.message');

        if (is_string($message) && trim($message) !== '') {
            return sprintf('Hetzner Cloud provisioning failed: %s', trim($message));
        }

        return sprintf('Hetzner Cloud provisioning failed with HTTP %d.', $response->status());
    }
}