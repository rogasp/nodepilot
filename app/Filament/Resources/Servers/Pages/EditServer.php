<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Filament\Resources\Servers\ServerResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditServer extends EditRecord
{
    protected static string $resource = ServerResource::class;

    /**
     * @var array<string, string>|null
     */
    public ?array $inlineGeneratedSshKeyReveal = null;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }
}
