<?php

namespace App\Filament\Resources\Servers;

use App\Domain\Provisioning\ProviderCatalog;
use App\Domain\Provisioning\ProviderCapability;
use App\Domain\Ssh\SshKeyProvisioner;
use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\AdoptHetznerServer;
use App\Filament\Resources\Servers\Pages\ProvisionHetznerServer;
use App\Filament\Resources\Servers\Pages\ViewContainerLogs;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\ServerStatus;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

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
        ];
    }

    public static function provisionPageNameForProvider(?string $providerKey): ?string
    {
        return match ($providerKey) {
            'hetzner_cloud' => 'provision-hetzner',
            default => null,
        };
    }

    public static function adoptPageNameForProvider(?string $providerKey): ?string
    {
        return match ($providerKey) {
            'hetzner_cloud' => 'adopt-hetzner',
            default => null,
        };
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

        $location = static::hetznerLocationCards()[$locationCode] ?? null;

        if ($location === null) {
            return strtoupper($locationCode);
        }

        return sprintf('%s (%s)', $location['label'], strtoupper($locationCode));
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

        return static::hetznerLocationCards()[$locationCode]['country_iso_code'] ?? null;
    }

    protected static function providerLocationCode(?Server $record): ?string
    {
        if ($record === null) {
            return null;
        }

        $locationCode = data_get($record->provider_metadata_json, 'datacenter.location.name')
            ?? data_get($record->provider_metadata_json, 'location.name')
            ?? data_get($record->provider_metadata_json, 'region');

        if (! is_string($locationCode) || trim($locationCode) === '') {
            return null;
        }

        return strtolower(trim($locationCode));
    }

    protected static function hetznerLocationCards(): array
    {
        return [
            'nbg1' => ['label' => 'Nuremberg, Germany', 'country_iso_code' => 'DE'],
            'fsn1' => ['label' => 'Falkenstein, Germany', 'country_iso_code' => 'DE'],
            'hel1' => ['label' => 'Helsinki, Finland', 'country_iso_code' => 'FI'],
            'ash' => ['label' => 'Ashburn, VA, United States', 'country_iso_code' => 'US'],
        ];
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
        $status = data_get($record?->provider_metadata_json, 'status');

        if (! is_string($status) || trim($status) === '') {
            return 'Not available';
        }

        return str($status)->replace('_', ' ')->title()->value();
    }

    public static function formattedProviderInstanceType(?Server $record): string
    {
        $instanceType = data_get($record?->provider_metadata_json, 'server_type.name');

        if (! is_string($instanceType) || trim($instanceType) === '') {
            return 'Not available';
        }

        return strtoupper(trim($instanceType));
    }

    public static function formattedProviderImage(?Server $record): string
    {
        $imageDescription = data_get($record?->provider_metadata_json, 'image.description');
        $imageName = data_get($record?->provider_metadata_json, 'image.name');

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
        $ipv4 = data_get($record?->provider_metadata_json, 'public_net.ipv4.ip');

        return is_string($ipv4) && trim($ipv4) !== '' ? trim($ipv4) : 'Not available';
    }

    public static function formattedProviderPublicIpv6(?Server $record): string
    {
        $ipv6 = data_get($record?->provider_metadata_json, 'public_net.ipv6.ip');

        return is_string($ipv6) && trim($ipv6) !== '' ? trim($ipv6) : 'Not available';
    }

    public static function formattedProviderLabels(?Server $record): string
    {
        $labels = data_get($record?->provider_metadata_json, 'labels');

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
                            ->options([
                                'home' => 'Home',
                                'lab' => 'Lab',
                                'prod' => 'Prod',
                                'test' => 'Test',
                            ]),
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
                            ->formatStateUsing(fn ($state): string => is_array($state) ? json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '' : (string) ($state ?? ''))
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
                //
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServers::route('/'),
            'create' => CreateServer::route('/create'),
            'adopt-hetzner' => AdoptHetznerServer::route('/adopt/hetzner'),
            'provision-hetzner' => ProvisionHetznerServer::route('/provision/hetzner'),
            'view' => ViewServer::route('/{record}'),
            'logs' => ViewContainerLogs::route('/{record}/container-logs'),
            'edit' => EditServer::route('/{record}/edit'),
        ];
    }
}
