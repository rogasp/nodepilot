# Hybrid Transport Model

## Summary

Nodepilot now treats SSH as the mandatory baseline transport.
That is true even if selected workflows later gain a second transport for better freshness or efficiency.
The target shape is not SSH-only forever, but a hybrid model where SSH remains permanent and an agent can be introduced where it adds clear operational value.

## Rules

The transport model follows these rules:

- SSH is always required for bootstrap and first contact with a server
- SSH remains available for setup, script execution, installation, and break-glass operations
- transport choice happens behind the typed command boundary, not in the UI
- every execution path continues to flow through the same audit lifecycle
- optimized transports may be added per workflow later, but they do not remove the SSH path

This is meant to preserve optionality, not to bias the product away from an agent.

## Current Implementation

The application still depends on `SshExecutionService` and `SshCommandRunner`.
The concrete binding now routes through a hybrid runner that resolves transport preference per command capability and always includes SSH as the baseline fallback.

Current command capabilities are still mapped to SSH only:

- `server_status`
- `docker_container_inventory`
- `docker_container_logs`
- `docker_container_action`

This means there is no behavior change for existing servers today.
The point of the hybrid layer is to make future telemetry-specific or event-driven transports possible without changing Filament resources, jobs, or audit semantics.

## Why This Shape

This preserves the product requirement that SSH must always exist for:

- provisioning follow-up after a server is created
- bootstrap preparation and script execution
- package installation and host setup
- fallback access when an optimized transport is unavailable

At the same time, it allows future work to target a narrower problem such as higher-frequency CPU and memory telemetry without replacing the full SSH control plane.
That is expected to be the first area where an agent could become the better transport.