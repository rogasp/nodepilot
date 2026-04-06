# Docker Container Logs

## Purpose

Nodepilot now supports a bounded, read-only Docker container log view for known containers.
This is intended for quick operator inspection, not for full log shipping or unrestricted terminal access.

## Safety Model

The current log view is restricted in four ways:

1. Only admin users may access container logs.
2. Only known container snapshots for the selected server may be targeted.
3. The command is fixed to a read-only `docker logs` probe.
4. Output is bounded to the last `200` lines and at most `12000` bytes.

There is no free-form container name input and no arbitrary Docker CLI access through the UI.

## Current Flow

The current implementation works like this:

1. The server view page links to a dedicated `Container Logs` page for Docker-enabled servers.
2. The operator selects one known container snapshot.
3. `ReadOnlyDockerContainerLogsService` validates that the target belongs to the selected server.
4. `SshExecutionService` executes the typed read-only Docker log command and records the access in the audit trail.
5. The page renders the bounded output in a read-only log panel.

## Current Limits

- Tail limit: `200` lines
- Output limit: `12000` bytes
- Timeout: `20` seconds

These limits are intentionally conservative to avoid turning the feature into an open-ended remote log console.

## Current Limitations

This issue does not yet:

- support full log download
- support live streaming or auto-refresh
- expose historical log sessions
- support stopped containers that have disappeared from the latest known snapshot inventory

Those behaviors can be layered on in later Docker issues.