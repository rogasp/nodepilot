<?php

namespace Tests\Feature;

use App\Domain\Operations\ApplicationOperationsMonitor;
use App\Filament\Widgets\ApplicationOperationsWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class ApplicationOperationsWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function signIn(User $user): void
    {
        $this->actingAs($user);
        Filament::auth()->login($user);
    }

    public function test_admin_can_view_the_application_operations_widget(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->once()
            ->andReturn($this->snapshot());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->assertSee('Application Operations')
            ->assertSee('Queue Worker')
            ->assertSee('Scheduler')
            ->assertSee('Queued Jobs')
            ->assertSee('Failed Jobs')
            ->assertSee('12')
            ->assertSee('Manual')
            ->assertSee('Play')
            ->assertSee('Restart');
    }

    public function test_admin_can_configure_manual_and_auto_refresh_for_the_widget(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->once()
            ->andReturn($this->snapshot());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        $component = Livewire::test(ApplicationOperationsWidget::class)
            ->assertSet('refreshInterval', 'manual')
            ->assertSet('autoRefreshRunning', false)
            ->set('refreshInterval', '5')
            ->call('toggleAutoRefresh')
            ->assertSet('refreshInterval', '5')
            ->assertSet('autoRefreshRunning', true)
            ->assertSee('Pause')
            ->assertSeeHtml('wire:poll.5s="refreshMonitor"')
            ->set('refreshInterval', 'manual')
            ->assertSet('autoRefreshRunning', false)
            ->assertSee('Play');

        $this->assertNull($component->instance()->activePollingInterval());
    }

    public function test_widget_refresh_preferences_are_restored_from_session_on_return_visit(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')->times(2)->andReturn($this->snapshot());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->set('refreshInterval', '20')
            ->call('toggleAutoRefresh')
            ->assertSet('refreshInterval', '20')
            ->assertSet('autoRefreshRunning', true);

        Livewire::test(ApplicationOperationsWidget::class)
            ->assertSet('refreshInterval', '20')
            ->assertSet('autoRefreshRunning', true)
            ->assertSee('Pause')
            ->assertSeeHtml('wire:poll.20s="refreshMonitor"');
    }

    public function test_admin_can_start_restart_and_stop_managed_services_from_the_widget(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')->times(4)->andReturn($this->snapshot());
        $monitor->shouldReceive('start')->once()->with('queue');
        $monitor->shouldReceive('stop')->once()->with('queue');
        $monitor->shouldReceive('restart')->once()->with('scheduler');

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->call('startService', 'queue')
            ->call('stopService', 'queue')
            ->call('restartService', 'scheduler');
    }

    public function test_viewer_cannot_view_the_application_operations_widget(): void
    {
        $viewer = User::factory()->viewer()->create();
        $this->signIn($viewer);

        $this->assertFalse(ApplicationOperationsWidget::canView());
    }

    public function test_controls_still_render_when_compose_control_is_reported_unavailable(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->once()
            ->andReturn($this->snapshot(composeControlAvailable: false));

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->assertSee('Start')
            ->assertSee('Stop')
            ->assertSee('Restart')
            ->assertSee('Manual Start')
            ->assertSee('Manual Restart')
            ->assertSee('Manual Stop');
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(bool $composeControlAvailable = true): array
    {
        return [
            'services' => [
                [
                    'key' => 'queue',
                    'label' => 'Queue Worker',
                    'heartbeat_at' => '2026-04-07 14:00:00',
                    'heartbeat_freshness' => 'Heartbeat 12s ago',
                    'compose_status' => 'Up 2 minutes',
                    'health' => ['label' => 'Healthy', 'color' => 'success'],
                    'manual_start_command' => 'docker compose up -d queue',
                    'manual_restart_command' => 'docker compose restart queue',
                    'manual_stop_command' => 'docker compose stop queue',
                ],
                [
                    'key' => 'scheduler',
                    'label' => 'Scheduler',
                    'heartbeat_at' => '2026-04-07 14:00:05',
                    'heartbeat_freshness' => 'Heartbeat 7s ago',
                    'compose_status' => 'Up 15 hours',
                    'health' => ['label' => 'Healthy', 'color' => 'success'],
                    'manual_start_command' => 'docker compose up -d scheduler',
                    'manual_restart_command' => 'docker compose restart scheduler',
                    'manual_stop_command' => 'docker compose stop scheduler',
                ],
            ],
            'metrics' => [
                'queued_jobs' => 12,
                'failed_jobs' => 1,
                'unique_locks' => 0,
                'oldest_queued_at' => '2026-04-07 13:55:00',
                'queue_last_job_type' => 'App\\Jobs\\RefreshServerStatusJob',
                'latest_failed_at' => '2026-04-07 13:40:00',
                'latest_failed_summary' => 'App\\Jobs\\RefreshServerStatusJob failed with a transient SSH error.',
            ],
            'alerts' => [
                ['message' => 'There are 12 queued jobs waiting to be processed.', 'color' => 'warning'],
            ],
            'compose_control_available' => $composeControlAvailable,
            'compose_error' => $composeControlAvailable ? null : 'Docker Compose control unavailable from the app runtime.',
            'updated_at' => '2026-04-07 14:00:12',
        ];
    }
}