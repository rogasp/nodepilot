# SSH Execution Abstraction

## Purpose

Nodepilot needs a transport layer for running a small set of SSH-backed operations without allowing arbitrary shell input from the UI.
This document describes the execution abstraction that sits between Filament resources and the concrete SSH transport.

## Design Goals

- keep Filament resources free of transport details
- allow only typed, whitelist-oriented commands
- make it possible to swap the transport later, for example to an agent-based model
- ensure every execution path can be audited consistently

## Current Flow

The current execution architecture is:

1. A service or job selects a concrete `SshCommand` implementation.
2. `SshExecutionService` creates the audit entry.
3. `SshCommandRunner` executes the command for the selected server.
4. `SshExecutionService` marks the audit log as succeeded or failed.

This keeps UI code out of the SSH transport and makes the command boundary explicit.

## Why There Is No Free-Form Command Input

The `SshCommandRunner` does not accept raw shell strings from Filament resources.
It only accepts objects implementing `SshCommand`.

That means the allowed SSH operations must be expressed as code-defined command types, for example:

- a read-only server status probe
- a Docker container restart
- a Docker Compose pull for a known project

If a command is not represented by a specific `SshCommand` implementation, it cannot be executed through the abstraction.

## Current Transport Implementation

The default binding uses `ProcessSshCommandRunner`, which:

- resolves the server connection details from the `servers` and `ssh_keys` records
- requires `ssh_key` authentication
- requires the SSH key to use the `system_path` storage driver
- manages a local `known_hosts` file for non-interactive host key trust-on-first-use
- executes the SSH call through the local `ssh` client in the application runtime

The process runner currently validates local misconfiguration eagerly, including:

- missing SSH key assignment
- inactive SSH keys
- unsupported storage drivers
- missing or unreadable private key files
- an unwritable SSH `known_hosts` file

## Host Key Behavior

The current SSH runner uses `StrictHostKeyChecking=accept-new` together with an application-managed `known_hosts` file under `storage/app/private/ssh/known_hosts`.

This means:

- first contact with a new host is accepted non-interactively and recorded locally
- subsequent connections still verify the stored host key
- unexpected host key changes fail closed instead of being ignored

## Future Transport Work

The abstraction is intentionally transport-agnostic at the interface level.
Later phases can replace the bound runner with another implementation, such as:

- an agent-based transport
- a secret-manager-backed SSH runner
- a hardened runtime wrapper around the system SSH client

See `docs/agent-transport-evaluation.md` for the current recommendation on when an agent is justified and how it should preserve the existing command boundary.
See `docs/hybrid-transport.md` for the current rule that SSH remains the mandatory bootstrap and fallback transport even if selected workflows later gain another transport.

The intent is a transport-neutral application core with a durable SSH path, not a permanent rejection of an agent.

The rest of the application should continue to depend on `SshCommandRunner` and `SshExecutionService`, not on `ProcessSshCommandRunner` directly.

## Current Limitations

This issue introduces the abstraction and audit integration only.
It does not yet define the production command set for:

- server status probes
- Docker inspection
- Docker Compose actions

Those concrete whitelist commands will be added by later issues.