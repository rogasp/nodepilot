<?php

namespace Tests\Feature;

use App\Domain\Ssh\ProbeMeasurementService;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProbeMeasurementCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_renders_probe_summary_and_recommendations(): void
    {
        $server = Server::create([
            'name' => 'Measured Host',
            'slug' => 'measured-host',
            'host' => 'measured.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $service = \Mockery::mock(ProbeMeasurementService::class);
        $service->shouldReceive('measure')
            ->once()
            ->withArgs(fn (Server $passedServer, int $iterations, bool $withLogs): bool => $passedServer->is($server) && $iterations === 3 && $withLogs)
            ->andReturn([
                'server' => [
                    'id' => $server->id,
                    'name' => $server->name,
                    'host' => $server->host,
                    'has_docker' => true,
                ],
                'iterations' => 3,
                'log_target' => 'fail2ban-ui',
                'probes' => [[
                    'action_type' => 'server.refresh_status',
                    'label' => 'Read-only status probe',
                    'samples' => [[
                        'iteration' => 1,
                        'status' => 'succeeded',
                        'measured_ms' => 321.0,
                        'wall_ms' => 327.0,
                        'audit_ms' => 321.0,
                        'error' => null,
                    ]],
                    'summary' => [
                        'source' => 'audit',
                        'success_count' => 1,
                        'failure_count' => 0,
                        'min_ms' => 321.0,
                        'median_ms' => 321.0,
                        'p95_ms' => 321.0,
                        'max_ms' => 321.0,
                        'avg_ms' => 321.0,
                    ],
                ]],
                'recommendations' => ['Use a slower cadence for Docker inventory than base runtime status.'],
            ]);
        $this->app->instance(ProbeMeasurementService::class, $service);

        $this->artisan('nodepilot:measure-probes', [
            'server' => (string) $server->id,
            '--iterations' => 3,
            '--with-logs' => true,
        ])
            ->expectsOutputToContain('Measured SSH probes for Measured Host')
            ->expectsOutputToContain('Read-only status probe')
            ->expectsOutputToContain('Log sample target: fail2ban-ui')
            ->expectsOutputToContain('Use a slower cadence for Docker inventory than base runtime status.')
            ->assertExitCode(0);
    }

    public function test_command_fails_for_unknown_server(): void
    {
        $this->artisan('nodepilot:measure-probes', [
            'server' => 'missing-server',
        ])
            ->expectsOutputToContain('Could not find a server for [missing-server].')
            ->assertExitCode(1);
    }
}
