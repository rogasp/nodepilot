# Docker Container Snapshots

## Purpose

Nodepilot can now collect a read-only inventory of Docker containers from Docker-enabled servers and persist the latest known snapshot in the application database.
This provides a stable base for later Compose-aware linking and operational actions.

## Collection Flow

The current collection flow is:

1. `ReadOnlyDockerContainerSnapshotCommand` runs `docker ps -a --no-trunc --format {{json .}}` over SSH.
2. `ReadOnlyDockerContainerSnapshotCollector` executes the probe through `SshExecutionService`, so the run is audited.
3. `ReadOnlyDockerContainerSnapshotParser` decodes each JSON line into structured container snapshot data.
4. `DockerContainerSnapshotStore` replaces the previously stored rows for the server with the latest known set.

The collection is intentionally limited to servers where `has_docker` is already true.

## Stored Fields

The `container_snapshots` table currently stores:

| Field | Type | Purpose |
| --- | --- | --- |
| `server_id` | foreign key | Owning server inventory record |
| `docker_project_id` | unsigned bigint, nullable | Reserved for later linking to registered Compose projects |
| `container_name` | string | Docker container name |
| `container_id` | string | Full container identifier from `docker ps --no-trunc` |
| `image` | string | Container image reference |
| `state` | string | Docker-reported lifecycle state |
| `status_text` | string | Human-readable Docker status text |
| `ports_json` | JSON, nullable | Normalized list of exposed port mappings |
| `collected_at` | timestamp | When the current snapshot set was collected |

## Current Storage Strategy

Container snapshots are treated as the latest known inventory for a server, not as an accumulating history table.
Each new collection replaces the existing rows for that server.

This keeps the current behavior simple and makes it possible to represent an empty container set by clearing stale rows.
Because the inventory now comes from `docker ps -a`, stopped containers remain in the latest known snapshot set and can still be targeted by whitelist-based `start` actions after a refresh.

## Current Limitations

This issue does not yet:

- surface container snapshots in Filament
- infer links from container snapshots to `docker_projects` automatically
- collect Compose metadata beyond the future-ready `docker_project_id` column
- expose manual container refresh actions in the UI

Those behaviors will be layered on in the later Docker issues.