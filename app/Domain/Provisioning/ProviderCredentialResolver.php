<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Models\ProviderCredential;

class ProviderCredentialResolver
{
    public function active(string $providerKey): ProviderCredential
    {
        $credential = ProviderCredential::query()
            ->where('provider_key', $providerKey)
            ->where('is_active', true)
            ->orderBy('name')
            ->first();

        if (! $credential instanceof ProviderCredential) {
            throw new ProvisioningException(sprintf('No active provider credential is configured for [%s].', $providerKey));
        }

        return $credential;
    }

    public function credentials(string $providerKey): array
    {
        $credential = $this->active($providerKey);

        return is_array($credential->credentials_json) ? $credential->credentials_json : [];
    }
}
