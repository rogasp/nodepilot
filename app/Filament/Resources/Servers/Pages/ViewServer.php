<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Filament\Resources\Servers\ServerResource;
use App\Jobs\RefreshServerStatusJob;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewServer extends ViewRecord
{
    protected static string $resource = ServerResource::class;

    protected function getHeaderActions(): array
    {
        return [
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
            ->body("Latest status snapshot collected at {$collectedAt}.")
            ->success()
            ->send();

        $this->redirect(static::getResource()::getUrl('view', ['record' => $server]));
    }

    protected function refreshRecordContext(): void
    {
        $this->record = $this->getRecord()->fresh(['sshKey', 'latestStatusSnapshot']);

        unset($this->cachedSchemas['infolist']);
    }
}
