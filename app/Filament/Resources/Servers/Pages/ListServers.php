<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListServers extends ListRecords
{
    protected static string $resource = ServerResource::class;

    protected function getTablePollingInterval(): ?string
    {
        return '2s';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('adoptHetznerServer')
                ->label('Adopt Hetzner server')
                ->icon(Heroicon::OutlinedLink)
                ->color('gray')
                ->visible(fn (): bool => Filament::auth()->user()?->can('create', Server::class) ?? false)
                ->url(ServerResource::getUrl('adopt-hetzner')),
            Action::make('provisionHetznerServer')
                ->label('Provision Hetzner server')
                ->icon(Heroicon::OutlinedCloud)
                ->color('gray')
                ->visible(fn (): bool => Filament::auth()->user()?->can('create', Server::class) ?? false)
                ->url(ServerResource::getUrl('provision-hetzner')),
            CreateAction::make(),
        ];
    }
}
