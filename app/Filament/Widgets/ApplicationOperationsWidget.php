<?php

namespace App\Filament\Widgets;

use App\Domain\Operations\ApplicationOperationsMonitor;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Livewire\Attributes\Session;
use RuntimeException;

class ApplicationOperationsWidget extends Widget
{
    protected string $view = 'filament.widgets.application-operations-widget';

    protected int | string | array $columnSpan = 'full';

    public array $services = [];

    public array $metrics = [];

    public array $alerts = [];

    public array $backgroundRefreshSignal = [];

    #[Session('nodepilot.operations-widget.refresh-interval')]
    public string $refreshInterval = 'manual';

    #[Session('nodepilot.operations-widget.auto-refresh-running')]
    public bool $autoRefreshRunning = false;

    public bool $composeControlAvailable = false;

    public ?string $composeError = null;

    public ?string $updatedAt = null;

    public function mount(): void
    {
        $this->normalizeRefreshControls();
        $this->reloadSnapshot();
    }

    public static function canView(): bool
    {
        return Filament::auth()->user()?->isAdmin() ?? false;
    }

    public function refreshMonitor(): void
    {
        $this->reloadSnapshot();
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

    /**
     * @return array<string, string>
     */
    public function refreshIntervalOptions(): array
    {
        return [
            'manual' => 'Manual',
            '1' => 'Auto 1s',
            '2' => 'Auto 2s',
            '5' => 'Auto 5s',
            '10' => 'Auto 10s',
            '20' => 'Auto 20s',
            '60' => 'Auto 60s',
            '120' => 'Auto 120s',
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

        return sprintf('Auto refresh every %s', $interval);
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

    public function startService(string $serviceKey): void
    {
        $this->authorizeAdmin();

        try {
            app(ApplicationOperationsMonitor::class)->start($serviceKey);
        } catch (RuntimeException $exception) {
            $this->reloadSnapshot();

            Notification::make()
                ->title('Service start failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->reloadSnapshot();

        Notification::make()
            ->title('Service started')
            ->body(sprintf('Started [%s].', $serviceKey))
            ->success()
            ->send();
    }

    public function restartService(string $serviceKey): void
    {
        $this->authorizeAdmin();

        try {
            app(ApplicationOperationsMonitor::class)->restart($serviceKey);
        } catch (RuntimeException $exception) {
            $this->reloadSnapshot();

            Notification::make()
                ->title('Service restart failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->reloadSnapshot();

        Notification::make()
            ->title('Service restarted')
            ->body(sprintf('Restarted [%s].', $serviceKey))
            ->success()
            ->send();
    }

    public function stopService(string $serviceKey): void
    {
        $this->authorizeAdmin();

        try {
            app(ApplicationOperationsMonitor::class)->stop($serviceKey);
        } catch (RuntimeException $exception) {
            $this->reloadSnapshot();

            Notification::make()
                ->title('Service stop failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->reloadSnapshot();

        Notification::make()
            ->title('Service stopped')
            ->body(sprintf('Stopped [%s].', $serviceKey))
            ->success()
            ->send();
    }

    private function reloadSnapshot(): void
    {
        $snapshot = app(ApplicationOperationsMonitor::class)->snapshot();

        $this->services = $snapshot['services'];
        $this->metrics = $snapshot['metrics'];
        $this->alerts = $snapshot['alerts'];
        $this->backgroundRefreshSignal = $snapshot['background_refresh_signal'] ?? [];
        $this->composeControlAvailable = $snapshot['compose_control_available'];
        $this->composeError = $snapshot['compose_error'];
        $this->updatedAt = $snapshot['updated_at'];
    }

    private function authorizeAdmin(): void
    {
        abort_unless(Filament::auth()->user()?->isAdmin() ?? false, 403);
    }
}