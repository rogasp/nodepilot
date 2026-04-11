<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Actions\AuditLogService;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ProvisioningManager;
use App\Domain\Provisioning\UpCloudCatalogService;
use App\Domain\Provisioning\UpCloudLabelBuilder;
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

class ProvisionUpcloudServer extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = ServerResource::class;

    protected string $view = 'filament.resources.servers.pages.provision-upcloud-server';

    protected static ?string $title = 'Provision UpCloud Server';

    protected static ?string $breadcrumb = 'Provision UpCloud';

    public string $name = '';

    public string $inventorySlug = '';

    public string $environment = 'prod';

    public ?string $sshKeyId = null;

    public ?string $zone = null;

    public ?string $plan = null;

    public string $planFamily = '';

    public ?string $template = null;

    public string $templateFamily = '';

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

        $this->syncCatalogSelections();
    }

    protected function getForms(): array
    {
        return [
            'accessForm',
            'detailsForm',
            'automationForm',
        ];
    }

    public function accessForm(Schema $schema): Schema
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
                    ->helperText('Select the stored SSH key record whose public key should be injected during UpCloud provisioning.'),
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
                    ->label('Slug / hostname')
                    ->required()
                    ->alphaDash()
                    ->rule('regex:/^[a-z0-9-]+$/')
                    ->maxLength(255)
                    ->helperText('Used as the Nodepilot slug and the initial UpCloud hostname.'),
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
            Action::make('refreshCatalog')
                ->label('Refresh catalog')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action('refreshCatalog'),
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

    public function selectZone(string $zone): void
    {
        if (! array_key_exists($zone, $this->zoneOptions())) {
            return;
        }

        $this->zone = $zone;
    }

    public function selectPlanFamily(string $family): void
    {
        if (! array_key_exists($family, $this->planFamilyCards())) {
            return;
        }

        $this->planFamily = $family;

        if (! array_key_exists((string) $this->plan, $this->planRows())) {
            $this->plan = array_key_first($this->planRows());
        }
    }

    public function selectPlan(string $plan): void
    {
        $row = $this->planRows()[$plan] ?? null;

        if (! is_array($row)) {
            return;
        }

        $this->plan = $plan;
        $this->planFamily = (string) ($row['family'] ?? $this->planFamily);
    }

    public function selectTemplateFamily(string $family): void
    {
        if (! array_key_exists($family, $this->templateFamilies())) {
            return;
        }

        $this->templateFamily = $family;

        $familyData = $this->templateFamilies()[$family];
        $selectedVersion = collect($familyData['versions'] ?? [])->firstWhere('selected', true);

        if (! is_array($selectedVersion)) {
            $firstVersion = $familyData['versions'][0]['uuid'] ?? null;

            if (is_string($firstVersion) && $firstVersion !== '') {
                $this->template = $firstVersion;
            }
        }
    }

    public function selectTemplate(string $templateUuid): void
    {
        $template = collect(app(UpCloudCatalogService::class)->templates())
            ->firstWhere('uuid', $templateUuid);

        if (! is_array($template)) {
            return;
        }

        $this->template = $templateUuid;
        $this->templateFamily = $this->templateFamilyKey($template);
    }

    public function refreshCatalog(): void
    {
        app(UpCloudCatalogService::class)->refresh();
        $this->syncCatalogSelections();

        Notification::make()
            ->title('Catalog refreshed')
            ->body('Nodepilot fetched the latest UpCloud zones, plans, and templates for this page.')
            ->success()
            ->send();
    }

    public function provision(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'inventorySlug' => ['required', 'string', 'regex:/^[a-z0-9-]+$/', 'max:255', Rule::unique(Server::class, 'slug')],
            'environment' => ['required', Rule::in(['home', 'lab', 'prod', 'test'])],
            'sshKeyId' => ['required', 'exists:ssh_keys,id'],
            'zone' => ['required', Rule::in(array_keys($this->zoneOptions()))],
            'plan' => ['required', Rule::in(array_keys($this->planOptions()))],
            'template' => ['required', Rule::in(array_keys($this->templateOptions()))],
            'sshUser' => ['required', 'string', 'max:255'],
            'runtimeTelemetryTransport' => ['required', Rule::in(['ssh', 'push'])],
            'runtimeTelemetryToken' => ['nullable', 'string', 'max:2048'],
            'description' => ['nullable', 'string'],
        ]);

        if ($validated['runtimeTelemetryTransport'] === 'push' && blank($validated['runtimeTelemetryToken'] ?? null)) {
            $this->addError('runtimeTelemetryToken', 'An ingest token is required when push telemetry is enabled.');

            return;
        }

        $template = $this->selectedTemplate();

        if ($template === null) {
            $this->addError('template', 'The selected UpCloud template is no longer available. Refresh the catalog and choose again.');

            return;
        }

        $sshKey = SshKey::query()->findOrFail($validated['sshKeyId']);
        $publicKey = trim((string) $sshKey->public_key);

        if ($publicKey === '') {
            Notification::make()
                ->title('Provisioning failed')
                ->body('The selected Nodepilot SSH key does not contain a public key.')
                ->danger()
                ->send();

            return;
        }

        try {
            $provisionedServer = app(ProvisioningManager::class)->provisionServer('upcloud', [
                'name' => $validated['name'],
                'hostname' => $validated['inventorySlug'],
                'zone' => $validated['zone'],
                'zone_label' => $this->zoneOptions()[$validated['zone']] ?? $validated['zone'],
                'plan' => $validated['plan'],
                'template' => $validated['template'],
                'image_name' => (string) ($template['title'] ?? $validated['template']),
                'image_description' => (string) ($template['title'] ?? $validated['template']),
                'ssh_user' => $validated['sshUser'],
                'ssh_public_keys' => [$publicKey],
                'labels' => $this->providerLabels(),
            ]);

            if (! is_string($provisionedServer->preferredHost) || trim($provisionedServer->preferredHost) === '') {
                throw new ProvisioningException('UpCloud did not return a reachable public IP address, so Nodepilot skipped inventory registration.');
            }

            $server = DB::transaction(function () use ($validated, $provisionedServer, $sshKey): Server {
                $server = Server::create([
                    'name' => $validated['name'],
                    'slug' => $validated['inventorySlug'],
                    'description' => $validated['description'] ?: null,
                    'provisioning_source' => 'upcloud',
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
                        'provider' => 'upcloud',
                        'provider_server_id' => $provisionedServer->providerServerId,
                        'zone' => $validated['zone'],
                        'plan' => $validated['plan'],
                        'template' => $validated['template'],
                        'ssh_key_id' => $sshKey->getKey(),
                    ],
                );

                app(AuditLogService::class)->markSucceeded(
                    $auditLog,
                    sprintf('Provisioned in UpCloud and registered in Nodepilot with host %s.', $server->host),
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
                ->body('Verify the server in UpCloud before retrying. Nodepilot could not finish creating the local inventory record.')
                ->danger()
                ->send();

            return;
        }

        $bootstrapActionId = $this->dispatchAutomaticPushAgentInstall($server);

        Notification::make()
            ->title('UpCloud server provisioned')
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

    public function shouldOfferAutomaticPushAgentInstall(): bool
    {
        return $this->runtimeTelemetryTransport === 'push';
    }

    /**
     * @return array<string, string>
     */
    public function zoneOptions(): array
    {
        return app(UpCloudCatalogService::class)->zoneOptions();
    }

    /**
     * @return array<string, array{name:string, region:string}>
     */
    public function zoneCards(): array
    {
        return collect($this->zoneOptions())
            ->mapWithKeys(function (string $label, string $zone): array {
                if (preg_match('/^(.*?)\s*\(([^)]+)\)$/', $label, $matches) !== 1) {
                    return [$zone => [
                        'name' => $label,
                        'region' => strtoupper($zone),
                    ]];
                }

                return [$zone => [
                    'name' => trim($matches[1]),
                    'region' => trim($matches[2]),
                ]];
            })
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function planOptions(): array
    {
        return app(UpCloudCatalogService::class)->planOptions();
    }

    /**
     * @return array<string, array{label:string, summary:string}>
     */
    public function planFamilyCards(): array
    {
        $cards = [];

        foreach ($this->plans() as $plan) {
            $family = $this->planFamilyKey($plan);

            if (array_key_exists($family, $cards)) {
                continue;
            }

            $cards[$family] = match ($family) {
                'developer' => [
                    'label' => 'Developer',
                    'summary' => 'Smaller plans for labs, edge nodes, and lower baseline workloads.',
                ],
                'gpu' => [
                    'label' => 'GPU',
                    'summary' => 'Accelerated plans for AI, compute-heavy rendering, and specialized workloads.',
                ],
                default => [
                    'label' => 'General purpose',
                    'summary' => 'Balanced plans for application servers, databases, and standard production workloads.',
                ],
            };
        }

        return $cards;
    }

    /**
     * @return array<string, array{code:string,name:string,family:string,family_label:string,cores:int,memory_gb:float,storage_gb:int,storage_type:string,gpu_label:?string}>
     */
    public function planRows(): array
    {
        $selectedFamily = $this->effectivePlanFamily();

        return collect($this->plans())
            ->filter(fn (array $plan): bool => $this->planFamilyKey($plan) === $selectedFamily)
            ->mapWithKeys(function (array $plan): array {
                $name = (string) ($plan['name'] ?? '');

                if ($name === '') {
                    return [];
                }

                $family = $this->planFamilyKey($plan);
                $gpuAmount = (int) ($plan['gpu_amount'] ?? 0);
                $gpuModel = trim((string) ($plan['gpu_model'] ?? ''));

                return [$name => [
                    'code' => $name,
                    'name' => $name,
                    'family' => $family,
                    'family_label' => $this->planFamilyCards()[$family]['label'] ?? Str::headline($family),
                    'cores' => (int) ($plan['core_number'] ?? 0),
                    'memory_gb' => round(((int) ($plan['memory_amount'] ?? 0)) / 1024, 1),
                    'storage_gb' => (int) ($plan['storage_size'] ?? 0),
                    'storage_type' => (string) ($plan['storage_tier'] ?? 'maxiops'),
                    'gpu_label' => $gpuAmount > 0
                        ? trim(sprintf('%d x %s', $gpuAmount, $gpuModel !== '' ? $gpuModel : 'GPU'))
                        : null,
                ]];
            })
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function templateOptions(): array
    {
        return app(UpCloudCatalogService::class)->templateOptions();
    }

    /**
     * @return array<string, array{name:string, summary:string, versions:list<array{uuid:string,label:string,selected:bool}>}>
     */
    public function templateFamilies(): array
    {
        $families = [];

        foreach (app(UpCloudCatalogService::class)->templates() as $template) {
            $familyKey = $this->templateFamilyKey($template);
            $familyName = $this->templateFamilyLabel($familyKey);

            if (! array_key_exists($familyKey, $families)) {
                $families[$familyKey] = [
                    'name' => $familyName,
                    'summary' => $this->templateFamilySummary($familyKey),
                    'versions' => [],
                ];
            }

            $uuid = (string) ($template['uuid'] ?? '');

            if ($uuid === '') {
                continue;
            }

            $families[$familyKey]['versions'][] = [
                'uuid' => $uuid,
                'label' => $this->templateVersionLabel($template),
                'selected' => $this->template === $uuid,
            ];
        }

        return $families;
    }

    public function selectedZoneLabel(): string
    {
        return $this->zone !== null
            ? ($this->zoneOptions()[$this->zone] ?? strtoupper($this->zone))
            : 'No zone selected';
    }

    public function selectedPlanLabel(): string
    {
        if ($this->plan === null) {
            return 'No plan selected';
        }

        $planRow = $this->planRows()[$this->plan] ?? null;

        if (! is_array($planRow)) {
            return $this->planOptions()[$this->plan] ?? $this->plan;
        }

        $parts = [
            $planRow['name'],
            sprintf('%d vCPU', $planRow['cores']),
            sprintf('%s GB RAM', rtrim(rtrim(number_format($planRow['memory_gb'], 1, '.', ''), '0'), '.')),
        ];

        if ($planRow['storage_gb'] > 0) {
            $parts[] = sprintf('%d GB %s', $planRow['storage_gb'], strtoupper($planRow['storage_type']));
        }

        if (is_string($planRow['gpu_label']) && $planRow['gpu_label'] !== '') {
            $parts[] = $planRow['gpu_label'];
        }

        return implode(' | ', $parts);
    }

    public function selectedTemplateLabel(): string
    {
        return $this->template !== null
            ? ($this->templateOptions()[$this->template] ?? $this->template)
            : 'No template selected';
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
                'queued_from' => 'upcloud_provision',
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

    /**
     * @return list<array{key:string, value:string}>
     */
    protected function providerLabels(): array
    {
        return app(UpCloudLabelBuilder::class)->nodepilotLabels(
            slug: $this->inventorySlug,
            environment: $this->environment,
        );
    }

    /**
     * @return array<string, string>
     */
    protected function sshKeyOptions(): array
    {
        return SshKey::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function selectedTemplate(): ?array
    {
        if ($this->template === null) {
            return null;
        }

        $template = collect(app(UpCloudCatalogService::class)->templates())
            ->firstWhere('uuid', $this->template);

        return is_array($template) ? $template : null;
    }

    protected function syncCatalogSelections(): void
    {
        $zoneOptions = $this->zoneOptions();
        $templateOptions = $this->templateOptions();

        if ($zoneOptions !== [] && ! array_key_exists((string) $this->zone, $zoneOptions)) {
            $this->zone = array_key_first($zoneOptions);
        }

        if ($this->planFamily === '' || ! array_key_exists($this->planFamily, $this->planFamilyCards())) {
            $this->planFamily = array_key_first($this->planFamilyCards()) ?? '';
        }

        if ($this->planRows() !== [] && ! array_key_exists((string) $this->plan, $this->planRows())) {
            $this->plan = array_key_first($this->planRows());
        }

        if ($templateOptions !== [] && ! array_key_exists((string) $this->template, $templateOptions)) {
            $this->template = app(UpCloudCatalogService::class)->preferredTemplateUuid() ?? array_key_first($templateOptions);
        }

        if ($this->template !== null) {
            $selectedTemplate = $this->selectedTemplate();

            if (is_array($selectedTemplate)) {
                $this->templateFamily = $this->templateFamilyKey($selectedTemplate);
            }
        }

        if ($this->templateFamily === '' || ! array_key_exists($this->templateFamily, $this->templateFamilies())) {
            $this->templateFamily = array_key_first($this->templateFamilies()) ?? '';
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function plans(): array
    {
        return app(UpCloudCatalogService::class)->plans();
    }

    protected function effectivePlanFamily(): string
    {
        if ($this->planFamily !== '' && array_key_exists($this->planFamily, $this->planFamilyCards())) {
            return $this->planFamily;
        }

        $selectedPlan = collect($this->plans())->firstWhere('name', $this->plan);

        if (is_array($selectedPlan)) {
            return $this->planFamilyKey($selectedPlan);
        }

        return array_key_first($this->planFamilyCards()) ?? 'developer';
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    protected function planFamilyKey(array $plan): string
    {
        $name = strtoupper(trim((string) ($plan['name'] ?? '')));

        if (str_starts_with($name, 'GPU-') || (int) ($plan['gpu_amount'] ?? 0) > 0) {
            return 'gpu';
        }

        $cores = (int) ($plan['core_number'] ?? 0);
        $memoryGb = ((int) ($plan['memory_amount'] ?? 0)) / 1024;

        if ($cores <= 2 && $memoryGb <= 4) {
            return 'developer';
        }

        return 'general_purpose';
    }

    /**
     * @param  array<string, mixed>  $template
     */
    protected function templateFamilyKey(array $template): string
    {
        $title = mb_strtolower((string) ($template['title'] ?? ''));

        foreach ([
            'ubuntu' => ['ubuntu'],
            'debian' => ['debian'],
            'rocky-linux' => ['rocky'],
            'alma-linux' => ['alma'],
            'fedora' => ['fedora'],
            'arch-linux' => ['arch'],
            'centos' => ['centos'],
            'windows-server' => ['windows'],
        ] as $key => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($title, $needle)) {
                    return $key;
                }
            }
        }

        return Str::slug((string) ($template['title'] ?? 'other')) ?: 'other';
    }

    protected function templateFamilyLabel(string $family): string
    {
        return match ($family) {
            'ubuntu' => 'Ubuntu',
            'debian' => 'Debian',
            'rocky-linux' => 'Rocky Linux',
            'alma-linux' => 'AlmaLinux',
            'arch-linux' => 'Arch Linux',
            'windows-server' => 'Windows Server',
            default => Str::headline($family),
        };
    }

    protected function templateFamilySummary(string $family): string
    {
        return match ($family) {
            'ubuntu' => 'Broad compatibility and the most common baseline for Nodepilot-managed Ubuntu hosts.',
            'debian' => 'Lean Debian images for operators who prefer a smaller, stable base system.',
            'windows-server' => 'Windows images are visible, but the current Nodepilot bootstrap flow still assumes Linux over SSH.',
            default => 'Choose a specific version inside this family.',
        };
    }

    /**
     * @param  array<string, mixed>  $template
     */
    protected function templateVersionLabel(array $template): string
    {
        $title = trim((string) ($template['title'] ?? 'Unnamed template'));
        $family = $this->templateFamilyLabel($this->templateFamilyKey($template));

        if (preg_match('/(\d+(?:\.\d+)+\s*(?:LTS)?)/i', $title, $matches) === 1) {
            return trim($matches[1]);
        }

        if (preg_match('/\(([^)]+)\)/', $title, $matches) === 1) {
            return trim($matches[1]);
        }

        return trim(str_ireplace($family, '', $title)) ?: $title;
    }
}
