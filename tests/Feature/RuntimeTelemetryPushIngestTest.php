<?php

namespace Tests\Feature;

use App\Domain\Telemetry\PushTelemetryLifecycleManager;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\ServerStatus;
use App\Models\SshKey;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class RuntimeTelemetryPushIngestTest extends TestCase
{
    use RefreshDatabase;

    public function test_push_endpoint_stores_runtime_telemetry_for_push_enabled_servers(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'push_agent_interval_seconds' => 90,
            'push_agent_timeout_seconds' => 7,
            'push_agent_max_backoff_seconds' => 1200,
            'push_agent_paused_poll_seconds' => 420,
        ]);

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7000,
            'cpu_load_1' => 0.10,
            'cpu_load_5' => 0.20,
            'cpu_load_15' => 0.30,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2000,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 12000000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now()->subMinute(),
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer push-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), $this->payload([
            'cpu_load_1' => 0.55,
            'memory_used_mb' => 3100,
            'agent_version' => '1.1.0',
            'settings_revision' => 'agent-old-revision',
            'collection_duration_ms' => 184,
            'collection_complete' => true,
            'collection_errors' => [],
            'agent_control_state' => 'active',
            'agent_previously_paused' => false,
        ]));

        $response->assertAccepted()
            ->assertJsonPath('status', 'accepted')
            ->assertJsonPath('settings.interval_seconds', 90)
            ->assertJsonPath('settings.timeout_seconds', 7)
            ->assertJsonPath('settings.max_backoff_seconds', 1200)
            ->assertJsonPath('settings.paused_poll_seconds', 420)
            ->assertJsonPath('settings_revision', sha1(json_encode([
                'interval_seconds' => 90,
                'timeout_seconds' => 7,
                'max_backoff_seconds' => 1200,
                'paused_poll_seconds' => 420,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

        $snapshot = $server->fresh()->latestStatusSnapshot;

        $this->assertNotNull($snapshot);
        $this->assertSame(0.55, $snapshot->cpu_load_1);
        $this->assertSame(3100, $snapshot->memory_used_mb);
        $this->assertSame('28.0.4', $snapshot->docker_version);
        $this->assertSame('online', $server->fresh()->last_status);

        $action = ServerAction::query()->sole();

        $this->assertSame('runtime_telemetry.push_ingest', $action->action_type);
        $this->assertSame('runtime_telemetry', $action->target_type);
        $this->assertSame('Push Agent', $action->target_name);
        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertNull($action->user_id);
        $this->assertStringContainsString('"status": "accepted"', (string) $action->output_text);
        $this->assertSame('active', $server->fresh()->push_reporting_state);
        $this->assertSame(0, $server->fresh()->push_reporting_failures);
        $this->assertNotNull($server->fresh()->push_reporting_last_reported_at);
        $this->assertSame('1.1.0', $server->fresh()->push_agent_version);
        $this->assertSame('agent-old-revision', $server->fresh()->push_agent_last_reported_settings_revision);
        $this->assertSame(184, $server->fresh()->push_agent_last_collection_duration_ms);
        $this->assertTrue($server->fresh()->push_agent_last_collection_complete);
        $this->assertSame([], $server->fresh()->push_agent_last_collection_errors_json);
        $this->assertSame('active', $server->fresh()->push_agent_last_reported_state);
        $this->assertFalse($server->fresh()->push_agent_last_reported_paused);
        $this->assertNotNull($server->fresh()->push_agent_last_sync_at);
    }

    public function test_push_ingest_pauses_after_the_second_runtime_ingest_failure(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'push_reporting_state' => 'active',
            'push_reporting_failures' => 1,
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer push-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), $this->payload())
            ->assertStatus(409)
            ->assertJsonPath('control_state', 'paused');

        $server->refresh();

        $this->assertSame('paused', $server->push_reporting_state);
        $this->assertSame(2, $server->push_reporting_failures);
        $this->assertNotNull($server->push_reporting_paused_until);
        $this->assertStringContainsString('baseline status snapshot is required', (string) $server->push_reporting_last_error);
    }

    public function test_push_ingest_blocks_when_reporting_is_paused(): void
    {
        Carbon::setTestNow('2026-04-11 16:00:00');

        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'push_reporting_state' => 'paused',
            'push_reporting_failures' => 2,
            'push_reporting_paused_until' => Carbon::parse('2026-04-11 16:10:00', 'UTC'),
            'push_reporting_last_error' => 'Push reporting is paused after repeated ingest failures.',
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer push-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), $this->payload())
            ->assertStatus(409)
            ->assertJsonPath('control_state', 'paused')
            ->assertJsonPath('retry_after_seconds', 600);
    }

    public function test_push_ingest_stops_after_the_fourth_runtime_ingest_failure(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'push_reporting_state' => 'active',
            'push_reporting_failures' => 3,
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer push-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), $this->payload())
            ->assertStatus(409)
            ->assertJsonPath('control_state', 'stopped')
            ->assertJsonPath('retry_after_seconds', 900);

        $server->refresh();

        $this->assertSame('stopped', $server->push_reporting_state);
        $this->assertSame(4, $server->push_reporting_failures);
        $this->assertStringContainsString('baseline status snapshot is required', (string) $server->push_reporting_last_error);
    }

    public function test_successful_push_ingest_resets_push_reporting_lifecycle(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'push_reporting_state' => 'paused',
            'push_reporting_failures' => 2,
            'push_reporting_paused_until' => now()->subMinute(),
            'push_reporting_last_error' => 'Push reporting is paused after repeated ingest failures.',
        ]);

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7000,
            'cpu_load_1' => 0.10,
            'cpu_load_5' => 0.20,
            'cpu_load_15' => 0.30,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2000,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 12000000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now()->subMinute(),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer push-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), $this->payload())
            ->assertAccepted()
            ->assertJsonPath('control_state', 'active');

        $server->refresh();

        $this->assertSame('active', $server->push_reporting_state);
        $this->assertSame(0, $server->push_reporting_failures);
        $this->assertNull($server->push_reporting_paused_until);
        $this->assertNull($server->push_reporting_last_error);
        $this->assertNotNull($server->push_reporting_last_reported_at);
    }

    public function test_admin_can_reset_push_reporting_lifecycle_from_the_server_view(): void
    {
        $admin = User::factory()->admin()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        Filament::auth()->login($admin);

        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'push_reporting_state' => PushTelemetryLifecycleManager::STATE_STOPPED,
            'push_reporting_failures' => 4,
            'push_reporting_last_error' => 'Push reporting was stopped after repeated failures.',
        ]);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('resetPushReportingLifecycle')
            ->callAction('resetPushReportingLifecycle');

        $server->refresh();

        $this->assertSame(PushTelemetryLifecycleManager::STATE_ACTIVE, $server->push_reporting_state);
        $this->assertSame(0, $server->push_reporting_failures);
        $this->assertNull($server->push_reporting_paused_until);
        $this->assertNull($server->push_reporting_last_failure_at);
        $this->assertNull($server->push_reporting_last_error);
    }

    public function test_view_page_surfaces_push_reporting_reason_for_push_servers(): void
    {
        $admin = User::factory()->admin()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        Filament::auth()->login($admin);

        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'push_reporting_state' => PushTelemetryLifecycleManager::STATE_PAUSED,
            'push_reporting_failures' => 2,
            'push_reporting_paused_until' => Carbon::parse('2026-04-11 16:30:00', 'UTC'),
            'push_reporting_last_error' => 'Push reporting is paused after repeated ingest failures.',
            'push_agent_version' => '1.1.0',
            'push_agent_last_reported_settings_revision' => 'test-revision',
            'push_agent_last_sync_at' => Carbon::parse('2026-04-11 16:00:00', 'UTC'),
            'push_agent_last_collection_duration_ms' => 184,
            'push_agent_last_collection_complete' => true,
            'push_agent_last_collection_errors_json' => [],
            'push_agent_last_reported_state' => 'active',
            'push_agent_last_reported_paused' => true,
            'push_agent_interval_seconds' => 90,
            'push_agent_timeout_seconds' => 7,
            'push_agent_max_backoff_seconds' => 1200,
            'push_agent_paused_poll_seconds' => 420,
        ]);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Push agent version')
            ->assertSee('1.1.0')
            ->assertSee('Push agent settings revision')
            ->assertSee('test-revision')
            ->assertSee('Push agent collection duration')
            ->assertSee('184 ms')
            ->assertSee('Push agent collection completeness')
            ->assertSee('Complete')
            ->assertSee('Push agent reported state')
            ->assertSee('active')
            ->assertSee('Push agent previously paused')
            ->assertSee('Yes')
            ->assertSee('Desired push interval')
            ->assertSee('90 seconds')
            ->assertSee('Push reporting lifecycle')
            ->assertSee('Paused')
            ->assertSee('Push reporting failures')
            ->assertSee('2')
            ->assertSee('Push reporting reason')
            ->assertSee('Push reporting is paused after repeated ingest failures.')
            ->assertSee('Push agent last report')
            ->assertSee('No push report received yet');
    }

    public function test_push_endpoint_rejects_invalid_tokens(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer wrong-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), $this->payload())
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid runtime telemetry token.');
    }

    public function test_push_endpoint_requires_push_transport_on_the_server(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'ssh',
            'runtime_telemetry_token' => 'push-token',
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer push-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), $this->payload())
            ->assertStatus(409)
            ->assertJsonPath('message', 'Push runtime telemetry is not enabled for this server.');
    }

    public function test_push_endpoint_validates_the_payload(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer push-token',
        ])->postJson(route('api.runtime-telemetry.ingest', ['server' => $server->slug]), [
            'uptime_seconds' => -1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'uptime_seconds',
                'cpu_load_1',
                'memory_total_mb',
                'disk_total_kb',
                'filesystem',
                'mount_point',
            ]);
    }

    /**
     * @param  array<string, mixed>  $serverOverrides
     */
    protected function createServerWithSshKey(array $serverOverrides = []): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-runtime-push-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Runtime push key',
            'slug' => 'runtime-push-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:runtimepush',
            'public_key' => 'ssh-ed25519 AAAAC3NzaRuntimePush runtime-push@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create(array_merge([
            'name' => 'Runtime Push Host',
            'slug' => 'runtime-push-host',
            'host' => 'runtime-push-host.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ], $serverOverrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'uptime_seconds' => 7123,
            'cpu_load_1' => 0.15,
            'cpu_load_5' => 0.22,
            'cpu_load_15' => 0.31,
            'memory_total_mb' => 15926,
            'memory_used_mb' => 2483,
            'disk_total_kb' => 51475008,
            'disk_used_kb' => 12538880,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'agent_version' => '1.1.0',
            'settings_revision' => 'local-revision',
            'collection_duration_ms' => 150,
            'collection_complete' => true,
            'collection_errors' => [],
            'agent_control_state' => 'active',
            'agent_previously_paused' => false,
        ], $overrides);
    }
}