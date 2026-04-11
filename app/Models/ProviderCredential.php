<?php

namespace App\Models;

use App\Domain\Provisioning\ProviderCredentialCatalog;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'name',
    'slug',
    'provider_key',
    'credential_type',
    'account_label',
    'credentials_json',
    'is_active',
    'notes',
])]
class ProviderCredential extends Model
{
    protected function casts(): array
    {
        return [
            'credentials_json' => 'encrypted:array',
            'is_active' => 'boolean',
        ];
    }

    public function providerLabel(): string
    {
        return app(ProviderCredentialCatalog::class)->providerLabel($this->provider_key);
    }

    public function credentialTypeLabel(): string
    {
        return app(ProviderCredentialCatalog::class)->credentialTypeLabel($this->provider_key, $this->credential_type);
    }

    public function maskedSecretSummary(): string
    {
        return app(ProviderCredentialCatalog::class)->maskedSecretSummary(
            $this->provider_key,
            $this->credential_type,
            is_array($this->credentials_json) ? $this->credentials_json : [],
        );
    }
}
