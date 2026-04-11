<?php

namespace App\Domain\Provisioning;

class UpCloudLabelBuilder
{
    /**
     * @return list<string>
     */
    public function nodepilotLabelKeys(): array
    {
        return [
            'managed-by',
            'nodepilot-slug',
            'nodepilot-environment',
        ];
    }

    /**
     * @return list<array{key:string, value:string}>
     */
    public function nodepilotLabels(string $slug, string $environment): array
    {
        return array_values(array_filter([
            $this->labelBlock('managed-by', 'nodepilot'),
            $this->labelBlock('nodepilot-slug', $this->sanitizeProviderLabelValue($slug)),
            $this->labelBlock('nodepilot-environment', $this->sanitizeProviderLabelValue($environment)),
        ]));
    }

    /**
     * @param  array<string, string>  $labels
     * @return list<array{key:string, value:string}>
     */
    public function labelBlocks(array $labels): array
    {
        ksort($labels);

        return array_values(array_filter(array_map(
            fn (string $key, string $value): ?array => $this->labelBlock($key, $value),
            array_keys($labels),
            array_values($labels),
        )));
    }

    /**
     * @param  array<string, mixed>  $labels
     * @return array<string, string>
     */
    public function removeNodepilotLabels(array $labels): array
    {
        $cleaned = [];

        foreach ($labels as $key => $value) {
            if (! is_string($key) || in_array($key, $this->nodepilotLabelKeys(), true)) {
                continue;
            }

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $cleaned[$key] = trim($value);
        }

        ksort($cleaned);

        return $cleaned;
    }

    private function labelBlock(string $key, ?string $value): ?array
    {
        $key = trim($key);
        $value = is_string($value) ? trim($value) : null;

        if ($key === '' || $value === null || $value === '') {
            return null;
        }

        return [
            'key' => $key,
            'value' => $value,
        ];
    }

    private function sanitizeProviderLabelValue(string $value): ?string
    {
        $normalized = strtolower(trim($value));
        $normalized = preg_replace('/[^a-z0-9.-]+/', '-', $normalized) ?? '';
        $normalized = trim($normalized, '-.');

        if ($normalized === '') {
            return null;
        }

        return substr($normalized, 0, 63);
    }
}
