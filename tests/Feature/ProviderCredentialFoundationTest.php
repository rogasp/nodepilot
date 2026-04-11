<?php

namespace Tests\Feature;

use App\Domain\Provisioning\ProviderCapability;
use App\Domain\Provisioning\ProviderCatalog;
use App\Domain\Provisioning\ProviderCredentialCatalog;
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

    public function test_provider_catalog_exposes_candidate_provider_capabilities_and_modes(): void
    {
        $catalog = app(ProviderCatalog::class);

        $this->assertSame('UpCloud', $catalog->providerLabel('upcloud'));
        $this->assertSame('Linode', $catalog->providerLabel('linode'));
        $this->assertSame('Contabo', $catalog->providerLabel('contabo'));
        $this->assertTrue($catalog->isImplemented('upcloud'));
        $this->assertTrue($catalog->supports('upcloud', ProviderCapability::CAN_CREATE));
        $this->assertTrue($catalog->supports('upcloud', ProviderCapability::CAN_ADOPT));
        $this->assertTrue($catalog->supports('linode', ProviderCapability::SUPPORTS_HOURLY_BILLING));
        $this->assertTrue($catalog->isManageOnly('contabo'));
        $this->assertFalse($catalog->supportsHourlyBilling('contabo'));
    }

    public function test_provider_credential_catalog_is_extensible_from_provider_definitions(): void
    {
        $catalog = app(ProviderCredentialCatalog::class);

        $this->assertSame([
            'hetzner_cloud' => 'Hetzner Cloud',
            'upcloud' => 'UpCloud',
        ], $catalog->providerOptions());
        $this->assertSame([
            'hetzner_cloud' => 'Hetzner Cloud',
            'upcloud' => 'UpCloud',
            'linode' => 'Linode',
            'contabo' => 'Contabo',
        ], $catalog->providerOptions(includeUnimplemented: true));
        $this->assertSame('api_token', $catalog->defaultCredentialType('upcloud'));
        $this->assertSame('UpCloud API token', $catalog->secretFieldLabel('upcloud', 'api_token'));
        $this->assertSame(['token' => 'upcloud-secret'], $catalog->payloadForSecret('upcloud', 'api_token', 'upcloud-secret'));
        $this->assertSame(['token' => 'linode-secret'], $catalog->payloadForSecret('linode', 'api_token', 'linode-secret'));
        $this->assertSame(['secret' => 'contabo-secret'], $catalog->payloadForSecret('contabo', 'api_access', 'contabo-secret'));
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
