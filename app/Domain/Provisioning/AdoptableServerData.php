<?php

namespace App\Domain\Provisioning;

readonly class AdoptableServerData
{
    /**
     * @param  list<string>  $privateNetworks
     * @param  array<string, mixed>  $providerMetadata
     */
    public function __construct(
        public string $providerKey,
        public string $providerServerId,
        public string $serverName,
        public ?string $preferredHost,
        public ?string $publicIpv4,
        public ?string $publicIpv6,
        public array $privateNetworks,
        public ?string $region,
        public ?string $image,
        public ?string $instanceType,
        public ?string $status,
        public array $providerMetadata,
    ) {}

    public function toProvisionedServerData(?string $defaultSshUser = null): ProvisionedServerData
    {
        return new ProvisionedServerData(
            providerKey: $this->providerKey,
            providerServerId: $this->providerServerId,
            serverName: $this->serverName,
            preferredHost: $this->preferredHost,
            publicIpv4: $this->publicIpv4,
            publicIpv6: $this->publicIpv6,
            privateNetworks: $this->privateNetworks,
            defaultSshUser: $defaultSshUser,
            region: $this->region,
            image: $this->image,
            instanceType: $this->instanceType,
            provisioningState: 'existing',
            providerMetadata: $this->providerMetadata,
        );
    }
}
