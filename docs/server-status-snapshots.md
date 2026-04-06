# Server Status Snapshots

## Purpose

Nodepilot persists normalized status snapshots separately from the `servers` inventory table.
This keeps machine observations historical and queryable without overloading the server record itself.

## Schema

The `server_statuses` table currently stores:

| Field | Type | Purpose |
| --- | --- | --- |
| `server_id` | foreign key | Owning server inventory record |
| `os_name` | string | Human-readable OS name from the status probe |
| `os_version` | string, nullable | Version identifier from the status probe |
| `kernel_version` | string | Kernel version |
| `uptime_seconds` | unsigned bigint | Reported uptime in seconds |
| `cpu_load_1` | decimal | 1-minute load average |
| `cpu_load_5` | decimal | 5-minute load average |
| `cpu_load_15` | decimal | 15-minute load average |
| `memory_total_mb` | unsigned integer | Total memory in MB |
| `memory_used_mb` | unsigned integer | Used memory in MB |
| `disk_total_kb` | unsigned bigint | Total capacity for the root filesystem in KB |
| `disk_used_kb` | unsigned bigint | Used capacity for the root filesystem in KB |
| `filesystem` | string | Root filesystem name |
| `mount_point` | string | Mount point used for the disk snapshot |
| `docker_version` | string, nullable | Reserved for later Docker-aware status enrichment |
| `docker_compose_version` | string, nullable | Reserved for later Compose-aware status enrichment |
| `collected_at` | timestamp | When the snapshot was collected |

## Relationships

The `Server` model now exposes:

- `statuses()` for the full snapshot history
- `latestStatusSnapshot()` for the most recent collected snapshot by `collected_at`

This keeps later presentation work simple while preserving full history.

## Storage Strategy

Snapshots are currently stored through `ServerStatusSnapshotStore`.
It accepts a `ServerStatusData` value object and writes a normalized snapshot row with the current `collected_at` timestamp.

The store deliberately does not yet:

- update `servers.last_seen_at`
- update `servers.last_status`
- calculate Docker-specific fields

Those behaviors will be layered on later when refresh actions and UI presentation are implemented.