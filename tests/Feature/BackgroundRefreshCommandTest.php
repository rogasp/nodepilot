<?php

namespace Tests\Feature;

use App\Jobs\RefreshRuntimeTelemetryJob;
use App\Jobs\RefreshServerStatusJob;
use App\Models\Server;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BackgroundRefreshCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_dispatches_background_refresh_jobs_for_active_servers_only(): void
    {
        Queue::fake();

        $activeServer = Server::create([
            'name' => 'Active Host',
            'slug' => 'active-host',
            'host' => 'active.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $inactiveServer = Server::create([
            'name' => 'Inactive Host',
            'slug' => 'inactive-host',
            'host' => 'inactive.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => false,
            'is_active' => false,
        ]);

        $this->artisan('nodepilot:dispatch-background-refresh')
            ->expectsOutputToContain('Dispatched background refresh jobs for 1 active server.')
            ->assertExitCode(0);

        Queue::assertPushed(RefreshServerStatusJob::class, function (RefreshServerStatusJob $job) use ($activeServer): bool {
            return $job->server->is($activeServer) && $job->user === null;
        });

        Queue::assertNotPushed(RefreshServerStatusJob::class, function (RefreshServerStatusJob $job) use ($inactiveServer): bool {
            return $job->server->is($inactiveServer);
        });
    }

    public function test_command_reports_servers_skipped_by_existing_unique_job_locks(): void
    {
        Queue::fake();

        $server = Server::create([
            'name' => 'Locked Host',
            'slug' => 'locked-host',
            'host' => 'locked.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $job = new RefreshServerStatusJob($server);
        cache()->lock(\Illuminate\Bus\UniqueLock::getKey($job), 600)->get();

        $this->artisan('nodepilot:dispatch-background-refresh')
            ->expectsOutputToContain('Dispatched background refresh jobs for 0 active servers.')
            ->expectsOutputToContain('Skipped 1 server because a background refresh job lock already exists.')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_scheduler_registers_the_background_refresh_command(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(function ($event): bool {
            return is_string($event->command) && str_contains($event->command, 'nodepilot:dispatch-background-refresh');
        }));
    }

    public function test_command_dispatches_runtime_telemetry_jobs_for_active_servers_only(): void
    {
        Queue::fake();

        $activeServer = Server::create([
            'name' => 'Runtime Host',
            'slug' => 'runtime-host',
            'host' => 'runtime.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'runtime_telemetry_transport' => 'ssh',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        Server::create([
            'name' => 'Inactive Runtime Host',
            'slug' => 'inactive-runtime-host',
            'host' => 'inactive-runtime.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'runtime_telemetry_transport' => 'ssh',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => false,
        ]);

        $this->artisan('nodepilot:dispatch-runtime-telemetry-refresh')
            ->expectsOutputToContain('Dispatched runtime telemetry refresh jobs for 1 active server.')
            ->assertExitCode(0);

        Queue::assertPushed(RefreshRuntimeTelemetryJob::class, function (RefreshRuntimeTelemetryJob $job) use ($activeServer): bool {
            return $job->server->is($activeServer) && $job->user === null;
        });
    }

    public function test_runtime_telemetry_command_skips_push_enabled_servers(): void
    {
        Queue::fake();

        Server::create([
            'name' => 'Push Runtime Host',
            'slug' => 'push-runtime-host',
            'host' => 'push-runtime.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-runtime-token',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $this->artisan('nodepilot:dispatch-runtime-telemetry-refresh')
            ->expectsOutputToContain('Dispatched runtime telemetry refresh jobs for 0 active servers.')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_runtime_telemetry_command_reports_servers_skipped_by_existing_unique_job_locks(): void
    {
        Queue::fake();

        $server = Server::create([
            'name' => 'Locked Runtime Host',
            'slug' => 'locked-runtime-host',
            'host' => 'locked-runtime.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $job = new RefreshRuntimeTelemetryJob($server);
        cache()->lock(\Illuminate\Bus\UniqueLock::getKey($job), 120)->get();

        $this->artisan('nodepilot:dispatch-runtime-telemetry-refresh')
            ->expectsOutputToContain('Dispatched runtime telemetry refresh jobs for 0 active servers.')
            ->expectsOutputToContain('Skipped 1 server because a runtime telemetry job lock already exists.')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_scheduler_registers_the_runtime_telemetry_refresh_command(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(function ($event): bool {
            return is_string($event->command) && str_contains($event->command, 'nodepilot:dispatch-runtime-telemetry-refresh');
        }));
    }
}