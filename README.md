# Nodepilot

Nodepilot is an internal control panel for managing a small set of self-hosted Linux servers and Docker environments.

The v1 goal is to provide a secure, focused operator experience for:

- server inventory
- read-only server status
- Docker and Compose visibility
- a small set of whitelist-based actions
- complete audit logging

This project is intentionally not a general-purpose remote shell or a full Portainer replacement.

## Core Principles

- security-first design
- strict issue-driven delivery
- documentation as part of every deliverable
- automated verification through Laravel Sail

## Documentation

- Product plan: [docs/new-project.md](docs/new-project.md)
- Development workflow: [docs/development-workflow.md](docs/development-workflow.md)
- Private development tunnel: [docs/private-dev-tunnel.md](docs/private-dev-tunnel.md)
- V1 hardening and operations: [docs/v1-hardening-and-operations.md](docs/v1-hardening-and-operations.md)
- Server inventory model: [docs/server-inventory.md](docs/server-inventory.md)
- Authorization model: [docs/authorization.md](docs/authorization.md)
- Audit log foundation: [docs/audit-log.md](docs/audit-log.md)
- Server resource: [docs/server-resource.md](docs/server-resource.md)
- SSH key management: [docs/ssh-keys.md](docs/ssh-keys.md)
- SSH execution abstraction: [docs/ssh-execution.md](docs/ssh-execution.md)
- SSH probe measurement: [docs/ssh-probe-measurement.md](docs/ssh-probe-measurement.md)
- Background refresh: [docs/background-refresh.md](docs/background-refresh.md)
- Refresh profiles: [docs/refresh-profiles.md](docs/refresh-profiles.md)
- Runtime telemetry push prototype: [docs/runtime-telemetry-agent.md](docs/runtime-telemetry-agent.md)
- Read-only status collection: [docs/read-only-status.md](docs/read-only-status.md)
- Server status snapshots: [docs/server-status-snapshots.md](docs/server-status-snapshots.md)
- Docker container snapshots: [docs/docker-container-snapshots.md](docs/docker-container-snapshots.md)
- Docker Compose projects: [docs/docker-projects.md](docs/docker-projects.md)
- Docker container actions: [docs/docker-container-actions.md](docs/docker-container-actions.md)
- Docker container logs: [docs/docker-container-logs.md](docs/docker-container-logs.md)

## Local Development

Start the local environment with Sail:

```bash
./vendor/bin/sail up -d
```

This starts the web app together with dedicated `queue` and `scheduler` containers, so background refresh and other queued work continue running without manual terminal sessions.

Run the test suite with Sail:

```bash
./vendor/bin/sail artisan test --env=testing
```

Do not omit `--env=testing` in this repository.
That flag is required to force Laravel into the isolated testing environment instead of the local runtime configuration.

## Current Delivery Model

Work is planned and executed through GitHub issues.
Each issue must be implemented, documented, tested, pushed, and explicitly verified before it is closed.
