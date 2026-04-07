<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Ssh\Exceptions\DockerContainerActionException;
use App\Domain\Ssh\Exceptions\DockerContainerLogException;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\ExecuteDockerContainerActionService;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentException;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentService;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsService;
use App\Domain\Ssh\RefreshDockerContainerSnapshotsService;
use App\Filament\Resources\Servers\ServerResource;
use App\Jobs\RefreshServerStatusJob;
use App\Models\ContainerSnapshot;
use App\Models\DockerProject;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\ServerStatus;
use App\Models\User;
use Carbon\CarbonInterval;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewServer extends ViewRecord
{
    protected static string $resource = ServerResource::class;

    protected string $view = 'filament.resources.servers.pages.view-server';

    protected const STATUS_STALE_AFTER_MINUTES = 15;

    protected const LIVE_REFRESH_INTERVAL = '10s';

    public bool $isContainerLogsModalOpen = false;

    public ?string $containerLogsOutput = null;

    public ?string $containerLogsError = null;

    public ?string $containerLogsContainerName = null;

    public bool $isActionHistoryModalOpen = false;

    public ?array $selectedActionHistory = null;

    public bool $isComposeProjectModalOpen = false;

    public ?array $selectedComposeProject = null;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('viewContainerLogs')
                ->label('Container Logs')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->getRecord()->has_docker)
                ->disabled(fn (): bool => ! $this->getRecord()->containerSnapshots()->exists())
                ->url(fn (): string => ServerResource::getUrl('logs', ['record' => $this->getRecord()])),
            Action::make('runTestConnection')
                ->label('Test Connection')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Test server connection')
                ->modalDescription('Run the read-only SSH status probe now and store a fresh snapshot.')
                ->visible(fn (): bool => Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false)
                ->action(function (): void {
                    $this->runTestConnection();
                }),
            Action::make('installPushAgent')
                ->label('Install Push Agent')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Install runtime telemetry push agent')
                ->modalDescription('Upload the bundled agent files and run the installer over SSH on the target server. This currently requires the server SSH user to be root.')
                ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->getRecord()->runtime_telemetry_transport === 'push')
                ->action(function (): void {
                    $this->installPushAgent();
                }),
            EditAction::make(),
        ];
    }

    public function runTestConnection(): void
    {
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorize('manageActions', $server);

        try {
            RefreshServerStatusJob::dispatchSync(
                $server,
                $user instanceof User ? $user : null,
            );
        } catch (ServerStatusCollectionException $exception) {
            $this->refreshRecordContext();

            Notification::make()
                ->title('Connection failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            $this->redirect(static::getResource()::getUrl('view', ['record' => $server]));

            return;
        }

        $this->refreshRecordContext();

        $collectedAt = $this->formatDisplayDateTime($this->record->latestStatusSnapshot?->collected_at, 'an unknown time');

        Notification::make()
            ->title('Connection succeeded')
            ->body($this->buildSuccessfulConnectionMessage($collectedAt))
            ->success()
            ->send();

        $this->redirect(static::getResource()::getUrl('view', ['record' => $server]));
    }

    public function installPushAgent(): void
    {
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorize('manageActions', $server);

        try {
            $result = app(InstallRuntimeTelemetryAgentService::class)->execute(
                $server,
                $user instanceof User ? $user : null,
            );
        } catch (InstallRuntimeTelemetryAgentException $exception) {
            Notification::make()
                ->title('Push agent installation failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Push agent installed')
            ->body(trim($result->output) !== '' ? trim($result->output) : 'The runtime telemetry push agent was installed successfully.')
            ->success()
            ->send();
    }

    /**
     * @param  array{container_snapshot_id:int|string, operation:string}  $data
     */
    public function runContainerAction(array $data): void
    {
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorize('manageActions', $server);

        try {
            app(ExecuteDockerContainerActionService::class)->execute(
                $server,
                (int) $data['container_snapshot_id'],
                $data['operation'],
                $user instanceof User ? $user : null,
            );
        } catch (DockerContainerActionException $exception) {
            Notification::make()
                ->title('Container action failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        app(RefreshDockerContainerSnapshotsService::class)->refresh(
            $server,
            $user instanceof User ? $user : null,
        );

        $this->refreshRecordContext();

        Notification::make()
            ->title('Container action succeeded')
            ->body(sprintf('The %s action completed for the selected container.', $data['operation']))
            ->success()
            ->send();
    }

    public function runContainerActionForSnapshot(int | string $containerSnapshotId, string $operation): void
    {
        $this->runContainerAction([
            'container_snapshot_id' => (int) $containerSnapshotId,
            'operation' => $operation,
        ]);
    }

    public function openContainerLogsModal(int | string $containerSnapshotId): void
    {
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorize('manageActions', $server);

        $snapshot = $server->containerSnapshots()->find((int) $containerSnapshotId);

        if (! $snapshot instanceof ContainerSnapshot) {
            Notification::make()
                ->title('Container logs unavailable')
                ->body('Only known container snapshots can be targeted.')
                ->danger()
                ->send();

            return;
        }

        $this->containerLogsContainerName = $snapshot->container_name;
        $this->containerLogsOutput = null;
        $this->containerLogsError = null;
        $this->isContainerLogsModalOpen = true;

        try {
            $this->containerLogsOutput = app(ReadOnlyDockerContainerLogsService::class)->view(
                $server,
                $snapshot->id,
                $user instanceof User ? $user : null,
            );
        } catch (DockerContainerLogException $exception) {
            $this->containerLogsError = $exception->getMessage();
        }
    }

    public function closeContainerLogsModal(): void
    {
        $this->isContainerLogsModalOpen = false;
        $this->containerLogsOutput = null;
        $this->containerLogsError = null;
        $this->containerLogsContainerName = null;
    }

    public function openActionHistoryModal(int | string $actionId): void
    {
        $action = ServerAction::query()
            ->with('user')
            ->whereBelongsTo($this->getRecord())
            ->find((int) $actionId);

        if (! $action instanceof ServerAction) {
            Notification::make()
                ->title('Action details unavailable')
                ->body('Only recent actions for this server can be viewed.')
                ->danger()
                ->send();

            return;
        }

        $this->selectedActionHistory = [
            'action_label' => $this->formatActionType($action->action_type),
            'status_label' => str($action->status)->replace('_', ' ')->title()->value(),
            'status_color' => $this->historyStatusColor($action->status),
            'target' => $action->target_name,
            'target_type' => str($action->target_type)->replace('_', ' ')->title()->value(),
            'actor' => $action->user?->name ?? 'System',
            'started_at' => $this->formatDisplayDateTime($action->started_at, 'Not recorded'),
            'finished_at' => $this->formatDisplayDateTime($action->finished_at, 'Still running'),
            'duration' => $this->formatActionDuration($action),
            'error_detail' => $this->formatActionDetail($action->error_text),
            'output_detail' => $this->formatActionDetail($action->output_text),
        ];

        $this->isActionHistoryModalOpen = true;
    }

    public function closeActionHistoryModal(): void
    {
        $this->isActionHistoryModalOpen = false;
        $this->selectedActionHistory = null;
    }

    public function openComposeProjectModal(string $projectName): void
    {
        $project = DockerProject::query()
            ->with('containerSnapshots')
            ->whereBelongsTo($this->getRecord())
            ->where('name', $projectName)
            ->first();

        if (! $project instanceof DockerProject) {
            Notification::make()
                ->title('Compose project unavailable')
                ->body('Only registered Compose projects for this server can be viewed.')
                ->danger()
                ->send();

            return;
        }

        $this->selectedComposeProject = [
            'name' => $project->name,
            'path' => $project->path,
            'compose_file' => $project->compose_file ?? 'Not recorded',
            'managed_label' => $project->is_managed ? 'Managed' : 'Inventory only',
            'managed_color' => $project->is_managed ? 'success' : 'gray',
            'last_deployed_at' => $project->last_deployed_at?->toDateTimeString() ?? 'Not recorded',
            'linked_containers' => $project->containerSnapshots
                ->sortBy('container_name')
                ->values()
                ->map(fn (ContainerSnapshot $snapshot): array => [
                    'name' => $snapshot->container_name,
                    'image' => $snapshot->image,
                    'state' => $snapshot->state,
                    'status_text' => $snapshot->status_text,
                ])
                ->all(),
        ];

        $this->isComposeProjectModalOpen = true;
    }

    public function closeComposeProjectModal(): void
    {
        $this->isComposeProjectModalOpen = false;
        $this->selectedComposeProject = null;
    }

    public function refreshLiveData(): void
    {
        $this->refreshRecordContext();
    }

    public function liveRefreshInterval(): string
    {
        return static::LIVE_REFRESH_INTERVAL;
    }

    protected function refreshRecordContext(): void
    {
        $this->record = $this->getRecord()->fresh(['sshKey', 'latestStatusSnapshot', 'containerSnapshots']);

        unset($this->cachedSchemas['infolist']);
    }

    protected function buildSuccessfulConnectionMessage(string $collectedAt): string
    {
        $snapshotCount = $this->record->containerSnapshots->count();

        if (! $this->record->has_docker) {
            return "Latest status snapshot collected at {$collectedAt}. Docker was not detected on this server.";
        }

        return sprintf(
            'Latest status snapshot collected at %s. Refreshed %d Docker container snapshot%s.',
            $collectedAt,
            $snapshotCount,
            $snapshotCount === 1 ? '' : 's',
        );
    }

    public function getInventoryItems(): array
    {
        $record = $this->recordWithRelations();
        $tags = is_array($record->tags) ? $record->tags : [];

        return [
            ['label' => 'Environment', 'value' => (string) $record->environment],
            ['label' => 'Host', 'value' => (string) $record->host],
            ['label' => 'SSH user', 'value' => (string) $record->ssh_user],
            ['label' => 'SSH key', 'value' => (string) ($record->sshKey?->name ?? 'No SSH key selected')],
            ['label' => 'Tags', 'value' => $tags !== [] ? implode(', ', $tags) : 'No tags assigned'],
            ['label' => 'Active', 'value' => $record->is_active ? 'Active' : 'Inactive'],
        ];
    }

    public function getLatestStatusPanel(): array
    {
        $record = $this->recordWithRelations();
        $snapshot = $record->latestStatusSnapshot;
        $status = $this->statusPresentation($snapshot);

        return [
            'freshness_label' => $status['label'],
            'freshness_color' => $status['color'],
            'last_contact' => $this->formatDisplayDateTime($snapshot?->collected_at, 'Not collected yet'),
            'os_name' => $snapshot?->os_name ?? 'Not collected yet',
            'kernel_version' => $snapshot?->kernel_version ?? 'Not collected yet',
            'uptime' => $this->formattedUptime($snapshot),
            'load_average' => $this->formattedLoadAverage($snapshot),
            'memory' => $this->memoryMetric($snapshot),
            'disk' => $this->diskMetric($snapshot),
        ];
    }

    public function getRuntimeMetadataItems(): array
    {
        $record = $this->recordWithRelations();
        $snapshot = $record->latestStatusSnapshot;

        return [
            ['label' => 'Docker capability', 'value' => $record->has_docker ? 'Docker detected' : 'Docker not detected'],
            ['label' => 'Runtime telemetry transport', 'value' => $record->runtime_telemetry_transport === 'push' ? 'Push agent to Nodepilot' : 'SSH only'],
            ['label' => 'Runtime telemetry ingest URL', 'value' => $record->runtime_telemetry_transport === 'push' ? $this->nodepilotBaseUrl().route('api.runtime-telemetry.ingest', ['server' => $record->slug], false) : 'Not used'],
            ['label' => 'Observed status', 'value' => filled($record->last_status) ? str($record->last_status)->replace('_', ' ')->title()->value() : 'Unknown'],
            ['label' => 'Observed last seen', 'value' => $this->formatDisplayDateTime($record->last_seen_at, 'Not observed yet')],
            ['label' => 'Latest snapshot contact', 'value' => $this->formatDisplayDateTime($snapshot?->collected_at, 'Not collected yet')],
            ['label' => 'Docker version', 'value' => $snapshot?->docker_version ?? 'Not collected yet'],
            ['label' => 'Docker Compose version', 'value' => $snapshot?->docker_compose_version ?? 'Not collected yet'],
        ];
    }

    public function getRuntimeTelemetryInstallPanel(): ?array
    {
        $record = $this->recordWithRelations();
        $user = Filament::auth()->user();

        if ($record->runtime_telemetry_transport !== 'push') {
            return null;
        }

        if (! ($user?->can('manageActions', $record) ?? false)) {
            return null;
        }

        $baseUrl = $this->nodepilotBaseUrl();

        return [
            'base_url' => $baseUrl,
            'service_name' => 'nodepilot-runtime-telemetry-agent.service',
            'env_path' => '/etc/nodepilot/runtime-telemetry-agent.env',
            'ssh_bootstrap_hint' => $record->ssh_user === 'root'
                ? 'Use the Install Push Agent button to upload the bundled files and run the installer over SSH automatically.'
                : 'Switch the server SSH user to root before using the Install Push Agent button for the first bootstrap.',
            'repo_command' => implode(" \\\n+  ", [
                'sudo ./scripts/runtime-telemetry-agent/install.sh',
                '--nodepilot-url '.escapeshellarg($baseUrl),
                '--server-slug '.escapeshellarg((string) $record->slug),
                '--token '.escapeshellarg((string) $record->runtime_telemetry_token),
                '--interval 60',
            ]),
        ];
    }

    public function getDockerContainers(): array
    {
        return $this->recordWithRelations()
            ->containerSnapshots
            ->sortBy('container_name')
            ->values()
            ->map(fn (ContainerSnapshot $snapshot): array => [
                'id' => $snapshot->id,
                'name' => $snapshot->container_name,
                'image' => $snapshot->image,
                'state' => $snapshot->state,
                'status_text' => $snapshot->status_text,
                'can_start' => $snapshot->state !== 'running',
                'can_stop' => $snapshot->state === 'running',
                'ports' => is_array($snapshot->ports_json) && $snapshot->ports_json !== [] ? implode(', ', $snapshot->ports_json) : 'No published ports',
            ])
            ->all();
    }

    public function getDockerProjects(): array
    {
        return $this->recordWithRelations()
            ->dockerProjects
            ->sortBy('name')
            ->values()
            ->map(function (DockerProject $project): array {
                $linkedContainers = $project->containerSnapshots
                    ->sortBy('container_name')
                    ->values()
                    ->map(fn (ContainerSnapshot $snapshot): array => [
                        'name' => $snapshot->container_name,
                        'state' => $snapshot->state,
                    ])
                    ->all();

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'path' => $project->path,
                    'compose_file' => $project->compose_file ?? 'Not recorded',
                    'managed_label' => $project->is_managed ? 'Managed' : 'Inventory only',
                    'managed_color' => $project->is_managed ? 'success' : 'gray',
                    'last_deployed_at' => $this->formatDisplayDateTime($project->last_deployed_at, 'Not recorded'),
                    'linked_containers' => $linkedContainers,
                    'linked_count' => count($linkedContainers),
                ];
            })
            ->all();
    }

    public function getRecentActionHistory(): array
    {
        return ServerAction::query()
            ->with('user')
            ->whereBelongsTo($this->getRecord())
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(12)
            ->get()
            ->map(fn (ServerAction $action): array => [
                'id' => $action->id,
                'action_label' => $this->formatActionType($action->action_type),
                'status_label' => str($action->status)->replace('_', ' ')->title()->value(),
                'status_color' => $this->historyStatusColor($action->status),
                'target' => $action->target_name,
                'target_type' => str($action->target_type)->replace('_', ' ')->title()->value(),
                'actor' => $action->user?->name ?? 'System',
                'started_at' => $this->formatDisplayDateTime($action->started_at, 'Not recorded'),
                'finished_at' => $this->formatDisplayDateTime($action->finished_at, 'Still running'),
                'duration' => $this->formatActionDuration($action),
                'has_details' => filled($action->error_text) || filled($action->output_text),
            ])
            ->all();
    }

    protected function recordWithRelations(): Server
    {
        /** @var Server $record */
        $record = $this->getRecord()->loadMissing(['sshKey', 'latestStatusSnapshot', 'containerSnapshots', 'dockerProjects.containerSnapshots']);

        return $record;
    }

    protected function nodepilotBaseUrl(): string
    {
        $runtimeTelemetryBaseUrl = config('nodepilot.runtime_telemetry.public_base_url');

        if (is_string($runtimeTelemetryBaseUrl) && trim($runtimeTelemetryBaseUrl) !== '') {
            return rtrim(trim($runtimeTelemetryBaseUrl), '/');
        }

        $configured = config('app.url');

        if (is_string($configured) && trim($configured) !== '' && trim($configured) !== 'http://localhost') {
            return rtrim(trim($configured), '/');
        }

        return rtrim(url('/'), '/');
    }

    protected function statusPresentation(?ServerStatus $snapshot): array
    {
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

    protected function formattedUptime(?ServerStatus $snapshot): string
    {
        if ($snapshot === null) {
            return 'Not collected yet';
        }

        return CarbonInterval::seconds($snapshot->uptime_seconds)
            ->cascade()
            ->forHumans(short: true);
    }

    protected function formattedLoadAverage(?ServerStatus $snapshot): string
    {
        if ($snapshot === null) {
            return 'Not collected yet';
        }

        return sprintf('%.2f / %.2f / %.2f', $snapshot->cpu_load_1, $snapshot->cpu_load_5, $snapshot->cpu_load_15);
    }

    protected function memoryMetric(?ServerStatus $snapshot): array
    {
        if ($snapshot === null || $snapshot->memory_total_mb <= 0) {
            return [
                'label' => 'Memory usage',
                'value' => 'Not collected yet',
                'percent' => 0,
            ];
        }

        $percent = (int) round(($snapshot->memory_used_mb / $snapshot->memory_total_mb) * 100);

        return [
            'label' => 'Memory usage',
            'value' => sprintf('%d / %d MB', $snapshot->memory_used_mb, $snapshot->memory_total_mb),
            'percent' => max(0, min(100, $percent)),
        ];
    }

    protected function diskMetric(?ServerStatus $snapshot): array
    {
        if ($snapshot === null || $snapshot->disk_total_kb <= 0) {
            return [
                'label' => 'Disk usage',
                'value' => 'Not collected yet',
                'percent' => 0,
            ];
        }

        $percent = (int) round(($snapshot->disk_used_kb / $snapshot->disk_total_kb) * 100);

        return [
            'label' => 'Disk usage',
            'value' => sprintf('%s: %.1f%% used', $snapshot->mount_point, ($snapshot->disk_used_kb / $snapshot->disk_total_kb) * 100),
            'percent' => max(0, min(100, $percent)),
        ];
    }

    protected function formatActionType(string $actionType): string
    {
        return str($actionType)
            ->replace(['.', '_'], ' ')
            ->title()
            ->value();
    }

    protected function historyStatusColor(string $status): string
    {
        return match ($status) {
            ServerAction::STATUS_SUCCEEDED => 'success',
            ServerAction::STATUS_FAILED => 'danger',
            ServerAction::STATUS_RUNNING => 'info',
            default => 'gray',
        };
    }

    protected function formatDisplayDateTime(?CarbonInterface $dateTime, string $fallback): string
    {
        if ($dateTime === null) {
            return $fallback;
        }

        return $dateTime
            ->copy()
            ->timezone((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }

    protected function formatActionDuration(ServerAction $action): string
    {
        if ($action->duration_ms !== null) {
            if ($action->duration_ms === 0) {
                return '<1000 ms';
            }

            return sprintf('%d ms', $action->duration_ms);
        }

        if ($action->started_at === null || $action->finished_at === null) {
            return 'In progress';
        }

        $milliseconds = $action->finished_at->diffInMilliseconds($action->started_at);

        if ($milliseconds === 0) {
            return '<1000 ms';
        }

        return sprintf('%d ms', $milliseconds);
    }

    protected function formatActionDetail(?string $content): ?array
    {
        if (blank($content)) {
            return null;
        }

        $trimmed = trim($content);

        if ($sections = $this->parseNodepilotSections($trimmed)) {
            return [
                'type' => 'sections',
                'sections' => $sections,
            ];
        }

        if ($json = $this->parseJsonPayload($trimmed)) {
            return [
                'type' => 'json',
                'content' => json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ];
        }

        return [
            'type' => 'text',
            'content' => $trimmed,
        ];
    }

    protected function parseJsonPayload(string $content): array | null
    {
        $decoded = json_decode($content, true);

        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        $lines = preg_split('/\r?\n/', $content) ?: [];
        $decodedLines = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $item = json_decode($line, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return null;
            }

            $decodedLines[] = $item;
        }

        return $decodedLines === [] ? null : $decodedLines;
    }

    protected function parseNodepilotSections(string $content): array
    {
        if (! str_contains($content, '__NODEPILOT_SECTION__:')) {
            return [];
        }

        $sections = [];
        $currentSection = null;
        $currentLines = [];

        foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
            if (str_starts_with($line, '__NODEPILOT_SECTION__:')) {
                if ($currentSection !== null) {
                    $sections[] = [
                        'label' => $this->formatSectionLabel($currentSection),
                        'content' => trim(implode("\n", $currentLines)),
                    ];
                }

                $currentSection = substr($line, strlen('__NODEPILOT_SECTION__:'));
                $currentLines = [];

                continue;
            }

            $currentLines[] = $line;
        }

        if ($currentSection !== null) {
            $sections[] = [
                'label' => $this->formatSectionLabel($currentSection),
                'content' => trim(implode("\n", $currentLines)),
            ];
        }

        return array_values(array_filter($sections, fn (array $section): bool => $section['content'] !== ''));
    }

    protected function formatSectionLabel(string $section): string
    {
        return str($section)
            ->replace('_', ' ')
            ->title()
            ->value();
    }
}
