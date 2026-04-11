<?php

namespace Tests\Feature;

use App\Filament\Resources\DockerProjects\Pages\CreateDockerProject;
use App\Filament\Resources\DockerProjects\Pages\EditDockerProject;
use App\Filament\Resources\DockerProjects\Pages\ListDockerProjects;
use App\Filament\Resources\DockerProjects\Pages\ViewDockerProject;
use App\Models\DockerProject;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DockerProjectResourceTest extends TestCase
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

    public function test_viewer_can_access_list_and_view_pages_but_not_create_or_edit_pages(): void
    {
        $viewer = User::factory()->viewer()->create();
        $project = $this->createDockerProject();

        $this->signInToPanel($viewer);

        Livewire::test(ListDockerProjects::class)
            ->assertStatus(200);

        Livewire::test(ViewDockerProject::class, ['record' => $project->getKey()])
            ->assertStatus(200)
            ->assertSee($project->name);

        Livewire::test(CreateDockerProject::class)
            ->assertStatus(403);

        Livewire::test(EditDockerProject::class, ['record' => $project->getKey()])
            ->assertStatus(403);
    }

    public function test_admin_can_create_a_docker_project(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('docker-project-create-host');

        $this->signInToPanel($admin);

        Livewire::test(CreateDockerProject::class)
            ->fillForm([
                'server_id' => $server->id,
                'name' => 'Nodepilot',
                'path' => '/srv/nodepilot',
                'compose_file' => 'compose.yaml',
                'is_managed' => true,
                'last_deployed_at' => '2026-04-06 14:00',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('docker_projects', [
            'server_id' => $server->id,
            'name' => 'Nodepilot',
            'path' => '/srv/nodepilot',
            'compose_file' => 'compose.yaml',
            'is_managed' => true,
        ]);
    }

    public function test_list_page_shows_registered_docker_projects(): void
    {
        $viewer = User::factory()->viewer()->create();
        $projects = collect([
            $this->createDockerProject(name: 'Nodepilot', path: '/srv/nodepilot'),
            $this->createDockerProject(name: 'Fail2Ban', path: '/opt/fail2ban-ui'),
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ListDockerProjects::class)
            ->assertCanSeeTableRecords($projects);
    }

    protected function createDockerProject(?Server $server = null, string $name = 'Nodepilot', string $path = '/srv/nodepilot'): DockerProject
    {
        $server ??= $this->createServerWithManagedSshKey('docker-project-resource-host-'.uniqid());

        return DockerProject::create([
            'server_id' => $server->id,
            'name' => $name,
            'path' => $path,
            'compose_file' => 'compose.yaml',
            'is_managed' => true,
        ]);
    }

    protected function createServerWithManagedSshKey(string $slug): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-docker-project-resource-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Managed key '.$slug,
            'slug' => $slug.'-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.$slug,
            'public_key' => 'ssh-ed25519 AAAAC3NzaDockerProjects docker-projects@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => str($slug)->replace('-', ' ')->title()->value(),
            'slug' => $slug,
            'host' => $slug.'.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
        ]);
    }
}
