<?php

namespace Tests\Feature;

use App\Domain\Operations\ApplicationOperationsMonitor;
use App\Filament\Widgets\ApplicationOperationsWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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
            ->assertSee('Refresh Controls')
            ->assertSee('Background Refresh')
            ->assertSee('Healthy')
            ->assertSee('Queue Worker')
            ->assertSee('Scheduler')
            ->assertSee('Logs')
            ->assertSee('Ready Queue Jobs')
            ->assertSee('Delayed Queue Jobs')
            ->assertSee('Failed Jobs')
            ->assertSee('Historical Failures')
            ->assertSee('12')
            ->assertSee('Delayed: 3')
            ->assertSee('In-flight: 2')
            ->assertSee('Queue Target')
            ->assertSee('203.0.113.10')
            ->assertSee('Failed Target')
            ->assertSee('Manual')
            ->assertSee('Manual mode. Refresh only when requested.')
            ->assertSee('Auto Disabled')
            ->assertSee('Refresh Now')
            ->assertSee('Restart');
    }

    public function test_admin_can_open_job_details_modal_for_failed_jobs(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->once()
            ->andReturn($this->snapshot());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->call('openJobDetail', 'failed', 201)
            ->assertSet('selectedJobSection', 'failed')
            ->assertSee('Close job details')
            ->assertSee('Refresh Snapshot')
            ->assertSee('Retry Failed Job')
            ->assertSee('App\\Domain\\Ssh\\ServerStatusCollectionException: Connection reset by 203.0.113.20 port 22');
    }

    public function test_admin_can_open_service_logs_modal(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->once()
            ->andReturn($this->snapshot());
        $monitor->shouldReceive('serviceLogs')
            ->once()
            ->with('queue')
            ->andReturn($this->serviceLogs('queue'));

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->call('openServiceLogs', 'queue')
            ->assertSee('Service Logs')
            ->assertSee('worker started')
            ->assertSee('Refresh Logs')
            ->assertSee('Close service logs');
    }

    public function test_admin_can_retry_failed_job_from_the_modal(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        Artisan::shouldReceive('call')
            ->once()
            ->with('queue:retry', ['id' => ['3166df34-69be-4f7b-bfe2-7c3de734a112']])
            ->andReturn(0);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->twice()
            ->andReturn($this->snapshot(), $this->snapshot());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->call('openJobDetail', 'failed', 201)
            ->call('retryFailedJob', '3166df34-69be-4f7b-bfe2-7c3de734a112')
            ->assertSet('selectedJobDetail', null)
            ->assertSet('selectedJobSection', null);
    }

    public function test_admin_can_clear_failed_jobs_from_the_widget(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        Artisan::shouldReceive('call')
            ->once()
            ->with('queue:flush')
            ->andReturn(0);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->twice()
            ->andReturn($this->snapshot(), $this->snapshotWithoutFailures());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->call('clearFailedJobs')
            ->assertSee('No failed jobs are currently recorded.');
    }

    public function test_admin_can_clear_failed_jobs_from_the_modal_and_close_it(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        Artisan::shouldReceive('call')
            ->once()
            ->with('queue:flush')
            ->andReturn(0);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->twice()
            ->andReturn($this->snapshot(), $this->snapshotWithoutFailures());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->call('openJobDetail', 'failed', 201)
            ->call('clearFailedJobs')
            ->assertSet('selectedJobDetail', null)
            ->assertSet('selectedJobSection', null);
    }

    public function test_admin_can_refresh_service_logs_from_the_modal(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->once()
            ->andReturn($this->snapshot());
        $monitor->shouldReceive('serviceLogs')
            ->twice()
            ->with('scheduler')
            ->andReturn($this->serviceLogs('scheduler'), $this->serviceLogs('scheduler', ['2026-04-08T15:00:00Z tick 1', '2026-04-08T15:00:01Z tick 2']));

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->call('openServiceLogs', 'scheduler')
            ->call('refreshServiceLogs')
            ->assertSee('tick 2');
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
            ->assertSee('Auto Paused')
            ->assertSee('Start Auto')
            ->call('toggleAutoRefresh')
            ->assertSet('refreshInterval', '5')
            ->assertSet('autoRefreshRunning', true)
            ->assertSee('Auto Running')
            ->assertSee('Pause Auto')
            ->assertSeeHtml('wire:poll.5s="refreshMonitor"')
            ->set('refreshInterval', 'manual')
            ->assertSet('autoRefreshRunning', false)
            ->assertSee('Auto Disabled');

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
            ->assertSee('Pause Auto')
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

    public function test_widget_highlights_degraded_background_refresh_and_active_failures(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $monitor = Mockery::mock(ApplicationOperationsMonitor::class);
        $monitor->shouldReceive('snapshot')
            ->once()
            ->andReturn($this->degradedSnapshot());

        $this->app->instance(ApplicationOperationsMonitor::class, $monitor);

        Livewire::test(ApplicationOperationsWidget::class)
            ->assertSee('Degraded')
            ->assertSee('Background refresh is still running, but collection is degraded.')
            ->assertSee('Growing Failures')
            ->assertSee('Recent failed jobs are still being recorded.');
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
                    'manual_logs_command' => 'docker compose logs --timestamps --tail 200 queue',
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
                    'manual_logs_command' => 'docker compose logs --timestamps --tail 200 scheduler',
                ],
            ],
            'metrics' => [
                'queued_jobs' => 12,
                'ready_jobs' => 12,
                'delayed_jobs' => 3,
                'in_flight_jobs' => 2,
                'ready_job_entries' => [
                    [
                        'id' => 101,
                        'status' => 'ready',
                        'queue' => 'default',
                        'attempts' => 1,
                        'job_class' => 'App\\Jobs\\RefreshServerStatusJob',
                        'job_label' => 'Refresh Server Status',
                        'server' => ['id' => 2, 'name' => 'Queue Target', 'host' => '203.0.113.10'],
                        'created_at' => '2026-04-07 13:55:00',
                        'available_at' => '2026-04-07 13:55:00',
                        'reserved_at' => null,
                    ],
                ],
                'delayed_job_entries' => [
                    [
                        'id' => 102,
                        'status' => 'delayed',
                        'queue' => 'default',
                        'attempts' => 1,
                        'job_class' => 'App\\Jobs\\RefreshRuntimeTelemetryJob',
                        'job_label' => 'Refresh Runtime Telemetry',
                        'server' => ['id' => 3, 'name' => 'Delayed Target', 'host' => '203.0.113.11'],
                        'created_at' => '2026-04-07 13:58:00',
                        'available_at' => '2026-04-07 14:10:00',
                        'reserved_at' => null,
                    ],
                ],
                'in_flight_job_entries' => [],
                'failed_jobs' => 1,
                'failed_job_entries' => [
                    [
                        'id' => 201,
                        'uuid' => '3166df34-69be-4f7b-bfe2-7c3de734a112',
                        'queue' => 'default',
                        'job_class' => 'App\\Jobs\\RefreshServerStatusJob',
                        'job_label' => 'Refresh Server Status',
                        'server' => ['id' => 4, 'name' => 'Failed Target', 'host' => '203.0.113.20'],
                        'failed_at' => '2026-04-07 13:40:00',
                        'summary' => 'App\\Domain\\Ssh\\ServerStatusCollectionException: Connection reset by 203.0.113.20 port 22',
                        'exception' => "Illuminate\\Queue\\MaxAttemptsExceededException: App\\Jobs\\RefreshServerStatusJob has been attempted too many times.\nApp\\Domain\\Ssh\\ServerStatusCollectionException: Connection reset by 203.0.113.20 port 22",
                        'payload' => "{\n    \"displayName\": \"App\\\\Jobs\\\\RefreshServerStatusJob\"\n}",
                    ],
                ],
                'failed_jobs_signal' => [
                    'label' => 'Historical Failures',
                    'color' => 'warning',
                    'message' => 'Failed jobs remain on record, but the latest failure is not recent. Cleanup or review may still be needed.',
                ],
                'unique_locks' => 0,
                'oldest_queued_at' => '2026-04-07 13:55:00',
                'next_delayed_at' => '2026-04-07 14:10:00',
                'queue_last_job_type' => 'App\\Jobs\\RefreshServerStatusJob',
                'latest_failed_at' => '2026-04-07 13:40:00',
                'latest_failed_summary' => 'App\\Jobs\\RefreshServerStatusJob failed with a transient SSH error.',
            ],
            'alerts' => [
                ['message' => 'There are 12 ready queue jobs waiting to be processed.', 'color' => 'warning'],
                ['message' => 'There are 3 delayed jobs scheduled for future execution.', 'color' => 'warning'],
            ],
            'background_refresh_signal' => [
                'label' => 'Healthy',
                'color' => 'success',
                'message' => 'Queue heartbeats and recent failure signals currently look healthy.',
            ],
            'compose_control_available' => $composeControlAvailable,
            'compose_error' => $composeControlAvailable ? null : 'Docker Compose control unavailable from the app runtime.',
            'updated_at' => '2026-04-07 14:00:12',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function degradedSnapshot(): array
    {
        $snapshot = $this->snapshot();
        $snapshot['services'][0]['health'] = ['label' => 'Degraded', 'color' => 'danger'];
        $snapshot['services'][0]['heartbeat_freshness'] = 'No queue heartbeat for 240s while jobs are queued';
        $snapshot['metrics']['ready_jobs'] = 4;
        $snapshot['metrics']['delayed_jobs'] = 0;
        $snapshot['metrics']['in_flight_jobs'] = 0;
        $snapshot['metrics']['failed_jobs'] = 4;
        $snapshot['metrics']['failed_jobs_signal'] = [
            'label' => 'Growing Failures',
            'color' => 'danger',
            'message' => 'Recent failed jobs are still being recorded. Restarting workers may help if heartbeats are stale, otherwise inspect the latest failure summary.',
        ];
        $snapshot['background_refresh_signal'] = [
            'label' => 'Degraded',
            'color' => 'warning',
            'message' => 'Background refresh is still running, but collection is degraded. A restart may help, but repeated failures need investigation.',
        ];

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotWithoutFailures(): array
    {
        $snapshot = $this->snapshot();
        $snapshot['metrics']['failed_jobs'] = 0;
        $snapshot['metrics']['failed_job_entries'] = [];
        $snapshot['metrics']['failed_jobs_signal'] = [
            'label' => 'Clean',
            'color' => 'success',
            'message' => 'No failed jobs are currently recorded.',
        ];
        $snapshot['metrics']['latest_failed_at'] = null;
        $snapshot['metrics']['latest_failed_summary'] = null;

        return $snapshot;
    }

    /**
     * @param  array<int, string>  $lines
     * @return array<string, mixed>
     */
    private function serviceLogs(string $serviceKey, array $lines = ['2026-04-08T15:00:00Z worker started', '2026-04-08T15:00:01Z processing next tick']): array
    {
        return [
            'service_key' => $serviceKey,
            'label' => $serviceKey === 'queue' ? 'Queue Worker' : 'Scheduler',
            'compose_service' => $serviceKey,
            'lines' => $lines,
            'fetched_at' => '2026-04-08 15:05:00',
            'manual_logs_command' => sprintf('docker compose logs --timestamps --tail 200 %s', $serviceKey),
        ];
    }
}
