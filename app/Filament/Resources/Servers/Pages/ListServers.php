<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Provisioning\ProviderCatalog;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class ListServers extends ListRecords
{
    protected static string $resource = ServerResource::class;

    protected function getTablePollingInterval(): ?string
    {
        return '2s';
    }

    protected function getHeaderActions(): array
    {
        $actions = [];
        $canCreate = Filament::auth()->user()?->can('create', Server::class) ?? false;
        $providers = app(ProviderCatalog::class);

        foreach ($providers->implementedProviderKeys() as $providerKey) {
            $providerLabel = $providers->providerLabel($providerKey);
            $adoptUrl = ServerResource::adoptUrlForProvider($providerKey);
            $provisionUrl = ServerResource::provisionUrlForProvider($providerKey);

            if ($adoptUrl !== null) {
                $actions[] = Action::make('adopt'.Str::studly($providerKey).'Server')
                    ->label(sprintf('Adopt %s server', $providerLabel))
                    ->icon(Heroicon::OutlinedLink)
                    ->color('gray')
                    ->visible(fn (): bool => $canCreate)
                    ->url($adoptUrl);
            }

            if ($provisionUrl !== null) {
                $actions[] = Action::make('provision'.Str::studly($providerKey).'Server')
                    ->label(sprintf('Provision %s server', $providerLabel))
                    ->icon(Heroicon::OutlinedCloud)
                    ->color('gray')
                    ->visible(fn (): bool => $canCreate)
                    ->url($provisionUrl);
            }
        }

        $actions[] = CreateAction::make();

        return $actions;
    }
}
