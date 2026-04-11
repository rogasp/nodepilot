<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class HetznerCloudCatalogService
{
    public function __construct(private ProviderCredentialResolver $credentialResolver) {}

    public function refreshServerTypes(): array
    {
        return $this->serverTypes(true);
    }

    /**
     * @return array{system:list<array<string, mixed>>,app:list<array<string, mixed>>}
     */
    public function refreshImages(): array
    {
        return [
            'system' => $this->systemImages(true),
            'app' => $this->appImages(true),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function refreshNetworks(): array
    {
        return $this->networks(true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function systemImages(bool $fresh = false): array
    {
        return $this->imagesByType('system', $fresh);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function appImages(bool $fresh = false): array
    {
        return $this->imagesByType('app', $fresh);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function networks(bool $fresh = false): array
    {
        try {
            $credential = $this->credentialResolver->active('hetzner_cloud');
        } catch (ProvisioningException) {
            return [];
        }

        $cacheKey = sprintf('nodepilot.hetzner.networks.%d', $credential->getKey());

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember(
            $cacheKey,
            now()->addMinutes(2),
            function (): array {
                $token = trim((string) ($this->credentialResolver->credentials('hetzner_cloud')['token'] ?? ''));

                if ($token === '') {
                    return [];
                }

                $networks = [];
                $page = 1;

                do {
                    $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
                        ->acceptJson()
                        ->withToken($token)
                        ->get('/networks', [
                            'page' => $page,
                            'per_page' => 50,
                        ]);

                    if ($response->failed()) {
                        return [];
                    }

                    $payload = $response->json();
                    $networks = [
                        ...$networks,
                        ...array_values(array_filter(Arr::get($payload, 'networks', []), 'is_array')),
                    ];

                    $page = Arr::get($payload, 'meta.pagination.next_page');
                } while (is_int($page));

                return $networks;
            },
        );
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function serverTypeOptions(?string $location = null): array
    {
        return collect($this->serverTypes())
            ->groupBy(fn (array $serverType): string => $this->serverTypeGroupLabel($serverType))
            ->map(function ($groupedServerTypes) use ($location): array {
                return collect($groupedServerTypes)
                    ->sortBy(fn (array $serverType): array => [
                        $this->monthlyPriceForLocation($serverType, $location) ?? ((float) Arr::get($this->lowestPrice($serverType), 'price_monthly.gross', INF)),
                        $serverType['name'] ?? '',
                    ])
                    ->mapWithKeys(fn (array $serverType): array => [
                        (string) $serverType['name'] => $this->serverTypeOptionLabel($serverType, $location),
                    ])
                    ->all();
            })
            ->all();
    }

    /**
     * @param  array<string, mixed>  $serverType
     * @return array<string, int|float|string|null>
     */
    public function serverTypeRow(array $serverType, ?string $location = null): array
    {
        $price = $this->priceForLocation($serverType, $location) ?? $this->lowestPrice($serverType);
        $architecture = $this->normalizeArchitectureValue((string) ($serverType['architecture'] ?? ''));
        $category = $this->normalizeCategoryValue((string) ($serverType['category'] ?? ''));

        return [
            'name' => strtoupper((string) ($serverType['name'] ?? 'unknown')),
            'code' => (string) ($serverType['name'] ?? ''),
            'description' => (string) ($serverType['description'] ?? 'Hetzner server type'),
            'cpu_type' => (string) ($serverType['cpu_type'] ?? ''),
            'cpu_type_label' => $this->cpuTypeLabel((string) ($serverType['cpu_type'] ?? '')),
            'category' => $category,
            'category_label' => $this->categoryLabel($category),
            'architecture' => $architecture,
            'architecture_label' => $this->architectureLabel($architecture),
            'cores' => (int) ($serverType['cores'] ?? 0),
            'memory_gb' => (float) ($serverType['memory'] ?? 0),
            'disk_gb' => (int) ($serverType['disk'] ?? 0),
            'storage_type_label' => $this->storageTypeLabel((string) ($serverType['storage_type'] ?? '')),
            'traffic_tb' => $price === null ? null : (float) $this->formatTrafficTb((int) Arr::get($price, 'included_traffic', 0)),
            'price_hourly_gross' => $price === null ? null : (float) Arr::get($price, 'price_hourly.gross'),
            'price_monthly_gross' => $price === null ? null : (float) Arr::get($price, 'price_monthly.gross'),
            'price_location' => is_array($price) ? strtoupper((string) ($price['location'] ?? '')) : null,
        ];
    }

    public function serverTypeDetails(?string $serverTypeName, ?string $location = null): string
    {
        if (! is_string($serverTypeName) || trim($serverTypeName) === '') {
            return 'Choose a server type to see CPU, memory, storage, traffic, and pricing details.';
        }

        $serverType = collect($this->serverTypes())->firstWhere('name', $serverTypeName);

        if (! is_array($serverType)) {
            return 'Server type metadata is not available right now.';
        }

        $price = $this->priceForLocation($serverType, $location) ?? $this->lowestPrice($serverType);
        $priceLabel = $price === null
            ? 'Pricing unavailable'
            : sprintf(
                '%s: EUR %s/h | EUR %s/mo gross',
                $location !== null && $this->priceForLocation($serverType, $location) !== null ? strtoupper($location) : sprintf('Lowest current price (%s)', strtoupper((string) ($price['location'] ?? 'n/a'))),
                $this->formatMoney(Arr::get($price, 'price_hourly.gross')),
                $this->formatMoney(Arr::get($price, 'price_monthly.gross')),
            );

        $traffic = $price === null
            ? 'Traffic unavailable'
            : sprintf('Traffic included: %s TB', $this->formatTrafficTb((int) Arr::get($price, 'included_traffic', 0)));

        return implode("\n", [
            sprintf('%s (%s)', strtoupper((string) ($serverType['name'] ?? 'unknown')), (string) ($serverType['description'] ?? 'Hetzner server type')),
            sprintf('%s / %s / %s', $this->cpuTypeLabel((string) ($serverType['cpu_type'] ?? '')), $this->categoryLabel($this->normalizeCategoryValue((string) ($serverType['category'] ?? ''))), $this->architectureLabel((string) ($serverType['architecture'] ?? ''))),
            sprintf('%s vCPU | %s GB RAM | %s GB SSD | %s storage', (string) ($serverType['cores'] ?? '?'), $this->formatNumber($serverType['memory'] ?? null), (string) ($serverType['disk'] ?? '?'), $this->storageTypeLabel((string) ($serverType['storage_type'] ?? ''))),
            $traffic,
            $priceLabel,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function serverTypes(bool $fresh = false): array
    {
        try {
            $credential = $this->credentialResolver->active('hetzner_cloud');
        } catch (ProvisioningException) {
            return [];
        }

        $cacheKey = sprintf('nodepilot.hetzner.server-types.%d', $credential->getKey());

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember(
            $cacheKey,
            now()->addMinutes(2),
            function (): array {
                $token = trim((string) ($this->credentialResolver->credentials('hetzner_cloud')['token'] ?? ''));

                if ($token === '') {
                    return [];
                }

                $serverTypes = [];
                $page = 1;

                do {
                    $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
                        ->acceptJson()
                        ->withToken($token)
                        ->get('/server_types', [
                            'page' => $page,
                            'per_page' => 50,
                        ]);

                    if ($response->failed()) {
                        return [];
                    }

                    $payload = $response->json();
                    $serverTypes = [
                        ...$serverTypes,
                        ...array_values(array_filter(Arr::get($payload, 'server_types', []), 'is_array')),
                    ];

                    $page = Arr::get($payload, 'meta.pagination.next_page');
                } while (is_int($page));

                return $serverTypes;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $serverType
     */
    protected function serverTypeGroupLabel(array $serverType): string
    {
        return sprintf(
            '%s / %s / %s',
            $this->cpuTypeLabel((string) ($serverType['cpu_type'] ?? '')),
            $this->categoryLabel($this->normalizeCategoryValue((string) ($serverType['category'] ?? ''))),
            $this->architectureLabel((string) ($serverType['architecture'] ?? '')),
        );
    }

    /**
     * @param  array<string, mixed>  $serverType
     */
    protected function serverTypeOptionLabel(array $serverType, ?string $location = null): string
    {
        $price = $this->priceForLocation($serverType, $location) ?? $this->lowestPrice($serverType);
        $priceSummary = $price === null
            ? 'pricing unavailable'
            : sprintf(
                'EUR %s/mo (%s)',
                $this->formatMoney(Arr::get($price, 'price_monthly.gross')),
                strtoupper((string) ($price['location'] ?? 'n/a')),
            );

        return sprintf(
            '%s | %s vCPU | %s GB RAM | %s GB SSD | %s',
            strtoupper((string) ($serverType['name'] ?? 'unknown')),
            (string) ($serverType['cores'] ?? '?'),
            $this->formatNumber($serverType['memory'] ?? null),
            (string) ($serverType['disk'] ?? '?'),
            $priceSummary,
        );
    }

    /**
     * @param  array<string, mixed>  $serverType
     * @return array<string, mixed>|null
     */
    protected function priceForLocation(array $serverType, ?string $location = null): ?array
    {
        if (! is_string($location) || trim($location) === '') {
            return null;
        }

        $price = collect($serverType['prices'] ?? [])->first(fn (mixed $price): bool => is_array($price) && ($price['location'] ?? null) === $location);

        return is_array($price) ? $price : null;
    }

    /**
     * @param  array<string, mixed>  $serverType
     * @return array<string, mixed>|null
     */
    protected function lowestPrice(array $serverType): ?array
    {
        $price = collect($serverType['prices'] ?? [])
            ->filter(fn (mixed $price): bool => is_array($price))
            ->sortBy(fn (array $price): float => (float) Arr::get($price, 'price_monthly.gross', INF))
            ->first();

        return is_array($price) ? $price : null;
    }

    /**
     * @param  array<string, mixed>  $serverType
     */
    protected function monthlyPriceForLocation(array $serverType, ?string $location = null): ?float
    {
        $price = $this->priceForLocation($serverType, $location);

        if ($price === null) {
            return null;
        }

        return (float) Arr::get($price, 'price_monthly.gross');
    }

    public function cpuTypeLabel(string $cpuType): string
    {
        return match ($cpuType) {
            'shared' => 'Shared resources',
            'dedicated' => 'Dedicated resources',
            default => str($cpuType)->replace('_', ' ')->title()->value(),
        };
    }

    public function categoryLabel(string $category): string
    {
        return match ($this->normalizeCategoryValue($category)) {
            'cpu_optimized' => 'Cost-optimized',
            'regular_purpose' => 'Regular performance',
            'general_purpose' => 'General purpose',
            default => str($category)->replace('_', ' ')->title()->value(),
        };
    }

    public function architectureLabel(string $architecture): string
    {
        return match ($this->normalizeArchitectureValue($architecture)) {
            'x86' => 'x86 (Intel/AMD)',
            'arm64' => 'Arm64 (Ampere)',
            default => strtoupper($architecture),
        };
    }

    public function normalizeArchitectureValue(string $architecture): string
    {
        return match (strtolower(trim($architecture))) {
            'arm', 'arm64', 'aarch64' => 'arm64',
            default => 'x86',
        };
    }

    public function normalizeCategoryValue(string $category): string
    {
        return match (strtolower(trim($category))) {
            'cost_optimized' => 'cpu_optimized',
            default => strtolower(trim($category)),
        };
    }

    public function storageTypeLabel(string $storageType): string
    {
        return match ($storageType) {
            'local' => 'Local',
            'network' => 'Network',
            default => str($storageType)->replace('_', ' ')->title()->value(),
        };
    }

    public function formatMoney(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    public function formatTrafficTb(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0';
        }

        return $this->formatNumber($bytes / 1024 / 1024 / 1024 / 1024);
    }

    public function formatNumber(mixed $value): string
    {
        $number = (float) $value;

        if (fmod($number, 1.0) === 0.0) {
            return number_format($number, 0, '.', '');
        }

        return number_format($number, 1, '.', '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function imagesByType(string $type, bool $fresh = false): array
    {
        try {
            $credential = $this->credentialResolver->active('hetzner_cloud');
        } catch (ProvisioningException) {
            return [];
        }

        $cacheKey = sprintf('nodepilot.hetzner.images.%s.%d', $type, $credential->getKey());

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember(
            $cacheKey,
            now()->addMinutes(2),
            function () use ($type): array {
                $token = trim((string) ($this->credentialResolver->credentials('hetzner_cloud')['token'] ?? ''));

                if ($token === '') {
                    return [];
                }

                $images = [];
                $page = 1;

                do {
                    $response = Http::baseUrl((string) config('services.hetzner_cloud.base_url', 'https://api.hetzner.cloud/v1'))
                        ->acceptJson()
                        ->withToken($token)
                        ->get('/images', [
                            'type' => $type,
                            'page' => $page,
                            'per_page' => 50,
                        ]);

                    if ($response->failed()) {
                        return [];
                    }

                    $payload = $response->json();
                    $images = [
                        ...$images,
                        ...array_values(array_filter(Arr::get($payload, 'images', []), 'is_array')),
                    ];

                    $page = Arr::get($payload, 'meta.pagination.next_page');
                } while (is_int($page));

                return $images;
            },
        );
    }
}
