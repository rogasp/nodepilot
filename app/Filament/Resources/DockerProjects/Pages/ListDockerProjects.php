<?php

namespace App\Filament\Resources\DockerProjects\Pages;

use App\Filament\Resources\DockerProjects\DockerProjectResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDockerProjects extends ListRecords
{
    protected static string $resource = DockerProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
