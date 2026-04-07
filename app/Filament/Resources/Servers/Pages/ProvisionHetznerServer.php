<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Actions\AuditLogService;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\HetznerCloudCatalogService;
use App\Domain\Provisioning\ProvisioningManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\SshKey;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class ProvisionHetznerServer extends Page
{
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

    public ?string $datacenter = null;

    public string $sshUser = 'root';

    public string $runtimeTelemetryTransport = 'ssh';

    public string $runtimeTelemetryToken = '';

    public string $description = '';

    public string $tagsInput = '';

    public string $cpuTypeFilter = '';

    public string $categoryFilter = '';

    public string $architectureFilter = '';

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
    }

    protected function getHeaderActions(): array
    {
        return [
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
        $this->serverType = $serverType;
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

    public function isCpuTypeAvailable(string $cpuType): bool
    {
        return $this->matchingServerTypes(cpuType: $cpuType, category: $this->categoryFilter !== '' ? $this->categoryFilter : null, architecture: $this->architectureFilter !== '' ? $this->architectureFilter : null) !== [];
    }

    public function isCategoryAvailable(string $cpuType, string $category): bool
    {
        return $this->matchingServerTypes(cpuType: $cpuType, category: $category, architecture: $this->architectureFilter !== '' ? $this->architectureFilter : null) !== [];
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
        $this->categoryFilter = $this->isCategorySelected($cpuType, $category) ? '' : $category;

        if ($this->categoryFilter === '') {
            $this->cpuTypeFilter = '';
        }

        $this->normalizeFilters();
    }

    public function selectArchitecture(string $cpuType, string $category, string $architecture): void
    {
        if (! $this->isArchitectureAvailable($cpuType, $category, $architecture)) {
            return;
        }

        $this->cpuTypeFilter = $cpuType;
        $this->categoryFilter = $category;
        $this->architectureFilter = $this->architectureFilter === $architecture ? '' : $architecture;

        $this->normalizeFilters();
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
            ->map(fn (array $serverType): array => $catalog->serverTypeRow($serverType, $this->location))
            ->sortBy([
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
    public function imageOptions(): array
    {
        return [
            'ubuntu-24.04' => 'Ubuntu 24.04',
            'ubuntu-22.04' => 'Ubuntu 22.04',
            'debian-12' => 'Debian 12',
            'debian-13' => 'Debian 13',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function locationOptions(): array
    {
        return [
            'fsn1' => 'Falkenstein (eu-central)',
            'nbg1' => 'Nuremberg (eu-central)',
            'hel1' => 'Helsinki (eu-central)',
            'ash' => 'Ashburn, VA (us-east)',
            'hil' => 'Hillsboro, OR (us-west)',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function datacenterOptions(): array
    {
        return [
            'fsn1-dc14' => 'FSN1-DC14',
            'nbg1-dc3' => 'NBG1-DC3',
            'hel1-dc2' => 'HEL1-DC2',
            'ash-dc1' => 'ASH-DC1',
            'hil-dc1' => 'HIL-DC1',
        ];
    }

    public function provision(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'inventorySlug' => ['required', 'string', 'regex:/^[a-z0-9-]+$/', 'max:255', Rule::unique(Server::class, 'slug')],
            'environment' => ['required', Rule::in(['home', 'lab', 'prod', 'test'])],
            'sshKeyId' => ['required', 'exists:ssh_keys,id'],
            'serverType' => ['required', 'string', 'max:255'],
            'image' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'datacenter' => ['nullable', 'string', 'max:255'],
            'sshUser' => ['required', 'string', 'max:255'],
            'runtimeTelemetryTransport' => ['required', Rule::in(['ssh', 'push'])],
            'runtimeTelemetryToken' => ['nullable', 'string', 'max:2048'],
            'description' => ['nullable', 'string'],
            'tagsInput' => ['nullable', 'string'],
        ]);

        if (($validated['location'] ?? null) === null && ($validated['datacenter'] ?? null) === null) {
            $this->addError('location', 'Choose either a location or a datacenter.');

            return;
        }

        if ($validated['runtimeTelemetryTransport'] === 'push' && blank($validated['runtimeTelemetryToken'] ?? null)) {
            $this->addError('runtimeTelemetryToken', 'An ingest token is required when push telemetry is enabled.');

            return;
        }

        $sshKey = SshKey::query()->findOrFail($validated['sshKeyId']);

        try {
            $provisionedServer = app(ProvisioningManager::class)->provisionServer('hetzner_cloud', [
                'name' => $validated['name'],
                'server_type' => $validated['serverType'],
                'image' => $validated['image'],
                'location' => $validated['location'] ?: null,
                'datacenter' => $validated['datacenter'] ?: null,
                'ssh_user' => $validated['sshUser'],
                'ssh_keys' => [$sshKey->fingerprint],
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
                    'tags' => $this->parsedTags(),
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
                        'location' => $validated['location'] ?: null,
                        'datacenter' => $validated['datacenter'] ?: null,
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

        Notification::make()
            ->title('Hetzner server provisioned')
            ->body('Registered in Nodepilot. Next step: wait for SSH to come up, then open the server and run Test connection.')
            ->success()
            ->send();

        $this->redirect(ServerResource::getUrl('view', ['record' => $server]));
    }

    /**
     * @return list<string>|null
     */
    protected function parsedTags(): ?array
    {
        $tags = collect(explode(',', $this->tagsInput))
            ->map(fn (string $tag): string => trim($tag))
            ->filter(fn (string $tag): bool => $tag !== '')
            ->values()
            ->all();

        return $tags === [] ? null : $tags;
    }

    protected function normalizeFilters(): void
    {
        if ($this->cpuTypeFilter !== '' && ! $this->isCpuTypeAvailable($this->cpuTypeFilter)) {
            $this->cpuTypeFilter = '';
        }

        if ($this->categoryFilter !== '' && ($this->cpuTypeFilter === '' || ! $this->isCategoryAvailable($this->cpuTypeFilter, $this->categoryFilter))) {
            $this->categoryFilter = '';
        }

        if ($this->architectureFilter !== '') {
            $cpuType = $this->cpuTypeFilter !== '' ? $this->cpuTypeFilter : null;
            $category = $this->categoryFilter !== '' ? $this->categoryFilter : null;

            if ($cpuType === null || $category === null || $this->matchingServerTypes(cpuType: $cpuType, category: $category, architecture: $this->architectureFilter) === []) {
                $this->architectureFilter = '';
            }
        }

        if ($this->serverType !== null) {
            $selectedExists = collect($this->getServerTypeRows())->contains(fn (array $row): bool => $row['code'] === $this->serverType);

            if (! $selectedExists) {
                $this->serverType = null;
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function matchingServerTypes(?string $cpuType = null, ?string $category = null, ?string $architecture = null): array
    {
        $catalog = app(HetznerCloudCatalogService::class);

        return collect($catalog->serverTypes())
            ->map(function (array $serverType): array {
                $serverType['architecture'] = $this->normalizeArchitectureValue((string) ($serverType['architecture'] ?? ''));

                return $serverType;
            })
            ->filter(function (array $serverType) use ($cpuType, $category, $architecture): bool {
                if ($cpuType !== null && ($serverType['cpu_type'] ?? null) !== $cpuType) {
                    return false;
                }

                if ($category !== null && ($serverType['category'] ?? null) !== $category) {
                    return false;
                }

                if ($architecture !== null && ($serverType['architecture'] ?? null) !== $architecture) {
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
}