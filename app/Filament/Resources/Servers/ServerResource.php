<?php

namespace App\Filament\Resources\Servers;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ProviderCapability;
use App\Domain\Provisioning\ProviderCatalog;
use App\Domain\Provisioning\ProviderProjectManager;
use App\Domain\Provisioning\ProviderServerPowerActionService;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentException;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentService;
use App\Domain\Ssh\ManagedKnownHostsService;
use App\Domain\Ssh\SshKeyProvisioner;
use App\Domain\Ssh\UninstallRuntimeTelemetryAgentException;
use App\Domain\Ssh\UninstallRuntimeTelemetryAgentService;
use App\Domain\Telemetry\PushTelemetrySettingsManager;
use App\Filament\Resources\Servers\Pages\AdoptHetznerServer;
use App\Filament\Resources\Servers\Pages\AdoptUpcloudServer;
use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ProvisionHetznerServer;
use App\Filament\Resources\Servers\Pages\ProvisionUpcloudServer;
use App\Filament\Resources\Servers\Pages\ViewContainerLogs;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Jobs\RefreshServerStatusJob;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\SshKey;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonInterval;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Nakanakaii\Countries\Countries;
use Nakanakaii\FilamentCountries\Forms\Components\CountrySelect;

class ServerResource extends Resource
{
    protected const STATUS_STALE_AFTER_MINUTES = 15;

    protected static ?string $model = Server::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?string $navigationLabel = 'Servers';

    protected static ?string $modelLabel = 'Server';

    protected static ?string $pluralModelLabel = 'Servers';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['sshKey', 'latestStatusSnapshot']);
    }

    protected static function latestSnapshot(?Server $record): ?ServerStatus
    {
        return $record?->latestStatusSnapshot;
    }

    protected static function statusPresentation(?Server $record): array
    {
        $snapshot = static::latestSnapshot($record);

        if ($snapshot === null) {
            return [
                'label' => 'Missing',
                'color' => 'gray',
            ];
        }

        if ($snapshot->collected_at->lt(now()->subMinutes(static::STATUS_STALE_AFTER_MINUTES))) {
            return [
                'label' => 'Stale',
                'color' => 'warning',
            ];
        }

        return [
            'label' => 'Fresh',
            'color' => 'success',
        ];
    }

    protected static function formattedLastContact(?Server $record): string
    {
        $snapshot = static::latestSnapshot($record);

        return $snapshot?->collected_at?->toDateTimeString() ?? 'Not collected yet';
    }

    protected static function formattedObservedStatus(?Server $record): string
    {
        if ($record === null || blank($record->last_status)) {
            return 'Unknown';
        }

        return str($record->last_status)
            ->replace('_', ' ')
            ->title()
            ->value();
    }

    protected static function formattedObservedLastSeen(?Server $record): string
    {
        return $record?->last_seen_at?->toDateTimeString() ?? 'Not observed yet';
    }

    protected static function formattedDockerCapability(?Server $record): string
    {
        return match (true) {
            $record === null => 'Not probed yet',
            $record->has_docker => 'Docker detected',
            default => 'Docker not detected',
        };
    }

    protected static function formattedDockerVersion(?Server $record): string
    {
        return static::latestSnapshot($record)?->docker_version ?? 'Not collected yet';
    }

    protected static function formattedDockerComposeVersion(?Server $record): string
    {
        return static::latestSnapshot($record)?->docker_compose_version ?? 'Not collected yet';
    }

    protected static function formattedRuntimeTelemetryTransport(?Server $record): string
    {
        return $record?->runtime_telemetry_transport === 'push'
            ? 'Push agent to Nodepilot'
            : 'SSH only';
    }

    public static function provisioningSourceOptions(): array
    {
        return ['manual' => 'Manual inventory'] + app(ProviderCatalog::class)->providerOptions(includeUnimplemented: true);
    }

    public static function provisioningStateOptions(): array
    {
        return [
            'requested' => 'Requested',
            'submitting' => 'Submitting',
            'provisioning' => 'Provisioning',
            'provisioned' => 'Provisioned',
            'awaiting_ssh' => 'Awaiting SSH',
            'bootstrap_pending' => 'Bootstrap pending',
            'managed' => 'Managed',
            'failed' => 'Failed',
            'deleted' => 'Deleted',
        ];
    }

    public static function environmentOptions(): array
    {
        $defaults = [
            'home' => 'Home',
            'lab' => 'Lab',
            'prod' => 'Prod',
            'test' => 'Test',
        ];

        $discovered = Server::query()
            ->whereNotNull('environment')
            ->pluck('environment')
            ->filter(fn (mixed $environment): bool => is_string($environment) && trim($environment) !== '')
            ->mapWithKeys(fn (string $environment): array => [$environment => str($environment)->replace('_', ' ')->title()->value()])
            ->all();

        return $defaults + $discovered;
    }

    public static function provisionPageNameForProvider(?string $providerKey): ?string
    {
        return app(ProviderCatalog::class)->pageName($providerKey, 'provision');
    }

    public static function adoptPageNameForProvider(?string $providerKey): ?string
    {
        return app(ProviderCatalog::class)->pageName($providerKey, 'adopt');
    }

    public static function provisionUrlForProvider(?string $providerKey): ?string
    {
        if (! app(ProviderCatalog::class)->supports($providerKey, ProviderCapability::CAN_CREATE)) {
            return null;
        }

        $pageName = static::provisionPageNameForProvider($providerKey);

        return $pageName !== null ? static::getUrl($pageName) : null;
    }

    public static function adoptUrlForProvider(?string $providerKey): ?string
    {
        if (! app(ProviderCatalog::class)->supports($providerKey, ProviderCapability::CAN_ADOPT)) {
            return null;
        }

        $pageName = static::adoptPageNameForProvider($providerKey);

        return $pageName !== null ? static::getUrl($pageName) : null;
    }

    public static function formattedProvisioningSource(?Server $record): string
    {
        return static::provisioningSourceOptions()[$record?->provisioning_source ?? 'manual'] ?? 'Unknown';
    }

    public static function formattedProviderLocation(?Server $record): string
    {
        $locationCode = static::providerLocationCode($record);

        if ($locationCode === null) {
            return 'Not set';
        }

        $providerKey = $record?->provisioning_source;
        $location = app(ProviderCatalog::class)->locationLabel($providerKey, $locationCode);

        if (! is_string($location) || $location === '') {
            return strtoupper($locationCode);
        }

        return sprintf('%s (%s)', $location, strtoupper($locationCode));
    }

    protected static function formattedProviderLocationWithFlag(?Server $record): HtmlString|string
    {
        $location = static::formattedProviderLocation($record);
        $countryIsoCode = static::providerCountryIsoCode($record);

        if ($countryIsoCode === null) {
            return $location;
        }

        $flagUrl = asset(sprintf('vendor/countries/flags/%s.png', strtolower($countryIsoCode)));

        return new HtmlString(sprintf(
            '<span class="inline-flex items-center gap-2"><img src="%s" alt="" class="h-4 w-5 shrink-0 rounded-sm object-cover" /><span>%s</span></span>',
            e($flagUrl),
            e($location),
        ));
    }

    protected static function providerCountryIsoCode(?Server $record): ?string
    {
        $locationCode = static::providerLocationCode($record);

        if ($locationCode === null) {
            return null;
        }

        return app(ProviderCatalog::class)->locationCountryIsoCode($record?->provisioning_source, $locationCode);
    }

    protected static function providerLocationCode(?Server $record): ?string
    {
        return app(ProviderCatalog::class)->locationCode($record?->provisioning_source, $record?->provider_metadata_json);
    }

    public static function formattedProvisioningState(?Server $record): string
    {
        if ($record === null || blank($record->provisioning_state)) {
            return 'Not set';
        }

        return static::provisioningStateOptions()[$record->provisioning_state] ?? str($record->provisioning_state)->replace('_', ' ')->title()->value();
    }

    protected static function formattedProviderMetadata(?Server $record): string
    {
        if ($record === null || ! is_array($record->provider_metadata_json) || $record->provider_metadata_json === []) {
            return 'No provider metadata stored.';
        }

        return json_encode($record->provider_metadata_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: 'No provider metadata stored.';
    }

    public static function formattedProviderStatus(?Server $record): string
    {
        $status = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'status');

        if (! is_string($status) || trim($status) === '') {
            return 'Not available';
        }

        return str($status)->replace('_', ' ')->title()->value();
    }

    protected static function normalizedProviderLifecycleState(?Server $record): ?string
    {
        $status = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'status');

        if (! is_string($status) || trim($status) === '') {
            return null;
        }

        return strtolower(trim($status));
    }

    protected static function providerLifecycleIndicatorTone(?Server $record): string
    {
        if (($record?->provisioning_source ?? 'manual') === 'manual') {
            return 'gray';
        }

        if (($record?->provisioning_state ?? null) === 'deleted') {
            return 'danger';
        }

        return match (static::normalizedProviderLifecycleState($record)) {
            'running', 'started' => 'success',
            'deleted', 'terminated', 'destroyed' => 'danger',
            null => 'gray',
            default => 'warning',
        };
    }

    protected static function providerLifecycleIndicatorClass(?Server $record): string
    {
        return match (static::providerLifecycleIndicatorTone($record)) {
            'success' => 'bg-success-500',
            'danger' => 'bg-danger-500',
            'warning' => 'bg-warning-500',
            default => 'bg-gray-400',
        };
    }

    protected static function providerLifecycleIndicatorLabel(?Server $record): string
    {
        if (($record?->provisioning_state ?? null) === 'deleted') {
            return 'Deleted';
        }

        $status = static::formattedProviderStatus($record);

        return $status !== 'Not available' ? $status : 'Provider status unavailable';
    }

    protected static function formattedNameWithProviderIndicator(?Server $record): HtmlString|string
    {
        $name = trim((string) ($record?->name ?? ''));

        if ($name === '') {
            return 'Unknown';
        }

        if (($record?->provisioning_source ?? 'manual') === 'manual') {
            return $name;
        }

        return new HtmlString(sprintf(
            '<span class="inline-flex items-center gap-2"><span class="h-2 w-2 rounded-full %s" title="%s"></span><span>%s</span></span>',
            e(static::providerLifecycleIndicatorClass($record)),
            e(static::providerLifecycleIndicatorLabel($record)),
            e($name),
        ));
    }

    public static function providerStatusExplanation(?Server $record): ?string
    {
        if ($record === null || ($record->provisioning_source ?? 'manual') === 'manual') {
            return null;
        }

        $providerField = match ($record->provisioning_source) {
            'hetzner_cloud' => 'status',
            'upcloud' => 'state',
            default => 'provider status field',
        };

        return sprintf(
            'This is the last provider lifecycle state saved in provider metadata. It currently comes from the %s field in the provider API payload when Nodepilot stores or refreshes provider metadata. It is not a live SSH or runtime telemetry signal.',
            $providerField,
        );
    }

    public static function formattedProviderMetadataRefreshedAt(?Server $record): string
    {
        return $record?->provider_metadata_refreshed_at?->toDateTimeString() ?? 'Not refreshed yet';
    }

    public static function formattedProviderInstanceType(?Server $record): string
    {
        $instanceType = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'instance_type');

        if (! is_string($instanceType) || trim($instanceType) === '') {
            return 'Not available';
        }

        return strtoupper(trim($instanceType));
    }

    public static function formattedProviderImage(?Server $record): string
    {
        $imageDescription = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'image_description');
        $imageName = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'image_name');

        if (is_string($imageDescription) && trim($imageDescription) !== '') {
            return trim($imageDescription);
        }

        if (is_string($imageName) && trim($imageName) !== '') {
            return trim($imageName);
        }

        return 'Not available';
    }

    public static function formattedProviderPublicIpv4(?Server $record): string
    {
        $ipv4 = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'public_ipv4');

        return is_string($ipv4) && trim($ipv4) !== '' ? trim($ipv4) : 'Not available';
    }

    public static function formattedProviderPublicIpv6(?Server $record): string
    {
        $ipv6 = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'public_ipv6');

        return is_string($ipv6) && trim($ipv6) !== '' ? trim($ipv6) : 'Not available';
    }

    public static function formattedProviderLabels(?Server $record): string
    {
        $labels = app(ProviderCatalog::class)->metadataValue($record?->provisioning_source, $record?->provider_metadata_json, 'labels');

        if (! is_array($labels) || $labels === []) {
            return 'No provider labels stored.';
        }

        $formatted = collect($labels)
            ->filter(fn (mixed $value, mixed $key): bool => is_string($key) && trim($key) !== '' && is_string($value) && trim($value) !== '')
            ->map(fn (string $value, string $key): string => sprintf('%s=%s', $key, $value))
            ->sort()
            ->values()
            ->all();

        return $formatted === [] ? 'No provider labels stored.' : implode(', ', $formatted);
    }

    protected static function runtimeTelemetryIngestUrl(?Server $record): string
    {
        if ($record === null || blank($record->slug)) {
            return '/api/servers/{server-slug}/runtime-telemetry';
        }

        $baseUrl = config('nodepilot.runtime_telemetry.public_base_url');
        $path = route('api.runtime-telemetry.ingest', ['server' => $record->slug], false);

        if (is_string($baseUrl) && trim($baseUrl) !== '') {
            return rtrim(trim($baseUrl), '/').$path;
        }

        return route('api.runtime-telemetry.ingest', ['server' => $record->slug]);
    }

    protected static function formattedUptime(?Server $record): string
    {
        $snapshot = static::latestSnapshot($record);

        if ($snapshot === null) {
            return 'Not collected yet';
        }

        return CarbonInterval::seconds($snapshot->uptime_seconds)
            ->cascade()
            ->forHumans(short: true);
    }

    protected static function formattedLoadAverage(?Server $record): string
    {
        $snapshot = static::latestSnapshot($record);

        if ($snapshot === null) {
            return 'Not collected yet';
        }

        return sprintf('%.2f / %.2f / %.2f', $snapshot->cpu_load_1, $snapshot->cpu_load_5, $snapshot->cpu_load_15);
    }

    protected static function formattedMemory(?Server $record): string
    {
        $snapshot = static::latestSnapshot($record);

        if ($snapshot === null) {
            return 'Not collected yet';
        }

        return sprintf('%d / %d MB', $snapshot->memory_used_mb, $snapshot->memory_total_mb);
    }

    protected static function formattedDisk(?Server $record): string
    {
        $snapshot = static::latestSnapshot($record);

        if ($snapshot === null || $snapshot->disk_total_kb === 0) {
            return 'Not collected yet';
        }

        $usagePercent = ($snapshot->disk_used_kb / $snapshot->disk_total_kb) * 100;

        return sprintf('%s: %.1f%% used', $snapshot->mount_point, $usagePercent);
    }

    public static function getInlineSshKeyAction(string $statePath = 'data.ssh_key_id'): Action
    {
        return Action::make('createSshKey')
            ->label('New SSH key')
            ->icon(Heroicon::OutlinedPlus)
            ->modalWidth('3xl')
            ->modalHeading('Create SSH key')
            ->modalDescription('Nodepilot will generate and store the private key internally. You will be able to copy the public key afterwards from the SSH key record.')
            ->schema([
                Section::make('Key identity')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                                if (($get('slug') ?? '') !== Str::slug($old ?? '')) {
                                    return;
                                }

                                $set('slug', Str::slug($state ?? ''));
                            }),
                        TextInput::make('slug')
                            ->required()
                            ->alphaDash()
                            ->rule('regex:/^[a-z0-9-]+$/')
                            ->maxLength(255)
                            ->unique(SshKey::class, 'slug'),
                        TextInput::make('algorithm')
                            ->required()
                            ->default('ed25519')
                            ->datalist(['ed25519', 'rsa', 'ecdsa']),
                    ]),
                Section::make('Notes')
                    ->schema([
                        Select::make('is_active')
                            ->required()
                            ->boolean()
                            ->options([
                                true => 'Active',
                                false => 'Inactive',
                            ])
                            ->default(true),
                        Textarea::make('notes')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
            ])
            ->action(function (array $data, $livewire) use ($statePath): void {
                $generated = app(SshKeyProvisioner::class)->generate(
                    slug: $data['slug'],
                    algorithm: $data['algorithm'],
                );

                $sshKey = SshKey::create(array_merge($data, $generated));

                data_set($livewire, $statePath, $sshKey->getKey());
            });
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Inventory')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                                if (($get('slug') ?? '') !== Str::slug($old ?? '')) {
                                    return;
                                }

                                $set('slug', Str::slug($state ?? ''));
                            })
                            ->required()
                            ->maxLength(255),
                        TextInput::make('slug')
                            ->required()
                            ->alphaDash()
                            ->rule('regex:/^[a-z0-9-]+$/')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Generated from the name by default, but you can customize it.'),
                        Select::make('environment')
                            ->required()
                            ->options(static::environmentOptions()),
                        TagsInput::make('tags')
                            ->placeholder('Add tags'),
                        Textarea::make('description')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
                Section::make('Provisioning')
                    ->columns(2)
                    ->schema([
                        Select::make('provisioning_source')
                            ->label('Provisioning source')
                            ->required()
                            ->default('manual')
                            ->live()
                            ->options(static::provisioningSourceOptions())
                            ->helperText('Manual inventory remains the default. Provider-backed servers use the same inventory record with additional metadata.'),
                        Select::make('provisioning_state')
                            ->label('Provisioning state')
                            ->options(static::provisioningStateOptions())
                            ->visible(fn (Get $get): bool => $get('provisioning_source') !== 'manual')
                            ->helperText('Tracks where a provider-created machine sits before it becomes a fully managed Nodepilot server.'),
                        TextInput::make('provider_server_id')
                            ->label('Provider server ID')
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => $get('provisioning_source') !== 'manual'),
                        Textarea::make('provider_metadata_json')
                            ->label('Provider metadata (JSON)')
                            ->rows(6)
                            ->formatStateUsing(function ($state): string {
                                if (is_array($state)) {
                                    return json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '';
                                }

                                return (string) ($state ?? '');
                            })
                            ->dehydrateStateUsing(function (?string $state): ?array {
                                $trimmed = trim((string) $state);

                                if ($trimmed === '') {
                                    return null;
                                }

                                $decoded = json_decode($trimmed, true);

                                return is_array($decoded) ? $decoded : null;
                            })
                            ->rules(['nullable', 'json'])
                            ->visible(fn (Get $get): bool => $get('provisioning_source') !== 'manual')
                            ->columnSpanFull()
                            ->helperText('Optional provider response metadata kept with the inventory record for operator context.'),
                    ]),
                Section::make('Connectivity')
                    ->columns(2)
                    ->schema([
                        TextInput::make('host')
                            ->required()
                            ->maxLength(255)
                            ->helperText('Accepts a hostname, IPv4 address, or IPv6 address.'),
                        TextInput::make('port')
                            ->required()
                            ->numeric()
                            ->default(22)
                            ->minValue(1)
                            ->maxValue(65535),
                        Select::make('connection_type')
                            ->required()
                            ->default('ssh')
                            ->options([
                                'ssh' => 'SSH',
                            ]),
                        TextInput::make('ssh_user')
                            ->required()
                            ->maxLength(255),
                        Hidden::make('auth_method')
                            ->default('ssh_key'),
                        Select::make('ssh_key_id')
                            ->label('SSH key')
                            ->relationship('sshKey', 'name', fn ($query) => $query->where('is_active', true))
                            ->getOptionLabelFromRecordUsing(fn (SshKey $record): string => "{$record->name} ({$record->fingerprint})")
                            ->searchable()
                            ->preload()
                            ->required()
                            ->suffixAction(static::getInlineSshKeyAction(), true)
                            ->helperText('Select a stored SSH key record or create a new one inline. You can review the public key afterwards in SSH Keys. Password authentication is intentionally unsupported.'),
                    ]),
                Section::make('Runtime telemetry')
                    ->columns(2)
                    ->schema([
                        Select::make('runtime_telemetry_transport')
                            ->label('Telemetry transport')
                            ->required()
                            ->default('ssh')
                            ->live()
                            ->options([
                                'ssh' => 'SSH only',
                                'push' => 'Push agent to Nodepilot',
                            ])
                            ->helperText('SSH remains the bootstrap and action path. Push mode only changes how lightweight runtime telemetry reaches Nodepilot.'),
                        TextInput::make('runtime_telemetry_token')
                            ->label('Ingest token')
                            ->password()
                            ->revealable()
                            ->default(fn (?Server $record): ?string => $record?->runtime_telemetry_token ?? Str::random(64))
                            ->maxLength(2048)
                            ->required(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                            ->visible(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                            ->columnSpanFull()
                            ->helperText('The monitored server POSTs telemetry to /api/servers/{server-slug}/runtime-telemetry with this bearer token. SSH remains required for bootstrap and actions.'),
                        TextInput::make('push_agent_interval_seconds')
                            ->label('Push agent interval (seconds)')
                            ->numeric()
                            ->default(PushTelemetrySettingsManager::DEFAULT_INTERVAL_SECONDS)
                            ->minValue(5)
                            ->required(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                            ->visible(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push'),
                        TextInput::make('push_agent_timeout_seconds')
                            ->label('Push agent timeout (seconds)')
                            ->numeric()
                            ->default(PushTelemetrySettingsManager::DEFAULT_TIMEOUT_SECONDS)
                            ->minValue(1)
                            ->required(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                            ->visible(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push'),
                        TextInput::make('push_agent_max_backoff_seconds')
                            ->label('Push agent max backoff (seconds)')
                            ->numeric()
                            ->default(PushTelemetrySettingsManager::DEFAULT_MAX_BACKOFF_SECONDS)
                            ->minValue(30)
                            ->required(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                            ->visible(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push'),
                        TextInput::make('push_agent_paused_poll_seconds')
                            ->label('Push agent paused poll (seconds)')
                            ->numeric()
                            ->default(PushTelemetrySettingsManager::DEFAULT_PAUSED_POLL_SECONDS)
                            ->minValue(30)
                            ->required(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                            ->visible(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                            ->columnSpanFull()
                            ->helperText('Nodepilot returns these settings in push API responses so the installed agent can adopt updated polling behavior without a fresh SSH reinstall.'),
                    ]),
                Section::make('Management')
                    ->columns(3)
                    ->schema([
                        Select::make('is_active')
                            ->required()
                            ->boolean()
                            ->options([
                                true => 'Active',
                                false => 'Inactive',
                            ])
                            ->default(true),
                        DateTimePicker::make('provisioned_at')
                            ->label('Provisioned at')
                            ->seconds(false),
                        DateTimePicker::make('managed_at')
                            ->label('Managed at')
                            ->seconds(false),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Inventory')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('environment')
                            ->badge(),
                        TextEntry::make('host'),
                        TextEntry::make('ssh_user')
                            ->label('SSH user'),
                        TextEntry::make('sshKey.name')
                            ->label('SSH key')
                            ->placeholder('No SSH key selected.'),
                        TextEntry::make('tags')
                            ->badge()
                            ->separator(', ')
                            ->placeholder('No tags assigned.'),
                    ]),
                Section::make('Provisioning')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('provisioning_source')
                            ->label('Provisioning source')
                            ->state(fn (?Server $record): string => static::formattedProvisioningSource($record))
                            ->badge(),
                        TextEntry::make('provisioning_state')
                            ->label('Provisioning state')
                            ->state(fn (?Server $record): string => static::formattedProvisioningState($record))
                            ->badge(),
                        TextEntry::make('provider_server_id')
                            ->label('Provider server ID')
                            ->placeholder('No provider server ID stored.'),
                        TextEntry::make('provider_location')
                            ->label('Provider location')
                            ->state(fn (?Server $record): string => static::formattedProviderLocation($record)),
                        TextEntry::make('provider_status')
                            ->label('Provider status')
                            ->state(fn (?Server $record): string => static::formattedProviderStatus($record)),
                        TextEntry::make('provider_instance_type')
                            ->label('Provider server type')
                            ->state(fn (?Server $record): string => static::formattedProviderInstanceType($record)),
                        TextEntry::make('provider_image')
                            ->label('Provider image')
                            ->state(fn (?Server $record): string => static::formattedProviderImage($record)),
                        TextEntry::make('provider_public_ipv4')
                            ->label('Provider public IPv4')
                            ->state(fn (?Server $record): string => static::formattedProviderPublicIpv4($record)),
                        TextEntry::make('provider_public_ipv6')
                            ->label('Provider public IPv6')
                            ->state(fn (?Server $record): string => static::formattedProviderPublicIpv6($record)),
                        TextEntry::make('provider_labels')
                            ->label('Provider labels')
                            ->state(fn (?Server $record): string => static::formattedProviderLabels($record))
                            ->columnSpanFull(),
                        TextEntry::make('provisioned_at')
                            ->label('Provisioned at')
                            ->placeholder('Not recorded.'),
                        TextEntry::make('managed_at')
                            ->label('Managed at')
                            ->placeholder('Not recorded.'),
                        TextEntry::make('provider_metadata_json')
                            ->label('Provider metadata')
                            ->state(fn (?Server $record): string => static::formattedProviderMetadata($record))
                            ->columnSpanFull(),
                    ]),
                Section::make('Runtime metadata')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('runtime_docker_capability')
                            ->label('Docker capability')
                            ->state(fn (?Server $record): string => static::formattedDockerCapability($record)),
                        TextEntry::make('runtime_telemetry_transport')
                            ->label('Runtime telemetry transport')
                            ->state(fn (?Server $record): string => static::formattedRuntimeTelemetryTransport($record)),
                        TextEntry::make('runtime_telemetry_ingest_url')
                            ->label('Runtime telemetry ingest URL')
                            ->state(fn (?Server $record): string => static::runtimeTelemetryIngestUrl($record))
                            ->visible(fn (?Server $record): bool => $record?->runtime_telemetry_transport === 'push'),
                        TextEntry::make('runtime_last_status')
                            ->label('Observed status')
                            ->state(fn (?Server $record): string => static::formattedObservedStatus($record)),
                        TextEntry::make('runtime_last_seen_at')
                            ->label('Observed last seen')
                            ->state(fn (?Server $record): string => static::formattedObservedLastSeen($record)),
                        TextEntry::make('runtime_last_contact')
                            ->label('Latest snapshot contact')
                            ->state(fn (?Server $record): string => static::formattedLastContact($record)),
                        TextEntry::make('runtime_docker_version')
                            ->label('Docker version')
                            ->state(fn (?Server $record): string => static::formattedDockerVersion($record)),
                        TextEntry::make('runtime_docker_compose_version')
                            ->label('Docker Compose version')
                            ->state(fn (?Server $record): string => static::formattedDockerComposeVersion($record)),
                    ]),
                Section::make('Latest status')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('status_freshness')
                            ->label('Status freshness')
                            ->state(fn (?Server $record): string => static::statusPresentation($record)['label'])
                            ->badge()
                            ->color(fn (?Server $record): string => static::statusPresentation($record)['color']),
                        TextEntry::make('latest_status_snapshot.collected_at')
                            ->label('Last contact')
                            ->state(fn (?Server $record): string => static::formattedLastContact($record)),
                        TextEntry::make('latest_status_snapshot.os_name')
                            ->label('Operating system')
                            ->state(fn (?Server $record): string => static::latestSnapshot($record)?->os_name ?? 'Not collected yet'),
                        TextEntry::make('latest_status_snapshot.kernel_version')
                            ->label('Kernel')
                            ->state(fn (?Server $record): string => static::latestSnapshot($record)?->kernel_version ?? 'Not collected yet'),
                        TextEntry::make('latest_status_snapshot.uptime_seconds')
                            ->label('Uptime')
                            ->state(fn (?Server $record): string => static::formattedUptime($record)),
                        TextEntry::make('latest_status_snapshot.cpu_load_1')
                            ->label('Load average')
                            ->state(fn (?Server $record): string => static::formattedLoadAverage($record)),
                        TextEntry::make('latest_status_snapshot.memory_total_mb')
                            ->label('Memory usage')
                            ->state(fn (?Server $record): string => static::formattedMemory($record)),
                        TextEntry::make('latest_status_snapshot.disk_total_kb')
                            ->label('Disk usage')
                            ->state(fn (?Server $record): string => static::formattedDisk($record)),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Name')
                    ->html()
                    ->state(fn (Server $record): HtmlString|string => static::formattedNameWithProviderIndicator($record))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('host')
                    ->searchable(),
                TextColumn::make('environment')
                    ->badge()
                    ->sortable(),
                TextColumn::make('provisioning_source')
                    ->label('Provider')
                    ->badge()
                    ->sortable()
                    ->formatStateUsing(fn (?string $state): string => static::provisioningSourceOptions()[$state ?? 'manual'] ?? 'Unknown')
                    ->color(fn (?Server $record): string => ($record?->provisioning_source ?? 'manual') === 'manual' ? 'gray' : 'info'),
                TextColumn::make('provider_location')
                    ->label('Location')
                    ->html()
                    ->state(fn (Server $record): HtmlString|string => static::formattedProviderLocationWithFlag($record)),
                IconColumn::make('has_docker')
                    ->label('Docker')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('status_summary')
                    ->label('Status')
                    ->state(fn (Server $record): string => static::statusPresentation($record)['label'])
                    ->badge()
                    ->color(fn (Server $record): string => static::statusPresentation($record)['color']),
                TextColumn::make('last_contact_summary')
                    ->label('Last seen')
                    ->state(fn (Server $record): string => static::formattedLastContact($record))
                    ->sortable()
                    ->placeholder('Never'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'fresh' => 'Fresh',
                        'stale' => 'Stale',
                        'missing' => 'Missing',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => static::applyStatusTableFilter($query, $data['value'] ?? null)),
                TernaryFilter::make('is_active')
                    ->label('Active'),
                TernaryFilter::make('has_docker')
                    ->label('Docker'),
                Filter::make('country')
                    ->label('Country')
                    ->schema([
                        CountrySelect::make('value')
                            ->label('Country')
                            ->options(static::countryFilterOptionsWithFlags())
                            ->imageFlags(),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => static::applyCountryTableFilter($query, $data['value'] ?? null)),
                SelectFilter::make('provisioning_source')
                    ->label('Provider')
                    ->options(static::providerFilterOptions()),
                SelectFilter::make('environment')
                    ->label('Environment')
                    ->options(static::environmentOptions()),
            ])
            ->recordActions([
                ActionGroup::make([
                    ActionGroup::make([
                        ViewAction::make(),
                        EditAction::make()
                            ->visible(fn (Server $record): bool => static::canEdit($record)),
                    ])
                        ->label('Open')
                        ->dropdown(false),
                    ActionGroup::make([
                        Action::make('startProviderServer')
                            ->label('Start Server')
                            ->icon(Heroicon::OutlinedPlay)
                            ->color('success')
                            ->requiresConfirmation()
                            ->modalHeading(fn (Server $record): string => sprintf('Start %s server', static::formattedProvisioningSource($record)))
                            ->modalDescription(fn (Server $record): string => static::providerPowerActionDescription($record, 'start'))
                            ->visible(fn (Server $record): bool => static::canStartProviderServer($record))
                            ->action(fn (Server $record): bool => static::requestProviderPowerAction($record, 'start')),
                        Action::make('stopProviderServer')
                            ->label('Stop Server')
                            ->icon(Heroicon::OutlinedPause)
                            ->color('warning')
                            ->requiresConfirmation()
                            ->modalHeading(fn (Server $record): string => sprintf('Stop %s server', static::formattedProvisioningSource($record)))
                            ->modalDescription(fn (Server $record): string => static::providerPowerActionDescription($record, 'stop'))
                            ->visible(fn (Server $record): bool => static::canStopProviderServer($record))
                            ->action(fn (Server $record): bool => static::requestProviderPowerAction($record, 'stop')),
                        Action::make('restartProviderServer')
                            ->label('Restart Server')
                            ->icon(Heroicon::OutlinedArrowPath)
                            ->color('gray')
                            ->requiresConfirmation()
                            ->modalHeading(fn (Server $record): string => sprintf('Restart %s server', static::formattedProvisioningSource($record)))
                            ->modalDescription(fn (Server $record): string => static::providerPowerActionDescription($record, 'restart'))
                            ->visible(fn (Server $record): bool => static::canRestartProviderServer($record))
                            ->action(fn (Server $record): bool => static::requestProviderPowerAction($record, 'restart')),
                        Action::make('viewContainerLogs')
                            ->label('Container Logs')
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->color('gray')
                            ->visible(fn (Server $record): bool => ($record->has_docker === true) && (Filament::auth()->user()?->can('manageActions', $record) ?? false))
                            ->url(fn (Server $record): string => static::getUrl('logs', ['record' => $record])),
                        Action::make('runTestConnection')
                            ->label('Test Connection')
                            ->icon(Heroicon::OutlinedArrowPath)
                            ->color('gray')
                            ->requiresConfirmation()
                            ->modalHeading('Test server connection')
                            ->modalDescription('Run the read-only SSH status probe now and store a fresh snapshot.')
                            ->visible(fn (Server $record): bool => (Filament::auth()->user()?->can('manageActions', $record) ?? false) && static::canAttemptSshActions($record))
                            ->action(fn (Server $record): bool => static::runTestConnectionForRecord($record)),
                        Action::make('installPushAgent')
                            ->label('Install Push Agent')
                            ->icon(Heroicon::OutlinedArrowDownTray)
                            ->color('primary')
                            ->requiresConfirmation()
                            ->modalHeading('Install runtime telemetry push agent')
                            ->modalDescription('Upload the bundled agent files and run the installer over SSH on the target server. This currently requires the server SSH user to be root.')
                            ->visible(fn (Server $record): bool => ($record->runtime_telemetry_transport === 'push') && (Filament::auth()->user()?->can('manageActions', $record) ?? false) && static::canAttemptSshActions($record))
                            ->action(fn (Server $record): bool => static::installPushAgentForRecord($record)),
                    ])
                        ->label('Operations')
                        ->dropdown(false),
                    ActionGroup::make([
                        Action::make('deleteLocalRecord')
                            ->label('Delete Local Record')
                            ->icon(Heroicon::OutlinedArchiveBoxXMark)
                            ->color('danger')
                            ->requiresConfirmation()
                            ->modalHeading('Delete local Nodepilot record')
                            ->modalDescription(fn (Server $record): string => static::deleteLocalRecordDescription($record))
                            ->schema(fn (Server $record): array => [static::deleteConfirmationInput($record)])
                            ->visible(fn (Server $record): bool => Filament::auth()->user()?->can('delete', $record) ?? false)
                            ->action(function (Server $record, array $data): bool {
                                if (! static::hasValidDeleteConfirmation($record, $data)) {
                                    return false;
                                }

                                return static::deleteLocalRecordForTable($record);
                            }),
                        Action::make('deleteProviderServer')
                            ->label(fn (Server $record): string => sprintf('Delete %s Server', static::formattedProvisioningSource($record)))
                            ->icon(Heroicon::OutlinedTrash)
                            ->color('danger')
                            ->requiresConfirmation()
                            ->modalHeading(fn (Server $record): string => sprintf('Delete %s server', static::formattedProvisioningSource($record)))
                            ->modalDescription(fn (Server $record): string => static::deleteProviderServerDescription($record))
                            ->schema(fn (Server $record): array => [static::deleteConfirmationInput($record)])
                            ->visible(fn (Server $record): bool => static::shouldDeleteProviderServerRecord($record))
                            ->action(function (Server $record, array $data): bool {
                                if (! static::hasValidDeleteConfirmation($record, $data)) {
                                    return false;
                                }

                                return static::deleteProviderServerForTable($record);
                            }),
                    ])
                        ->label('Delete')
                        ->dropdown(false)
                        ->visible(fn (Server $record): bool => static::shouldShowSplitDeleteActions($record)),
                    Action::make('deleteRecord')
                        ->label('Delete')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Delete local Nodepilot record')
                        ->modalDescription(fn (Server $record): string => static::deleteLocalRecordDescription($record))
                        ->schema(fn (Server $record): array => [static::deleteConfirmationInput($record)])
                        ->visible(fn (Server $record): bool => (Filament::auth()->user()?->can('delete', $record) ?? false) && ! static::shouldShowSplitDeleteActions($record))
                        ->action(function (Server $record, array $data): bool {
                            if (! static::hasValidDeleteConfirmation($record, $data)) {
                                return false;
                            }

                            return static::deleteLocalRecordForTable($record, purelyLocal: true);
                        }),
                ])
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->tooltip('Menu')
                    ->button()
                    ->color('gray')
                    ->dropdownPlacement('bottom-end')
                    ->dropdownWidth(Width::Small),
            ])
            ->toolbarActions([]);
    }

    protected static function applyStatusTableFilter(Builder $query, mixed $status): Builder
    {
        $status = is_string($status) ? trim($status) : null;

        if ($status === null || $status === '') {
            return $query;
        }

        $staleThreshold = now()->subMinutes(static::STATUS_STALE_AFTER_MINUTES);

        return match ($status) {
            'fresh' => $query->whereHas('latestStatusSnapshot', fn (Builder $statusQuery): Builder => $statusQuery->where('collected_at', '>=', $staleThreshold)),
            'stale' => $query->whereHas('latestStatusSnapshot', fn (Builder $statusQuery): Builder => $statusQuery->where('collected_at', '<', $staleThreshold)),
            'missing' => $query->whereDoesntHave('latestStatusSnapshot'),
            default => $query,
        };
    }

    protected static function providerFilterOptions(): array
    {
        return ['manual' => 'Manual inventory'] + app(ProviderCatalog::class)->providerOptions();
    }

    protected static function countryFilterOptions(): array
    {
        $options = [];

        foreach (app(ProviderCatalog::class)->definitions() as $definition) {
            if (! ($definition['implemented'] ?? false)) {
                continue;
            }

            foreach (($definition['locations'] ?? []) as $location) {
                if (! is_array($location)) {
                    continue;
                }

                $countryIsoCode = strtoupper(trim((string) ($location['country_iso_code'] ?? '')));

                if ($countryIsoCode === '') {
                    continue;
                }

                $options[$countryIsoCode] ??= static::countryFilterLabel($location['label'] ?? null, $countryIsoCode);
            }
        }

        asort($options);

        return $options;
    }

    protected static function countryFilterOptionsWithFlags(): array
    {
        return collect(static::countryFilterOptions())
            ->mapWithKeys(function (string $label, string $countryIsoCode): array {
                $country = Countries::findByCode($countryIsoCode);

                if (! is_array($country)) {
                    return [$countryIsoCode => $label];
                }

                $flagUrl = asset(sprintf('vendor/countries/flags/%s.png', strtolower($countryIsoCode)));

                return [
                    $countryIsoCode => sprintf(
                        '<img src="%s" alt="%s flag" style="height: 1.25em; display: inline-block; vertical-align: middle; margin-right: 0.5rem;" /> %s',
                        e($flagUrl),
                        e($country['name'] ?? $countryIsoCode),
                        e($label),
                    ),
                ];
            })
            ->all();
    }

    protected static function countryFilterLabel(?string $locationLabel, string $countryIsoCode): string
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', (string) $locationLabel))));
        $country = $parts === [] ? $countryIsoCode : (string) end($parts);

        return $country === '' ? $countryIsoCode : sprintf('%s (%s)', $country, $countryIsoCode);
    }

    protected static function applyCountryTableFilter(Builder $query, mixed $countryIsoCode): Builder
    {
        $countryIsoCode = strtoupper(trim((string) $countryIsoCode));

        if ($countryIsoCode === '') {
            return $query;
        }

        $providerLocationCodes = collect(app(ProviderCatalog::class)->definitions())
            ->filter(fn (array $definition): bool => (bool) ($definition['implemented'] ?? false))
            ->mapWithKeys(function (array $definition, string $providerKey) use ($countryIsoCode): array {
                $locationCodes = collect($definition['locations'] ?? [])
                    ->filter(fn (array $location): bool => strtoupper(trim((string) ($location['country_iso_code'] ?? ''))) === $countryIsoCode)
                    ->keys()
                    ->map(fn (mixed $locationCode): string => strtolower(trim((string) $locationCode)))
                    ->filter(fn (string $locationCode): bool => $locationCode !== '')
                    ->values()
                    ->all();

                return $locationCodes === [] ? [] : [$providerKey => $locationCodes];
            })
            ->all();

        if ($providerLocationCodes === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $countryQuery) use ($providerLocationCodes): void {
            foreach ($providerLocationCodes as $providerKey => $locationCodes) {
                $countryQuery->orWhere(function (Builder $providerQuery) use ($locationCodes, $providerKey): void {
                    $providerQuery->where('provisioning_source', $providerKey);

                    static::applyProviderLocationCodeFilter($providerQuery, $providerKey, $locationCodes);
                });
            }
        });
    }

    protected static function applyProviderLocationCodeFilter(Builder $query, string $providerKey, array $locationCodes): Builder
    {
        $paths = data_get(app(ProviderCatalog::class)->definitions(), $providerKey.'.metadata_paths.location_code');

        if (is_string($paths) && $paths !== '') {
            $paths = [$paths];
        }

        if (! is_array($paths) || $paths === []) {
            return $query->whereRaw('1 = 0');
        }

        $normalizedCodes = array_values(array_unique(array_filter(array_map(
            fn (mixed $locationCode): string => strtolower(trim((string) $locationCode)),
            $locationCodes,
        ))));

        if ($normalizedCodes === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $pathQuery) use ($normalizedCodes, $paths): void {
            foreach ($paths as $path) {
                if (! is_string($path) || $path === '') {
                    continue;
                }

                static::orWhereJsonPathIn($pathQuery, 'provider_metadata_json', $path, $normalizedCodes);
            }
        });
    }

    protected static function orWhereJsonPathIn(Builder $query, string $column, string $dotPath, array $values): void
    {
        $driver = $query->getConnection()->getDriverName();
        $qualifiedColumn = $query->qualifyColumn($column);
        $wrappedColumn = $query->getConnection()->getQueryGrammar()->wrap($qualifiedColumn);
        $segments = array_values(array_filter(explode('.', $dotPath), fn (string $segment): bool => $segment !== ''));

        if ($segments === [] || $values === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));

        if ($driver === 'pgsql') {
            $pathLiteral = '{'.implode(',', array_map(fn (string $segment): string => str_replace(['{', '}', ','], ['\\{', '\\}', '\\,'], $segment), $segments)).'}';

            $query->orWhereRaw(
                sprintf("LOWER((%s #>> '%s')) in (%s)", $wrappedColumn, $pathLiteral, $placeholders),
                $values,
            );

            return;
        }

        $jsonPath = '$.'.implode('.', $segments);

        if ($driver === 'mysql') {
            $query->orWhereRaw(
                sprintf('LOWER(JSON_UNQUOTE(JSON_EXTRACT(%s, ?))) in (%s)', $wrappedColumn, $placeholders),
                [$jsonPath, ...$values],
            );

            return;
        }

        $query->orWhereRaw(
            sprintf('LOWER(json_extract(%s, ?)) in (%s)', $wrappedColumn, $placeholders),
            [$jsonPath, ...$values],
        );
    }

    protected static function deleteConfirmationPhrase(Server $record): string
    {
        return $record->name;
    }

    protected static function deleteConfirmationInput(Server $record): TextInput
    {
        return TextInput::make('confirmation')
            ->label('Confirmation text')
            ->required()
            ->placeholder(static::deleteConfirmationPhrase($record))
            ->helperText(sprintf('Type the exact server name: %s', static::deleteConfirmationPhrase($record)))
            ->extraInputAttributes([
                'autocapitalize' => 'off',
                'spellcheck' => 'false',
            ]);
    }

    protected static function hasValidDeleteConfirmation(Server $record, array $data): bool
    {
        $confirmation = trim((string) ($data['confirmation'] ?? ''));

        if ($confirmation === static::deleteConfirmationPhrase($record)) {
            return true;
        }

        Notification::make()
            ->title('Confirmation text mismatch')
            ->body(sprintf('Type the exact server name to continue: %s', static::deleteConfirmationPhrase($record)))
            ->danger()
            ->send();

        return false;
    }

    protected static function deleteLocalRecordDescription(Server $record): string
    {
        if (($record->provisioning_source ?? 'manual') !== 'manual') {
            return sprintf('Remove only the Nodepilot inventory record. The %s server will not be changed. Type %s to confirm.', static::formattedProvisioningSource($record), static::deleteConfirmationPhrase($record));
        }

        return sprintf('Delete this server from the Nodepilot inventory. This does not affect any external provider resources. Type %s to confirm.', static::deleteConfirmationPhrase($record));
    }

    protected static function deleteProviderServerDescription(Server $record): string
    {
        return sprintf('Delete the linked server in %s and remove this Nodepilot record. This action cannot be undone. Type %s to confirm.', static::formattedProvisioningSource($record), static::deleteConfirmationPhrase($record));
    }

    public static function canStartProviderServer(Server $record): bool
    {
        return static::canPerformProviderPowerAction($record, 'start');
    }

    public static function canStopProviderServer(Server $record): bool
    {
        return static::canPerformProviderPowerAction($record, 'stop');
    }

    public static function canRestartProviderServer(Server $record): bool
    {
        return static::canPerformProviderPowerAction($record, 'restart');
    }

    public static function providerPowerActionDescription(Server $record, string $action): string
    {
        return sprintf(
            'Send a %s request to the linked %s server. This action is only shown when the saved provider state is %s.',
            strtolower(static::providerPowerActionLabel($action)),
            static::formattedProvisioningSource($record),
            static::providerPowerActionExpectedStatesLabel($record, $action),
        );
    }

    protected static function canDeleteProviderServerRecord(Server $record): bool
    {
        return (Filament::auth()->user()?->can('delete', $record) ?? false)
            && filled($record->provider_server_id)
            && app(ProviderCatalog::class)->supports($record->provisioning_source, ProviderCapability::CAN_DELETE);
    }

    protected static function shouldDeleteProviderServerRecord(Server $record): bool
    {
        return static::canDeleteProviderServerRecord($record)
            && $record->provisioning_state !== 'deleted';
    }

    protected static function shouldShowSplitDeleteActions(Server $record): bool
    {
        return static::shouldDeleteProviderServerRecord($record);
    }

    protected static function canAttemptSshActions(Server $record): bool
    {
        return $record->provisioning_state !== 'deleted' && $record->is_active;
    }

    public static function requestProviderPowerAction(Server $record, string $action): bool
    {
        $user = Filament::auth()->user();

        if (! static::canPerformProviderPowerAction($record, $action)) {
            Notification::make()
                ->title(sprintf('%s unavailable', static::providerPowerActionLabel($action)))
                ->body(sprintf(
                    '%s is only available when the saved provider status is %s for a supported provider-linked server.',
                    static::providerPowerActionLabel($action),
                    static::providerPowerActionExpectedStatesLabel($record, $action),
                ))
                ->danger()
                ->send();

            return false;
        }

        try {
            $message = match ($action) {
                'start' => app(ProviderServerPowerActionService::class)->start($record, $user instanceof User ? $user : null),
                'stop' => app(ProviderServerPowerActionService::class)->stop($record, $user instanceof User ? $user : null),
                'restart' => app(ProviderServerPowerActionService::class)->restart($record, $user instanceof User ? $user : null),
                default => throw new ProvisioningException(sprintf('Unsupported provider power action [%s].', $action)),
            };
        } catch (ProvisioningException $exception) {
            Log::warning('Provider server power action failed.', [
                'server_id' => $record->getKey(),
                'provider_key' => $record->provisioning_source,
                'provider_server_id' => $record->provider_server_id,
                'power_action' => $action,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title(sprintf('%s request failed', static::providerPowerActionLabel($action)))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title(sprintf('%s requested', static::providerPowerActionLabel($action)))
            ->body($message)
            ->success()
            ->send();

        return true;
    }

    protected static function runTestConnectionForRecord(Server $record): bool
    {
        $user = Filament::auth()->user();

        if (! static::canAttemptSshActions($record)) {
            Notification::make()
                ->title('Connection refresh unavailable')
                ->body('SSH refresh is disabled for servers marked as deleted at the provider.')
                ->danger()
                ->send();

            return false;
        }

        try {
            RefreshServerStatusJob::dispatchSync(
                $record,
                $user instanceof User ? $user : null,
            );
        } catch (ServerStatusCollectionException $exception) {
            Notification::make()
                ->title('Connection failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        $record->refresh()->loadMissing('latestStatusSnapshot');

        Notification::make()
            ->title('Connection succeeded')
            ->body(sprintf('Latest status snapshot collected at %s.', $record->latestStatusSnapshot?->collected_at?->toDateTimeString() ?? 'an unknown time'))
            ->success()
            ->send();

        return true;
    }

    protected static function installPushAgentForRecord(Server $record): bool
    {
        $user = Filament::auth()->user();

        if (! static::canAttemptSshActions($record)) {
            Notification::make()
                ->title('Push agent installation unavailable')
                ->body('SSH actions are disabled for servers marked as deleted at the provider.')
                ->danger()
                ->send();

            return false;
        }

        try {
            $result = app(InstallRuntimeTelemetryAgentService::class)->execute(
                $record,
                $user instanceof User ? $user : null,
            );
        } catch (InstallRuntimeTelemetryAgentException $exception) {
            Notification::make()
                ->title('Push agent installation failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title('Push agent installed')
            ->body(trim($result->output) !== '' ? trim($result->output) : 'The runtime telemetry push agent was installed successfully.')
            ->success()
            ->send();

        return true;
    }

    protected static function canPerformProviderPowerAction(Server $record, string $action): bool
    {
        return (Filament::auth()->user()?->can('manageActions', $record) ?? false)
            && filled($record->provider_server_id)
            && ($record->provisioning_source ?? 'manual') !== 'manual'
            && $record->provisioning_state !== 'deleted'
            && app(ProviderProjectManager::class)->supports($record->provisioning_source)
            && app(ProviderCatalog::class)->supports($record->provisioning_source, static::providerPowerActionCapability($action))
            && in_array(static::normalizedProviderLifecycleState($record), static::providerPowerActionAllowedStates($record, $action), true);
    }

    protected static function providerPowerActionCapability(string $action): string
    {
        return match ($action) {
            'start' => ProviderCapability::CAN_START,
            'stop' => ProviderCapability::CAN_STOP,
            'restart' => ProviderCapability::CAN_RESTART,
            default => throw new \InvalidArgumentException(sprintf('Unsupported provider power action [%s].', $action)),
        };
    }

    protected static function providerPowerActionLabel(string $action): string
    {
        return match ($action) {
            'start' => 'Start',
            'stop' => 'Stop',
            'restart' => 'Restart',
            default => str($action)->replace('_', ' ')->title()->value(),
        };
    }

    /**
     * @return list<string>
     */
    protected static function providerPowerActionAllowedStates(Server $record, string $action): array
    {
        return match ($record->provisioning_source) {
            'hetzner_cloud' => match ($action) {
                'start' => ['off'],
                'stop', 'restart' => ['running'],
                default => [],
            },
            'upcloud' => match ($action) {
                'start' => ['stopped'],
                'stop', 'restart' => ['started'],
                default => [],
            },
            default => [],
        };
    }

    protected static function providerPowerActionExpectedStatesLabel(Server $record, string $action): string
    {
        $labels = array_map(
            fn (string $state): string => str($state)->replace('_', ' ')->title()->value(),
            static::providerPowerActionAllowedStates($record, $action),
        );

        return match (count($labels)) {
            0 => 'a supported state',
            1 => $labels[0],
            default => implode(' or ', $labels),
        };
    }

    protected static function deleteProviderServerForTable(Server $record): bool
    {
        if (! static::canDeleteProviderServerRecord($record) || blank($record->provider_server_id)) {
            Notification::make()
                ->title('Delete unavailable')
                ->body('Only provider-linked servers with remote delete support can be deleted through this action.')
                ->danger()
                ->send();

            return false;
        }

        try {
            app(ProviderProjectManager::class)->deleteServer((string) $record->provisioning_source, (string) $record->provider_server_id);
        } catch (ProvisioningException $exception) {
            Log::warning('Provider server deletion failed.', [
                'server_id' => $record->getKey(),
                'provider_key' => $record->provisioning_source,
                'provider_server_id' => $record->provider_server_id,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title(sprintf('%s deletion failed', static::formattedProvisioningSource($record)))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        $serverName = $record->name;
        $providerName = static::formattedProvisioningSource($record);

        static::cleanupManagedKnownHosts($record);
        $record->delete();

        Notification::make()
            ->title(sprintf('%s server deleted', $providerName))
            ->body(sprintf('Deleted %s in %s and removed the local Nodepilot record.', $serverName, $providerName))
            ->success()
            ->send();

        return true;
    }

    protected static function deleteLocalRecordForTable(Server $record, bool $purelyLocal = false): bool
    {
        $user = Filament::auth()->user();

        if (! $purelyLocal && $record->runtime_telemetry_transport === 'push') {
            try {
                app(UninstallRuntimeTelemetryAgentService::class)->execute(
                    $record,
                    $user instanceof User ? $user : null,
                );
            } catch (UninstallRuntimeTelemetryAgentException $exception) {
                Notification::make()
                    ->title('Push agent uninstall failed')
                    ->body($exception->getMessage())
                    ->danger()
                    ->send();

                return false;
            }
        }

        if (! $purelyLocal
            && ($record->provisioning_source ?? 'manual') !== 'manual'
            && filled($record->provider_server_id)
            && $record->provisioning_state !== 'deleted'
            && app(ProviderProjectManager::class)->supports($record->provisioning_source)) {
            try {
                app(ProviderProjectManager::class)->clearNodepilotLabels((string) $record->provisioning_source, (string) $record->provider_server_id);
            } catch (ProvisioningException $exception) {
                Log::warning('Provider label cleanup failed during local delete.', [
                    'server_id' => $record->getKey(),
                    'provider_key' => $record->provisioning_source,
                    'provider_server_id' => $record->provider_server_id,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ]);

                Notification::make()
                    ->title(sprintf('%s label cleanup failed', static::formattedProvisioningSource($record)))
                    ->body(sprintf('[%s] %s', class_basename($exception), $exception->getMessage()))
                    ->danger()
                    ->send();

                return false;
            }
        }

        $serverName = $record->name;
        $providerName = static::formattedProvisioningSource($record);
        $isProviderBacked = ($record->provisioning_source ?? 'manual') !== 'manual';

        static::cleanupManagedKnownHosts($record);
        $record->delete();

        Notification::make()
            ->title('Local record deleted')
            ->body($isProviderBacked
                ? sprintf('Removed %s from Nodepilot only. The %s server was left unchanged.', $serverName, $providerName)
                : sprintf('Removed %s from the Nodepilot inventory.', $serverName))
            ->success()
            ->send();

        return true;
    }

    protected static function cleanupManagedKnownHosts(Server $record): void
    {
        try {
            app(ManagedKnownHostsService::class)->removeHost($record->host);
        } catch (\RuntimeException $exception) {
            Log::warning('Managed SSH known_hosts cleanup failed during server delete.', [
                'server_id' => $record->getKey(),
                'server_host' => $record->host,
                'exception_message' => $exception->getMessage(),
            ]);
        }
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function canEdit($record): bool
    {
        return parent::canEdit($record)
            && $record instanceof Server
            && $record->provisioning_state !== 'deleted';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServers::route('/'),
            'create' => CreateServer::route('/create'),
            'adopt-hetzner' => AdoptHetznerServer::route('/adopt/hetzner'),
            'adopt-upcloud' => AdoptUpcloudServer::route('/adopt/upcloud'),
            'provision-hetzner' => ProvisionHetznerServer::route('/provision/hetzner'),
            'provision-upcloud' => ProvisionUpcloudServer::route('/provision/upcloud'),
            'view' => ViewServer::route('/{record}'),
            'logs' => ViewContainerLogs::route('/{record}/container-logs'),
            'edit' => EditServer::route('/{record}/edit'),
        ];
    }
}
