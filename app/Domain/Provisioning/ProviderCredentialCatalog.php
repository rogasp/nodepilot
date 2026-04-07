<?php

namespace App\Domain\Provisioning;

class ProviderCredentialCatalog
{
    public function providerOptions(): array
    {
        return [
            'hetzner_cloud' => 'Hetzner Cloud',
        ];
    }

    public function providerLabel(?string $providerKey): string
    {
        return $this->providerOptions()[$providerKey ?? ''] ?? 'Unknown provider';
    }

    public function credentialTypeOptions(?string $providerKey): array
    {
        return match ($providerKey) {
            'hetzner_cloud' => [
                'api_token' => 'API token',
            ],
            default => [],
        };
    }

    public function credentialTypeLabel(?string $providerKey, ?string $credentialType): string
    {
        return $this->credentialTypeOptions($providerKey)[$credentialType ?? ''] ?? 'Unknown credential type';
    }

    public function defaultCredentialType(?string $providerKey): ?string
    {
        $options = $this->credentialTypeOptions($providerKey);

        return array_key_first($options);
    }

    public function secretFieldLabel(?string $providerKey, ?string $credentialType): string
    {
        return match ([$providerKey, $credentialType]) {
            ['hetzner_cloud', 'api_token'] => 'Hetzner API token',
            default => 'Secret',
        };
    }

    public function secretHelperText(?string $providerKey, ?string $credentialType): string
    {
        return match ([$providerKey, $credentialType]) {
            ['hetzner_cloud', 'api_token'] => 'Stored encrypted. Leave blank during edits to keep the current token.',
            default => 'Stored encrypted. Leave blank during edits to keep the current secret.',
        };
    }

    public function payloadForSecret(?string $providerKey, ?string $credentialType, string $secret): array
    {
        return match ([$providerKey, $credentialType]) {
            ['hetzner_cloud', 'api_token'] => ['token' => $secret],
            default => ['secret' => $secret],
        };
    }

    public function maskedSecretSummary(?string $providerKey, ?string $credentialType, array $payload): string
    {
        $secret = match ([$providerKey, $credentialType]) {
            ['hetzner_cloud', 'api_token'] => $payload['token'] ?? null,
            default => $payload['secret'] ?? null,
        };

        if (! is_string($secret) || trim($secret) === '') {
            return 'No secret configured';
        }

        $suffix = substr($secret, -4);

        return sprintf('Configured (%s%s)', str_repeat('*', max(0, strlen($secret) - 4)), $suffix);
    }
}