<?php

namespace App\Domain\Provisioning;

interface ExistingServerAdoptionDriver
{
    /**
     * @return list<AdoptableServerData>
     */
    public function listServers(): array;

    public function adoptServer(string $providerServerId): ProvisionedServerData;
}
