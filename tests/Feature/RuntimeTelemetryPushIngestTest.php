<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\ServerAction;
use App\Models\ServerStatus;
use App\Models\SshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RuntimeTelemetryPushIngestTest extends TestCase
{
    use RefreshDatabase;

    public function test_push_endpoint_stores_runtime_telemetry_for_push_enabled_servers(): void
    {
        $server = $this->createServerWithSshKey([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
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
        ]));

        $response->assertAccepted()
            ->assertJsonPath('status', 'accepted');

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
        ], $overrides);
    }
}