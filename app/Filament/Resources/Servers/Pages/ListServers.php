<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Provisioning\AdoptDiscoveredProviderServerService;
use App\Domain\Provisioning\DiscoveredProviderServerRegistry;
use App\Domain\Provisioning\ProviderCatalog;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\DiscoveredProviderServer;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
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

        if ($canCreate && $this->pendingDiscoveredServerCount() > 0) {
            $actions[] = Action::make('reviewDiscoveredServers')
                ->label(sprintf('You have %d discovered servers', $this->pendingDiscoveredServerCount()))
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->modalHeading('Discovered Servers Waiting For Review')
                ->modalSubmitAction(false)
                ->modalContent(fn () => view('filament.resources.servers.pages.discovered-servers-modal', [
                    'servers' => $this->pendingDiscoveredServers(),
                ]));
        }

        $adoptActions = $this->providerActions('adopt');

        if ($canCreate && $adoptActions !== []) {
            $actions[] = ActionGroup::make($adoptActions)
                ->label('Adopt')
                ->icon(Heroicon::OutlinedLink)
                ->color('gray')
                ->button();
        }

        $provisionActions = $this->providerActions('provision');

        if ($canCreate && $provisionActions !== []) {
            $actions[] = ActionGroup::make($provisionActions)
                ->label('Provision')
                ->icon(Heroicon::OutlinedCloud)
                ->color('gray')
                ->button();
        }

        $actions[] = CreateAction::make();

        return $actions;
    }

    /**
     * @return list<Action>
     */
    private function providerActions(string $mode): array
    {
        $providers = app(ProviderCatalog::class);

        return collect($providers->implementedProviderKeys())
            ->map(function (string $providerKey) use ($providers, $mode): ?Action {
                $url = $mode === 'adopt'
                    ? ServerResource::adoptUrlForProvider($providerKey)
                    : ServerResource::provisionUrlForProvider($providerKey);

                if ($url === null) {
                    return null;
                }

                return Action::make($mode.Str::studly($providerKey).'Server')
                    ->label($providers->providerLabel($providerKey))
                    ->icon($mode === 'adopt' ? Heroicon::OutlinedLink : Heroicon::OutlinedCloud)
                    ->color('gray')
                    ->url($url);
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return list<array{id:string,name:string,provider:string,host:?string,location:?string,image:?string,status:?string,actionable:bool,reason:?string}>
     */
    public function pendingDiscoveredServers(): array
    {
        $catalog = app(ProviderCatalog::class);
        $hasActiveSshKey = $this->hasActiveSshKey();

        return app(DiscoveredProviderServerRegistry::class)
            ->pending()
            ->map(function (DiscoveredProviderServer $server) use ($catalog, $hasActiveSshKey): array {
                $hasReachableHost = collect([$server->preferred_host, $server->public_ipv4, $server->public_ipv6])
                    ->contains(fn (mixed $value): bool => is_string($value) && trim($value) !== '');

                $reason = null;

                if (! $hasReachableHost) {
                    $reason = 'No public IP address is available for SSH bootstrap.';
                } elseif (! $hasActiveSshKey) {
                    $reason = 'Create at least one active SSH key before adding discovered servers.';
                }

                return [
                    'id' => (string) $server->getKey(),
                    'name' => $server->server_name,
                    'provider' => $catalog->providerLabel($server->provider_key),
                    'host' => $server->preferred_host ?: $server->public_ipv4 ?: $server->public_ipv6,
                    'location' => $server->region !== null ? strtoupper($server->region) : null,
                    'image' => $server->image,
                    'status' => $server->provider_status,
                    'actionable' => $reason === null,
                    'reason' => $reason,
                ];
            })
            ->values()
            ->all();
    }

    public function pendingDiscoveredServerCount(): int
    {
        return app(DiscoveredProviderServerRegistry::class)->pendingCount();
    }

    public function addDiscoveredServer(string $discoveredServerId, string $runtimeTelemetryTransport)
    {
        ServerResource::authorizeCreate();

        $discoveredServer = DiscoveredProviderServer::query()
            ->pending()
            ->findOrFail($discoveredServerId);

        try {
            $user = Filament::auth()->user();
            $server = app(AdoptDiscoveredProviderServerService::class)->adopt(
                $discoveredServer,
                $runtimeTelemetryTransport,
                $user instanceof User ? $user : null,
            );

            Notification::make()
                ->title('Discovered server added')
                ->body(sprintf('%s is now tracked in Nodepilot.', $server->name))
                ->success()
                ->send();

            return redirect(ServerResource::getUrl('view', ['record' => $server]));
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Unable to add discovered server')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        }
    }

    private function hasActiveSshKey(): bool
    {
        return SshKey::query()->where('is_active', true)->exists();
    }
}
