<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Ssh\DockerContainerActionCommand;
use App\Domain\Ssh\Exceptions\DockerContainerActionException;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\ExecuteDockerContainerActionService;
use App\Filament\Resources\Servers\ServerResource;
use App\Jobs\RefreshServerStatusJob;
use App\Models\ContainerSnapshot;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewServer extends ViewRecord
{
    protected static string $resource = ServerResource::class;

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
            Action::make('runContainerAction')
                ->label('Container Action')
                ->icon(Heroicon::OutlinedCube)
                ->color('gray')
                ->modalWidth('2xl')
                ->modalHeading('Run container action')
                ->modalDescription('Select a known container snapshot and run a whitelist-based Docker action.')
                ->visible(fn (): bool => (Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false) && $this->getRecord()->has_docker)
                ->disabled(fn (): bool => ! $this->getRecord()->containerSnapshots()->exists())
                ->schema([
                    Select::make('operation')
                        ->required()
                        ->options([
                            DockerContainerActionCommand::ACTION_START => 'Start',
                            DockerContainerActionCommand::ACTION_STOP => 'Stop',
                            DockerContainerActionCommand::ACTION_RESTART => 'Restart',
                        ]),
                    Select::make('container_snapshot_id')
                        ->label('Container')
                        ->required()
                        ->options(fn (): array => $this->getRecord()->containerSnapshots()
                            ->orderBy('container_name')
                            ->get()
                            ->mapWithKeys(fn (ContainerSnapshot $snapshot): array => [
                                $snapshot->id => sprintf('%s (%s, %s)', $snapshot->container_name, $snapshot->state, $snapshot->image),
                            ])
                            ->all()),
                ])
                ->action(function (array $data): void {
                    $this->runContainerAction($data);
                }),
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

        Notification::make()
            ->title('Container action succeeded')
            ->body(sprintf('The %s action completed for the selected container.', $data['operation']))
            ->success()
            ->send();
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
}
