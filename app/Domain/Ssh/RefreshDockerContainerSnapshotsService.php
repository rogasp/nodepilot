<?php

namespace App\Domain\Ssh;

use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class RefreshDockerContainerSnapshotsService
{
    public function __construct(
        private readonly ReadOnlyDockerContainerSnapshotCollector $collector,
        private readonly DockerContainerSnapshotStore $store,
    ) {}

    /**
     * @return Collection<int, ContainerSnapshot>
     */
    public function refresh(Server $server, ?User $user = null): Collection
    {
        return $this->store->replace($server, $this->collector->collect($server, $user));
    }
}
