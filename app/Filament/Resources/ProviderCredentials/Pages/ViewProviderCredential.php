<?php

namespace App\Filament\Resources\ProviderCredentials\Pages;

use App\Filament\Resources\ProviderCredentials\ProviderCredentialResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewProviderCredential extends ViewRecord
{
    protected static string $resource = ProviderCredentialResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
