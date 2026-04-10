<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Models\Server;
use App\Filament\Resources\Servers\ServerResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class EditServer extends EditRecord
{
    protected static string $resource = ServerResource::class;

    public function mount(int | string $record): void
    {
        parent::mount($record);

        if (! ServerResource::canEdit($this->getRecord())) {
            throw new AccessDeniedHttpException();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }
}
