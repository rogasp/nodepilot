<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

class UpCloudCatalogService
{
    public function __construct(
        private readonly ProviderCredentialResolver $credentialResolver,
        private readonly UpCloudApiClient $client,
    ) {}

    /**
     * @return array{zones:list<array<string, mixed>>,plans:list<array<string, mixed>>,templates:list<array<string, mixed>>}
     */
    public function refresh(): array
    {
        return [
            'zones' => $this->zones(true),
            'plans' => $this->plans(true),
            'templates' => $this->templates(true),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function zones(bool $fresh = false): array
    {
        return $this->rememberCatalog('zones', $fresh, function (): array {
            $response = $this->client->get('/zone');

            if ($response->failed()) {
                return [];
            }

            return collect($this->items(Arr::get($response->json(), 'zones.zone')))
                ->sortBy(fn (array $zone): string => (string) ($zone['id'] ?? ''))
                ->values()
                ->all();
        });
    }

    /**
     * @return array<string, string>
     */
    public function zoneOptions(): array
    {
        return collect($this->zones())
            ->mapWithKeys(function (array $zone): array {
                $id = (string) ($zone['id'] ?? '');

                if ($id === '') {
                    return [];
                }

                $description = trim((string) ($zone['description'] ?? ''));
                $label = $description !== '' ? sprintf('%s (%s)', $description, strtoupper($id)) : strtoupper($id);

                return [$id => $label];
            })
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function plans(bool $fresh = false): array
    {
        return $this->rememberCatalog('plans', $fresh, function (): array {
            $response = $this->client->get('/plan');

            if ($response->failed()) {
                return [];
            }

            return collect($this->items(Arr::get($response->json(), 'plans.plan')))
                ->sortBy(fn (array $plan): array => [
                    (int) ($plan['core_number'] ?? PHP_INT_MAX),
                    (int) ($plan['memory_amount'] ?? PHP_INT_MAX),
                    (string) ($plan['name'] ?? ''),
                ])
                ->values()
                ->all();
        });
    }

    /**
     * @return array<string, string>
     */
    public function planOptions(): array
    {
        return collect($this->plans())
            ->mapWithKeys(function (array $plan): array {
                $name = (string) ($plan['name'] ?? '');

                if ($name === '') {
                    return [];
                }

                return [$name => $this->planLabel($plan)];
            })
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function templates(bool $fresh = false): array
    {
        return $this->rememberCatalog('templates', $fresh, function (): array {
            $response = $this->client->get('/storage/template');

            if ($response->failed()) {
                return [];
            }

            return collect($this->items(Arr::get($response->json(), 'storages.storage')))
                ->filter(function (array $template): bool {
                    return ($template['type'] ?? null) === 'template'
                        && (($template['state'] ?? 'online') === 'online');
                })
                ->sortBy(fn (array $template): string => mb_strtolower((string) ($template['title'] ?? '')))
                ->values()
                ->all();
        });
    }

    /**
     * @return array<string, string>
     */
    public function templateOptions(): array
    {
        return collect($this->templates())
            ->mapWithKeys(function (array $template): array {
                $uuid = (string) ($template['uuid'] ?? '');

                if ($uuid === '') {
                    return [];
                }

                $title = trim((string) ($template['title'] ?? 'Unnamed template'));
                $templateType = trim((string) ($template['template_type'] ?? ''));
                $suffix = $templateType !== '' ? sprintf(' [%s]', $templateType) : '';

                return [$uuid => $title.$suffix];
            })
            ->all();
    }

    public function preferredTemplateUuid(): ?string
    {
        $templates = $this->templates();

        foreach ([['ubuntu', '24.04'], ['ubuntu', '22.04'], ['ubuntu']] as $needles) {
            $match = collect($templates)->first(function (array $template) use ($needles): bool {
                $title = mb_strtolower((string) ($template['title'] ?? ''));

                foreach ($needles as $needle) {
                    if (! str_contains($title, $needle)) {
                        return false;
                    }
                }

                return true;
            });

            if (is_array($match) && is_string($match['uuid'] ?? null) && $match['uuid'] !== '') {
                return $match['uuid'];
            }
        }

        $first = $templates[0]['uuid'] ?? null;

        return is_string($first) && $first !== '' ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    public function planLabel(array $plan): string
    {
        $name = (string) ($plan['name'] ?? 'Unknown');
        $cores = (int) ($plan['core_number'] ?? 0);
        $memoryMb = (int) ($plan['memory_amount'] ?? 0);
        $storageGb = (int) ($plan['storage_size'] ?? 0);

        $parts = [$name];

        if ($cores > 0) {
            $parts[] = sprintf('%d vCPU', $cores);
        }

        if ($memoryMb > 0) {
            $parts[] = sprintf('%s GB RAM', rtrim(rtrim(number_format($memoryMb / 1024, 1, '.', ''), '0'), '.'));
        }

        if ($storageGb > 0) {
            $parts[] = sprintf('%d GB disk', $storageGb);
        }

        return implode(' | ', $parts);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rememberCatalog(string $segment, bool $fresh, callable $resolver): array
    {
        try {
            $credential = $this->credentialResolver->active('upcloud');
        } catch (ProvisioningException) {
            return [];
        }

        $cacheKey = sprintf('nodepilot.upcloud.%s.%d', $segment, $credential->getKey());

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        /** @var list<array<string, mixed>> $catalog */
        $catalog = Cache::remember($cacheKey, now()->addMinutes(2), $resolver);

        return $catalog;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        if (Arr::isAssoc($value)) {
            return [$value];
        }

        return array_values(array_filter($value, 'is_array'));
    }
}
