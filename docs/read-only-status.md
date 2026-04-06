# Read-Only SSH Status Collection

## Purpose

Nodepilot uses a dedicated read-only SSH probe to collect a baseline Linux status snapshot without allowing arbitrary remote shell input.
This issue introduces the command shape, parsing rules, and structured result object. Persistence is handled later.

## Read-Only Command Profile

The current status probe runs a fixed shell script over SSH that executes these read-only commands:

- `cat /etc/os-release`
- `uname -r`
- `cat /proc/uptime`
- `cat /proc/loadavg`
- `free -m`
- `df -kP /`

The script emits named sections so the parser can validate and decode each payload explicitly.

## Parsed Output Shape

The current parser returns a structured status object with these fields:

| Field | Type | Source |
| --- | --- | --- |
| `os_name` | string | `PRETTY_NAME` or `NAME` from `/etc/os-release` |
| `os_version` | string nullable | `VERSION_ID` from `/etc/os-release` |
| `kernel_version` | string | `uname -r` |
| `uptime_seconds` | integer | first value from `/proc/uptime` |
| `cpu_load_1` | float | first value from `/proc/loadavg` |
| `cpu_load_5` | float | second value from `/proc/loadavg` |
| `cpu_load_15` | float | third value from `/proc/loadavg` |
| `memory_total_mb` | integer | `Mem:` total from `free -m` |
| `memory_used_mb` | integer | `Mem:` used from `free -m` |
| `disk_total_kb` | integer | total blocks for `/` from `df -kP /` |
| `disk_used_kb` | integer | used blocks for `/` from `df -kP /` |
| `filesystem` | string | filesystem column for `/` |
| `mount_point` | string | mount point column for `/` |
| `docker_version` | string nullable | detected Docker server version when Docker is available |
| `docker_compose_version` | string nullable | detected Docker Compose version when available |

## Error Handling

The collection flow is explicit about failure cases:

- SSH command failures raise a collection exception with the remote error message when available
- missing probe sections are rejected instead of being silently ignored
- malformed memory, disk, uptime, or load-average output is rejected with a targeted parser exception

This is intentional so later persistence and UI work can distinguish transport failures from parsing failures.

## Current Boundaries

The status probe now also performs lightweight Docker capability detection during the same `Test Connection` flow.
When Docker is available, the refresh flow updates `servers.has_docker` automatically based on the observed result.
The same refresh flow now also repopulates the latest known `container_snapshots` inventory for Docker-enabled servers and clears stale snapshot rows when Docker is no longer detected.

This issue does not yet:

- persist the parsed snapshot to `server_statuses`
- update `servers.last_status` or `servers.last_seen_at`
- expose a manual refresh action in Filament

Those behaviors will build on top of the current collector and parser in later issues.

## Follow-Up Integration

The collector is now used by a later refresh flow that:

- stores the parsed snapshot in `server_statuses`
- updates `servers.last_status` and `servers.last_seen_at`
- refreshes the latest known Docker container snapshots when Docker is available
- exposes a `Test Connection` action on the server view page

The collector itself remains intentionally focused on transport plus parsing so the refresh orchestration can be reused from both synchronous UI actions and queueable jobs.