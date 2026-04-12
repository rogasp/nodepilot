<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ProviderCapability;
use App\Domain\Provisioning\ProviderCatalog;
use App\Domain\Provisioning\ProviderProjectManager;
use App\Domain\Provisioning\RefreshProviderMetadataService;
use App\Domain\Ssh\Exceptions\DockerContainerActionException;
use App\Domain\Ssh\Exceptions\DockerContainerLogException;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\ExecuteDockerContainerActionService;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentException;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentService;
use App\Domain\Ssh\ManagedKnownHostsService;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsService;
use App\Domain\Ssh\RefreshDockerContainerSnapshotsService;
use App\Domain\Ssh\RefreshJobLifecycleManager;
use App\Domain\Ssh\UninstallRuntimeTelemetryAgentException;
use App\Domain\Ssh\UninstallRuntimeTelemetryAgentService;
use App\Domain\Telemetry\PushTelemetryLifecycleManager;
use App\Domain\Telemetry\PushTelemetrySettingsManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Jobs\RefreshServerStatusJob;
use App\Models\ContainerSnapshot;
use App\Models\DockerProject;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\ServerStatus;
use App\Models\User;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ViewServer extends ViewRecord
{
    protected static string $resource = ServerResource::class;

    protected string $view = 'filament.resources.servers.pages.view-server';

    protected const STATUS_STALE_AFTER_MINUTES = 15;

    protected const LIVE_REFRESH_INTERVAL = '2s';

    public bool $isContainerLogsModalOpen = false;

    public string $activeTab = 'runtime';

    public ?string $containerLogsOutput = null;

    public ?string $containerLogsError = null;

    public ?string $containerLogsContainerName = null;

    public bool $isActionHistoryModalOpen = false;

    public ?int $selectedActionHistoryId = null;

    public ?array $selectedActionHistory = null;

    public string $actionHistorySortColumn = 'started_at';

    public string $actionHistorySortDirection = 'desc';

    public string $actionHistoryActionFilter = '';

    public string $actionHistoryTargetFilter = '';

    public string $actionHistoryStatusFilter = '';

    public string $actionHistoryActorFilter = '';

    public string $actionHistoryPerPage = '25';

    public int $actionHistoryPage = 1;

    public bool $isComposeProjectModalOpen = false;

    public ?array $selectedComposeProject = null;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('runTestConnection')
                    ->label('Test Connection')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading('Test server connection')
                    ->modalDescription('Run the read-only SSH status probe now and store a fresh snapshot.')
                    ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->canAttemptSshActions())
                    ->action(function (): void {
                        $this->runTestConnection();
                    }),
                Action::make('refreshProviderMetadata')
                    ->label('Refresh Provider Metadata')
                    ->icon(Heroicon::OutlinedCloudArrowDown)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading('Refresh provider metadata')
                    ->modalDescription('Fetch the latest saved metadata from the infrastructure provider and update the provider inventory fields shown in Nodepilot.')
                    ->visible(fn (): bool => $this->canRefreshProviderMetadata())
                    ->action(function (): void {
                        $this->refreshProviderMetadata();
                    }),
                Action::make('startProviderServer')
                    ->label('Start Server')
                    ->icon(Heroicon::OutlinedPlay)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => sprintf('Start %s server', ServerResource::formattedProvisioningSource($this->getRecord())))
                    ->modalDescription(fn (): string => ServerResource::providerPowerActionDescription($this->getRecord(), 'start'))
                    ->visible(fn (): bool => ServerResource::canStartProviderServer($this->getRecord()))
                    ->action(function (): void {
                        $this->startProviderServer();
                    }),
                Action::make('stopProviderServer')
                    ->label('Stop Server')
                    ->icon(Heroicon::OutlinedPause)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => sprintf('Stop %s server', ServerResource::formattedProvisioningSource($this->getRecord())))
                    ->modalDescription(fn (): string => ServerResource::providerPowerActionDescription($this->getRecord(), 'stop'))
                    ->visible(fn (): bool => ServerResource::canStopProviderServer($this->getRecord()))
                    ->action(function (): void {
                        $this->stopProviderServer();
                    }),
                Action::make('restartProviderServer')
                    ->label('Restart Server')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => sprintf('Restart %s server', ServerResource::formattedProvisioningSource($this->getRecord())))
                    ->modalDescription(fn (): string => ServerResource::providerPowerActionDescription($this->getRecord(), 'restart'))
                    ->visible(fn (): bool => ServerResource::canRestartProviderServer($this->getRecord()))
                    ->action(function (): void {
                        $this->restartProviderServer();
                    }),
                Action::make('viewContainerLogs')
                    ->label('Container Logs')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->color('gray')
                    ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->getRecord()->has_docker)
                    ->disabled(fn (): bool => ! $this->getRecord()->containerSnapshots()->exists())
                    ->url(fn (): string => ServerResource::getUrl('logs', ['record' => $this->getRecord()])),
                Action::make('installPushAgent')
                    ->label('Install Push Agent')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Install runtime telemetry push agent')
                    ->modalDescription('Upload the bundled agent files and run the installer over SSH on the target server. This currently requires the server SSH user to be root.')
                    ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->getRecord()->runtime_telemetry_transport === 'push' && $this->canAttemptSshActions())
                    ->action(function (): void {
                        $this->installPushAgent();
                    }),
                Action::make('resetSshRefreshLifecycle')
                    ->label('Reset SSH Refresh Lifecycle')
                    ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Reset SSH refresh lifecycle')
                    ->modalDescription('Clear failure counters and resume recurring SSH-backed refresh jobs for this server.')
                    ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->hasResettableRefreshLifecycle())
                    ->action(function (): void {
                        $this->resetSshRefreshLifecycle();
                    }),
                Action::make('resetPushReportingLifecycle')
                    ->label('Reset Push Reporting Lifecycle')
                    ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Reset push reporting lifecycle')
                    ->modalDescription('Clear push ingest failure counters and allow the agent to resume normal reporting.')
                    ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->hasResettablePushReportingLifecycle())
                    ->action(function (): void {
                        $this->resetPushReportingLifecycle();
                    }),
            ])
                ->label('Operations')
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->button()
                ->color('gray'),
            ActionGroup::make([
                Action::make('deleteLocalRecord')
                    ->label('Delete Local Record')
                    ->icon(Heroicon::OutlinedArchiveBoxXMark)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Delete local Nodepilot record')
                    ->modalDescription(fn (): string => $this->deleteLocalRecordDescription())
                    ->schema([
                        $this->deleteConfirmationInput(),
                    ])
                    ->visible(fn (): bool => Filament::auth()->user()?->can('delete', $this->getRecord()) ?? false)
                    ->action(function (array $data): void {
                        if (! $this->hasValidDeleteConfirmation($data)) {
                            return;
                        }

                        $this->deleteLocalRecord();
                    }),
                Action::make('deleteProviderServer')
                    ->label(fn (): string => sprintf('Delete %s Server', ServerResource::formattedProvisioningSource($this->getRecord())))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => sprintf('Delete %s server', ServerResource::formattedProvisioningSource($this->getRecord())))
                    ->modalDescription(fn (): string => $this->deleteProviderServerDescription())
                    ->schema([
                        $this->deleteConfirmationInput(),
                    ])
                    ->visible(fn (): bool => $this->shouldDeleteProviderServer())
                    ->action(function (array $data): void {
                        if (! $this->hasValidDeleteConfirmation($data)) {
                            return;
                        }

                        $this->deleteProviderServer();
                    }),
            ])
                ->label('Delete')
                ->icon(Heroicon::OutlinedTrash)
                ->button()
                ->color('danger')
                ->visible(fn (): bool => (Filament::auth()->user()?->can('delete', $this->getRecord()) ?? false) && $this->shouldShowSplitDeleteActions()),
            Action::make('deleteRecord')
                ->label('Delete')
                ->icon(Heroicon::OutlinedTrash)
                ->button()
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Delete local Nodepilot record')
                ->modalDescription(fn (): string => $this->deleteLocalRecordDescription())
                ->schema([
                    $this->deleteConfirmationInput(),
                ])
                ->visible(fn (): bool => (Filament::auth()->user()?->can('delete', $this->getRecord()) ?? false) && ! $this->shouldShowSplitDeleteActions())
                ->action(function (array $data): void {
                    if (! $this->hasValidDeleteConfirmation($data)) {
                        return;
                    }

                    $this->deleteLocalRecord(purelyLocal: true);
                }),
            EditAction::make()
                ->visible(fn (): bool => ServerResource::canEdit($this->getRecord())),
        ];
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $request = app(Request::class);
        $requestedTab = trim((string) $request->query('tab', ''));

        if (in_array($requestedTab, ['runtime', 'containers', 'compose', 'history', 'notes'], true)) {
            $this->activeTab = $requestedTab;
        }

        $actionId = (int) $request->query('action', 0);

        if ($actionId > 0) {
            $this->openActionHistoryModal($actionId);
            $this->activeTab = 'history';
        }

        if ($this->hidesLiveStatePanels() && in_array($this->activeTab, ['runtime', 'containers', 'compose'], true)) {
            $this->activeTab = 'history';
        }
    }

    public function runTestConnection(): void
    {
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorize('manageActions', $server);

        if (! $this->canAttemptSshActions()) {
            Notification::make()
                ->title('Connection refresh unavailable')
                ->body('SSH refresh is disabled for servers marked as deleted at the provider.')
                ->danger()
                ->send();

            return;
        }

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

    public function refreshProviderMetadata(): void
    {
        $server = $this->getRecord();

        $this->authorize('manageActions', $server);

        if (! $this->canRefreshProviderMetadata()) {
            Notification::make()
                ->title('Refresh unavailable')
                ->body('Only provider-backed servers with a registered provider integration can refresh provider metadata.')
                ->danger()
                ->send();

            return;
        }

        try {
            app(RefreshProviderMetadataService::class)->refresh($server);
        } catch (ProvisioningException $exception) {
            Notification::make()
                ->title('Provider metadata refresh failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->refreshRecordContext();

        Notification::make()
            ->title('Provider metadata refreshed')
            ->body('Nodepilot fetched the latest metadata from the provider and updated the saved provider inventory fields.')
            ->success()
            ->send();
    }

    public function resetSshRefreshLifecycle(): void
    {
        $server = $this->getRecord();

        $this->authorize('manageActions', $server);

        app(RefreshJobLifecycleManager::class)->reset($server);

        $this->refreshRecordContext();

        Notification::make()
            ->title('SSH refresh lifecycle reset')
            ->body('Recurring SSH-backed refresh jobs are active again for this server.')
            ->success()
            ->send();
    }

    public function resetPushReportingLifecycle(): void
    {
        $server = $this->getRecord();

        $this->authorize('manageActions', $server);

        app(PushTelemetryLifecycleManager::class)->reset($server);

        $this->refreshRecordContext();

        Notification::make()
            ->title('Push reporting lifecycle reset')
            ->body('The push agent can resume sending runtime telemetry for this server.')
            ->success()
            ->send();
    }

    public function installPushAgent(): void
    {
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorize('manageActions', $server);

        if (! $this->canAttemptSshActions()) {
            Notification::make()
                ->title('Push agent installation unavailable')
                ->body('SSH actions are disabled for servers marked as deleted at the provider.')
                ->danger()
                ->send();

            return;
        }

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

    public function startProviderServer(): void
    {
        $server = $this->getRecord();

        $this->authorize('manageActions', $server);

        ServerResource::requestProviderPowerAction($server, 'start');
        $this->refreshRecordContext();
    }

    public function stopProviderServer(): void
    {
        $server = $this->getRecord();

        $this->authorize('manageActions', $server);

        ServerResource::requestProviderPowerAction($server, 'stop');
        $this->refreshRecordContext();
    }

    public function restartProviderServer(): void
    {
        $server = $this->getRecord();

        $this->authorize('manageActions', $server);

        ServerResource::requestProviderPowerAction($server, 'restart');
        $this->refreshRecordContext();
    }

    public function deleteProviderServer(): void
    {
        $server = $this->getRecord();

        $this->authorize('delete', $server);

        $providerKey = trim((string) $server->provisioning_source);
        $providerServerId = trim((string) $server->provider_server_id);

        if (! $this->canDeleteProviderServer() || $providerServerId === '') {
            Notification::make()
                ->title('Delete unavailable')
                ->body('Only provider-linked servers with remote delete support can be deleted through this action.')
                ->danger()
                ->send();

            return;
        }

        try {
            app(ProviderProjectManager::class)->deleteServer($providerKey, $providerServerId);
        } catch (ProvisioningException $exception) {
            $providerName = ServerResource::formattedProvisioningSource($server);

            Log::warning('Provider server deletion failed.', [
                'server_id' => $server->getKey(),
                'provider_key' => $providerKey,
                'provider_server_id' => $providerServerId,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title(sprintf('%s deletion failed', $providerName))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $serverName = $server->name;
        $providerName = ServerResource::formattedProvisioningSource($server);
        $this->cleanupManagedKnownHosts($server);
        $server->delete();

        Notification::make()
            ->title(sprintf('%s server deleted', $providerName))
            ->body(sprintf('Deleted %s in %s and removed the local Nodepilot record.', $serverName, $providerName))
            ->success()
            ->send();

        $this->redirect(ServerResource::getUrl('index'));
    }

    public function deleteLocalRecord(bool $purelyLocal = false): void
    {
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorize('delete', $server);

        if (! $purelyLocal && $server->runtime_telemetry_transport === 'push') {
            try {
                app(UninstallRuntimeTelemetryAgentService::class)->execute(
                    $server,
                    $user instanceof User ? $user : null,
                );
            } catch (UninstallRuntimeTelemetryAgentException $exception) {
                Notification::make()
                    ->title('Push agent uninstall failed')
                    ->body($exception->getMessage())
                    ->danger()
                    ->send();

                return;
            }
        }

        if (! $purelyLocal
            && ($server->provisioning_source ?? 'manual') !== 'manual'
            && filled($server->provider_server_id)
            && $server->provisioning_state !== 'deleted'
            && app(ProviderProjectManager::class)->supports($server->provisioning_source)) {
            try {
                app(ProviderProjectManager::class)->clearNodepilotLabels((string) $server->provisioning_source, (string) $server->provider_server_id);
            } catch (ProvisioningException $exception) {
                Log::warning('Provider label cleanup failed during local delete.', [
                    'server_id' => $server->getKey(),
                    'provider_key' => $server->provisioning_source,
                    'provider_server_id' => $server->provider_server_id,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ]);

                $providerName = ServerResource::formattedProvisioningSource($server);

                Notification::make()
                    ->title(sprintf('%s label cleanup failed', $providerName))
                    ->body(sprintf('[%s] %s', class_basename($exception), $exception->getMessage()))
                    ->danger()
                    ->send();

                return;
            }
        }

        $serverName = $server->name;
        $providerName = ServerResource::formattedProvisioningSource($server);
        $isProviderBacked = ($server->provisioning_source ?? 'manual') !== 'manual';

        $this->cleanupManagedKnownHosts($server);
        $server->delete();

        Notification::make()
            ->title('Local record deleted')
            ->body($isProviderBacked
                ? sprintf('Removed %s from Nodepilot only. The %s server was left unchanged.', $serverName, $providerName)
                : sprintf('Removed %s from the Nodepilot inventory.', $serverName))
            ->success()
            ->send();

        $this->redirect(ServerResource::getUrl('index'));
    }

    protected function deleteConfirmationPhrase(): string
    {
        return $this->getRecord()->name;
    }

    protected function deleteConfirmationInput(): TextInput
    {
        return TextInput::make('confirmation')
            ->label('Confirmation text')
            ->required()
            ->placeholder($this->deleteConfirmationPhrase())
            ->helperText(sprintf('Type the exact server name: %s', $this->deleteConfirmationPhrase()))
            ->extraInputAttributes([
                'autocapitalize' => 'off',
                'spellcheck' => 'false',
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function hasValidDeleteConfirmation(array $data): bool
    {
        $confirmation = trim((string) ($data['confirmation'] ?? ''));

        if ($confirmation === $this->deleteConfirmationPhrase()) {
            return true;
        }

        Notification::make()
            ->title('Confirmation text mismatch')
            ->body(sprintf('Type the exact server name to continue: %s', $this->deleteConfirmationPhrase()))
            ->danger()
            ->send();

        return false;
    }

    protected function canDeleteProviderServer(): bool
    {
        $server = $this->getRecord();

        return (Filament::auth()->user()?->can('delete', $server) ?? false)
            && filled($server->provider_server_id)
            && app(ProviderCatalog::class)->supports($server->provisioning_source, ProviderCapability::CAN_DELETE)
            && app(ProviderProjectManager::class)->supports($server->provisioning_source);
    }

    protected function canRefreshProviderMetadata(): bool
    {
        $server = $this->getRecord();

        return (Filament::auth()->user()?->can('manageActions', $server) ?? false)
            && filled($server->provider_server_id)
            && ($server->provisioning_source ?? 'manual') !== 'manual'
            && $server->provisioning_state !== 'deleted'
            && app(ProviderProjectManager::class)->supports($server->provisioning_source);
    }

    protected function hasResettableRefreshLifecycle(): bool
    {
        $server = $this->recordWithRelations();
        $lifecycle = app(RefreshJobLifecycleManager::class);

        return $lifecycle->failures($server, RefreshJobLifecycleManager::SUBSYSTEM_STATUS) > 0
            || $lifecycle->failures($server, RefreshJobLifecycleManager::SUBSYSTEM_RUNTIME) > 0
            || $lifecycle->state($server, RefreshJobLifecycleManager::SUBSYSTEM_STATUS) !== RefreshJobLifecycleManager::STATE_ACTIVE
            || $lifecycle->state($server, RefreshJobLifecycleManager::SUBSYSTEM_RUNTIME) !== RefreshJobLifecycleManager::STATE_ACTIVE;
    }

    protected function hasResettablePushReportingLifecycle(): bool
    {
        $server = $this->recordWithRelations();

        if ($server->runtime_telemetry_transport !== 'push') {
            return false;
        }

        $lifecycle = app(PushTelemetryLifecycleManager::class);

        return (int) $server->push_reporting_failures > 0
            || $lifecycle->state($server) !== PushTelemetryLifecycleManager::STATE_ACTIVE;
    }

    protected function canAttemptSshActions(): bool
    {
        $server = $this->getRecord();

        return $server->provisioning_state !== 'deleted' && $server->is_active;
    }

    protected function deleteLocalRecordDescription(): string
    {
        $server = $this->getRecord();

        if (($server->provisioning_source ?? 'manual') !== 'manual') {
            return sprintf('Remove only the Nodepilot inventory record. The %s server will not be changed. Type %s to confirm.', ServerResource::formattedProvisioningSource($server), $this->deleteConfirmationPhrase());
        }

        return sprintf('Delete this server from the Nodepilot inventory. This does not affect any external provider resources. Type %s to confirm.', $this->deleteConfirmationPhrase());
    }

    protected function deleteProviderServerDescription(): string
    {
        $providerName = ServerResource::formattedProvisioningSource($this->getRecord());

        return sprintf('Delete the linked server in %s and remove this Nodepilot record. This action cannot be undone. Type %s to confirm.', $providerName, $this->deleteConfirmationPhrase());
    }

    protected function shouldDeleteProviderServer(): bool
    {
        return $this->canDeleteProviderServer()
            && $this->getRecord()->provisioning_state !== 'deleted';
    }

    protected function shouldShowSplitDeleteActions(): bool
    {
        return $this->shouldDeleteProviderServer();
    }

    protected function cleanupManagedKnownHosts(Server $server): void
    {
        try {
            app(ManagedKnownHostsService::class)->removeHost($server->host);
        } catch (\RuntimeException $exception) {
            Log::warning('Managed SSH known_hosts cleanup failed during server delete.', [
                'server_id' => $server->getKey(),
                'server_host' => $server->host,
                'exception_message' => $exception->getMessage(),
            ]);
        }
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

    public function runContainerActionForSnapshot(int|string $containerSnapshotId, string $operation): void
    {
        $this->runContainerAction([
            'container_snapshot_id' => (int) $containerSnapshotId,
            'operation' => $operation,
        ]);
    }

    public function openContainerLogsModal(int|string $containerSnapshotId): void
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

    public function openActionHistoryModal(int|string $actionId): void
    {
        $this->activeTab = 'history';
        $this->loadActionHistorySelection((int) $actionId);

        if ($this->selectedActionHistory === null) {
            return;
        }

        $this->isActionHistoryModalOpen = true;
    }

    public function closeActionHistoryModal(): void
    {
        $this->isActionHistoryModalOpen = false;
        $this->selectedActionHistoryId = null;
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

        if ($this->isActionHistoryModalOpen && $this->selectedActionHistoryId !== null) {
            $this->loadActionHistorySelection($this->selectedActionHistoryId, notifyIfMissing: false);
        }
    }

    public function liveRefreshInterval(): string
    {
        return static::LIVE_REFRESH_INTERVAL;
    }

    public function sortActionHistoryBy(string $column): void
    {
        if (! array_key_exists($column, $this->actionHistorySortableColumns())) {
            return;
        }

        if ($this->actionHistorySortColumn === $column) {
            $this->actionHistorySortDirection = $this->actionHistorySortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->actionHistorySortColumn = $column;
            $this->actionHistorySortDirection = $column === 'started_at' ? 'desc' : 'asc';
        }

        $this->actionHistoryPage = 1;
    }

    public function previousActionHistoryPage(): void
    {
        if ($this->actionHistoryPage > 1) {
            $this->actionHistoryPage--;
        }
    }

    public function nextActionHistoryPage(): void
    {
        $table = $this->getActionHistoryTable();

        if ($table['has_next_page']) {
            $this->actionHistoryPage++;
        }
    }

    public function resetActionHistoryFilters(): void
    {
        $this->actionHistoryActionFilter = '';
        $this->actionHistoryTargetFilter = '';
        $this->actionHistoryStatusFilter = '';
        $this->actionHistoryActorFilter = '';
        $this->actionHistoryPage = 1;
    }

    public function updatedActionHistoryActionFilter(): void
    {
        $this->actionHistoryPage = 1;
    }

    public function updatedActionHistoryTargetFilter(): void
    {
        $this->actionHistoryPage = 1;
    }

    public function updatedActionHistoryStatusFilter(): void
    {
        $this->actionHistoryPage = 1;
    }

    public function updatedActionHistoryActorFilter(): void
    {
        $this->actionHistoryPage = 1;
    }

    public function updatedActionHistoryPerPage(string $value): void
    {
        if (! array_key_exists($value, $this->actionHistoryPerPageOptions())) {
            $this->actionHistoryPerPage = '25';
        }

        $this->actionHistoryPage = 1;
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

        $items = [
            ['label' => 'Environment', 'value' => (string) $record->environment],
            ['label' => 'Host', 'value' => (string) $record->host, 'copyable' => filled($record->host)],
            ['label' => 'SSH user', 'value' => (string) $record->ssh_user],
            ['label' => 'SSH key', 'value' => (string) ($record->sshKey?->name ?? 'No SSH key selected')],
            ['label' => 'Tags', 'value' => $tags !== [] ? implode(', ', $tags) : 'No tags assigned'],
            ['label' => 'Active', 'value' => $record->is_active ? 'Active' : 'Inactive'],
        ];

        if ($record->provisioning_source !== 'manual') {
            $items = [
                ...$items,
                ['label' => 'Provisioning source', 'value' => ServerResource::formattedProvisioningSource($record)],
                ['label' => 'Provisioning state', 'value' => ServerResource::formattedProvisioningState($record)],
                ['label' => 'Provider server ID', 'value' => filled($record->provider_server_id) ? (string) $record->provider_server_id : 'Not set', 'copyable' => filled($record->provider_server_id)],
            ];

            if ($record->provisioning_state !== 'deleted') {
                $items = [
                    ...$items,
                    ['label' => 'Provider location', 'value' => ServerResource::formattedProviderLocation($record)],
                    ['label' => 'Provider status', 'value' => ServerResource::formattedProviderStatus($record), 'hint' => ServerResource::providerStatusExplanation($record)],
                    ['label' => 'Provider metadata refreshed', 'value' => ServerResource::formattedProviderMetadataRefreshedAt($record)],
                    ['label' => 'Provider server type', 'value' => ServerResource::formattedProviderInstanceType($record)],
                    ['label' => 'Provider image', 'value' => ServerResource::formattedProviderImage($record)],
                    ['label' => 'Provider public IPv4', 'value' => ServerResource::formattedProviderPublicIpv4($record), 'copyable' => ServerResource::formattedProviderPublicIpv4($record) !== 'Not available'],
                    ['label' => 'Provider public IPv6', 'value' => ServerResource::formattedProviderPublicIpv6($record), 'copyable' => ServerResource::formattedProviderPublicIpv6($record) !== 'Not available'],
                    ['label' => 'Provider labels', 'value' => ServerResource::formattedProviderLabels($record)],
                ];
            }
        }

        return $items;
    }

    public function hidesLiveStatePanels(): bool
    {
        $record = $this->recordWithRelations();

        return $record->provisioning_state === 'deleted';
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
        $lifecycle = app(RefreshJobLifecycleManager::class);
        $pushLifecycle = app(PushTelemetryLifecycleManager::class)->presentation($record);
        $pushSettings = app(PushTelemetrySettingsManager::class)->payload($record);
        $statusRefresh = $lifecycle->presentation($record, RefreshJobLifecycleManager::SUBSYSTEM_STATUS);
        $runtimeRefresh = $lifecycle->presentation($record, RefreshJobLifecycleManager::SUBSYSTEM_RUNTIME);

        return [
            ['label' => 'Docker capability', 'value' => $record->has_docker ? 'Docker detected' : 'Docker not detected'],
            ['label' => 'Runtime telemetry transport', 'value' => $record->runtime_telemetry_transport === 'push' ? 'Push agent to Nodepilot' : 'SSH only'],
            ['label' => 'Runtime telemetry ingest URL', 'value' => $record->runtime_telemetry_transport === 'push' ? $this->nodepilotBaseUrl().route('api.runtime-telemetry.ingest', ['server' => $record->slug], false) : 'Not used'],
            ['label' => 'Push agent version', 'value' => $record->runtime_telemetry_transport === 'push' ? ($record->push_agent_version ?? 'Unknown') : 'Not used'],
            ['label' => 'Push agent settings revision', 'value' => $record->runtime_telemetry_transport === 'push' ? ($record->push_agent_last_reported_settings_revision ?? $pushSettings['settings_revision']) : 'Not used'],
            ['label' => 'Push agent last sync', 'value' => $record->runtime_telemetry_transport === 'push' ? $this->formatDisplayDateTime($record->push_agent_last_sync_at, 'No settings sync reported yet') : 'Not used'],
            ['label' => 'Push agent collection duration', 'value' => $record->runtime_telemetry_transport === 'push' ? ($record->push_agent_last_collection_duration_ms !== null ? sprintf('%d ms', $record->push_agent_last_collection_duration_ms) : 'Not reported yet') : 'Not used'],
            ['label' => 'Push agent collection completeness', 'value' => $record->runtime_telemetry_transport === 'push' ? ($record->push_agent_last_collection_complete ? 'Complete' : 'Partial') : 'Not used'],
            ['label' => 'Push agent collection errors', 'value' => $record->runtime_telemetry_transport === 'push' ? (filled($record->push_agent_last_collection_errors_json) ? implode("\n", $record->push_agent_last_collection_errors_json) : 'No collection errors reported.') : 'Not used'],
            ['label' => 'Push agent reported state', 'value' => $record->runtime_telemetry_transport === 'push' ? ($record->push_agent_last_reported_state ?? 'Not reported yet') : 'Not used'],
            ['label' => 'Push agent previously paused', 'value' => $record->runtime_telemetry_transport === 'push' ? ($record->push_agent_last_reported_paused ? 'Yes' : 'No') : 'Not used'],
            ['label' => 'Desired push interval', 'value' => $record->runtime_telemetry_transport === 'push' ? sprintf('%d seconds', $record->push_agent_interval_seconds) : 'Not used'],
            ['label' => 'Desired push timeout', 'value' => $record->runtime_telemetry_transport === 'push' ? sprintf('%d seconds', $record->push_agent_timeout_seconds) : 'Not used'],
            ['label' => 'Desired push max backoff', 'value' => $record->runtime_telemetry_transport === 'push' ? sprintf('%d seconds', $record->push_agent_max_backoff_seconds) : 'Not used'],
            ['label' => 'Desired push paused poll', 'value' => $record->runtime_telemetry_transport === 'push' ? sprintf('%d seconds', $record->push_agent_paused_poll_seconds) : 'Not used'],
            ['label' => 'Observed status', 'value' => filled($record->last_status) ? str($record->last_status)->replace('_', ' ')->title()->value() : 'Unknown'],
            ['label' => 'Observed last seen', 'value' => $this->formatDisplayDateTime($record->last_seen_at, 'Not observed yet')],
            ['label' => 'Push reporting lifecycle', 'value' => $record->runtime_telemetry_transport === 'push' ? $pushLifecycle['label'] : 'Not used for SSH transport'],
            ['label' => 'Push reporting failures', 'value' => $record->runtime_telemetry_transport === 'push' ? (string) $pushLifecycle['failures'] : '0'],
            ['label' => 'Push reporting reason', 'value' => $record->runtime_telemetry_transport === 'push' ? ($pushLifecycle['reason'] ?? 'No pause or stop reason recorded.') : 'Runtime telemetry arrives through SSH refresh for this server.'],
            ['label' => 'Push agent last report', 'value' => $record->runtime_telemetry_transport === 'push' ? $this->formatDisplayDateTime($record->push_reporting_last_reported_at, 'No push report received yet') : 'Not used'],
            ['label' => 'Status refresh lifecycle', 'value' => $statusRefresh['label']],
            ['label' => 'Status refresh failures', 'value' => (string) $statusRefresh['failures']],
            ['label' => 'Status refresh reason', 'value' => $statusRefresh['reason'] ?? 'No pause or stop reason recorded.'],
            ['label' => 'Latest snapshot contact', 'value' => $this->formatDisplayDateTime($snapshot?->collected_at, 'Not collected yet')],
            ['label' => 'Runtime refresh lifecycle', 'value' => $record->runtime_telemetry_transport === 'push' ? 'Not used for push transport' : $runtimeRefresh['label']],
            ['label' => 'Runtime refresh failures', 'value' => $record->runtime_telemetry_transport === 'push' ? '0' : (string) $runtimeRefresh['failures']],
            ['label' => 'Runtime refresh reason', 'value' => $record->runtime_telemetry_transport === 'push' ? 'Runtime telemetry arrives through push ingest for this server.' : ($runtimeRefresh['reason'] ?? 'No pause or stop reason recorded.')],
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
            'ssh_bootstrap_hint' => $record->provisioning_state === 'bootstrap_pending'
                ? 'Automatic bootstrap retries were exhausted while the server was still becoming reachable. Use the Install Push Agent button to retry once SSH is ready.'
                : ($record->ssh_user === 'root'
                    ? 'Use the Install Push Agent button to upload the bundled files and run the installer over SSH automatically. The installer detects supported Linux families from /etc/os-release.'
                    : 'Switch the server SSH user to root before using the Install Push Agent button for the first bootstrap.'),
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

    public function getActionHistoryTable(): array
    {
        $query = $this->actionHistoryQuery();
        $total = (clone $query)->count('server_actions.id');
        $perPage = $this->resolvedActionHistoryPerPage();

        if ($perPage === null) {
            $actions = $query->get();

            return [
                'rows' => $actions->map(fn (ServerAction $action): array => $this->mapActionHistoryRow($action))->all(),
                'total' => $total,
                'from' => $total > 0 ? 1 : 0,
                'to' => $total,
                'current_page' => 1,
                'last_page' => 1,
                'has_previous_page' => false,
                'has_next_page' => false,
            ];
        }

        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min(max(1, $this->actionHistoryPage), $lastPage);
        $this->actionHistoryPage = $currentPage;

        $actions = $query
            ->skip(($currentPage - 1) * $perPage)
            ->take($perPage)
            ->get();

        $from = $total === 0 ? 0 : (($currentPage - 1) * $perPage) + 1;
        $to = $total === 0 ? 0 : min($total, $from + $actions->count() - 1);

        return [
            'rows' => $actions->map(fn (ServerAction $action): array => $this->mapActionHistoryRow($action))->all(),
            'total' => $total,
            'from' => $from,
            'to' => $to,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'has_previous_page' => $currentPage > 1,
            'has_next_page' => $currentPage < $lastPage,
        ];
    }

    public function actionHistoryPerPageOptions(): array
    {
        return [
            '5' => '5',
            '10' => '10',
            '20' => '20',
            '50' => '50',
            '100' => '100',
        ];
    }

    public function actionHistoryStatusOptions(): array
    {
        return [
            ServerAction::STATUS_PENDING => 'Pending',
            ServerAction::STATUS_RUNNING => 'Running',
            ServerAction::STATUS_SUCCEEDED => 'Succeeded',
            ServerAction::STATUS_FAILED => 'Failed',
        ];
    }

    public function actionHistoryActionOptions(): array
    {
        return ServerAction::query()
            ->whereBelongsTo($this->getRecord())
            ->distinct()
            ->orderBy('action_type')
            ->pluck('action_type')
            ->mapWithKeys(fn (string $actionType): array => [$actionType => $this->formatActionType($actionType)])
            ->all();
    }

    public function actionHistoryActorOptions(): array
    {
        $options = [];

        if (ServerAction::query()->whereBelongsTo($this->getRecord())->whereNull('user_id')->exists()) {
            $options['system'] = 'System';
        }

        $userOptions = User::query()
            ->join('server_actions', 'server_actions.user_id', '=', 'users.id')
            ->where('server_actions.server_id', $this->getRecord()->getKey())
            ->distinct()
            ->orderBy('users.name')
            ->pluck('users.name', 'users.id')
            ->all();

        foreach ($userOptions as $id => $name) {
            $options['user:'.$id] = $name;
        }

        return $options;
    }

    public function actionHistorySortableColumns(): array
    {
        return [
            'action' => 'Action',
            'status' => 'Status',
            'target' => 'Target',
            'actor' => 'Actor',
            'started_at' => 'Started',
            'duration' => 'Duration',
        ];
    }

    protected function actionHistoryQuery(): Builder
    {
        $query = ServerAction::query()
            ->select('server_actions.*')
            ->with('user')
            ->leftJoin('users', 'users.id', '=', 'server_actions.user_id')
            ->whereBelongsTo($this->getRecord());

        if ($this->actionHistoryActionFilter !== '') {
            $query->where('server_actions.action_type', $this->actionHistoryActionFilter);
        }

        if ($this->actionHistoryTargetFilter !== '') {
            $query->where('server_actions.target_name', 'like', '%'.$this->actionHistoryTargetFilter.'%');
        }

        if ($this->actionHistoryStatusFilter !== '') {
            $query->where('server_actions.status', $this->actionHistoryStatusFilter);
        }

        if ($this->actionHistoryActorFilter === 'system') {
            $query->whereNull('server_actions.user_id');
        } elseif (str_starts_with($this->actionHistoryActorFilter, 'user:')) {
            $query->where('server_actions.user_id', (int) str($this->actionHistoryActorFilter)->after('user:')->value());
        }

        return $this->applyActionHistorySorting($query);
    }

    protected function applyActionHistorySorting(Builder $query): Builder
    {
        $direction = $this->actionHistorySortDirection === 'asc' ? 'asc' : 'desc';

        match ($this->actionHistorySortColumn) {
            'action' => $query->orderBy('server_actions.action_type', $direction),
            'status' => $query->orderBy('server_actions.status', $direction),
            'target' => $query->orderBy('server_actions.target_name', $direction),
            'actor' => $query->orderByRaw("COALESCE(users.name, 'System') {$direction}"),
            'duration' => $query->orderByRaw("COALESCE(server_actions.duration_ms, 0) {$direction}"),
            default => $query->orderBy('server_actions.started_at', $direction),
        };

        return $query->orderBy('server_actions.id', $direction);
    }

    protected function resolvedActionHistoryPerPage(): ?int
    {
        return (int) $this->actionHistoryPerPage;
    }

    protected function mapActionHistoryRow(ServerAction $action): array
    {
        return [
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
        ];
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

    protected function loadActionHistorySelection(int $actionId, bool $notifyIfMissing = true): void
    {
        $action = ServerAction::query()
            ->with('user')
            ->whereBelongsTo($this->getRecord())
            ->find($actionId);

        if (! $action instanceof ServerAction) {
            $this->selectedActionHistoryId = null;
            $this->selectedActionHistory = null;

            if ($notifyIfMissing) {
                Notification::make()
                    ->title('Action details unavailable')
                    ->body('Only recent actions for this server can be viewed.')
                    ->danger()
                    ->send();
            }

            return;
        }

        $this->selectedActionHistoryId = $action->id;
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

    protected function parseJsonPayload(string $content): ?array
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
