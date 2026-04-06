<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthorizationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_table_contains_a_role_column(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'role'));
    }

    public function test_viewer_role_can_read_servers_but_cannot_manage_them(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'Lab Host',
            'slug' => 'lab-host',
            'host' => 'lab.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $this->assertTrue($viewer->can('viewAny', Server::class));
        $this->assertTrue($viewer->can('view', $server));
        $this->assertFalse($viewer->can('create', Server::class));
        $this->assertFalse($viewer->can('update', $server));
        $this->assertFalse($viewer->can('delete', $server));
        $this->assertFalse($viewer->can('manageActions', $server));
    }

    public function test_admin_role_can_manage_servers_and_actions(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::create([
            'name' => 'Prod Host',
            'slug' => 'prod-host',
            'host' => 'prod.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $this->assertTrue($admin->can('viewAny', Server::class));
        $this->assertTrue($admin->can('view', $server));
        $this->assertTrue($admin->can('create', Server::class));
        $this->assertTrue($admin->can('update', $server));
        $this->assertTrue($admin->can('delete', $server));
        $this->assertTrue($admin->can('manageActions', $server));
    }
}
