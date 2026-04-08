<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Session;

class AuditLog extends Page
{
    protected string $view = 'filament.pages.audit-log';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Audit Log';

    protected static ?string $title = 'Audit Log';

    protected static ?string $slug = 'audit-log';

    protected static ?int $navigationSort = 2;

    public bool $isActionDetailsModalOpen = false;

    public ?array $selectedAction = null;

    public string $sortColumn = 'started_at';

    public string $sortDirection = 'desc';

    public string $serverFilter = '';

    public string $actionFilter = '';

    public string $targetFilter = '';

    public string $statusFilter = '';

    public string $actorFilter = '';

    #[Session('nodepilot.audit-log.refresh-interval')]
    public string $refreshInterval = 'manual';

    #[Session('nodepilot.audit-log.auto-refresh-running')]
    public bool $autoRefreshRunning = false;

    public string $perPage = '25';

    public int $page = 1;

    public ?string $updatedAt = null;

    public function mount(): void
    {
        $this->normalizeRefreshControls();
        $this->touchUpdatedAt();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isAdmin();
    }

    public function refreshAuditLog(): void
    {
        if ($this->selectedAction !== null && isset($this->selectedAction['id'])) {
            $this->openActionDetails((int) $this->selectedAction['id']);
        }

        $this->touchUpdatedAt();
    }

    public function toggleAutoRefresh(): void
    {
        if ($this->refreshInterval === 'manual') {
            $this->autoRefreshRunning = false;

            return;
        }

        $this->autoRefreshRunning = ! $this->autoRefreshRunning;
    }

    public function updatedRefreshInterval(string $value): void
    {
        if (! array_key_exists($value, $this->refreshIntervalOptions())) {
            $this->refreshInterval = 'manual';
            $this->autoRefreshRunning = false;

            return;
        }

        if ($value === 'manual') {
            $this->autoRefreshRunning = false;
        }
    }

    public function refreshIntervalOptions(): array
    {
        return [
            'manual' => 'Manual',
            '2' => 'Live 2s',
            '5' => 'Live 5s',
            '10' => 'Live 10s',
            '20' => 'Live 20s',
            '60' => 'Live 60s',
        ];
    }

    public function activePollingInterval(): ?string
    {
        if (! $this->autoRefreshRunning || $this->refreshInterval === 'manual') {
            return null;
        }

        return sprintf('%ss', (int) $this->refreshInterval);
    }

    public function refreshStatusLabel(): string
    {
        $interval = $this->activePollingInterval();

        if ($interval === null) {
            return 'Manual refresh';
        }

        return sprintf('Live refresh every %s', $interval);
    }

    public function refreshModeBadge(): array
    {
        if ($this->refreshInterval === 'manual') {
            return [
                'label' => 'Manual',
                'color' => 'gray',
            ];
        }

        if ($this->autoRefreshRunning) {
            return [
                'label' => 'Auto Running',
                'color' => 'success',
            ];
        }

        return [
            'label' => 'Auto Paused',
            'color' => 'warning',
        ];
    }

    public function refreshModeDescription(): string
    {
        if ($this->refreshInterval === 'manual') {
            return 'Manual mode. Refresh only when requested.';
        }

        if ($this->autoRefreshRunning) {
            return sprintf('Polling is active and refreshes every %ss.', (int) $this->refreshInterval);
        }

        return sprintf('Auto polling is configured for every %ss, but currently paused.', (int) $this->refreshInterval);
    }

    public function toggleAutoRefreshLabel(): string
    {
        if ($this->refreshInterval === 'manual') {
            return 'Auto Disabled';
        }

        return $this->autoRefreshRunning ? 'Pause Auto' : 'Start Auto';
    }

    public function sortBy(string $column): void
    {
        if (! array_key_exists($column, $this->sortableColumns())) {
            return;
        }

        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = $column === 'started_at' ? 'desc' : 'asc';
        }

        $this->page = 1;
    }

    public function previousPage(): void
    {
        if ($this->page > 1) {
            $this->page--;
        }
    }

    public function nextPage(): void
    {
        $table = $this->getAuditLogTable();

        if ($table['has_next_page']) {
            $this->page++;
        }
    }

    public function resetFilters(): void
    {
        $this->serverFilter = '';
        $this->actionFilter = '';
        $this->targetFilter = '';
        $this->statusFilter = '';
        $this->actorFilter = '';
        $this->page = 1;
    }

    public function updatedServerFilter(): void
    {
        $this->page = 1;
    }

    public function updatedActionFilter(): void
    {
        $this->page = 1;
    }

    public function updatedTargetFilter(): void
    {
        $this->page = 1;
    }

    public function updatedStatusFilter(): void
    {
        $this->page = 1;
    }

    public function updatedActorFilter(): void
    {
        $this->page = 1;
    }

    public function updatedPerPage(string $value): void
    {
        if (! array_key_exists($value, $this->perPageOptions())) {
            $this->perPage = '25';
        }

        $this->page = 1;
    }

    public function openActionDetails(int | string $actionId): void
    {
        $action = ServerAction::query()
            ->with(['user', 'server'])
            ->find((int) $actionId);

        if (! $action instanceof ServerAction) {
            Notification::make()
                ->title('Action details unavailable')
                ->body('That action could not be found.')
                ->danger()
                ->send();

            return;
        }

        $this->selectedAction = [
            'id' => $action->id,
            'action_label' => $this->formatActionType($action->action_type),
            'status_label' => str($action->status)->replace('_', ' ')->title()->value(),
            'status_color' => $this->statusColor($action->status),
            'server_name' => $action->server?->name ?? 'Unknown server',
            'server_url' => $action->server ? ServerResource::getUrl('view', ['record' => $action->server]) : null,
            'target' => $action->target_name,
            'target_type' => str($action->target_type)->replace('_', ' ')->title()->value(),
            'actor' => $action->user?->name ?? 'System',
            'started_at' => $this->formatDisplayDateTime($action->started_at, 'Not recorded'),
            'finished_at' => $this->formatDisplayDateTime($action->finished_at, 'Still running'),
            'duration' => $this->formatActionDuration($action),
            'error_detail' => $this->formatActionDetail($action->error_text),
            'output_detail' => $this->formatActionDetail($action->output_text),
        ];

        $this->isActionDetailsModalOpen = true;
    }

    public function closeActionDetails(): void
    {
        $this->isActionDetailsModalOpen = false;
        $this->selectedAction = null;
    }

    public function getAuditLogTable(): array
    {
        $query = $this->auditLogQuery();
        $total = (clone $query)->count('server_actions.id');
        $perPage = $this->resolvedPerPage();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min(max(1, $this->page), $lastPage);
        $this->page = $currentPage;

        $actions = $query
            ->skip(($currentPage - 1) * $perPage)
            ->take($perPage)
            ->get();

        $from = $total === 0 ? 0 : (($currentPage - 1) * $perPage) + 1;
        $to = $total === 0 ? 0 : min($total, $from + $actions->count() - 1);

        return [
            'rows' => $actions->map(fn (ServerAction $action): array => $this->mapRow($action))->all(),
            'total' => $total,
            'from' => $from,
            'to' => $to,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'has_previous_page' => $currentPage > 1,
            'has_next_page' => $currentPage < $lastPage,
        ];
    }

    public function serverOptions(): array
    {
        return Server::query()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function actionOptions(): array
    {
        return ServerAction::query()
            ->distinct()
            ->orderBy('action_type')
            ->pluck('action_type')
            ->mapWithKeys(fn (string $actionType): array => [$actionType => $this->formatActionType($actionType)])
            ->all();
    }

    public function actorOptions(): array
    {
        $options = [];

        if (ServerAction::query()->whereNull('user_id')->exists()) {
            $options['system'] = 'System';
        }

        $userOptions = User::query()
            ->join('server_actions', 'server_actions.user_id', '=', 'users.id')
            ->distinct()
            ->orderBy('users.name')
            ->pluck('users.name', 'users.id')
            ->all();

        foreach ($userOptions as $id => $name) {
            $options['user:'.$id] = $name;
        }

        return $options;
    }

    public function statusOptions(): array
    {
        return [
            ServerAction::STATUS_PENDING => 'Pending',
            ServerAction::STATUS_RUNNING => 'Running',
            ServerAction::STATUS_SUCCEEDED => 'Succeeded',
            ServerAction::STATUS_FAILED => 'Failed',
        ];
    }

    public function perPageOptions(): array
    {
        return [
            '10' => '10',
            '25' => '25',
            '50' => '50',
            '100' => '100',
        ];
    }

    public function sortableColumns(): array
    {
        return [
            'server' => 'Server',
            'action' => 'Action',
            'status' => 'Status',
            'target' => 'Target',
            'actor' => 'Actor',
            'started_at' => 'Started',
            'duration' => 'Duration',
        ];
    }

    protected function auditLogQuery(): Builder
    {
        $query = ServerAction::query()
            ->select('server_actions.*')
            ->with(['user', 'server'])
            ->join('servers', 'servers.id', '=', 'server_actions.server_id')
            ->leftJoin('users', 'users.id', '=', 'server_actions.user_id');

        if ($this->serverFilter !== '') {
            $query->where('server_actions.server_id', (int) $this->serverFilter);
        }

        if ($this->actionFilter !== '') {
            $query->where('server_actions.action_type', $this->actionFilter);
        }

        if ($this->targetFilter !== '') {
            $query->where('server_actions.target_name', 'like', '%'.$this->targetFilter.'%');
        }

        if ($this->statusFilter !== '') {
            $query->where('server_actions.status', $this->statusFilter);
        }

        if ($this->actorFilter === 'system') {
            $query->whereNull('server_actions.user_id');
        } elseif (str_starts_with($this->actorFilter, 'user:')) {
            $query->where('server_actions.user_id', (int) str($this->actorFilter)->after('user:')->value());
        }

        return $this->applySorting($query);
    }

    protected function applySorting(Builder $query): Builder
    {
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';

        match ($this->sortColumn) {
            'server' => $query->orderBy('servers.name', $direction),
            'action' => $query->orderBy('server_actions.action_type', $direction),
            'status' => $query->orderBy('server_actions.status', $direction),
            'target' => $query->orderBy('server_actions.target_name', $direction),
            'actor' => $query->orderByRaw("COALESCE(users.name, 'System') {$direction}"),
            'duration' => $query->orderByRaw("COALESCE(server_actions.duration_ms, 0) {$direction}"),
            default => $query->orderBy('server_actions.started_at', $direction),
        };

        return $query->orderBy('server_actions.id', $direction);
    }

    protected function resolvedPerPage(): int
    {
        return (int) $this->perPage;
    }

    protected function mapRow(ServerAction $action): array
    {
        return [
            'id' => $action->id,
            'server_name' => $action->server?->name ?? 'Unknown server',
            'action_label' => $this->formatActionType($action->action_type),
            'status_label' => str($action->status)->replace('_', ' ')->title()->value(),
            'status_color' => $this->statusColor($action->status),
            'target' => $action->target_name,
            'target_type' => str($action->target_type)->replace('_', ' ')->title()->value(),
            'actor' => $action->user?->name ?? 'System',
            'started_at' => $this->formatDisplayDateTime($action->started_at, 'Not recorded'),
            'duration' => $this->formatActionDuration($action),
            'has_details' => filled($action->error_text) || filled($action->output_text),
        ];
    }

    protected function formatActionType(string $actionType): string
    {
        return str($actionType)
            ->replace(['.', '_'], ' ')
            ->title()
            ->value();
    }

    protected function statusColor(string $status): string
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
            return sprintf('%d ms', max(1, $action->duration_ms));
        }

        if ($action->started_at === null || $action->finished_at === null) {
            return 'In progress';
        }

        return sprintf('%d ms', max(1, $action->finished_at->diffInMilliseconds($action->started_at)));
    }

    protected function formatActionDetail(?string $content): ?array
    {
        if (blank($content)) {
            return null;
        }

        $trimmed = trim($content);

        if ($sections = $this->parseSections($trimmed)) {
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

    protected function parseSections(string $content): array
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

    private function normalizeRefreshControls(): void
    {
        if (! array_key_exists($this->refreshInterval, $this->refreshIntervalOptions())) {
            $this->refreshInterval = 'manual';
        }

        if ($this->refreshInterval === 'manual') {
            $this->autoRefreshRunning = false;
        }
    }

    private function touchUpdatedAt(): void
    {
        $this->updatedAt = now()
            ->timezone((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }
}