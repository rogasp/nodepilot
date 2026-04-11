<?php

namespace App\Filament\Resources\SshKeys\Pages;

use App\Filament\Resources\SshKeys\SshKeyResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewSshKey extends ViewRecord
{
    protected static string $resource = SshKeyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            SshKeyResource::deleteAction(),
        ];
    }
}
