<?php

namespace App\Filament\Widgets;

use App\Domain\Operations\ApplicationOperationsMonitor;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Artisan;
use Livewire\Attributes\Session;
use RuntimeException;
use Throwable;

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

    public ?array $selectedJobDetail = null;

    public ?string $selectedJobSection = null;

    public ?array $selectedServiceLogs = null;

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

        $this->refreshOpenServiceLogs($serviceKey);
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

        $this->refreshOpenServiceLogs($serviceKey);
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

        $this->refreshOpenServiceLogs($serviceKey);
    }

    public function openServiceLogs(string $serviceKey): void
    {
        $this->authorizeAdmin();

        try {
            $this->selectedServiceLogs = app(ApplicationOperationsMonitor::class)->serviceLogs($serviceKey);
        } catch (RuntimeException $exception) {
            Notification::make()
                ->title('Service logs unavailable')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    public function refreshServiceLogs(): void
    {
        $serviceKey = $this->selectedServiceLogs['service_key'] ?? null;

        if (! is_string($serviceKey) || $serviceKey === '') {
            return;
        }

        $this->openServiceLogs($serviceKey);
    }

    public function closeServiceLogs(): void
    {
        $this->selectedServiceLogs = null;
    }

    public function openJobDetail(string $section, int $jobId): void
    {
        $this->authorizeAdmin();

        $entry = $this->jobEntry($section, $jobId);

        abort_unless($entry !== null, 404);

        $this->selectedJobSection = $section;
        $this->selectedJobDetail = $entry;
    }

    public function closeJobDetail(): void
    {
        $this->selectedJobSection = null;
        $this->selectedJobDetail = null;
    }

    public function retryFailedJob(string $uuid): void
    {
        $this->authorizeAdmin();

        try {
            $exitCode = Artisan::call('queue:retry', ['id' => [$uuid]]);

            if ($exitCode !== 0) {
                throw new RuntimeException(trim(Artisan::output()) !== '' ? trim(Artisan::output()) : 'Retry command failed.');
            }
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Failed job retry failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->reloadSnapshot();

        if (($this->selectedJobDetail['uuid'] ?? null) === $uuid) {
            $this->closeJobDetail();
        }

        Notification::make()
            ->title('Failed job re-queued')
            ->body(sprintf('Queued failed job [%s] for another attempt.', $uuid))
            ->success()
            ->send();
    }

    public function clearFailedJobs(): void
    {
        $this->authorizeAdmin();

        $failedJobs = (int) ($this->metrics['failed_jobs'] ?? 0);

        if ($failedJobs === 0) {
            Notification::make()
                ->title('No failed jobs to clear')
                ->body('The failed jobs history is already empty.')
                ->success()
                ->send();

            return;
        }

        try {
            $exitCode = Artisan::call('queue:flush');

            if ($exitCode !== 0) {
                throw new RuntimeException(trim(Artisan::output()) !== '' ? trim(Artisan::output()) : 'Failed jobs flush command failed.');
            }
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Failed job cleanup failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->reloadSnapshot();

        if ($this->selectedJobSection === 'failed') {
            $this->closeJobDetail();
        }

        Notification::make()
            ->title('Failed jobs cleared')
            ->body(sprintf('Removed %d failed job%s from history.', $failedJobs, $failedJobs === 1 ? '' : 's'))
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

        if ($this->selectedJobSection !== null && ($this->selectedJobDetail['id'] ?? null) !== null) {
            $this->selectedJobDetail = $this->jobEntry($this->selectedJobSection, (int) $this->selectedJobDetail['id']);

            if ($this->selectedJobDetail === null) {
                $this->selectedJobSection = null;
            }
        }
    }

    private function jobEntry(string $section, int $jobId): ?array
    {
        $metricKey = match ($section) {
            'ready' => 'ready_job_entries',
            'delayed' => 'delayed_job_entries',
            'in_flight' => 'in_flight_job_entries',
            'failed' => 'failed_job_entries',
            default => null,
        };

        if ($metricKey === null) {
            return null;
        }

        $entries = $this->metrics[$metricKey] ?? [];

        foreach ($entries as $entry) {
            if ((int) ($entry['id'] ?? 0) === $jobId) {
                return $entry;
            }
        }

        return null;
    }

    private function refreshOpenServiceLogs(string $serviceKey): void
    {
        if (($this->selectedServiceLogs['service_key'] ?? null) !== $serviceKey) {
            return;
        }

        try {
            $this->selectedServiceLogs = app(ApplicationOperationsMonitor::class)->serviceLogs($serviceKey);
        } catch (RuntimeException) {
            $this->selectedServiceLogs = null;
        }
    }

    private function authorizeAdmin(): void
    {
        abort_unless(Filament::auth()->user()?->isAdmin() ?? false, 403);
    }
}