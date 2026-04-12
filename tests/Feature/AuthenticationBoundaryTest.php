<?php

namespace Tests\Feature;

use App\Filament\Pages\AuditLog;
use App\Filament\Resources\DockerProjects\Pages\ListDockerProjects;
use App\Filament\Resources\ProviderCredentials\Pages\ListProviderCredentials;
use App\Filament\Resources\Servers\Pages\AdoptHetznerServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ProvisionUpcloudServer;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\SshKeys\Pages\ListSshKeys;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AuthenticationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_public_entrypoints_are_available_without_an_authenticated_panel_session(): void
    {
        $user = User::factory()->admin()->create([
            'email' => 'boundary-user@example.com',
        ]);
        $token = Password::createToken($user);
        $resetUrl = Filament::getPanel('admin')->getResetPasswordUrl($token, $user);

        $this->get('/')
            ->assertOk();

        $this->get(Filament::getPanel('admin')->getLoginUrl())
            ->assertOk();

        $this->get(Filament::getPanel('admin')->getRequestPasswordResetUrl())
            ->assertOk();

        $this->get(route('filament.admin.auth.password-reset.reset', [
            'email' => $user->email,
            'token' => $token,
        ]))->assertForbidden();

        $this->get($resetUrl)
            ->assertOk();
    }

    public function test_guest_is_redirected_to_login_from_privileged_panel_surfaces(): void
    {
        $server = Server::create([
            'name' => 'Boundary Host',
            'slug' => 'boundary-host',
            'host' => 'boundary.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $loginUrl = Filament::getPanel('admin')->getLoginUrl();

        foreach ([
            Dashboard::getUrl(panel: 'admin'),
            AuditLog::getUrl(panel: 'admin'),
            route('filament.admin.auth.profile'),
            Filament::getPanel('admin')->getSetUpRequiredMultiFactorAuthenticationUrl(),
            ListServers::getUrl(panel: 'admin'),
            ViewServer::getUrl(['record' => $server], panel: 'admin'),
            ProvisionUpcloudServer::getUrl(panel: 'admin'),
            AdoptHetznerServer::getUrl(panel: 'admin'),
            ListSshKeys::getUrl(panel: 'admin'),
            ListProviderCredentials::getUrl(panel: 'admin'),
            ListDockerProjects::getUrl(panel: 'admin'),
            ListUsers::getUrl(panel: 'admin'),
        ] as $url) {
            $this->get($url)
                ->assertRedirect($loginUrl);
        }
    }
}
