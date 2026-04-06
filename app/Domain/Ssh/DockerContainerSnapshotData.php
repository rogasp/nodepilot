<?php

namespace App\Domain\Ssh;

final readonly class DockerContainerSnapshotData
{
    /**
     * @param  list<string>  $ports
     */
    public function __construct(
        public string $containerName,
        public string $containerId,
        public string $image,
        public string $state,
        public string $statusText,
        public array $ports = [],
    ) {}

    /**
     * @return array<string, int|string|array<string>|null>
     */
    public function toArray(): array
    {
        return [
            'docker_project_id' => null,
            'container_name' => $this->containerName,
            'container_id' => $this->containerId,
            'image' => $this->image,
            'state' => $this->state,
            'status_text' => $this->statusText,
            'ports_json' => $this->ports,
        ];
    }
}
