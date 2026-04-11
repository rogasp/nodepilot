<?php

namespace App\Domain\Provisioning;

interface ProviderDriver
{
    public function key(): string;

    /**
     * Capabilities should use ProviderCapability::* constants.
     *
     * @return list<string>
     */
    public function capabilities(): array;

    /**
     * @param  array<string, mixed>  $input
     */
    public function createServer(array $input): ProvisionedServerData;
}
