<?php

namespace App\Domain\Provisioning;

class ProviderCredentialCatalog
{
    public function __construct(private readonly ProviderCatalog $providers) {}

    public function providerOptions(bool $includeUnimplemented = false): array
    {
        return $this->providers->providerOptions($includeUnimplemented);
    }

    public function providerLabel(?string $providerKey): string
    {
        return $this->providers->providerLabel($providerKey);
    }

    public function credentialTypeOptions(?string $providerKey): array
    {
        return $this->providers->credentialTypeOptions($providerKey);
    }

    public function credentialTypeLabel(?string $providerKey, ?string $credentialType): string
    {
        return $this->credentialTypeOptions($providerKey)[$credentialType ?? ''] ?? 'Unknown credential type';
    }

    public function defaultCredentialType(?string $providerKey): ?string
    {
        return $this->providers->defaultCredentialType($providerKey);
    }

    public function secretFieldLabel(?string $providerKey, ?string $credentialType): string
    {
        return $this->credentialTypeDefinition($providerKey, $credentialType)['secret_field_label'] ?? 'Secret';
    }

    public function secretHelperText(?string $providerKey, ?string $credentialType): string
    {
        return $this->credentialTypeDefinition($providerKey, $credentialType)['secret_helper_text']
            ?? 'Stored encrypted. Leave blank during edits to keep the current secret.';
    }

    public function payloadForSecret(?string $providerKey, ?string $credentialType, string $secret): array
    {
        $payloadKey = $this->credentialTypeDefinition($providerKey, $credentialType)['payload_key'] ?? 'secret';

        return [$payloadKey => $secret];
    }

    public function maskedSecretSummary(?string $providerKey, ?string $credentialType, array $payload): string
    {
        $payloadKey = $this->credentialTypeDefinition($providerKey, $credentialType)['payload_key'] ?? 'secret';
        $secret = $payload[$payloadKey] ?? null;

        if (! is_string($secret) || trim($secret) === '') {
            return 'No secret configured';
        }

        $suffix = substr($secret, -4);

        return sprintf('Configured (%s%s)', str_repeat('*', max(0, strlen($secret) - 4)), $suffix);
    }

    /**
     * @return array{label:string, secret_field_label:string, secret_helper_text:string, payload_key:string}|null
     */
    private function credentialTypeDefinition(?string $providerKey, ?string $credentialType): ?array
    {
        if (! is_string($credentialType) || $credentialType === '') {
            return null;
        }

        return $this->providers->credentialTypes($providerKey)[$credentialType] ?? null;
    }
}
