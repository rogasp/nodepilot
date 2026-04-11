<?php

namespace App\Domain\Provisioning;

class HetznerServerLabelBuilder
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
     * @return array<string, string>
     */
    public function nodepilotLabels(string $slug, string $environment): array
    {
        return array_filter([
            'managed-by' => 'nodepilot',
            'nodepilot-slug' => $this->sanitizeProviderLabelValue($slug),
            'nodepilot-environment' => $this->sanitizeProviderLabelValue($environment),
        ], fn (?string $value): bool => is_string($value) && $value !== '');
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
