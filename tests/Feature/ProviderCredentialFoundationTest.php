<?php

namespace Tests\Feature;

use App\Domain\Provisioning\ProviderCredentialResolver;
use App\Models\ProviderCredential;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProviderCredentialFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_provider_credentials_table_contains_foundation_columns(): void
    {
        $this->assertTrue(Schema::hasTable('provider_credentials'));
        $this->assertTrue(Schema::hasColumns('provider_credentials', [
            'name',
            'slug',
            'provider_key',
            'credential_type',
            'account_label',
            'credentials_json',
            'is_active',
        ]));
    }

    public function test_provider_credentials_are_encrypted_at_rest_and_resolved_decrypted(): void
    {
        $credential = ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $rawStoredValue = DB::table('provider_credentials')
            ->where('id', $credential->id)
            ->value('credentials_json');

        $this->assertIsString($rawStoredValue);
        $this->assertStringNotContainsString('hcloud-secret-token', $rawStoredValue);
        $this->assertSame(['token' => 'hcloud-secret-token'], $credential->fresh()->credentials_json);
        $this->assertSame(['token' => 'hcloud-secret-token'], app(ProviderCredentialResolver::class)->credentials('hetzner_cloud'));
    }

    public function test_viewer_cannot_manage_provider_credentials_but_admin_can(): void
    {
        $viewer = User::factory()->viewer()->create();
        $admin = User::factory()->admin()->create();
        $credential = ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $this->assertFalse($viewer->can('viewAny', ProviderCredential::class));
        $this->assertFalse($viewer->can('view', $credential));
        $this->assertFalse($viewer->can('create', ProviderCredential::class));
        $this->assertFalse($viewer->can('update', $credential));
        $this->assertFalse($viewer->can('delete', $credential));

        $this->assertTrue($admin->can('viewAny', ProviderCredential::class));
        $this->assertTrue($admin->can('view', $credential));
        $this->assertTrue($admin->can('create', ProviderCredential::class));
        $this->assertTrue($admin->can('update', $credential));
        $this->assertTrue($admin->can('delete', $credential));
    }
}