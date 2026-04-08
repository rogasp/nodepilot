<?php

namespace App\Domain\Provisioning;

class HetznerServerLabelBuilder
{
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