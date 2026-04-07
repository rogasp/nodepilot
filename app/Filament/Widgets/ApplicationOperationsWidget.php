<?php

namespace App\Filament\Widgets;

use App\Domain\Operations\ApplicationOperationsMonitor;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use RuntimeException;

class ApplicationOperationsWidget extends Widget
{
    protected string $view = 'filament.widgets.application-operations-widget';

    protected int | string | array $columnSpan = 'full';

    protected static ?string $pollingInterval = '10s';

    public array $services = [];

    public array $metrics = [];

    public array $alerts = [];

    public bool $composeControlAvailable = false;

    public ?string $composeError = null;

    public ?string $updatedAt = null;

    public function mount(): void
    {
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

    private function reloadSnapshot(): void
    {
        $snapshot = app(ApplicationOperationsMonitor::class)->snapshot();

        $this->services = $snapshot['services'];
        $this->metrics = $snapshot['metrics'];
        $this->alerts = $snapshot['alerts'];
        $this->composeControlAvailable = $snapshot['compose_control_available'];
        $this->composeError = $snapshot['compose_error'];
        $this->updatedAt = $snapshot['updated_at'];
    }

    private function authorizeAdmin(): void
    {
        abort_unless(Filament::auth()->user()?->isAdmin() ?? false, 403);
    }
}