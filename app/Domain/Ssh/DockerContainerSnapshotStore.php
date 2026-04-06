<?php

namespace App\Domain\Ssh;

use App\Models\ContainerSnapshot;
use App\Models\Server;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class DockerContainerSnapshotStore
{
    /**
     * @param  list<DockerContainerSnapshotData>  $snapshots
     * @return Collection<int, ContainerSnapshot>
     */
    public function replace(Server $server, array $snapshots): Collection
    {
        return DB::transaction(function () use ($server, $snapshots): Collection {
            $collectedAt = now();

            $server->containerSnapshots()->delete();

            if ($snapshots === []) {
                return new Collection;
            }

            $server->containerSnapshots()->createMany(array_map(
                static fn (DockerContainerSnapshotData $snapshot): array => [
                    ...$snapshot->toArray(),
                    'collected_at' => $collectedAt,
                ],
                $snapshots,
            ));

            return $server->containerSnapshots()->latest('id')->get()->reverse()->values();
        });
    }
}
