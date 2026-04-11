<?php

namespace App\Filament\Resources\DockerProjects\Pages;

use App\Filament\Resources\DockerProjects\DockerProjectResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDockerProject extends ViewRecord
{
    protected static string $resource = DockerProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
