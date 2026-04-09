<?php

namespace Tests\Feature;

use App\Domain\Actions\AuditLogService;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditLogFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_server_actions_table_contains_the_expected_audit_columns(): void
    {
        $this->assertTrue(Schema::hasTable('server_actions'));

        $this->assertTrue(Schema::hasColumns('server_actions', [
            'server_id',
            'user_id',
            'action_type',
            'target_type',
            'target_name',
            'parameters_json',
            'status',
            'output_text',
            'error_text',
            'started_at',
            'finished_at',
            'duration_ms',
        ]));
    }

    public function test_audit_log_service_creates_a_running_action_entry(): void
    {
        $auditLog = app(AuditLogService::class);
        $user = User::factory()->admin()->create();
        $server = Server::create([
            'name' => 'Docker Host',
            'slug' => 'docker-host',
            'host' => 'docker.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $action = $auditLog->start(
            user: $user,
            server: $server,
            actionType: 'server.refresh_status',
            targetType: 'server',
            targetName: 'docker-host',
            parameters: ['force' => true],
        );

        $this->assertSame(ServerAction::STATUS_RUNNING, $action->status);
        $this->assertSame(['force' => true], $action->parameters_json);
        $this->assertNotNull($action->started_at);
        $this->assertNull($action->finished_at);
        $this->assertTrue($server->actions()->whereKey($action->id)->exists());
        $this->assertTrue($user->serverActions()->whereKey($action->id)->exists());
    }

    public function test_audit_log_service_marks_actions_as_succeeded_and_failed(): void
    {
        $auditLog = app(AuditLogService::class);
        $server = Server::create([
            'name' => 'Compose Host',
            'slug' => 'compose-host',
            'host' => 'compose.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $successful = $auditLog->start(
            user: null,
            server: $server,
            actionType: 'docker.compose.pull',
            targetType: 'compose_project',
            targetName: 'mail-stack',
        );

        $failed = $auditLog->start(
            user: null,
            server: $server,
            actionType: 'docker.container.restart',
            targetType: 'container',
            targetName: 'nginx',
        );

        $successful = $auditLog->markSucceeded($successful, 'Pulled latest images.');
        $failed = $auditLog->markFailed($failed, 'Container restart timed out.', 'Restart command issued.');

        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $successful->status);
        $this->assertSame('Pulled latest images.', $successful->output_text);
        $this->assertNotNull($successful->finished_at);
        $this->assertNotNull($successful->duration_ms);
        $this->assertGreaterThanOrEqual(1, $successful->duration_ms);

        $this->assertSame(ServerAction::STATUS_FAILED, $failed->status);
        $this->assertSame('Container restart timed out.', $failed->error_text);
        $this->assertSame('Restart command issued.', $failed->output_text);
        $this->assertNotNull($failed->finished_at);
        $this->assertNotNull($failed->duration_ms);
        $this->assertGreaterThanOrEqual(1, $failed->duration_ms);
    }

    public function test_audit_log_service_can_append_output_and_mark_actions_pending(): void
    {
        $auditLog = app(AuditLogService::class);
        $server = Server::create([
            'name' => 'Pending Host',
            'slug' => 'pending-host',
            'host' => 'pending.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $action = $auditLog->start(
            user: null,
            server: $server,
            actionType: 'server.install_runtime_telemetry_agent',
            targetType: 'server',
            targetName: 'pending-host',
        );

        $auditLog->appendOutput($action, "Booting installer...\n");
        $auditLog->appendError($action, "Connection timed out\n");
        $pending = $auditLog->markPending($action, 'SSH retry scheduled.');

        $this->assertSame(ServerAction::STATUS_PENDING, $pending->status);
        $this->assertSame("Booting installer...\n", $pending->output_text);
        $this->assertSame('SSH retry scheduled.', $pending->error_text);
        $this->assertNull($pending->finished_at);
        $this->assertNull($pending->duration_ms);
    }
}
