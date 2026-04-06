# Docker Container Actions

## Purpose

Nodepilot now supports a bounded set of Docker container actions for known containers.
The current v1 action set is intentionally limited to start, stop, and restart.

## Safety Model

The current action flow is restricted in three ways:

1. Only admin users may run container actions.
2. Only known container snapshots for the selected server may be targeted.
3. Only the whitelist operations `start`, `stop`, and `restart` are supported.

There is no free-form container name input and no arbitrary Docker CLI access through the UI.

## Current Flow

The current implementation works like this:

1. The server view page exposes per-container actions from the Docker container list.
2. The operator chooses one known container row and one allowed operation from that row's action menu.
3. The menu is state-aware: `Start` is disabled for already-running containers, and `Stop` is disabled for containers that are not currently running.
4. The same row menu can open a bounded log modal for the selected known container without leaving the server view.
5. `ExecuteDockerContainerActionService` validates the target against the server's current snapshot rows.
6. `SshExecutionService` executes the typed Docker command and records the full audit log lifecycle.
7. The latest known container snapshots are refreshed so the table reflects current runtime state.

## Current Action Set

The supported v1 operations are:

- `start`
- `stop`
- `restart`

All actions are executed as `docker container <operation> <container_name>` against the selected server.

## Current Limitations

This issue does not yet:

- support Docker Compose project-level actions
- support arbitrary Docker subcommands

Those behaviors will be layered on in later Docker issues.