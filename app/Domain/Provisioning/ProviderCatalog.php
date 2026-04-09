<?php

namespace App\Domain\Provisioning;

class ProviderCatalog
{
    /**
     * @return array<string, array{
     *     label:string,
     *     implemented:bool,
     *     capabilities:list<string>,
     *     credential_types:array<string, array{label:string, secret_field_label:string, secret_helper_text:string, payload_key:string}>
     * }>
     */
    public function definitions(): array
    {
        return [
            'hetzner_cloud' => [
                'label' => 'Hetzner Cloud',
                'implemented' => true,
                'capabilities' => ProviderCapability::normalize([
                    ProviderCapability::CAN_CREATE,
                    ProviderCapability::CAN_ADOPT,
                    ProviderCapability::CAN_DELETE,
                    ProviderCapability::SUPPORTS_HOURLY_BILLING,
                ]),
                'credential_types' => [
                    'api_token' => [
                        'label' => 'API token',
                        'secret_field_label' => 'Hetzner API token',
                        'secret_helper_text' => 'Stored encrypted. Leave blank during edits to keep the current token.',
                        'payload_key' => 'token',
                    ],
                ],
            ],
            'upcloud' => [
                'label' => 'UpCloud',
                'implemented' => false,
                'capabilities' => ProviderCapability::normalize([
                    ProviderCapability::CAN_CREATE,
                    ProviderCapability::CAN_ADOPT,
                    ProviderCapability::CAN_DELETE,
                    ProviderCapability::SUPPORTS_HOURLY_BILLING,
                ]),
                'credential_types' => [
                    'api_access' => [
                        'label' => 'API access',
                        'secret_field_label' => 'UpCloud API access secret',
                        'secret_helper_text' => 'Planned provider support. The final UpCloud credential shape will be confirmed when implementation starts.',
                        'payload_key' => 'secret',
                    ],
                ],
            ],
            'linode' => [
                'label' => 'Linode',
                'implemented' => false,
                'capabilities' => ProviderCapability::normalize([
                    ProviderCapability::CAN_CREATE,
                    ProviderCapability::CAN_ADOPT,
                    ProviderCapability::CAN_DELETE,
                    ProviderCapability::SUPPORTS_HOURLY_BILLING,
                ]),
                'credential_types' => [
                    'api_token' => [
                        'label' => 'API token',
                        'secret_field_label' => 'Linode API token',
                        'secret_helper_text' => 'Planned provider support. The final Linode credential shape will be confirmed when implementation starts.',
                        'payload_key' => 'token',
                    ],
                ],
            ],
            'contabo' => [
                'label' => 'Contabo',
                'implemented' => false,
                'capabilities' => ProviderCapability::normalize([
                    ProviderCapability::CAN_ADOPT,
                    ProviderCapability::MANAGE_ONLY,
                ]),
                'credential_types' => [
                    'api_access' => [
                        'label' => 'API access',
                        'secret_field_label' => 'Contabo API access secret',
                        'secret_helper_text' => 'Planned provider support. The final Contabo credential shape will be confirmed when implementation starts.',
                        'payload_key' => 'secret',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function providerOptions(bool $includeUnimplemented = false): array
    {
        return collect($this->definitions())
            ->filter(fn (array $definition): bool => $includeUnimplemented || $definition['implemented'])
            ->mapWithKeys(fn (array $definition, string $providerKey): array => [$providerKey => $definition['label']])
            ->all();
    }

    public function providerLabel(?string $providerKey): string
    {
        if (! is_string($providerKey) || $providerKey === '') {
            return 'Unknown provider';
        }

        return $this->definitions()[$providerKey]['label'] ?? 'Unknown provider';
    }

    /**
     * @return array<string, array{label:string, secret_field_label:string, secret_helper_text:string, payload_key:string}>
     */
    public function credentialTypes(?string $providerKey): array
    {
        if (! is_string($providerKey) || $providerKey === '') {
            return [];
        }

        return $this->definitions()[$providerKey]['credential_types'] ?? [];
    }

    /**
     * @return array<string, string>
     */
    public function credentialTypeOptions(?string $providerKey): array
    {
        return collect($this->credentialTypes($providerKey))
            ->mapWithKeys(fn (array $credentialType, string $credentialTypeKey): array => [$credentialTypeKey => $credentialType['label']])
            ->all();
    }

    public function defaultCredentialType(?string $providerKey): ?string
    {
        $options = $this->credentialTypeOptions($providerKey);

        return array_key_first($options);
    }

    /**
     * @return list<string>
     */
    public function capabilities(?string $providerKey): array
    {
        if (! is_string($providerKey) || $providerKey === '') {
            return [];
        }

        return $this->definitions()[$providerKey]['capabilities'] ?? [];
    }

    public function supports(?string $providerKey, string $capability): bool
    {
        return in_array($capability, $this->capabilities($providerKey), true);
    }

    public function isManageOnly(?string $providerKey): bool
    {
        return $this->supports($providerKey, ProviderCapability::MANAGE_ONLY);
    }

    public function supportsHourlyBilling(?string $providerKey): bool
    {
        return $this->supports($providerKey, ProviderCapability::SUPPORTS_HOURLY_BILLING);
    }

    public function isImplemented(?string $providerKey): bool
    {
        if (! is_string($providerKey) || $providerKey === '') {
            return false;
        }

        return (bool) ($this->definitions()[$providerKey]['implemented'] ?? false);
    }

    /**
     * @return list<string>
     */
    public function implementedProviderKeys(): array
    {
        return array_keys(array_filter(
            $this->definitions(),
            static fn (array $definition): bool => (bool) ($definition['implemented'] ?? false),
        ));
    }

    /**
     * @return list<string>
     */
    public function implementedProviderKeysSupporting(string $capability): array
    {
        return array_values(array_filter(
            $this->implementedProviderKeys(),
            fn (string $providerKey): bool => $this->supports($providerKey, $capability),
        ));
    }
}