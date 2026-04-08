# Refresh Profiles

## Purpose

Nodepilot should not poll all server data at the same cadence.
Some fields are cheap and operationally time-sensitive, while others change rarely or are better refreshed only after explicit operator actions.

This document defines the intended refresh profile strategy for background collection.
It is a design target for later scheduler and job implementation work.

## Why Profiles Exist

The current manual `Test Connection` path runs a broad probe and then refreshes Docker container inventory.
That is useful for diagnostics, but a background scheduler should optimize for:

- fresh operator-relevant runtime signals
- bounded load on managed servers
- bounded queue load in the Nodepilot application
- clean reuse of the current transport abstraction

The first live measurement run on `WWW Test 1` showed roughly `~1s` wall-clock timing for both the current status probe and Docker inventory.
That is acceptable for a very small fleet, but it is still not a good reason to poll low-change fields as often as runtime metrics.

## Profile Overview

Nodepilot should use three collection profiles plus one manual full probe.

### 1. Fast Runtime Profile

Purpose:
Keep the server view operationally fresh for the metrics an operator expects to change frequently.

Recommended starting cadence:
- every `1 minute` on a very small fleet when using the lightweight runtime-only probe
- relax to every `5 minutes` if queue pressure or host latency grows

Fields in this profile:
- `servers.last_seen_at`
- `servers.last_status`
- `server_statuses.uptime_seconds`
- `server_statuses.cpu_load_1`
- `server_statuses.cpu_load_5`
- `server_statuses.cpu_load_15`
- `server_statuses.memory_total_mb`
- `server_statuses.memory_used_mb`
- `server_statuses.disk_total_kb`
- `server_statuses.disk_used_kb`
- `server_statuses.filesystem`
- `server_statuses.mount_point`

Why these belong here:
- they are cheap to collect from `/proc`, `free`, and `df`
- they support the most time-sensitive operator questions
- they are the fields that make the dashboard feel alive

Current implementation status:
- implemented as a separate `nodepilot:dispatch-runtime-telemetry-refresh` scheduler path
- backed by `RefreshRuntimeTelemetryJob`
- stores a fresh runtime snapshot while carrying forward the last known low-change metadata from the latest full snapshot

### 2. Inventory Profile

Purpose:
Refresh Docker runtime inventory without trying to mirror every small server change in near real time.

Recommended starting cadence:
- every `10 minutes`
- tighten only after repeated measurement across real servers shows it is worthwhile

Fields and data in this profile:
- `container_snapshots.*`
- `container_snapshots.collected_at`

Why this belongs here:
- container inventory is operationally useful, but less urgent than uptime/load/memory/disk
- hosts with more containers are more likely to make this probe comparatively heavier
- many inventory changes also follow explicit user actions, and those paths already refresh snapshots immediately after a container action

Important note:
For the current codebase, the inventory profile should continue using `docker ps -a` so stopped containers remain actionable after refresh.

### 3. Capability Profile

Purpose:
Refresh low-change server and Docker metadata that almost never needs minute-level polling.

Recommended starting cadence:
- every `60 minutes`
- also refresh on manual `Test Connection`

Fields in this profile:
- `server_statuses.os_name`
- `server_statuses.os_version`
- `server_statuses.kernel_version`
- `server_statuses.docker_version`
- `server_statuses.docker_compose_version`
- `servers.has_docker`

Why this belongs here:
- OS, kernel, and version metadata changes infrequently
- capability detection is important, but not on a near-real-time cadence
- keeping this slower reduces unnecessary Docker version checks on managed servers

### 4. Manual Full Probe

Purpose:
Give the operator an explicit "refresh everything now" action for diagnostics and immediate verification.

Current mapping:
- `Test Connection`

The manual full probe should continue to:
- run the widest supported read-only status collection
- refresh capability fields
- refresh Docker container inventory when Docker is detected
- clear stale Docker snapshot rows when Docker is no longer detected

This path stays intentionally broader than background polling.

## What Should Not Be Polled In Background

These should remain on-demand only:

- bounded Docker log reads
- container actions (`start`, `stop`, `restart`)
- future Compose pull/restart/deploy actions

The reasons are simple:
- they are action-oriented, not state-oriented
- they are more expensive or less predictable than status reads
- they already fit the explicit audit trail model better as operator-driven events

## Scheduling Principles

When the scheduler work is implemented, it should follow these rules:

1. Do not allow overlapping refreshes for the same `server + profile` pair.
2. Do not allow different SSH-backed background profiles to execute concurrently against the same server unless the transport has been proven safe for that concurrency.
3. Stagger runs across servers so the fleet does not spike at the same second.
4. Record system-initiated background refreshes in `server_actions` with `user_id = null`.
5. Keep manual operator refresh available even when scheduled refresh exists.
6. Revisit cadences using the measurement command whenever the fleet shape changes.

## Mapping From Current Code

The current implementation still bundles base status collection and Docker-related enrichment in one refresh path.
That is acceptable for the current v1 state, but the next scheduler implementation should move toward profile-specific command boundaries.

The intended future direction is:

- runtime probe command: only cheap runtime fields
- inventory probe command: Docker container inventory
- capability probe command: OS/kernel/Docker/Compose metadata
- manual full probe: compose the above into one operator-triggered flow

This keeps the current `SshCommandRunner` abstraction intact and also makes a later agent-based transport easier to introduce without changing UI semantics.

## Initial Recommendation

Use this as the starting plan for implementation:

1. Build scheduled refresh around the fast runtime profile first.
2. Add a slower Docker inventory schedule second.
3. Move capability/version checks to the slowest profile.
4. Keep `Test Connection` as the explicit full probe.

The first step is now in place.
That preserves operator value while keeping both remote load and implementation risk bounded.