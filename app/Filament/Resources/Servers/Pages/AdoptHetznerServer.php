<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Actions\AuditLogService;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ServerAdoptionManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\SshKey;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class AdoptHetznerServer extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = ServerResource::class;

    protected string $view = 'filament.resources.servers.pages.adopt-hetzner-server';

    protected static ?string $title = 'Adopt Hetzner Server';

    protected static ?string $breadcrumb = 'Adopt Hetzner';

    public ?string $selectedServerId = null;

    public string $name = '';

    public string $inventorySlug = '';

    public string $environment = 'prod';

    public ?string $sshKeyId = null;

    public string $sshUser = 'root';

    public string $runtimeTelemetryTransport = 'ssh';

    public string $runtimeTelemetryToken = '';

    public string $description = '';

    public static function canAccess(array $parameters = []): bool
    {
        return parent::canAccess($parameters) && static::getResource()::canCreate();
    }

    public function mount(): void
    {
        static::getResource()::authorizeCreate();

        if ($this->runtimeTelemetryToken === '') {
            $this->runtimeTelemetryToken = Str::random(64);
        }

        $this->form->fill();
    }

    protected function getForms(): array
    {
        return [
            'form',
            'detailsForm',
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('sshKeyId')
                    ->label('SSH key')
                    ->options($this->sshKeyOptions())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->suffixAction(ServerResource::getInlineSshKeyAction('sshKeyId'), true)
                    ->helperText('Select the stored SSH key record that already has access to the existing server. Nodepilot does not push a new key during adoption.'),
            ]);
    }

    public function detailsForm(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                        if (($get('inventorySlug') ?? '') !== Str::slug($old ?? '')) {
                            return;
                        }

                        $set('inventorySlug', Str::slug($state ?? ''));
                    }),
                TextInput::make('inventorySlug')
                    ->label('Slug')
                    ->required()
                    ->alphaDash()
                    ->rule('regex:/^[a-z0-9-]+$/')
                    ->maxLength(255)
                    ->helperText('Generated from the name by default, but you can customize it.'),
                Select::make('environment')
                    ->required()
                    ->options([
                        'home' => 'Home',
                        'lab' => 'Lab',
                        'prod' => 'Prod',
                        'test' => 'Test',
                    ]),
                TextInput::make('sshUser')
                    ->label('SSH user')
                    ->required()
                    ->maxLength(255),
                Select::make('runtimeTelemetryTransport')
                    ->label('Telemetry transport')
                    ->required()
                    ->live()
                    ->options([
                        'ssh' => 'SSH only',
                        'push' => 'Push agent to Nodepilot',
                    ])
                    ->helperText('SSH remains the bootstrap and action path. Push mode only changes how lightweight runtime telemetry reaches Nodepilot.'),
                Textarea::make('description')
                    ->rows(4)
                    ->columnSpanFull(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refreshServers')
                ->label('Refresh servers')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action('refreshServers'),
            Action::make('backToServers')
                ->label('Back to Servers')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(ServerResource::getUrl('index')),
        ];
    }

    public function updatedName(string $value): void
    {
        if ($this->inventorySlug === '') {
            $this->inventorySlug = Str::slug($value);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function existingServerCards(): array
    {
        return collect(app(ServerAdoptionManager::class)->listServers('hetzner_cloud'))
            ->map(function ($server): array {
                $linkedServer = Server::query()
                    ->where('provisioning_source', 'hetzner_cloud')
                    ->where('provider_server_id', $server->providerServerId)
                    ->first();

                $hasReachableHost = is_string($server->preferredHost) && trim($server->preferredHost) !== '';

                return [
                    'id' => $server->providerServerId,
                    'name' => $server->serverName,
                    'host' => $server->preferredHost,
                    'ipv4' => $server->publicIpv4,
                    'ipv6' => $server->publicIpv6,
                    'region' => $server->region,
                    'image' => $server->image,
                    'instance_type' => $server->instanceType,
                    'status' => $server->status,
                    'linked_server_name' => $linkedServer?->name,
                    'selected' => $this->selectedServerId === $server->providerServerId,
                    'adoptable' => $linkedServer === null && $hasReachableHost,
                    'reason' => $linkedServer !== null
                        ? sprintf('Already linked to %s.', $linkedServer->name)
                        : (! $hasReachableHost ? 'No public IP address is available for SSH bootstrap.' : null),
                ];
            })
            ->sortBy(fn (array $server): array => [($server['adoptable'] ?? false) ? 0 : 1, strtolower((string) $server['name'])])
            ->mapWithKeys(fn (array $server): array => [$server['id'] => $server])
            ->all();
    }

    public function selectExistingServer(string $providerServerId): void
    {
        $server = $this->existingServerCards()[$providerServerId] ?? null;

        if (! is_array($server) || ! ($server['adoptable'] ?? false)) {
            return;
        }

        $previousName = $this->name;
        $this->selectedServerId = $providerServerId;

        if ($this->name === '' || $this->name === $previousName) {
            $this->name = (string) $server['name'];
        }

        if ($this->inventorySlug === '' || $this->inventorySlug === Str::slug($previousName)) {
            $this->inventorySlug = Str::slug((string) $server['name']);
        }

        if ($this->description === '') {
            $parts = array_filter([
                $server['instance_type'] ? sprintf('Type: %s', $server['instance_type']) : null,
                $server['image'] ? sprintf('Image: %s', $server['image']) : null,
                $server['region'] ? sprintf('Location: %s', strtoupper((string) $server['region'])) : null,
            ]);

            $this->description = implode("\n", $parts);
        }
    }

    public function selectedServerSummary(): string
    {
        $server = $this->selectedServerId !== null ? ($this->existingServerCards()[$this->selectedServerId] ?? null) : null;

        if (! is_array($server)) {
            return 'Choose an existing Hetzner server to attach it to a Nodepilot inventory record.';
        }

        $parts = array_filter([
            sprintf('Remote host: %s', $server['host'] ?? 'Unavailable'),
            $server['instance_type'] ? sprintf('Type: %s', $server['instance_type']) : null,
            $server['image'] ? sprintf('Image: %s', $server['image']) : null,
            $server['region'] ? sprintf('Location: %s', strtoupper((string) $server['region'])) : null,
            $server['status'] ? sprintf('Provider status: %s', $server['status']) : null,
        ]);

        return implode("\n", $parts);
    }

    public function refreshServers(): void
    {
        $this->selectedServerId = null;

        Notification::make()
            ->title('Server list refreshed')
            ->body('Nodepilot fetched the latest Hetzner server inventory for this page.')
            ->success()
            ->send();
    }

    /**
     * @return array<string, string>
     */
    public function sshKeyOptions(): array
    {
        return SshKey::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (SshKey $record): array => [$record->getKey() => "{$record->name} ({$record->fingerprint})"])
            ->all();
    }

    public function adopt(): void
    {
        $validated = $this->validate([
            'selectedServerId' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'inventorySlug' => ['required', 'string', 'regex:/^[a-z0-9-]+$/', 'max:255', Rule::unique(Server::class, 'slug')],
            'environment' => ['required', Rule::in(['home', 'lab', 'prod', 'test'])],
            'sshKeyId' => ['required', 'exists:ssh_keys,id'],
            'sshUser' => ['required', 'string', 'max:255'],
            'runtimeTelemetryTransport' => ['required', Rule::in(['ssh', 'push'])],
            'runtimeTelemetryToken' => ['nullable', 'string', 'max:2048'],
            'description' => ['nullable', 'string'],
        ]);

        if ($validated['runtimeTelemetryTransport'] === 'push' && blank($validated['runtimeTelemetryToken'] ?? null)) {
            $this->addError('runtimeTelemetryToken', 'An ingest token is required when push telemetry is enabled.');

            return;
        }

        $selectedServer = $this->existingServerCards()[$validated['selectedServerId']] ?? null;

        if (! is_array($selectedServer) || ! ($selectedServer['adoptable'] ?? false)) {
            $this->addError('selectedServerId', 'Choose an adoptable Hetzner server from the current list.');

            return;
        }

        if (Server::query()
            ->where('provisioning_source', 'hetzner_cloud')
            ->where('provider_server_id', $validated['selectedServerId'])
            ->exists()) {
            $this->addError('selectedServerId', 'That Hetzner server is already linked in Nodepilot.');

            return;
        }

        $sshKey = SshKey::query()->findOrFail($validated['sshKeyId']);

        try {
            $adoptedServer = app(ServerAdoptionManager::class)->adoptServer('hetzner_cloud', $validated['selectedServerId']);

            if (! is_string($adoptedServer->preferredHost) || trim($adoptedServer->preferredHost) === '') {
                throw new ProvisioningException('Hetzner did not return a reachable public IP address, so Nodepilot cannot finish adoption.');
            }

            $server = DB::transaction(function () use ($adoptedServer, $sshKey, $validated): Server {
                $server = Server::create([
                    'name' => $validated['name'],
                    'slug' => $validated['inventorySlug'],
                    'description' => $validated['description'] ?: null,
                    'provisioning_source' => 'hetzner_cloud',
                    'provider_server_id' => $adoptedServer->providerServerId,
                    'provisioning_state' => 'awaiting_ssh',
                    'provider_metadata_json' => $adoptedServer->providerMetadata,
                    'host' => $adoptedServer->preferredHost,
                    'port' => 22,
                    'connection_type' => 'ssh',
                    'ssh_user' => $validated['sshUser'],
                    'auth_method' => 'ssh_key',
                    'runtime_telemetry_transport' => $validated['runtimeTelemetryTransport'],
                    'runtime_telemetry_token' => $validated['runtimeTelemetryTransport'] === 'push' ? $validated['runtimeTelemetryToken'] : null,
                    'ssh_key_id' => $sshKey->getKey(),
                    'environment' => $validated['environment'],
                    'has_docker' => false,
                    'is_active' => true,
                    'provisioned_at' => $this->providerProvisionedAt($adoptedServer->providerMetadata),
                    'tags' => null,
                ]);

                $auditLog = app(AuditLogService::class)->start(
                    user: Filament::auth()->user(),
                    server: $server,
                    actionType: 'server.adopt',
                    targetType: 'server',
                    targetName: $server->name,
                    parameters: [
                        'provider' => 'hetzner_cloud',
                        'provider_server_id' => $adoptedServer->providerServerId,
                        'remote_server_name' => $adoptedServer->serverName,
                        'host' => $adoptedServer->preferredHost,
                        'ssh_key_id' => $sshKey->getKey(),
                    ],
                );

                app(AuditLogService::class)->markSucceeded(
                    $auditLog,
                    sprintf('Linked existing Hetzner server %s to Nodepilot with host %s.', $adoptedServer->serverName, $server->host),
                );

                return $server;
            });
        } catch (ProvisioningException $exception) {
            Notification::make()
                ->title('Adoption failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Adoption completed but inventory registration failed')
                ->body('Verify the server in Hetzner before retrying. Nodepilot could not finish creating the local inventory record.')
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Hetzner server linked')
            ->body('Registered in Nodepilot. Next step: open the server and run Test connection.')
            ->success()
            ->send();

        $this->redirect(ServerResource::getUrl('view', ['record' => $server]));
    }

    /**
     * @param  array<string, mixed>  $providerMetadata
     */
    protected function providerProvisionedAt(array $providerMetadata): ?Carbon
    {
        $createdAt = data_get($providerMetadata, 'created');

        if (! is_string($createdAt) || trim($createdAt) === '') {
            return null;
        }

        try {
            return Carbon::parse($createdAt);
        } catch (Throwable) {
            return null;
        }
    }
}