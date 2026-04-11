<?php

namespace App\Filament\Resources\SshKeys\Pages;

use App\Filament\Resources\SshKeys\SshKeyResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditSshKey extends EditRecord
{
    protected static string $resource = SshKeyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            SshKeyResource::deleteAction(),
        ];
    }
}
