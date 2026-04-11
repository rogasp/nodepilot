<?php

namespace App\Domain\Provisioning;

interface ProviderProjectService
{
    public function key(): string;

    /**
     * @return list<AdoptableServerData>
     */
    public function listServers(): array;

    /**
     * @return array<string, mixed>
     */
    public function fetchServerMetadata(string $serverId): array;

    public function startServer(string $serverId): void;

    public function stopServer(string $serverId): void;

    public function restartServer(string $serverId): void;

    public function deleteServer(string $serverId): void;

    /**
     * @return array<string, mixed>
     */
    public function clearNodepilotLabels(string $serverId): array;
}
