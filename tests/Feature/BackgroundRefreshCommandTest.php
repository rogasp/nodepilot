<?php

namespace Tests\Feature;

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
}