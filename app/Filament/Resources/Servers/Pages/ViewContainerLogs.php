<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Ssh\Exceptions\DockerContainerLogException;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsCommand;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsService;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;

class ViewContainerLogs extends Page
{
    use InteractsWithRecord;

    protected static string $resource = ServerResource::class;

    protected string $view = 'filament.resources.servers.pages.view-container-logs';

    protected static ?string $title = 'Container Logs';

    protected static ?string $breadcrumb = 'Container Logs';

    public ?int $selectedContainerSnapshotId = null;

    public ?string $logOutput = null;

    public ?string $logError = null;

    public ?string $selectedContainerName = null;

    public function mount(int | string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->authorizeAccess();

        $this->selectedContainerSnapshotId = $this->getRecord()
            ->containerSnapshots()
            ->orderBy('container_name')
            ->value('id');

        if ($this->selectedContainerSnapshotId !== null) {
            $this->selectContainer($this->selectedContainerSnapshotId);
        }
    }

    protected function authorizeAccess(): void
    {
        abort_unless(Filament::auth()->user()?->can('manageActions', $this->getRecord()) ?? false, 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToServer')
                ->label('Back to Server')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url($this->getResourceUrl('view')),
        ];
    }

    public function loadLogs(): void
    {
        /** @var Server $server */
        $server = $this->getRecord();
        $user = Filament::auth()->user();

        $this->authorizeAccess();

        $containerSnapshotId = $this->normalizeSelectedContainerSnapshotId();

        if (! is_int($containerSnapshotId)) {
            $this->logOutput = null;
            $this->selectedContainerName = null;
            $this->logError = 'Select a known container first.';

            return;
        }

        $containerSnapshot = $server->containerSnapshots()->find($containerSnapshotId);

        $this->selectedContainerName = $containerSnapshot instanceof ContainerSnapshot
            ? $containerSnapshot->container_name
            : null;

        try {
            $this->logOutput = app(ReadOnlyDockerContainerLogsService::class)->view(
                $server,
                $containerSnapshotId,
                $user instanceof User ? $user : null,
            );
            $this->logError = null;
        } catch (DockerContainerLogException $exception) {
            $this->logOutput = null;
            $this->logError = $exception->getMessage();
        }
    }

    public function selectContainer(int | string $containerSnapshotId): void
    {
        $this->selectedContainerSnapshotId = is_numeric($containerSnapshotId)
            ? (int) $containerSnapshotId
            : null;

        $this->loadLogs();
    }

    /**
     * @return array<int, string>
     */
    public function getContainerOptions(): array
    {
        return $this->getRecord()
            ->containerSnapshots()
            ->orderBy('container_name')
            ->get()
            ->mapWithKeys(fn (ContainerSnapshot $snapshot): array => [
                $snapshot->id => sprintf('%s (%s, %s)', $snapshot->container_name, $snapshot->state, $snapshot->image),
            ])
            ->all();
    }

    /**
     * @return list<array{id:int,name:string,state:string,image:string,status_text:string}>
     */
    public function getContainerCards(): array
    {
        return $this->getRecord()
            ->containerSnapshots()
            ->orderBy('container_name')
            ->get()
            ->map(fn (ContainerSnapshot $snapshot): array => [
                'id' => $snapshot->id,
                'name' => $snapshot->container_name,
                'state' => $snapshot->state,
                'image' => $snapshot->image,
                'status_text' => $snapshot->status_text,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{id:int,name:string,state:string,image:string,status_text:string}|null
     */
    public function getSelectedContainerCard(): ?array
    {
        $selectedId = $this->normalizeSelectedContainerSnapshotId();

        if (! is_int($selectedId)) {
            return null;
        }

        foreach ($this->getContainerCards() as $snapshot) {
            if ($snapshot['id'] === $selectedId) {
                return $snapshot;
            }
        }

        return null;
    }

    protected function normalizeSelectedContainerSnapshotId(): ?int
    {
        if (is_int($this->selectedContainerSnapshotId)) {
            return $this->selectedContainerSnapshotId;
        }

        if (is_string($this->selectedContainerSnapshotId) && is_numeric($this->selectedContainerSnapshotId)) {
            return (int) $this->selectedContainerSnapshotId;
        }

        return null;
    }

    public function getTailLimit(): int
    {
        return ReadOnlyDockerContainerLogsCommand::TAIL_LINES;
    }

    public function getOutputByteLimit(): int
    {
        return ReadOnlyDockerContainerLogsCommand::MAX_OUTPUT_BYTES;
    }
}