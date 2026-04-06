# Authorization Model

## Purpose

Nodepilot v1 uses a deliberately small authorization model.
The goal is to separate read-only access from privileged management actions without introducing unnecessary complexity too early.

## Roles

The application currently supports two roles:

| Role | Purpose |
| --- | --- |
| `admin` | Can manage inventory and execute privileged server-related actions |
| `viewer` | Can inspect data but cannot change inventory or execute privileged actions |

New users default to the `viewer` role unless explicitly assigned otherwise.

## Current Authorization Rules

For the `Server` domain:

- `viewer` can view the server list
- `viewer` can view individual server records
- `viewer` cannot create server records
- `viewer` cannot update server records
- `viewer` cannot delete server records
- `viewer` cannot execute privileged server actions
- `admin` can view and manage server records
- `admin` can execute privileged server actions

For the `SSH key` domain:

- only `admin` can view managed SSH keys
- only `admin` can create or update managed SSH keys
- `viewer` has no direct access to SSH key inventory

## Implementation Notes

- Role information is stored on the `users.role` column.
- The `App\Policies\ServerPolicy` policy is registered through `AppServiceProvider`.
- The custom `manageActions` ability exists so later Docker and status actions can be restricted without redefining the authorization model.

## Role Assignment

Role assignment is currently expected to happen through application code, seeders, or administrative maintenance tasks.
Later issues can introduce a dedicated user management flow in the UI if needed.

## Future Extensions

This model is intentionally small for v1.
If the project later needs more granular permissions, the next step should be to extend the policy surface first and only then consider a more detailed permission system.
