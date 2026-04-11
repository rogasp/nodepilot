<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;

class ProviderRegistry
{
    /**
     * @param  iterable<ProviderDriver>  $drivers
     */
    public function __construct(private iterable $drivers) {}

    public function driver(string $providerKey): ProviderDriver
    {
        foreach ($this->drivers as $driver) {
            if ($driver->key() === $providerKey) {
                return $driver;
            }
        }

        throw new ProvisioningException(sprintf('No provisioning driver is registered for [%s].', $providerKey));
    }
}
