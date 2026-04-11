<?php

namespace App\Filament\Resources\ProviderCredentials\Pages;

use App\Domain\Provisioning\ProviderCredentialCatalog;
use App\Filament\Resources\ProviderCredentials\ProviderCredentialResource;
use Filament\Resources\Pages\CreateRecord;

class CreateProviderCredential extends CreateRecord
{
    protected static string $resource = ProviderCredentialResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $secret = trim((string) ($data['provider_secret'] ?? ''));
        unset($data['provider_secret']);

        $data['credentials_json'] = app(ProviderCredentialCatalog::class)->payloadForSecret(
            $data['provider_key'] ?? null,
            $data['credential_type'] ?? null,
            $secret,
        );

        return $data;
    }
}
