<?php

namespace Tests\Feature;

use App\Domain\Ssh\InstallRuntimeTelemetryAgentCommand;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentException;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentService;
use App\Domain\Ssh\SshExecutionResult;
use App\Jobs\InstallRuntimeTelemetryAgentJob;
use App\Jobs\RefreshRuntimeTelemetryJob;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Tests\TestCase;

class InstallRuntimeTelemetryAgentJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_install_job_delegates_to_the_install_service(): void
    {
        $server = $this->createServerWithSshKey('install-job-host');
        $user = User::factory()->admin()->create();
        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser, int $intervalSeconds, bool $performPackageUpgrade): bool => $passedServer->is($server)
                && $passedUser?->is($user)
                && $intervalSeconds === 60
                && $performPackageUpgrade === true)
            ->andReturn(new SshExecutionResult(0, 'Installed.', ''));

        $job = new InstallRuntimeTelemetryAgentJob($server, $user, true);

        $job->handle($service);
    }

    public function test_install_job_is_unique_per_server(): void
    {
        $server = $this->createServerWithSshKey('install-unique-host');
        $job = new InstallRuntimeTelemetryAgentJob($server);

        $this->assertSame(sprintf('server-runtime-telemetry-install:%d', $server->id), $job->uniqueId());
        $this->assertSame(900, $job->uniqueFor);
        $this->assertSame(6, $job->tries);
        $this->assertTrue($job->deleteWhenMissingModels);
    }

    public function test_install_job_marks_awaiting_ssh_servers_as_managed_after_success(): void
    {
        $server = $this->createServerWithSshKey('install-managed-host');
        $server->forceFill(['provisioning_state' => 'awaiting_ssh'])->save();

        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andReturn(new SshExecutionResult(0, 'Installed.', ''));

        $job = new InstallRuntimeTelemetryAgentJob($server);

        $job->handle($service);

        $server->refresh();

        $this->assertSame('managed', $server->provisioning_state);
        $this->assertNotNull($server->managed_at);
    }

    public function test_install_job_can_resume_a_precreated_bootstrap_action(): void
    {
        $server = $this->createServerWithSshKey('install-resume-action-host');
        $user = User::factory()->admin()->create();

        $action = ServerAction::create([
            'server_id' => $server->id,
            'user_id' => $user->id,
            'action_type' => 'server.install_runtime_telemetry_agent',
            'target_type' => 'server',
            'target_name' => $server->name,
            'status' => ServerAction::STATUS_PENDING,
            'output_text' => 'Bootstrap queued.',
            'started_at' => now(),
        ]);

        $service = new class extends InstallRuntimeTelemetryAgentService
        {
            public ?Server $passedServer = null;

            public ?User $passedUser = null;

            public ?int $passedIntervalSeconds = null;

            public ?bool $passedPerformPackageUpgrade = null;

            public ?ServerAction $passedServerAction = null;

            public int $calls = 0;

            public function __construct() {}

            public function execute(
                Server $server,
                ?User $user = null,
                int $intervalSeconds = 60,
                bool $performPackageUpgrade = false,
                ?ServerAction $serverAction = null,
            ): SshExecutionResult {
                $this->calls++;
                $this->passedServer = $server;
                $this->passedUser = $user;
                $this->passedIntervalSeconds = $intervalSeconds;
                $this->passedPerformPackageUpgrade = $performPackageUpgrade;
                $this->passedServerAction = $serverAction;

                return new SshExecutionResult(0, 'Installed.', '');
            }
        };

        $job = new InstallRuntimeTelemetryAgentJob($server, $user, true, $action->id);

        $job->handle($service);

        $action->refresh();

        $this->assertSame(1, $service->calls);
        $this->assertTrue($service->passedServer?->is($server));
        $this->assertTrue($service->passedUser?->is($user));
        $this->assertSame(60, $service->passedIntervalSeconds);
        $this->assertTrue($service->passedPerformPackageUpgrade);
        $this->assertTrue($service->passedServerAction?->is($action));
        $this->assertSame(ServerAction::STATUS_RUNNING, $action->status);
        $this->assertStringContainsString('Bootstrap attempt 1 started.', (string) $action->output_text);
    }

    public function test_install_job_skips_inactive_servers(): void
    {
        $server = $this->createServerWithSshKey('install-inactive-host');
        $server->forceFill(['is_active' => false])->save();

        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldNotReceive('execute');

        $job = new InstallRuntimeTelemetryAgentJob($server);

        $job->handle($service);
    }

    public function test_install_and_runtime_refresh_jobs_share_a_server_scoped_overlap_lock(): void
    {
        $server = $this->createServerWithSshKey('install-shared-lock-host');
        $installJob = new InstallRuntimeTelemetryAgentJob($server);
        $runtimeJob = new RefreshRuntimeTelemetryJob($server);

        $installMiddleware = $installJob->middleware();
        $runtimeMiddleware = $runtimeJob->middleware();

        $this->assertCount(1, $installMiddleware);
        $this->assertCount(1, $runtimeMiddleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $installMiddleware[0]);
        $this->assertInstanceOf(WithoutOverlapping::class, $runtimeMiddleware[0]);
        $this->assertTrue($installMiddleware[0]->shareKey);
        $this->assertTrue($runtimeMiddleware[0]->shareKey);
        $this->assertSame(
            $installMiddleware[0]->getLockKey($installJob),
            $runtimeMiddleware[0]->getLockKey($runtimeJob),
        );
    }

    public function test_install_job_releases_transient_ssh_failures_with_bounded_backoff(): void
    {
        $server = $this->createServerWithSshKey('install-transient-host');
        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andThrow(new InstallRuntimeTelemetryAgentException('Connection reset by peer while waiting for SSH'));

        $job = (new InstallRuntimeTelemetryAgentJob($server))->withFakeQueueInteractions();

        $job->handle($service);

        $job->assertReleased(30);
        $job->assertNotFailed();
    }

    public function test_install_job_uses_the_second_backoff_delay_on_the_second_attempt(): void
    {
        $server = $this->createServerWithSshKey('install-second-attempt-host');
        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andThrow(new InstallRuntimeTelemetryAgentException('Connection timed out during banner exchange'));

        $queueJob = new FakeJob;
        $queueJob->attempts = 2;

        $job = (new InstallRuntimeTelemetryAgentJob($server))->setJob($queueJob);

        $job->handle($service);

        $job->assertReleased(120);
        $job->assertNotFailed();
    }

    public function test_install_job_uses_bootstrap_retry_schedule_while_awaiting_ssh(): void
    {
        $server = $this->createServerWithSshKey('install-bootstrap-retry-host');
        $server->forceFill(['provisioning_state' => 'awaiting_ssh'])->save();

        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andThrow(new InstallRuntimeTelemetryAgentException('ssh: connect to host 203.0.113.10 port 22: Connection timed out'));

        $queueJob = new FakeJob;
        $queueJob->attempts = 2;

        $job = (new InstallRuntimeTelemetryAgentJob($server))->setJob($queueJob);

        $job->handle($service);

        $job->assertReleased(60);
        $job->assertNotFailed();
        $this->assertSame('awaiting_ssh', $server->fresh()->provisioning_state);
    }

    public function test_install_job_treats_connection_refused_as_a_bootstrap_retry_while_awaiting_ssh(): void
    {
        $server = $this->createServerWithSshKey('install-bootstrap-connection-refused-host');
        $server->forceFill(['provisioning_state' => 'awaiting_ssh'])->save();

        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andThrow(new InstallRuntimeTelemetryAgentException('ssh: connect to host 62.238.14.125 port 22: Connection refused'));

        $queueJob = new FakeJob;
        $queueJob->attempts = 2;

        $job = (new InstallRuntimeTelemetryAgentJob($server))->setJob($queueJob);

        $job->handle($service);

        $job->assertReleased(60);
        $job->assertNotFailed();
        $this->assertSame('awaiting_ssh', $server->fresh()->provisioning_state);
    }

    public function test_install_job_marks_server_bootstrap_pending_after_exhausting_awaiting_ssh_budget(): void
    {
        $server = $this->createServerWithSshKey('install-bootstrap-exhausted-host');
        $server->forceFill(['provisioning_state' => 'awaiting_ssh'])->save();

        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andThrow(new InstallRuntimeTelemetryAgentException('ssh: connect to host 203.0.113.10 port 22: Connection timed out'));

        $queueJob = new FakeJob;
        $queueJob->attempts = 6;

        $job = (new InstallRuntimeTelemetryAgentJob($server))->setJob($queueJob);

        $job->handle($service);

        $server->refresh();

        $job->assertNotReleased();
        $job->assertNotFailed();
        $this->assertSame('bootstrap_pending', $server->provisioning_state);
        $this->assertSame('connection_failed', $server->last_status);
    }

    public function test_install_job_fails_after_exhausting_transient_retry_budget(): void
    {
        $server = $this->createServerWithSshKey('install-exhausted-host');
        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andThrow(new InstallRuntimeTelemetryAgentException('client_loop: send disconnect: Broken pipe'));

        $queueJob = new FakeJob;
        $queueJob->attempts = 4;

        $job = (new InstallRuntimeTelemetryAgentJob($server))->setJob($queueJob);

        $job->handle($service);

        $job->assertNotReleased();
        $job->assertFailedWith(new InstallRuntimeTelemetryAgentException('client_loop: send disconnect: Broken pipe'));
    }

    public function test_install_job_fails_non_transient_errors_without_retry(): void
    {
        $server = $this->createServerWithSshKey('install-permanent-host');
        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->andThrow(new InstallRuntimeTelemetryAgentException('The runtime telemetry public URL is not configured.'));

        $job = (new InstallRuntimeTelemetryAgentJob($server))->withFakeQueueInteractions();

        $job->handle($service);

        $job->assertNotReleased();
        $job->assertFailedWith(new InstallRuntimeTelemetryAgentException('The runtime telemetry public URL is not configured.'));
    }

    public function test_install_command_uses_a_longer_timeout_when_package_upgrade_is_enabled(): void
    {
        $server = $this->createServerWithSshKey('install-timeout-upgrade-host');

        $command = new InstallRuntimeTelemetryAgentCommand(
            server: $server,
            nodepilotBaseUrl: 'https://nodepilot.example.com',
            ingestToken: 'test-token',
            intervalSeconds: 60,
            performPackageUpgrade: true,
            agentScript: '#!/usr/bin/env python3',
            serviceUnit: '[Unit]',
            installScript: '#!/bin/sh',
        );

        $this->assertSame(900, $command->timeoutSeconds());
    }

    public function test_install_command_uses_the_default_timeout_without_package_upgrade(): void
    {
        $server = $this->createServerWithSshKey('install-timeout-default-host');

        $command = new InstallRuntimeTelemetryAgentCommand(
            server: $server,
            nodepilotBaseUrl: 'https://nodepilot.example.com',
            ingestToken: 'test-token',
            intervalSeconds: 60,
            performPackageUpgrade: false,
            agentScript: '#!/usr/bin/env python3',
            serviceUnit: '[Unit]',
            installScript: '#!/bin/sh',
        );

        $this->assertSame(180, $command->timeoutSeconds());
    }

    public function test_install_command_uses_the_generic_package_upgrade_flag(): void
    {
        $server = $this->createServerWithSshKey('install-package-upgrade-flag-host');

        $command = new InstallRuntimeTelemetryAgentCommand(
            server: $server,
            nodepilotBaseUrl: 'https://nodepilot.example.com',
            ingestToken: 'test-token',
            intervalSeconds: 60,
            performPackageUpgrade: true,
            agentScript: '#!/usr/bin/env python3',
            serviceUnit: '[Unit]',
            installScript: '#!/bin/sh',
        );

        $this->assertStringContainsString('--package-upgrade', $command->command()[2]);
        $this->assertStringNotContainsString('--apt-upgrade', $command->command()[2]);
    }

    public function test_install_command_omits_the_package_upgrade_flag_when_disabled(): void
    {
        $server = $this->createServerWithSshKey('install-package-upgrade-disabled-host');

        $command = new InstallRuntimeTelemetryAgentCommand(
            server: $server,
            nodepilotBaseUrl: 'https://nodepilot.example.com',
            ingestToken: 'test-token',
            intervalSeconds: 60,
            performPackageUpgrade: false,
            agentScript: '#!/usr/bin/env python3',
            serviceUnit: '[Unit]',
            installScript: '#!/bin/sh',
        );

        $this->assertStringNotContainsString('--package-upgrade', $command->command()[2]);
        $this->assertStringNotContainsString('--apt-upgrade', $command->command()[2]);
    }

    protected function createServerWithSshKey(string $slug): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-install-job-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Install job key '.$slug,
            'slug' => $slug.'-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.$slug,
            'public_key' => 'ssh-ed25519 AAAAC3NzaInstallJob install-job@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => 'Install Job Host '.$slug,
            'slug' => $slug,
            'host' => $slug.'.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'install-job-token',
            'environment' => 'lab',
            'has_docker' => false,
            'is_active' => true,
        ]);
    }
}
