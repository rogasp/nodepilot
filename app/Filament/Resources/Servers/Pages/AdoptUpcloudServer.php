<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Actions\AuditLogService;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ServerAdoptionManager;
use App\Domain\Provisioning\UpCloudLabelBuilder;
use App\Domain\Provisioning\UpCloudProjectService;
use App\Filament\Resources\Servers\ServerResource;
use App\Jobs\InstallRuntimeTelemetryAgentJob;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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

class AdoptUpcloudServer extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = ServerResource::class;

    protected string $view = 'filament.resources.servers.pages.adopt-upcloud-server';

    protected static ?string $title = 'Adopt UpCloud Server';

    protected static ?string $breadcrumb = 'Adopt UpCloud';

    public string $inventoryMode = 'new';

    public ?string $selectedServerId = null;

    public ?string $existingInventoryServerId = null;

    public string $name = '';

    public string $inventorySlug = '';

    public string $environment = 'prod';

    public ?string $sshKeyId = null;

    public string $sshUser = 'root';

    public string $runtimeTelemetryTransport = 'ssh';

    public string $runtimeTelemetryToken = '';

    public bool $autoInstallPushAgent = true;

    public bool $autoInstallPushAgentPackageUpgrade = true;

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
            'automationForm',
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

    public function automationForm(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Checkbox::make('autoInstallPushAgent')
                    ->label('Install push agent automatically after adoption')
                    ->live()
                    ->visible(fn (): bool => $this->shouldOfferAutomaticPushAgentInstall())
                    ->helperText('Nodepilot queues the SSH-based push-agent install immediately after the UpCloud link is saved. The installer detects supported Linux families on the target host.'),
                Checkbox::make('autoInstallPushAgentPackageUpgrade')
                    ->label('Run system package update and upgrade first')
                    ->visible(fn (): bool => $this->shouldOfferAutomaticPushAgentInstall() && $this->autoInstallPushAgent)
                    ->helperText('Uses the detected package manager for the target Linux family before installing the push agent.'),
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

    public function selectInventoryMode(string $mode): void
    {
        if (! in_array($mode, ['new', 'existing'], true)) {
            return;
        }

        $this->inventoryMode = $mode;

        if ($mode === 'new') {
            $this->existingInventoryServerId = null;

            return;
        }

        $this->resetNewInventoryFields();
        $this->suggestExistingInventoryServerMatch();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function existingServerCards(): array
    {
        return collect(app(ServerAdoptionManager::class)->listServers('upcloud'))
            ->map(function ($server): array {
                $linkedServer = Server::query()
                    ->where('provisioning_source', 'upcloud')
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

        $this->suggestExistingInventoryServerMatch();

        if ($this->inventoryMode !== 'new') {
            return;
        }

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

    /**
     * @return array<string, array<string, mixed>>
     */
    public function existingInventoryServerCards(): array
    {
        $matchedInventoryServerId = $this->matchedExistingInventoryServerId();

        return Server::query()
            ->where(function ($query): void {
                $query->whereNull('provisioning_source')
                    ->orWhere('provisioning_source', 'manual');
            })
            ->whereNull('provider_server_id')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(function (Server $server) use ($matchedInventoryServerId): array {
                return [
                    (string) $server->getKey() => [
                        'id' => (string) $server->getKey(),
                        'name' => $server->name,
                        'host' => $server->host,
                        'environment' => $server->environment,
                        'ssh_user' => $server->ssh_user,
                        'runtime_telemetry_transport' => $server->runtime_telemetry_transport,
                        'suggested_match' => $matchedInventoryServerId === (string) $server->getKey(),
                        'selected' => $this->existingInventoryServerId === (string) $server->getKey(),
                    ],
                ];
            })
            ->sortBy(fn (array $server): array => [($server['suggested_match'] ?? false) ? 0 : 1, strtolower((string) $server['name'])])
            ->all();
    }

    public function selectExistingInventoryServer(string $serverId): void
    {
        $server = $this->existingInventoryServerCards()[$serverId] ?? null;

        if (! is_array($server)) {
            return;
        }

        $this->inventoryMode = 'existing';
        $this->existingInventoryServerId = $serverId;
    }

    public function selectedServerSummary(): string
    {
        $server = $this->selectedServerId !== null ? ($this->existingServerCards()[$this->selectedServerId] ?? null) : null;

        if (! is_array($server)) {
            return 'Choose an existing UpCloud server to attach it to a Nodepilot inventory record.';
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

    public function selectedInventorySummary(): string
    {
        if ($this->inventoryMode === 'new') {
            return 'Create a new Nodepilot inventory record for the selected UpCloud server.';
        }

        $server = $this->existingInventoryServerId !== null ? ($this->existingInventoryServerCards()[$this->existingInventoryServerId] ?? null) : null;

        if (! is_array($server)) {
            return 'Choose an existing manual Nodepilot server to link to the selected UpCloud server.';
        }

        return implode("\n", array_filter([
            sprintf('Existing record: %s', $server['name']),
            sprintf('Current host: %s', $server['host']),
            $server['environment'] ? sprintf('Environment: %s', strtoupper((string) $server['environment'])) : null,
            $server['ssh_user'] ? sprintf('SSH user: %s', $server['ssh_user']) : null,
            $server['runtime_telemetry_transport'] ? sprintf('Telemetry: %s', $server['runtime_telemetry_transport']) : null,
            'Nodepilot keeps the current connectivity and telemetry settings on this record and adds UpCloud provider linkage.',
        ]));
    }

    public function refreshServers(): void
    {
        $this->selectedServerId = null;

        Notification::make()
            ->title('Server list refreshed')
            ->body('Nodepilot fetched the latest UpCloud server inventory for this page.')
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
            'inventoryMode' => ['required', Rule::in(['new', 'existing'])],
            'selectedServerId' => ['required', 'string', 'max:255'],
            'existingInventoryServerId' => [Rule::requiredIf($this->inventoryMode === 'existing'), 'nullable', 'string'],
            'name' => [Rule::requiredIf($this->inventoryMode === 'new'), 'nullable', 'string', 'max:255'],
            'inventorySlug' => [Rule::requiredIf($this->inventoryMode === 'new'), 'nullable', 'string', 'regex:/^[a-z0-9-]+$/', 'max:255', Rule::unique(Server::class, 'slug')],
            'environment' => [Rule::requiredIf($this->inventoryMode === 'new'), 'nullable', Rule::in(['home', 'lab', 'prod', 'test'])],
            'sshKeyId' => [Rule::requiredIf($this->inventoryMode === 'new'), 'nullable', 'exists:ssh_keys,id'],
            'sshUser' => [Rule::requiredIf($this->inventoryMode === 'new'), 'nullable', 'string', 'max:255'],
            'runtimeTelemetryTransport' => [Rule::requiredIf($this->inventoryMode === 'new'), 'nullable', Rule::in(['ssh', 'push'])],
            'runtimeTelemetryToken' => ['nullable', 'string', 'max:2048'],
            'description' => ['nullable', 'string'],
        ]);

        if (($validated['runtimeTelemetryTransport'] ?? null) === 'push' && blank($validated['runtimeTelemetryToken'] ?? null)) {
            $this->addError('runtimeTelemetryToken', 'An ingest token is required when push telemetry is enabled.');

            return;
        }

        $selectedServer = $this->existingServerCards()[$validated['selectedServerId']] ?? null;

        if (! is_array($selectedServer) || ! ($selectedServer['adoptable'] ?? false)) {
            $this->addError('selectedServerId', 'Choose an adoptable UpCloud server from the current list.');

            return;
        }

        if (Server::query()
            ->where('provisioning_source', 'upcloud')
            ->where('provider_server_id', $validated['selectedServerId'])
            ->exists()) {
            $this->addError('selectedServerId', 'That UpCloud server is already linked in Nodepilot.');

            return;
        }

        $existingInventoryServer = null;

        if ($validated['inventoryMode'] === 'existing') {
            $existingInventoryServer = Server::query()
                ->whereKey($validated['existingInventoryServerId'])
                ->where(function ($query): void {
                    $query->whereNull('provisioning_source')
                        ->orWhere('provisioning_source', 'manual');
                })
                ->whereNull('provider_server_id')
                ->first();

            if (! $existingInventoryServer instanceof Server) {
                $this->addError('existingInventoryServerId', 'Choose an existing manual Nodepilot server to link.');

                return;
            }
        }

        $sshKey = $validated['inventoryMode'] === 'new'
            ? SshKey::query()->findOrFail($validated['sshKeyId'])
            : null;

        try {
            $adoptedServer = app(ServerAdoptionManager::class)->adoptServer('upcloud', $validated['selectedServerId']);

            if (! is_string($adoptedServer->preferredHost) || trim($adoptedServer->preferredHost) === '') {
                throw new ProvisioningException('UpCloud did not return a reachable public IP address, so Nodepilot cannot finish adoption.');
            }

            $providerMetadata = app(UpCloudProjectService::class)->syncServerLabels(
                serverId: $adoptedServer->providerServerId,
                labels: $this->providerLabelsForAdoption(
                    providerMetadata: $adoptedServer->providerMetadata,
                    existingInventoryServer: $existingInventoryServer,
                    validated: $validated,
                ),
            );

            $server = DB::transaction(function () use ($adoptedServer, $existingInventoryServer, $providerMetadata, $sshKey, $validated): Server {
                if ($existingInventoryServer instanceof Server) {
                    $existingInventoryServer->forceFill([
                        'provisioning_source' => 'upcloud',
                        'provider_server_id' => $adoptedServer->providerServerId,
                        'provisioning_state' => 'awaiting_ssh',
                        'provider_metadata_json' => $providerMetadata,
                        'provisioned_at' => $existingInventoryServer->provisioned_at ?? $this->providerProvisionedAt($adoptedServer->providerMetadata) ?? now(),
                    ])->save();

                    $server = $existingInventoryServer->fresh();
                } else {
                    $server = Server::create([
                        'name' => $validated['name'],
                        'slug' => $validated['inventorySlug'],
                        'description' => $validated['description'] ?: null,
                        'provisioning_source' => 'upcloud',
                        'provider_server_id' => $adoptedServer->providerServerId,
                        'provisioning_state' => 'awaiting_ssh',
                        'provider_metadata_json' => $providerMetadata,
                        'host' => $adoptedServer->preferredHost,
                        'port' => 22,
                        'connection_type' => 'ssh',
                        'ssh_user' => $validated['sshUser'],
                        'auth_method' => 'ssh_key',
                        'runtime_telemetry_transport' => $validated['runtimeTelemetryTransport'],
                        'runtime_telemetry_token' => $validated['runtimeTelemetryTransport'] === 'push' ? $validated['runtimeTelemetryToken'] : null,
                        'ssh_key_id' => $sshKey?->getKey(),
                        'environment' => $validated['environment'],
                        'has_docker' => false,
                        'is_active' => true,
                        'provisioned_at' => $this->providerProvisionedAt($adoptedServer->providerMetadata) ?? now(),
                        'tags' => null,
                    ]);
                }

                $auditLog = app(AuditLogService::class)->start(
                    user: Filament::auth()->user(),
                    server: $server,
                    actionType: 'server.adopt',
                    targetType: 'server',
                    targetName: $server->name,
                    parameters: [
                        'provider' => 'upcloud',
                        'provider_server_id' => $adoptedServer->providerServerId,
                        'remote_server_name' => $adoptedServer->serverName,
                        'host' => $adoptedServer->preferredHost,
                        'inventory_mode' => $validated['inventoryMode'],
                        'linked_existing_server_id' => $existingInventoryServer?->getKey(),
                        'ssh_key_id' => $sshKey?->getKey(),
                    ],
                );

                app(AuditLogService::class)->markSucceeded(
                    $auditLog,
                    $existingInventoryServer instanceof Server
                        ? sprintf('Linked existing UpCloud server %s to existing Nodepilot server %s.', $adoptedServer->serverName, $server->name)
                        : sprintf('Linked existing UpCloud server %s to Nodepilot with host %s.', $adoptedServer->serverName, $server->host),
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
                ->body('Verify the server in UpCloud before retrying. Nodepilot could not finish creating the local inventory record.')
                ->danger()
                ->send();

            return;
        }

        $bootstrapActionId = $this->dispatchAutomaticPushAgentInstall($server);

        Notification::make()
            ->title('UpCloud server linked')
            ->body($bootstrapActionId !== null
                ? 'The server is linked in Nodepilot and the bootstrap session is now visible while SSH comes up.'
                : ($validated['inventoryMode'] === 'existing'
                    ? 'The existing Nodepilot server is now linked to UpCloud. Next step: open the server and run Test connection if needed.'
                    : 'Registered in Nodepilot. Next step: open the server and run Test connection.'))
            ->success()
            ->send();

        $this->redirect(ServerResource::getUrl('view', array_filter([
            'record' => $server,
            'tab' => $bootstrapActionId !== null ? 'history' : null,
            'action' => $bootstrapActionId,
        ], fn (mixed $value): bool => $value !== null)));
    }

    /**
     * @param  array<string, mixed>  $providerMetadata
     */
    protected function providerProvisionedAt(array $providerMetadata): ?Carbon
    {
        $createdAt = data_get($providerMetadata, 'created') ?? data_get($providerMetadata, 'created_at');

        if (! is_string($createdAt) || trim($createdAt) === '') {
            return null;
        }

        try {
            return Carbon::parse($createdAt);
        } catch (Throwable) {
            return null;
        }
    }

    protected function resetNewInventoryFields(): void
    {
        $this->name = '';
        $this->inventorySlug = '';
        $this->environment = 'prod';
        $this->sshKeyId = null;
        $this->sshUser = 'root';
        $this->runtimeTelemetryTransport = 'ssh';
        $this->runtimeTelemetryToken = Str::random(64);
        $this->description = '';
    }

    public function shouldOfferAutomaticPushAgentInstall(): bool
    {
        if ($this->inventoryMode === 'new') {
            return $this->runtimeTelemetryTransport === 'push';
        }

        $server = $this->existingInventoryServerId !== null
            ? ($this->existingInventoryServerCards()[$this->existingInventoryServerId] ?? null)
            : null;

        return is_array($server) && ($server['runtime_telemetry_transport'] ?? null) === 'push';
    }

    protected function dispatchAutomaticPushAgentInstall(Server $server): ?int
    {
        if (! $this->autoInstallPushAgent || $server->runtime_telemetry_transport !== 'push') {
            return null;
        }

        if ($server->ssh_user !== 'root') {
            return null;
        }

        if (blank($server->runtime_telemetry_token)) {
            return null;
        }

        $user = Filament::auth()->user();
        $auditLog = app(AuditLogService::class);
        $bootstrapAction = $auditLog->start(
            user: $user instanceof User ? $user : null,
            server: $server,
            actionType: 'server.install_runtime_telemetry_agent',
            targetType: 'server',
            targetName: $server->name,
            parameters: [
                'automatic' => true,
                'queued_from' => 'upcloud_adopt',
                'perform_package_upgrade' => $this->autoInstallPushAgentPackageUpgrade,
            ],
        );
        $auditLog->appendOutput($bootstrapAction, sprintf("[%s] Bootstrap queued. Waiting for SSH to become reachable.\n", now()->format('Y-m-d H:i:s')));
        $auditLog->markPending($bootstrapAction);

        InstallRuntimeTelemetryAgentJob::dispatch(
            $server,
            $user instanceof User ? $user : null,
            $this->autoInstallPushAgentPackageUpgrade,
            $bootstrapAction->id,
        );

        return $bootstrapAction->id;
    }

    protected function suggestExistingInventoryServerMatch(): void
    {
        if ($this->inventoryMode !== 'existing') {
            return;
        }

        $matchedInventoryServerId = $this->matchedExistingInventoryServerId();

        if ($matchedInventoryServerId !== null) {
            $this->existingInventoryServerId = $matchedInventoryServerId;
        }
    }

    protected function matchedExistingInventoryServerId(): ?string
    {
        $providerServer = $this->selectedServerId !== null ? ($this->existingServerCards()[$this->selectedServerId] ?? null) : null;

        if (! is_array($providerServer)) {
            return null;
        }

        $candidateHosts = collect([
            $providerServer['host'] ?? null,
            $providerServer['ipv4'] ?? null,
            $providerServer['ipv6'] ?? null,
        ])
            ->filter(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            ->map(fn (string $value): string => strtolower(trim($value)))
            ->unique()
            ->values();

        if ($candidateHosts->isEmpty()) {
            return null;
        }

        $matchedServer = Server::query()
            ->where(function ($query): void {
                $query->whereNull('provisioning_source')
                    ->orWhere('provisioning_source', 'manual');
            })
            ->whereNull('provider_server_id')
            ->get()
            ->first(function (Server $server) use ($candidateHosts): bool {
                return $candidateHosts->contains(strtolower(trim((string) $server->host)));
            });

        return $matchedServer instanceof Server ? (string) $matchedServer->getKey() : null;
    }

    /**
     * @param  array<string, mixed>  $providerMetadata
     * @param  array<string, mixed>  $validated
     * @return array<string, string>
     */
    protected function providerLabelsForAdoption(array $providerMetadata, ?Server $existingInventoryServer, array $validated): array
    {
        $currentLabels = collect(data_get($providerMetadata, 'nodepilot.labels', []))
            ->filter(fn (mixed $value, mixed $key): bool => is_string($key) && is_string($value) && trim((string) $key) !== '' && trim((string) $value) !== '')
            ->mapWithKeys(fn (string $value, string $key): array => [$key => $value])
            ->all();

        $slug = $existingInventoryServer?->slug ?? (string) ($validated['inventorySlug'] ?? '');
        $environment = $existingInventoryServer?->environment ?? (string) ($validated['environment'] ?? '');

        $labels = array_merge(
            $currentLabels,
            collect(app(UpCloudLabelBuilder::class)->nodepilotLabels(
                slug: $slug,
                environment: $environment,
            ))->mapWithKeys(fn (array $label): array => [($label['key'] ?? '') => ($label['value'] ?? '')])->all(),
        );

        return $labels;
    }
}
