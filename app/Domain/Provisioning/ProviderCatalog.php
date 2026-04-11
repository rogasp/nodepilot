<?php

namespace App\Domain\Provisioning;

use Illuminate\Support\Arr;

class ProviderCatalog
{
    /**
     * @return array<string, array{
     *     label:string,
     *     implemented:bool,
     *     capabilities:list<string>,
     *     credential_types:array<string, array{label:string, secret_field_label:string, secret_helper_text:string, payload_key:string}>,
     *     page_names?:array{provision?:string, adopt?:string},
     *     metadata_paths?:array<string, string|list<string>>,
     *     locations?:array<string, array{label:string, country_iso_code?:string}>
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
                    ProviderCapability::CAN_START,
                    ProviderCapability::CAN_STOP,
                    ProviderCapability::CAN_RESTART,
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
                'page_names' => [
                    'provision' => 'provision-hetzner',
                    'adopt' => 'adopt-hetzner',
                ],
                'metadata_paths' => [
                    'location_code' => ['datacenter.location.name', 'location.name', 'region'],
                    'status' => 'status',
                    'instance_type' => 'server_type.name',
                    'image_description' => 'image.description',
                    'image_name' => 'image.name',
                    'public_ipv4' => 'public_net.ipv4.ip',
                    'public_ipv6' => 'public_net.ipv6.ip',
                    'labels' => 'labels',
                ],
                'locations' => [
                    'nbg1' => ['label' => 'Nuremberg, Germany', 'country_iso_code' => 'DE'],
                    'fsn1' => ['label' => 'Falkenstein, Germany', 'country_iso_code' => 'DE'],
                    'hel1' => ['label' => 'Helsinki, Finland', 'country_iso_code' => 'FI'],
                    'ash' => ['label' => 'Ashburn, VA, United States', 'country_iso_code' => 'US'],
                ],
            ],
            'upcloud' => [
                'label' => 'UpCloud',
                'implemented' => true,
                'capabilities' => ProviderCapability::normalize([
                    ProviderCapability::CAN_CREATE,
                    ProviderCapability::CAN_ADOPT,
                    ProviderCapability::CAN_DELETE,
                    ProviderCapability::CAN_START,
                    ProviderCapability::CAN_STOP,
                    ProviderCapability::CAN_RESTART,
                    ProviderCapability::SUPPORTS_HOURLY_BILLING,
                ]),
                'credential_types' => [
                    'api_token' => [
                        'label' => 'API token',
                        'secret_field_label' => 'UpCloud API token',
                        'secret_helper_text' => 'Stored encrypted. Leave blank during edits to keep the current token.',
                        'payload_key' => 'token',
                    ],
                ],
                'page_names' => [
                    'provision' => 'provision-upcloud',
                    'adopt' => 'adopt-upcloud',
                ],
                'metadata_paths' => [
                    'location_code' => ['nodepilot.location_code', 'zone'],
                    'status' => 'state',
                    'instance_type' => 'plan',
                    'image_description' => ['nodepilot.image_description', 'nodepilot.image_name'],
                    'image_name' => 'nodepilot.image_name',
                    'public_ipv4' => 'nodepilot.public_ipv4',
                    'public_ipv6' => 'nodepilot.public_ipv6',
                    'labels' => 'nodepilot.labels',
                ],
                'locations' => [
                    'au-syd1' => ['label' => 'Sydney, Australia', 'country_iso_code' => 'AU'],
                    'de-fra1' => ['label' => 'Frankfurt, Germany', 'country_iso_code' => 'DE'],
                    'es-mad1' => ['label' => 'Madrid, Spain', 'country_iso_code' => 'ES'],
                    'fi-hel1' => ['label' => 'Helsinki, Finland', 'country_iso_code' => 'FI'],
                    'nl-ams1' => ['label' => 'Amsterdam, Netherlands', 'country_iso_code' => 'NL'],
                    'pl-waw1' => ['label' => 'Warsaw, Poland', 'country_iso_code' => 'PL'],
                    'se-sto1' => ['label' => 'Stockholm, Sweden', 'country_iso_code' => 'SE'],
                    'sg-sin1' => ['label' => 'Singapore', 'country_iso_code' => 'SG'],
                    'uk-lon1' => ['label' => 'London, United Kingdom', 'country_iso_code' => 'GB'],
                    'us-chi1' => ['label' => 'Chicago, United States', 'country_iso_code' => 'US'],
                    'us-nyc1' => ['label' => 'New York City, United States', 'country_iso_code' => 'US'],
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

    public function pageName(?string $providerKey, string $action): ?string
    {
        if (! is_string($providerKey) || $providerKey === '') {
            return null;
        }

        $pageName = $this->definitions()[$providerKey]['page_names'][$action] ?? null;

        return is_string($pageName) && $pageName !== '' ? $pageName : null;
    }

    public function metadataValue(?string $providerKey, ?array $providerMetadata, string $field): mixed
    {
        if (! is_string($providerKey) || $providerKey === '' || ! is_array($providerMetadata)) {
            return null;
        }

        $isUpcloud = $providerKey === 'upcloud';

        $path = $this->definitions()[$providerKey]['metadata_paths'][$field] ?? null;

        if (is_string($path) && $path !== '') {
            $value = data_get($providerMetadata, $path);

            if ($value !== null && $value !== '') {
                return $value;
            }

            return $isUpcloud ? $this->fallbackUpcloudMetadataValue($providerMetadata, $field) : null;
        }

        if (is_array($path)) {
            foreach ($path as $candidatePath) {
                if (! is_string($candidatePath) || $candidatePath === '') {
                    continue;
                }

                $value = data_get($providerMetadata, $candidatePath);

                if ($value !== null && $value !== '') {
                    return $value;
                }
            }

            return $isUpcloud ? $this->fallbackUpcloudMetadataValue($providerMetadata, $field) : null;
        }

        if ($isUpcloud) {
            return $this->fallbackUpcloudMetadataValue($providerMetadata, $field);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $existingMetadata
     * @param  array<string, mixed>|null  $incomingMetadata
     * @return array<string, mixed>
     */
    public function mergeMetadata(?string $providerKey, ?array $existingMetadata, ?array $incomingMetadata): array
    {
        $existingMetadata = is_array($existingMetadata) ? $existingMetadata : [];
        $incomingMetadata = is_array($incomingMetadata) ? $incomingMetadata : [];

        if ($providerKey !== 'upcloud') {
            return $incomingMetadata;
        }

        $mergedMetadata = $incomingMetadata;

        $incomingPublicIpv4 = $this->metadataValue('upcloud', $incomingMetadata, 'public_ipv4');
        $incomingPublicIpv6 = $this->metadataValue('upcloud', $incomingMetadata, 'public_ipv6');
        $existingPublicIpv4 = $this->metadataValue('upcloud', $existingMetadata, 'public_ipv4');
        $existingPublicIpv6 = $this->metadataValue('upcloud', $existingMetadata, 'public_ipv6');
        $incomingLabels = $this->metadataValue('upcloud', $incomingMetadata, 'labels');
        $existingLabels = $this->metadataValue('upcloud', $existingMetadata, 'labels');
        $incomingImageName = $this->metadataValue('upcloud', $incomingMetadata, 'image_name');
        $existingImageName = $this->metadataValue('upcloud', $existingMetadata, 'image_name');
        $incomingImageDescription = $this->metadataValue('upcloud', $incomingMetadata, 'image_description');
        $existingImageDescription = $this->metadataValue('upcloud', $existingMetadata, 'image_description');
        $incomingLocationCode = $this->locationCode('upcloud', $incomingMetadata);
        $existingLocationCode = $this->locationCode('upcloud', $existingMetadata);

        if ($incomingPublicIpv4 === null && $existingPublicIpv4 !== null) {
            $this->preserveUpcloudPath($mergedMetadata, $existingMetadata, 'nodepilot.public_ipv4');
        }

        if ($incomingPublicIpv6 === null && $existingPublicIpv6 !== null) {
            $this->preserveUpcloudPath($mergedMetadata, $existingMetadata, 'nodepilot.public_ipv6');
        }

        if ($incomingPublicIpv4 === null
            && $incomingPublicIpv6 === null
            && ($existingPublicIpv4 !== null || $existingPublicIpv6 !== null)) {
            $this->replaceUpcloudPath($mergedMetadata, $existingMetadata, 'ip_addresses');
            $this->replaceUpcloudPath($mergedMetadata, $existingMetadata, 'networking');
        }

        if ($incomingLabels === null && $existingLabels !== null) {
            $this->replaceUpcloudPath($mergedMetadata, $existingMetadata, 'labels');
            $this->preserveUpcloudPath($mergedMetadata, $existingMetadata, 'nodepilot.labels');
        }

        if ($incomingImageName === null && $existingImageName !== null) {
            $this->preserveUpcloudPath($mergedMetadata, $existingMetadata, 'nodepilot.image_name');
        }

        if ($incomingImageDescription === null && $existingImageDescription !== null) {
            $this->preserveUpcloudPath($mergedMetadata, $existingMetadata, 'nodepilot.image_description');
        }

        if ($incomingLocationCode === null && $existingLocationCode !== null) {
            $this->preserveUpcloudPath($mergedMetadata, $existingMetadata, 'nodepilot.location_code');
            $this->preserveUpcloudPath($mergedMetadata, $existingMetadata, 'zone');
        }

        return $mergedMetadata;
    }

    private function fallbackUpcloudMetadataValue(array $providerMetadata, string $field): mixed
    {
        return match ($field) {
            'image_description', 'image_name' => $this->upcloudImageName($providerMetadata),
            'public_ipv4' => $this->upcloudPublicIpAddress($providerMetadata, 'IPv4'),
            'public_ipv6' => $this->upcloudPublicIpAddress($providerMetadata, 'IPv6'),
            'labels' => $this->upcloudLabels($providerMetadata),
            default => null,
        };
    }

    private function upcloudPublicIpAddress(array $providerMetadata, string $family): ?string
    {
        foreach ($this->upcloudArrayItems(data_get($providerMetadata, 'ip_addresses.ip_address', data_get($providerMetadata, 'ip_addresses', []))) as $ipAddress) {
            if (($ipAddress['access'] ?? null) !== 'public' || ($ipAddress['family'] ?? null) !== $family) {
                continue;
            }

            $address = $ipAddress['address'] ?? null;

            if (is_string($address) && trim($address) !== '') {
                return trim($address);
            }
        }

        foreach ($this->upcloudArrayItems(data_get($providerMetadata, 'networking.interfaces.interface', [])) as $interface) {
            if (($interface['type'] ?? null) !== 'public') {
                continue;
            }

            foreach ($this->upcloudArrayItems(data_get($interface, 'ip_addresses.ip_address', [])) as $ipAddress) {
                if (($ipAddress['family'] ?? null) !== $family) {
                    continue;
                }

                $address = $ipAddress['address'] ?? null;

                if (is_string($address) && trim($address) !== '') {
                    return trim($address);
                }
            }
        }

        return null;
    }

    private function upcloudImageName(array $providerMetadata): ?string
    {
        $candidates = [
            data_get($providerMetadata, 'nodepilot.image_name'),
            data_get($providerMetadata, 'nodepilot.image_description'),
            data_get($providerMetadata, 'storage_devices.storage_device.0.title'),
            data_get($providerMetadata, 'storage_devices.storage_device.title'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $targetMetadata
     * @param  array<string, mixed>  $existingMetadata
     */
    private function preserveUpcloudPath(array &$targetMetadata, array $existingMetadata, string $path): void
    {
        $incomingValue = data_get($targetMetadata, $path);

        if ($incomingValue !== null && $incomingValue !== '' && $incomingValue !== []) {
            return;
        }

        $existingValue = data_get($existingMetadata, $path);

        if ($existingValue === null || $existingValue === '' || $existingValue === []) {
            return;
        }

        data_set($targetMetadata, $path, $existingValue);
    }

    /**
     * @param  array<string, mixed>  $targetMetadata
     * @param  array<string, mixed>  $existingMetadata
     */
    private function replaceUpcloudPath(array &$targetMetadata, array $existingMetadata, string $path): void
    {
        $existingValue = data_get($existingMetadata, $path);

        if ($existingValue === null || $existingValue === '' || $existingValue === []) {
            return;
        }

        data_set($targetMetadata, $path, $existingValue);
    }

    /**
     * @return array<string, string>|null
     */
    private function upcloudLabels(array $providerMetadata): ?array
    {
        $labels = [];

        foreach ($this->upcloudArrayItems(data_get($providerMetadata, 'labels.label', [])) as $label) {
            $key = trim((string) ($label['key'] ?? ''));
            $value = trim((string) ($label['value'] ?? ''));

            if ($key === '' || $value === '') {
                continue;
            }

            $labels[$key] = $value;
        }

        if ($labels === []) {
            return null;
        }

        ksort($labels);

        return $labels;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function upcloudArrayItems(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        if (Arr::isAssoc($value)) {
            return [$value];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    public function locationCode(?string $providerKey, ?array $providerMetadata): ?string
    {
        $locationCode = $this->metadataValue($providerKey, $providerMetadata, 'location_code');

        if (! is_string($locationCode) || trim($locationCode) === '') {
            return null;
        }

        return strtolower(trim($locationCode));
    }

    public function locationLabel(?string $providerKey, ?string $locationCode): ?string
    {
        if (! is_string($providerKey) || $providerKey === '' || ! is_string($locationCode) || $locationCode === '') {
            return null;
        }

        $location = $this->definitions()[$providerKey]['locations'][strtolower($locationCode)] ?? null;

        return is_array($location) ? ($location['label'] ?? null) : null;
    }

    public function locationCountryIsoCode(?string $providerKey, ?string $locationCode): ?string
    {
        if (! is_string($providerKey) || $providerKey === '' || ! is_string($locationCode) || $locationCode === '') {
            return null;
        }

        $countryIsoCode = $this->definitions()[$providerKey]['locations'][strtolower($locationCode)]['country_iso_code'] ?? null;

        return is_string($countryIsoCode) && $countryIsoCode !== '' ? $countryIsoCode : null;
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
