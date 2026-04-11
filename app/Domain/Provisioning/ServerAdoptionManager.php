<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;

class ServerAdoptionManager
{
    public function __construct(private ProviderRegistry $registry) {}

    /**
     * @return list<AdoptableServerData>
     */
    public function listServers(string $providerKey): array
    {
        return $this->driver($providerKey)->listServers();
    }

    public function adoptServer(string $providerKey, string $providerServerId): ProvisionedServerData
    {
        return $this->driver($providerKey)->adoptServer($providerServerId);
    }

    private function driver(string $providerKey): ExistingServerAdoptionDriver
    {
        $driver = $this->registry->driver($providerKey);

        if ($driver instanceof ExistingServerAdoptionDriver) {
            return $driver;
        }

        throw new ProvisioningException(sprintf('Provider [%s] does not support existing server adoption.', $providerKey));
    }
}
