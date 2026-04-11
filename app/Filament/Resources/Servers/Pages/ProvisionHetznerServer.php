<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Actions\AuditLogService;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\HetznerCloudCatalogService;
use App\Domain\Provisioning\HetznerCloudProjectService;
use App\Domain\Provisioning\HetznerServerLabelBuilder;
use App\Domain\Provisioning\ProvisioningManager;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class ProvisionHetznerServer extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = ServerResource::class;

    protected string $view = 'filament.resources.servers.pages.provision-hetzner-server';

    protected static ?string $title = 'Provision Hetzner Server';

    protected static ?string $breadcrumb = 'Provision Hetzner';

    public string $name = '';

    public string $inventorySlug = '';

    public string $environment = 'prod';

    public ?string $sshKeyId = null;

    public ?string $serverType = null;

    public string $image = 'ubuntu-24.04';

    public ?string $location = null;

    public string $sshUser = 'root';

    public string $runtimeTelemetryTransport = 'ssh';

    public string $runtimeTelemetryToken = '';

    public bool $autoInstallPushAgent = true;

    public bool $autoInstallPushAgentPackageUpgrade = true;

    public string $description = '';

    public string $cpuTypeFilter = '';

    public string $categoryFilter = '';

    public string $architectureFilter = '';

    public string $imageSelectionType = 'system';

    public string $imageFamily = '';

    public ?string $privateNetworkId = null;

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

        $this->normalizeFilters();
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
                    ->helperText('Select a stored SSH key record or create a new one inline. You can review the public key afterwards in SSH Keys. Password authentication is intentionally unsupported.'),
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
                    ->label('Install push agent automatically after provisioning')
                    ->live()
                    ->visible(fn (): bool => $this->shouldOfferAutomaticPushAgentInstall())
                    ->helperText('Nodepilot queues the SSH-based push-agent install as soon as the new server record is created. The installer detects supported Linux families on the target host.'),
                Checkbox::make('autoInstallPushAgentPackageUpgrade')
                    ->label('Run system package update and upgrade first')
                    ->visible(fn (): bool => $this->shouldOfferAutomaticPushAgentInstall() && $this->autoInstallPushAgent)
                    ->helperText('Uses the detected package manager for the target Linux family before installing the push agent.'),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refreshAvailability')
                ->label('Refresh availability')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action('refreshAvailability'),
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

    public function selectServerType(string $serverType): void
    {
        if (! $this->isServerTypeAvailableInSelectedLocation($serverType)) {
            return;
        }

        $this->serverType = $serverType;
    }

    public function selectLocation(string $location): void
    {
        if (! array_key_exists($location, $this->locationCards())) {
            return;
        }

        $this->location = $location;
        $this->normalizeFilters();
    }

    public function refreshAvailability(): void
    {
        app(HetznerCloudCatalogService::class)->refreshServerTypes();
        app(HetznerCloudCatalogService::class)->refreshImages();
        app(HetznerCloudCatalogService::class)->refreshNetworks();

        $this->normalizeFilters();

        Notification::make()
            ->title('Availability refreshed')
            ->body('Nodepilot fetched the latest Hetzner availability snapshot for this page.')
            ->success()
            ->send();
    }

    public function setCpuTypeFilter(string $value): void
    {
        $this->cpuTypeFilter = $this->cpuTypeFilter === $value ? '' : $value;

        $this->normalizeFilters();
    }

    public function setCategoryFilter(string $value): void
    {
        $this->categoryFilter = $this->categoryFilter === $value ? '' : $value;

        $this->normalizeFilters();
    }

    public function setArchitectureFilter(string $value): void
    {
        $this->architectureFilter = $this->architectureFilter === $value ? '' : $value;

        $this->normalizeFilters();
    }

    /**
     * @return array<string, string>
     */
    public function cpuTypeFilterOptions(): array
    {
        return [
            'shared' => 'Shared resources',
            'dedicated' => 'Dedicated resources',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function categoryFilterOptions(): array
    {
        return [
            'cpu_optimized' => 'Cost-optimized',
            'regular_purpose' => 'Regular performance',
            'general_purpose' => 'General purpose',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function architectureFilterOptions(): array
    {
        return [
            'x86' => 'x86 (Intel/AMD)',
            'arm64' => 'Arm64 (Ampere)',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function imageSelectionTypeOptions(): array
    {
        return [
            'system' => 'OS images',
            'app' => 'Apps',
        ];
    }

    /**
     * @return array<string, array{name:string,categories:array<int, string>}>
     */
    public function serverTypeGroups(): array
    {
        return [
            'shared' => [
                'name' => 'Shared resources',
                'categories' => ['cpu_optimized', 'regular_purpose'],
            ],
            'dedicated' => [
                'name' => 'Dedicated resources',
                'categories' => ['general_purpose'],
            ],
        ];
    }

    /**
     * @return array<string, array{name:string,region:string}>
     */
    public function locationCards(): array
    {
        return [
            'nbg1' => ['name' => 'Nuremberg', 'region' => 'eu-central'],
            'fsn1' => ['name' => 'Falkenstein', 'region' => 'eu-central'],
            'hel1' => ['name' => 'Helsinki', 'region' => 'eu-central'],
            'sin' => ['name' => 'Singapore', 'region' => 'ap-southeast'],
            'hil' => ['name' => 'Hillsboro, OR', 'region' => 'us-west'],
            'ash' => ['name' => 'Ashburn, VA', 'region' => 'us-east'],
        ];
    }

    public function isLocationAvailable(string $location): bool
    {
        return $this->matchingServerTypes(
            cpuType: $this->cpuTypeFilter !== '' ? $this->cpuTypeFilter : null,
            category: $this->categoryFilter !== '' ? $this->categoryFilter : null,
            architecture: $this->architectureFilter !== '' ? $this->architectureFilter : null,
            location: $location,
        ) !== [];
    }

    public function selectedLocationLabel(): string
    {
        if ($this->location === null || ! array_key_exists($this->location, $this->locationCards())) {
            return 'No location selected';
        }

        $location = $this->locationCards()[$this->location];

        return sprintf('%s (%s)', $location['name'], $location['region']);
    }

    /**
     * @return array<string, array{id:string,name:string,ip_range:string,network_zone:string,subnet_count:int,available:bool,selected:bool}>
     */
    public function privateNetworkCards(): array
    {
        return collect(app(HetznerCloudCatalogService::class)->networks())
            ->map(function (array $network): array {
                $zone = $this->networkZoneValue($network);
                $id = (string) ($network['id'] ?? '');

                return [
                    'id' => $id,
                    'name' => (string) ($network['name'] ?? ('Network '.$id)),
                    'ip_range' => (string) ($network['ip_range'] ?? 'Unknown range'),
                    'network_zone' => $zone,
                    'subnet_count' => count(array_filter($network['subnets'] ?? [], 'is_array')),
                    'available' => $this->selectedLocationNetworkZone() === null || $zone === '' || $zone === $this->selectedLocationNetworkZone(),
                    'selected' => $this->privateNetworkId !== null && $this->privateNetworkId === $id,
                ];
            })
            ->filter(fn (array $network): bool => $network['id'] !== '')
            ->sortBy(fn (array $network): array => [$network['available'] ? 0 : 1, $network['name']])
            ->mapWithKeys(fn (array $network): array => [$network['id'] => $network])
            ->all();
    }

    public function selectPrivateNetwork(string $networkId = ''): void
    {
        if ($networkId === '') {
            $this->privateNetworkId = null;

            return;
        }

        $network = $this->privateNetworkCards()[$networkId] ?? null;

        if (! is_array($network) || ! ($network['available'] ?? false)) {
            return;
        }

        $this->privateNetworkId = $networkId;
    }

    public function selectedPrivateNetworkLabel(): string
    {
        if ($this->privateNetworkId === null) {
            return 'No private network attached';
        }

        $network = $this->privateNetworkCards()[$this->privateNetworkId] ?? null;

        if (! is_array($network)) {
            return 'No private network attached';
        }

        return sprintf('%s (%s)', $network['name'], $network['ip_range']);
    }

    public function isCpuTypeAvailable(string $cpuType): bool
    {
        return $this->matchingServerTypes(cpuType: $cpuType, category: $this->categoryFilter !== '' ? $this->categoryFilter : null, architecture: $this->architectureFilter !== '' ? $this->architectureFilter : null) !== [];
    }

    public function isCategoryAvailable(string $cpuType, string $category): bool
    {
        return $this->matchingServerTypes(cpuType: $cpuType, category: $category) !== [];
    }

    public function isArchitectureAvailable(string $cpuType, string $category, string $architecture): bool
    {
        return $this->matchingServerTypes(cpuType: $cpuType, category: $category, architecture: $architecture) !== [];
    }

    public function isCategorySelected(string $cpuType, string $category): bool
    {
        return $this->cpuTypeFilter === $cpuType && $this->categoryFilter === $category;
    }

    public function selectCategory(string $cpuType, string $category): void
    {
        if (! $this->isCategoryAvailable($cpuType, $category)) {
            return;
        }

        $this->cpuTypeFilter = $cpuType;
        $this->categoryFilter = $category;
        $this->architectureFilter = '';

        $this->normalizeFilters();
    }

    public function selectArchitecture(string $cpuType, string $category, string $architecture): void
    {
        if (! $this->isArchitectureAvailable($cpuType, $category, $architecture)) {
            return;
        }

        $this->cpuTypeFilter = $cpuType;
        $this->categoryFilter = $category;
        $this->architectureFilter = $architecture;

        $this->normalizeFilters();
    }

    public function selectImageSelectionType(string $type): void
    {
        if (! array_key_exists($type, $this->imageSelectionTypeOptions())) {
            return;
        }

        $this->imageSelectionType = $type;
        $this->normalizeImageSelection();
    }

    public function selectSystemImageFamily(string $family): void
    {
        if (! array_key_exists($family, $this->systemImageFamilies())) {
            return;
        }

        $this->imageSelectionType = 'system';
        $this->imageFamily = $family;
        $this->normalizeImageSelection();
    }

    public function selectSystemImage(string $family, string $image): void
    {
        $familyCard = $this->systemImageFamilies()[$family] ?? null;

        if (! is_array($familyCard) || ! collect($familyCard['versions'] ?? [])->contains(fn (array $version): bool => ($version['code'] ?? null) === $image)) {
            return;
        }

        $this->imageSelectionType = 'system';
        $this->imageFamily = $family;
        $this->image = $image;
    }

    public function selectAppImage(string $image): void
    {
        $app = collect($this->appImageCards())->firstWhere('code', $image);

        if (! is_array($app) || ! ($app['available'] ?? false)) {
            return;
        }

        $this->imageSelectionType = 'app';
        $this->imageFamily = '';
        $this->image = $image;
    }

    /**
     * @return array<string, array{name:string,summary:string,versions:list<array{code:string,label:string,selected:bool}>}>
     */
    public function systemImageFamilies(): array
    {
        $images = collect(app(HetznerCloudCatalogService::class)->systemImages())
            ->map(function (array $image): array {
                $image['architecture'] = $this->normalizeArchitectureValue((string) ($image['architecture'] ?? ''));

                return $image;
            })
            ->filter(fn (array $image): bool => ($image['architecture'] ?? null) === $this->selectedArchitectureValue())
            ->filter(fn (array $image): bool => ! (bool) ($image['deprecated'] ?? false));

        $familyDefinitions = $this->systemImageFamilyDefinitions();

        return collect($familyDefinitions)
            ->map(function (array $definition, string $family) use ($images): ?array {
                $familyImages = $images
                    ->filter(fn (array $image): bool => ($image['os_flavor'] ?? null) === $family)
                    ->sortByDesc(fn (array $image): array => [$this->sortableVersionValue((string) ($image['os_version'] ?? '0')), (string) ($image['os_version'] ?? '')])
                    ->values();

                if ($familyImages->isEmpty()) {
                    return null;
                }

                return [
                    'name' => $definition['name'],
                    'summary' => $definition['summary'],
                    'versions' => $familyImages
                        ->map(fn (array $image): array => [
                            'code' => (string) ($image['name'] ?? ''),
                            'label' => (string) ($image['os_version'] ?? 'latest'),
                            'selected' => $this->imageSelectionType === 'system' && $this->image === ($image['name'] ?? null),
                        ])
                        ->all(),
                ];
            })
            ->filter(fn (?array $family): bool => is_array($family))
            ->all();
    }

    /**
     * @return list<array{code:string,name:string,summary:string,version_label:string,available:bool,selected:bool}>
     */
    public function appImageCards(): array
    {
        $images = collect(app(HetznerCloudCatalogService::class)->appImages())
            ->map(function (array $image): array {
                $image['architecture'] = $this->normalizeArchitectureValue((string) ($image['architecture'] ?? ''));

                return $image;
            });

        $definitions = $this->appImageDefinitions();

        return collect($definitions)
            ->map(function (array $definition, string $slug) use ($images): ?array {
                $variants = $images->where('name', $slug)->values();

                if ($variants->isEmpty()) {
                    return null;
                }

                $available = $variants->contains(fn (array $image): bool => ($image['architecture'] ?? null) === $this->selectedArchitectureValue());

                return [
                    'code' => $slug,
                    'name' => $definition['name'],
                    'summary' => $definition['summary'],
                    'version_label' => $definition['version_label'],
                    'available' => $available,
                    'selected' => $this->imageSelectionType === 'app' && $this->image === $slug,
                ];
            })
            ->filter(fn (?array $app): bool => is_array($app))
            ->values()
            ->all();
    }

    public function selectedImageLabel(): string
    {
        if ($this->imageSelectionType === 'app') {
            $app = collect($this->appImageCards())->firstWhere('code', $this->image);

            if (is_array($app)) {
                return sprintf('App image: %s (%s)', $app['name'], $app['version_label']);
            }
        }

        foreach ($this->systemImageFamilies() as $family) {
            $version = collect($family['versions'])->firstWhere('code', $this->image);

            if (is_array($version)) {
                return sprintf('OS image: %s %s', $family['name'], $version['label']);
            }
        }

        return 'No image selected';
    }

    /**
     * @return list<array<string, int|float|string|null>>
     */
    public function getServerTypeRows(): array
    {
        $catalog = app(HetznerCloudCatalogService::class);

        return collect($this->matchingServerTypes(
            cpuType: $this->cpuTypeFilter !== '' ? $this->cpuTypeFilter : null,
            category: $this->categoryFilter !== '' ? $this->categoryFilter : null,
            architecture: $this->architectureFilter !== '' ? $this->architectureFilter : null,
        ))
            ->map(function (array $serverType) use ($catalog): array {
                $availableInLocation = $this->location === null || $this->serverTypeHasLocation($serverType, $this->location);
                $row = $catalog->serverTypeRow($serverType, $availableInLocation ? $this->location : null);

                $row['available_in_location'] = $availableInLocation;
                $row['unavailable_in_location_label'] = $availableInLocation || $this->location === null
                    ? null
                    : sprintf('Unavailable in %s', strtoupper($this->location));

                if (! $availableInLocation) {
                    $row['traffic_tb'] = null;
                    $row['price_hourly_gross'] = null;
                    $row['price_monthly_gross'] = null;
                    $row['price_location'] = strtoupper($this->location);
                }

                return $row;
            })
            ->sortBy([
                ['available_in_location', 'desc'],
                ['price_monthly_gross', 'asc'],
                ['name', 'asc'],
            ])
            ->values()
            ->all();
    }

    public function selectedServerTypeDetails(): string
    {
        return app(HetznerCloudCatalogService::class)->serverTypeDetails($this->serverType, $this->location);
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

    /**
     * @return array<string, string>
     */
    public function locationOptions(): array
    {
        return collect($this->locationCards())
            ->mapWithKeys(fn (array $location, string $code): array => [$code => sprintf('%s (%s)', $location['name'], $location['region'])])
            ->all();
    }

    public function provision(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'inventorySlug' => ['required', 'string', 'regex:/^[a-z0-9-]+$/', 'max:255', Rule::unique(Server::class, 'slug')],
            'environment' => ['required', Rule::in(['home', 'lab', 'prod', 'test'])],
            'sshKeyId' => ['required', 'exists:ssh_keys,id'],
            'privateNetworkId' => ['nullable', 'string', 'max:255'],
            'serverType' => ['required', 'string', 'max:255'],
            'image' => ['required', 'string', 'max:255'],
            'location' => ['required', 'string', 'max:255'],
            'sshUser' => ['required', 'string', 'max:255'],
            'runtimeTelemetryTransport' => ['required', Rule::in(['ssh', 'push'])],
            'runtimeTelemetryToken' => ['nullable', 'string', 'max:2048'],
            'description' => ['nullable', 'string'],
        ]);

        if ($validated['runtimeTelemetryTransport'] === 'push' && blank($validated['runtimeTelemetryToken'] ?? null)) {
            $this->addError('runtimeTelemetryToken', 'An ingest token is required when push telemetry is enabled.');

            return;
        }

        if (! $this->selectedServerTypeIsStillAvailable()) {
            $this->addError('serverType', 'The selected server type is no longer available for the current location. Refresh availability and choose again.');

            Notification::make()
                ->title('Availability changed')
                ->body('Hetzner availability changed since the page loaded. Refresh the list and choose an available server type again.')
                ->danger()
                ->send();

            return;
        }

        if (! $this->selectedImageIsStillAvailable()) {
            $this->addError('image', 'The selected image is no longer available for the chosen architecture. Refresh availability and choose again.');

            Notification::make()
                ->title('Image availability changed')
                ->body('Hetzner image availability changed since the page loaded. Refresh the list and choose a supported image again.')
                ->danger()
                ->send();

            return;
        }

        $sshKey = SshKey::query()->findOrFail($validated['sshKeyId']);

        if (! $this->selectedPrivateNetworkIsAvailable()) {
            $this->addError('privateNetworkId', 'The selected private network is no longer available for the current location. Choose another network or continue without one.');

            return;
        }

        try {
            $providerSshKey = app(HetznerCloudProjectService::class)->ensureSshKeyExists($sshKey);

            $providerSshKeyName = trim((string) ($providerSshKey['name'] ?? ''));

            if ($providerSshKeyName === '') {
                throw new ProvisioningException('Hetzner SSH key sync did not return a usable SSH key name for server provisioning.');
            }

            $provisionedServer = app(ProvisioningManager::class)->provisionServer('hetzner_cloud', [
                'name' => $validated['name'],
                'server_type' => $validated['serverType'],
                'image' => $validated['image'],
                'location' => $validated['location'],
                'ssh_user' => $validated['sshUser'],
                'ssh_keys' => [$providerSshKeyName],
                'networks' => $validated['privateNetworkId'] !== null ? [(int) $validated['privateNetworkId']] : null,
                'labels' => $this->providerLabels(),
            ]);

            if (! is_string($provisionedServer->preferredHost) || trim($provisionedServer->preferredHost) === '') {
                throw new ProvisioningException('Hetzner did not return a reachable public IP address, so Nodepilot skipped inventory registration.');
            }

            $server = DB::transaction(function () use ($validated, $provisionedServer, $sshKey): Server {
                $server = Server::create([
                    'name' => $validated['name'],
                    'slug' => $validated['inventorySlug'],
                    'description' => $validated['description'] ?: null,
                    'provisioning_source' => 'hetzner_cloud',
                    'provider_server_id' => $provisionedServer->providerServerId,
                    'provisioning_state' => 'awaiting_ssh',
                    'provider_metadata_json' => $provisionedServer->providerMetadata,
                    'host' => $provisionedServer->preferredHost,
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
                    'provisioned_at' => now(),
                    'tags' => null,
                ]);

                $auditLog = app(AuditLogService::class)->start(
                    user: Filament::auth()->user(),
                    server: $server,
                    actionType: 'server.provision',
                    targetType: 'server',
                    targetName: $server->name,
                    parameters: [
                        'provider' => 'hetzner_cloud',
                        'provider_server_id' => $provisionedServer->providerServerId,
                        'server_type' => $validated['serverType'],
                        'image' => $validated['image'],
                        'location' => $validated['location'],
                        'private_network_id' => $validated['privateNetworkId'] ?: null,
                        'ssh_key_id' => $sshKey->getKey(),
                    ],
                );

                app(AuditLogService::class)->markSucceeded(
                    $auditLog,
                    sprintf('Provisioned in Hetzner and registered in Nodepilot with host %s.', $server->host),
                );

                return $server;
            });
        } catch (ProvisioningException $exception) {
            if ($this->shouldTreatProvisioningExceptionAsStaleAvailability($exception)) {
                app(HetznerCloudCatalogService::class)->refreshServerTypes();
                $this->normalizeFilters();
                $this->serverType = null;
                $this->addError('serverType', 'The selected server type is no longer available for the current location. Refresh availability and choose again.');

                Notification::make()
                    ->title('Availability changed')
                    ->body('Hetzner rejected the selected server type for this location. Nodepilot refreshed the availability snapshot; choose a currently supported type and try again.')
                    ->danger()
                    ->send();

                return;
            }

            Notification::make()
                ->title('Provisioning failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Provisioning completed but inventory registration failed')
                ->body('Verify the server in Hetzner before retrying. Nodepilot could not finish creating the local inventory record.')
                ->danger()
                ->send();

            return;
        }

        $bootstrapActionId = $this->dispatchAutomaticPushAgentInstall($server);

        Notification::make()
            ->title('Hetzner server provisioned')
            ->body($bootstrapActionId !== null
                ? 'Registered in Nodepilot. Nodepilot queued the push-agent install and will keep the bootstrap session visible while SSH comes up.'
                : 'Registered in Nodepilot. Next step: wait for SSH to come up, then open the server and run Test connection.')
            ->success()
            ->send();

        $this->redirect(ServerResource::getUrl('view', array_filter([
            'record' => $server,
            'tab' => $bootstrapActionId !== null ? 'history' : null,
            'action' => $bootstrapActionId,
        ], fn (mixed $value): bool => $value !== null)));
    }

    protected function shouldTreatProvisioningExceptionAsStaleAvailability(ProvisioningException $exception): bool
    {
        $message = strtolower(trim($exception->getMessage()));

        return $message !== '' && (
            str_contains($message, 'unsupported location for server type')
            || str_contains($message, 'server type unavailable in the selected location')
        );
    }

    /**
     * @return array<string, string>
     */
    protected function providerLabels(): array
    {
        return app(HetznerServerLabelBuilder::class)->nodepilotLabels(
            slug: $this->inventorySlug,
            environment: $this->environment,
        );
    }

    public function shouldOfferAutomaticPushAgentInstall(): bool
    {
        return $this->runtimeTelemetryTransport === 'push';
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
                'queued_from' => 'hetzner_provision',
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

    protected function normalizeFilters(): void
    {
        if ($this->cpuTypeFilter !== '' && ! $this->isCpuTypeAvailable($this->cpuTypeFilter)) {
            $this->cpuTypeFilter = '';
        }

        if ($this->categoryFilter !== '' && ($this->cpuTypeFilter === '' || ! $this->isCategoryAvailable($this->cpuTypeFilter, $this->categoryFilter))) {
            $this->categoryFilter = '';
        }

        if ($this->categoryFilter === '' || $this->cpuTypeFilter === '') {
            $this->architectureFilter = '';
        } else {
            $defaultArchitecture = $this->defaultArchitectureFor($this->cpuTypeFilter, $this->categoryFilter);

            if ($defaultArchitecture === null) {
                $this->architectureFilter = '';
            } elseif ($this->architectureFilter === '' || ! $this->isArchitectureAvailable($this->cpuTypeFilter, $this->categoryFilter, $this->architectureFilter)) {
                $this->architectureFilter = $defaultArchitecture;
            }
        }

        $defaultLocation = $this->defaultLocationForCurrentFilters();

        if ($defaultLocation === null) {
            $this->location = null;
        } elseif ($this->location === null || ! $this->isLocationAvailable($this->location)) {
            $this->location = $defaultLocation;
        }

        if ($this->serverType !== null) {
            $selectedExists = collect($this->getServerTypeRows())
                ->contains(fn (array $row): bool => $row['code'] === $this->serverType && ($row['available_in_location'] ?? false));

            if (! $selectedExists) {
                $this->serverType = null;
            }
        }

        if (! $this->selectedPrivateNetworkIsAvailable()) {
            $this->privateNetworkId = null;
        }

        $this->normalizeImageSelection();
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function matchingServerTypes(?string $cpuType = null, ?string $category = null, ?string $architecture = null, ?string $location = null): array
    {
        return $this->filterServerTypes(
            app(HetznerCloudCatalogService::class)->serverTypes(),
            $cpuType,
            $category,
            $architecture,
            $location,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $serverTypes
     * @return list<array<string, mixed>>
     */
    protected function filterServerTypes(array $serverTypes, ?string $cpuType = null, ?string $category = null, ?string $architecture = null, ?string $location = null): array
    {
        return collect($serverTypes)
            ->map(function (array $serverType): array {
                $serverType['architecture'] = $this->normalizeArchitectureValue((string) ($serverType['architecture'] ?? ''));
                $serverType['category'] = $this->normalizeCategoryValue((string) ($serverType['category'] ?? ''));

                return $serverType;
            })
            ->filter(function (array $serverType) use ($cpuType, $category, $architecture, $location): bool {
                if ($cpuType !== null && ($serverType['cpu_type'] ?? null) !== $cpuType) {
                    return false;
                }

                if ($category !== null && ($serverType['category'] ?? null) !== $category) {
                    return false;
                }

                if ($architecture !== null && ($serverType['architecture'] ?? null) !== $architecture) {
                    return false;
                }

                if ($location !== null && ! $this->serverTypeHasLocation($serverType, $location)) {
                    return false;
                }

                return true;
            })
            ->values()
            ->all();
    }

    protected function normalizeArchitectureValue(string $architecture): string
    {
        return match (strtolower(trim($architecture))) {
            'arm', 'arm64', 'aarch64' => 'arm64',
            default => 'x86',
        };
    }

    protected function normalizeCategoryValue(string $category): string
    {
        return match (strtolower(trim($category))) {
            'cost_optimized' => 'cpu_optimized',
            default => strtolower(trim($category)),
        };
    }

    /**
     * @param  array<string, mixed>  $serverType
     */
    protected function serverTypeHasLocation(array $serverType, string $location): bool
    {
        return collect($serverType['prices'] ?? [])
            ->contains(fn (mixed $price): bool => is_array($price) && ($price['location'] ?? null) === $location);
    }

    protected function defaultLocationForCurrentFilters(): ?string
    {
        foreach (array_keys($this->locationCards()) as $location) {
            if ($this->isLocationAvailable($location)) {
                return $location;
            }
        }

        return null;
    }

    protected function isServerTypeAvailableInSelectedLocation(string $serverType): bool
    {
        $row = collect($this->getServerTypeRows())->firstWhere('code', $serverType);

        return is_array($row) && (bool) ($row['available_in_location'] ?? false);
    }

    protected function selectedServerTypeIsStillAvailable(): bool
    {
        if ($this->serverType === null || $this->location === null) {
            return false;
        }

        $freshServerTypes = app(HetznerCloudCatalogService::class)->refreshServerTypes();

        return collect($this->filterServerTypes(
            $freshServerTypes,
            $this->cpuTypeFilter !== '' ? $this->cpuTypeFilter : null,
            $this->categoryFilter !== '' ? $this->categoryFilter : null,
            $this->architectureFilter !== '' ? $this->architectureFilter : null,
            $this->location,
        ))->contains(fn (array $serverType): bool => ($serverType['name'] ?? null) === $this->serverType);
    }

    protected function selectedImageIsStillAvailable(): bool
    {
        $catalog = app(HetznerCloudCatalogService::class);
        $architecture = $this->selectedArchitectureValue();

        if ($this->imageSelectionType === 'app') {
            return collect($catalog->appImages(true))
                ->map(function (array $image): array {
                    $image['architecture'] = $this->normalizeArchitectureValue((string) ($image['architecture'] ?? ''));

                    return $image;
                })
                ->contains(fn (array $image): bool => ($image['name'] ?? null) === $this->image && ($image['architecture'] ?? null) === $architecture);
        }

        return collect($catalog->systemImages(true))
            ->map(function (array $image): array {
                $image['architecture'] = $this->normalizeArchitectureValue((string) ($image['architecture'] ?? ''));

                return $image;
            })
            ->contains(fn (array $image): bool => ($image['name'] ?? null) === $this->image && ($image['architecture'] ?? null) === $architecture);
    }

    protected function defaultArchitectureFor(string $cpuType, string $category): ?string
    {
        foreach (array_keys($this->architectureFilterOptions()) as $architecture) {
            if ($this->isArchitectureAvailable($cpuType, $category, $architecture)) {
                return $architecture;
            }
        }

        return null;
    }

    protected function normalizeImageSelection(): void
    {
        $systemFamilies = $this->systemImageFamilies();
        $appCards = $this->appImageCards();

        if ($this->imageSelectionType === 'app') {
            $selectedApp = collect($appCards)->firstWhere('code', $this->image);

            if (is_array($selectedApp) && ($selectedApp['available'] ?? false)) {
                return;
            }

            $firstAvailableApp = collect($appCards)->first(fn (array $app): bool => $app['available']);

            if (is_array($firstAvailableApp)) {
                $this->image = $firstAvailableApp['code'];

                return;
            }

            $this->imageSelectionType = 'system';
        }

        $selectedFamily = $this->selectedSystemImageFamily($systemFamilies, $this->image);

        if ($selectedFamily !== null) {
            $this->imageFamily = $selectedFamily;

            return;
        }

        if ($this->imageFamily !== '' && isset($systemFamilies[$this->imageFamily])) {
            $firstVersion = $systemFamilies[$this->imageFamily]['versions'][0] ?? null;

            if (is_array($firstVersion)) {
                $this->image = $firstVersion['code'];

                return;
            }
        }

        $firstFamilyKey = array_key_first($systemFamilies);

        if ($firstFamilyKey !== null) {
            $this->imageFamily = $firstFamilyKey;
            $firstVersion = $systemFamilies[$firstFamilyKey]['versions'][0] ?? null;

            if (is_array($firstVersion)) {
                $this->image = $firstVersion['code'];
            }
        }
    }

    /**
     * @param  array<string, array{name:string,summary:string,versions:list<array{code:string,label:string,selected:bool}>}>  $families
     */
    protected function selectedSystemImageFamily(array $families, string $image): ?string
    {
        foreach ($families as $family => $familyCard) {
            if (collect($familyCard['versions'])->contains(fn (array $version): bool => ($version['code'] ?? null) === $image)) {
                return $family;
            }
        }

        return null;
    }

    protected function selectedArchitectureValue(): string
    {
        return $this->architectureFilter !== '' ? $this->architectureFilter : 'x86';
    }

    protected function selectedLocationNetworkZone(): ?string
    {
        if ($this->location === null || ! isset($this->locationCards()[$this->location])) {
            return null;
        }

        return (string) $this->locationCards()[$this->location]['region'];
    }

    /**
     * @param  array<string, mixed>  $network
     */
    protected function networkZoneValue(array $network): string
    {
        $topLevelZone = trim((string) ($network['network_zone'] ?? ''));

        if ($topLevelZone !== '') {
            return $topLevelZone;
        }

        $subnetZone = collect($network['subnets'] ?? [])
            ->first(fn (mixed $subnet): bool => is_array($subnet) && trim((string) ($subnet['network_zone'] ?? '')) !== '');

        return is_array($subnetZone) ? trim((string) ($subnetZone['network_zone'] ?? '')) : '';
    }

    protected function selectedPrivateNetworkIsAvailable(): bool
    {
        if ($this->privateNetworkId === null) {
            return true;
        }

        $network = $this->privateNetworkCards()[$this->privateNetworkId] ?? null;

        return is_array($network) && (bool) ($network['available'] ?? false);
    }

    /**
     * @return array<string, array{name:string,summary:string}>
     */
    protected function systemImageFamilyDefinitions(): array
    {
        return [
            'ubuntu' => ['name' => 'Ubuntu', 'summary' => 'General-purpose Linux distribution with broad package support.'],
            'fedora' => ['name' => 'Fedora', 'summary' => 'Fast-moving upstream distribution with current releases.'],
            'debian' => ['name' => 'Debian', 'summary' => 'Stable base image with long-lived package ecosystem.'],
            'centos' => ['name' => 'CentOS', 'summary' => 'CentOS Stream images for Red Hat-compatible workloads.'],
            'rocky' => ['name' => 'Rocky Linux', 'summary' => 'Enterprise Linux compatible image with long support windows.'],
            'alma' => ['name' => 'AlmaLinux', 'summary' => 'Enterprise Linux compatible image maintained as a community fork.'],
            'opensuse' => ['name' => 'openSUSE', 'summary' => 'openSUSE Leap images for SUSE-style package workflows.'],
        ];
    }

    /**
     * @return array<string, array{name:string,summary:string,version_label:string}>
     */
    protected function appImageDefinitions(): array
    {
        return [
            'coolify' => ['name' => 'Coolify', 'summary' => 'Self-hosted deployment platform image maintained by Hetzner.', 'version_label' => 'Latest'],
            'docker-ce' => ['name' => 'Docker CE', 'summary' => 'Docker Community Edition image for container-first hosts.', 'version_label' => 'Latest'],
            'gitlab' => ['name' => 'GitLab CE', 'summary' => 'Prebuilt GitLab Community Edition application image.', 'version_label' => 'Latest'],
            'jitsi' => ['name' => 'Jitsi Meet', 'summary' => 'Prebuilt Jitsi conferencing image.', 'version_label' => 'Latest'],
            'lamp' => ['name' => 'LAMP Stack', 'summary' => 'Apache, MariaDB, and PHP base application image.', 'version_label' => 'Latest'],
            'nextcloud' => ['name' => 'Nextcloud', 'summary' => 'Prebuilt Nextcloud application image.', 'version_label' => 'Latest'],
            'owncast' => ['name' => 'Owncast', 'summary' => 'Prebuilt Owncast live streaming image.', 'version_label' => 'Latest'],
            'photoprism' => ['name' => 'PhotoPrism', 'summary' => 'Prebuilt PhotoPrism image for photo library workloads.', 'version_label' => 'Latest'],
            'prometheus-grafana' => ['name' => 'Prometheus Grafana', 'summary' => 'Combined Prometheus and Grafana monitoring image.', 'version_label' => 'Latest'],
            'rustdesk' => ['name' => 'RustDesk', 'summary' => 'Prebuilt RustDesk remote desktop image.', 'version_label' => 'Latest'],
            'wireguard' => ['name' => 'WireGuard', 'summary' => 'WireGuard VPN image maintained by Hetzner.', 'version_label' => 'Latest'],
            'wordpress' => ['name' => 'WordPress', 'summary' => 'Prebuilt WordPress image maintained by Hetzner.', 'version_label' => 'Latest'],
        ];
    }

    protected function sortableVersionValue(string $version): string
    {
        preg_match_all('/\d+/', $version, $matches);

        return collect($matches[0] ?? [])->map(fn (string $part): string => str_pad($part, 5, '0', STR_PAD_LEFT))->implode('.');
    }
}
