# V1 Hardening And Operations Guide

## Purpose

This guide summarizes the current v1 operating model for Nodepilot.
It is intended to help developers and operators understand how the project should be run locally, how managed SSH access is expected to work, and which security boundaries are intentional in the current implementation.

This document is operational guidance for the current codebase, not a future architecture proposal.

## Local Development

Nodepilot local development is expected to run through Laravel Sail.
Routine commands should be executed through Sail so the PHP, Composer, Node, and database tooling stays aligned with the project environment.

Common local commands:

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan test
./vendor/bin/sail composer test
./vendor/bin/sail npm install
./vendor/bin/sail npm run build
```

The Sail stack now starts dedicated `queue` and `scheduler` services alongside the web container so background refresh and other queued work keep running during local development.

Recommended local workflow:

1. Start Sail.
2. Apply migrations.
3. Run the relevant automated test scope before review.
4. Rebuild frontend assets when changing Filament or other frontend-facing UI.

## Frontend And Filament Assets

The admin panel now uses a dedicated Filament theme entrypoint in addition to the general application assets.

Current Vite inputs include:

- `resources/css/app.css`
- `resources/css/filament/admin/theme.css`
- `resources/js/app.js`

This matters because custom Filament resource pages may not render correctly unless the Filament theme asset is built.
If a custom admin page appears visually unstyled, rebuild the frontend assets through Sail before assuming the page markup is wrong.

## Managed SSH Key Model

Nodepilot does not expect operators to paste raw private keys into server forms.
Instead, the intended v1 model is:

1. Create a managed SSH key record in Nodepilot.
2. Let Nodepilot store the private key internally.
3. Copy the public key from the SSH key record.
4. Install that public key on the target server for the intended SSH user.
5. Assign the managed SSH key record to the server.

Current implementation boundaries:

- the database stores metadata, the public key, and a private key reference
- the database does not store plaintext private key material
- the current runtime SSH runner requires `ssh_key` authentication
- the current runtime SSH runner requires the `system_path` storage driver

## SSH Runtime Expectations

The current SSH transport uses the local system `ssh` client through the application runtime.
It is intentionally narrow and only executes typed `SshCommand` objects.

Current behavior:

- no free-form remote shell input from the UI
- no arbitrary command text accepted from Filament pages
- command execution is routed through `SshExecutionService`
- action lifecycle is recorded in `server_actions`

The SSH runner also manages host keys for non-interactive operation.

Current host key behavior:

- `StrictHostKeyChecking=accept-new`
- application-managed `known_hosts` file under `storage/app/private/ssh/known_hosts`
- first contact is accepted automatically and recorded locally
- later unexpected host key changes fail closed

## Restricted Server User Model

Nodepilot v1 assumes that each managed server is accessed through a deliberately chosen SSH user.
That user should be treated as an operational account for Nodepilot, not as a general-purpose shell account.

Current expectations for the remote account:

- the account already exists on the target server
- the account is configured for public key authentication
- the account has the minimal remote privileges needed for the intended v1 operations
- the account is reviewed per server or server group instead of being treated as an unrestricted global root login by default

The exact privilege setup is environment-specific, but the intended hardening direction is clear:

- prefer a dedicated operational user over ad hoc personal accounts
- prefer the narrowest practical permissions for the required Docker and read-only status operations
- avoid treating Nodepilot as a general remote administration shell

## Current Security Boundaries

The current application is deliberately restrictive.
Important v1 boundaries include:

- only `admin` users may manage inventory or run privileged actions
- `viewer` users can inspect data but cannot execute actions
- all remote activity is expressed as typed, code-defined commands
- Docker actions are limited to a whitelist
- Docker log viewing is read-only and bounded
- known container targeting is required for container actions and container log access
- server action execution is audited with user, action type, target, status, and bounded output context

These boundaries are part of the product shape, not accidental omissions.

## Current Docker Scope

The implemented Docker feature set is intentionally narrow.

Current v1 Docker capabilities:

- detect Docker and Docker Compose during status refresh
- collect latest-known container snapshots
- register Docker Compose projects
- run whitelist container actions: `start`, `stop`, `restart`
- view bounded recent container logs for known containers

Current Docker exclusions:

- arbitrary Docker subcommands
- free-form container name input
- full log download or streaming
- unrestricted shell access through Docker features

Operators should think of Nodepilot as a reviewed operations surface, not as a replacement for direct shell access when unusual recovery work is required.

## Operational Assumptions For V1

The current project assumes all of the following:

- the managed server inventory is small and curated
- operators understand which SSH user and key should be installed on each target host
- Docker-enabled servers are explicitly identified through refresh, not operator guesswork
- production runs a Laravel queue worker and scheduler when background refresh is enabled
- GitHub issues drive delivery, review, and closure
- user verification happens before issues are closed

The project is optimized for deliberate operational workflows rather than broad self-service automation.

## Recommended Operator Checklist

When onboarding a server into the current v1 system:

1. Create or select a managed SSH key.
2. Install the public key for the intended remote user.
3. Create the server record with the correct host, port, SSH user, and SSH key.
4. Run `Test Connection` from the server view.
5. Confirm that status data is collected successfully.
6. If Docker is present, confirm that container snapshots are populated.
7. Use bounded actions and log views only against known containers.

## When Something Looks Wrong

Useful first checks in the current setup:

- if UI styling looks broken on a Filament page, rebuild frontend assets through Sail
- if SSH fails immediately, verify the managed key path and target server public key installation
- if first contact works but later fails, inspect host key changes in the managed `known_hosts` flow
- if Docker actions are disabled, confirm that `Test Connection` has refreshed current container snapshots

## Relationship To Other Docs

This guide is a summary layer over the more focused documents in `docs/`.
For deeper implementation detail, also see:

- `docs/development-workflow.md`
- `docs/ssh-keys.md`
- `docs/ssh-execution.md`
- `docs/authorization.md`
- `docs/audit-log.md`
- `docs/read-only-status.md`
- `docs/docker-container-actions.md`
- `docs/docker-container-logs.md`