<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Ssh\Exceptions\DockerContainerActionException;
use App\Domain\Ssh\Exceptions\DockerContainerLogException;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\ExecuteDockerContainerActionService;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsService;
use App\Domain\Ssh\RefreshDockerContainerSnapshotsService;
use App\Filament\Resources\Servers\ServerResource;
use App\Jobs\RefreshServerStatusJob;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\User;
use Carbon\CarbonInterval;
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

        $collectedAt = $this->record->latestStatusSnapshot?->collected_at?->toDateTimeString() ?? 'an unknown time';

        Notification::make()
            ->title('Connection succeeded')
            ->body($this->buildSuccessfulConnectionMessage($collectedAt))
            ->success()
            ->send();

        $this->redirect(static::getResource()::getUrl('view', ['record' => $server]));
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
            'last_contact' => $snapshot?->collected_at?->toDateTimeString() ?? 'Not collected yet',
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
            ['label' => 'Observed status', 'value' => filled($record->last_status) ? str($record->last_status)->replace('_', ' ')->title()->value() : 'Unknown'],
            ['label' => 'Observed last seen', 'value' => $record->last_seen_at?->toDateTimeString() ?? 'Not observed yet'],
            ['label' => 'Latest snapshot contact', 'value' => $snapshot?->collected_at?->toDateTimeString() ?? 'Not collected yet'],
            ['label' => 'Docker version', 'value' => $snapshot?->docker_version ?? 'Not collected yet'],
            ['label' => 'Docker Compose version', 'value' => $snapshot?->docker_compose_version ?? 'Not collected yet'],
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

    protected function recordWithRelations(): Server
    {
        /** @var Server $record */
        $record = $this->getRecord()->loadMissing(['sshKey', 'latestStatusSnapshot', 'containerSnapshots']);

        return $record;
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
}
