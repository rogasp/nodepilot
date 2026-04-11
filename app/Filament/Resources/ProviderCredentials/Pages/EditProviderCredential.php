<?php

namespace App\Filament\Resources\ProviderCredentials\Pages;

use App\Domain\Provisioning\ProviderCredentialCatalog;
use App\Filament\Resources\ProviderCredentials\ProviderCredentialResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditProviderCredential extends EditRecord
{
    protected static string $resource = ProviderCredentialResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $secret = trim((string) ($data['provider_secret'] ?? ''));
        unset($data['provider_secret']);

        if ($secret === '') {
            $data['credentials_json'] = $this->record->credentials_json;

            return $data;
        }

        $data['credentials_json'] = app(ProviderCredentialCatalog::class)->payloadForSecret(
            $data['provider_key'] ?? $this->record->provider_key,
            $data['credential_type'] ?? $this->record->credential_type,
            $secret,
        );

        return $data;
    }
}
