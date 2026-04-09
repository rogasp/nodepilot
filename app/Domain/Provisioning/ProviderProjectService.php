<?php

namespace App\Domain\Provisioning;

interface ProviderProjectService
{
    public function key(): string;

    public function deleteServer(string $serverId): void;

    /**
     * @return array<string, mixed>
     */
    public function clearNodepilotLabels(string $serverId): array;
}