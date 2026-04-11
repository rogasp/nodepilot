<?php

namespace Tests\Feature;

use App\Filament\Pages\AuditLog;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class AuditLogPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function signInToPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::auth()->login($user);
    }

    public function test_admin_can_access_the_global_audit_log_page_component(): void
    {
        $admin = User::factory()->admin()->create();

        $this->signInToPanel($admin);

        $this->assertTrue(AuditLog::canAccess());

        Livewire::test(AuditLog::class)
            ->assertSee('Global Action History');
    }

    public function test_audit_log_page_can_filter_across_servers_and_open_action_details(): void
    {
        Carbon::setTestNow('2026-04-07 12:00:00');

        $admin = User::factory()->admin()->create(['name' => 'Ops Admin']);
        $serverA = Server::create([
            'name' => 'Alpha Host',
            'slug' => 'alpha-host',
            'host' => 'alpha.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);
        $serverB = Server::create([
            'name' => 'Beta Host',
            'slug' => 'beta-host',
            'host' => 'beta.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $first = ServerAction::create([
            'server_id' => $serverA->id,
            'user_id' => $admin->id,
            'action_type' => 'docker.container.restart',
            'target_type' => 'container',
            'target_name' => 'alpha-web',
            'status' => ServerAction::STATUS_SUCCEEDED,
            'output_text' => '{"status":"ok"}',
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinutes(2)->addSecond(),
            'duration_ms' => 1000,
        ]);

        ServerAction::create([
            'server_id' => $serverB->id,
            'user_id' => null,
            'action_type' => 'server.refresh_status',
            'target_type' => 'server',
            'target_name' => 'beta-host',
            'status' => ServerAction::STATUS_FAILED,
            'error_text' => 'SSH timed out.',
            'started_at' => now()->subMinute(),
            'finished_at' => now()->subMinute()->addSecond(),
            'duration_ms' => 1000,
        ]);

        $this->signInToPanel($admin);

        Livewire::test(AuditLog::class)
            ->assertSee('Alpha Host')
            ->assertSee('Beta Host')
            ->set('serverFilter', (string) $serverA->id)
            ->assertSee('alpha-web')
            ->assertDontSee('beta-host')
            ->set('serverFilter', '')
            ->set('statusFilter', ServerAction::STATUS_FAILED)
            ->assertSee('beta-host')
            ->assertDontSee('alpha-web')
            ->call('openActionDetails', (string) $first->id)
            ->assertSet('isActionDetailsModalOpen', true)
            ->assertSee('Alpha Host')
            ->assertSee('alpha-web')
            ->assertSee('Open server');
    }

    public function test_audit_log_page_links_back_to_server_view(): void
    {
        Carbon::setTestNow('2026-04-07 12:00:00');

        $admin = User::factory()->admin()->create();
        $server = Server::create([
            'name' => 'Gamma Host',
            'slug' => 'gamma-host',
            'host' => 'gamma.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $action = ServerAction::create([
            'server_id' => $server->id,
            'user_id' => $admin->id,
            'action_type' => 'server.refresh_status',
            'target_type' => 'server',
            'target_name' => $server->name,
            'status' => ServerAction::STATUS_SUCCEEDED,
            'started_at' => now()->subMinute(),
            'finished_at' => now()->subMinute()->addSecond(),
            'duration_ms' => 1000,
        ]);

        $this->signInToPanel($admin);

        $component = Livewire::test(AuditLog::class)
            ->call('openActionDetails', (string) $action->id)
            ->assertSet('selectedAction.server_name', 'Gamma Host');

        $this->assertSame(ServerResource::getUrl('view', ['record' => $server]), $component->get('selectedAction')['server_url']);
    }

    public function test_audit_log_page_reuses_dashboard_style_refresh_controls(): void
    {
        $admin = User::factory()->admin()->create();

        $this->signInToPanel($admin);

        Livewire::test(AuditLog::class)
            ->assertSet('refreshInterval', 'manual')
            ->assertSet('autoRefreshRunning', false)
            ->call('toggleAutoRefresh')
            ->assertSet('autoRefreshRunning', false)
            ->set('refreshInterval', '5')
            ->assertSee('Refresh Controls')
            ->assertSee('Auto Paused')
            ->assertSee('Start Auto')
            ->call('toggleAutoRefresh')
            ->assertSet('autoRefreshRunning', true)
            ->assertSee('Auto Running')
            ->assertSee('Pause Auto')
            ->call('refreshAuditLog')
            ->assertSet('updatedAt', now()->format('Y-m-d H:i:s'))
            ->set('refreshInterval', 'manual')
            ->assertSet('autoRefreshRunning', false)
            ->assertSee('Manual mode. Refresh only when requested.');
    }
}
