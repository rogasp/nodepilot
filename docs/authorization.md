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

Nodepilot v1 now uses a deliberately controlled onboarding model:

- the first admin is created through the `nodepilot:create-initial-admin` Artisan command when the instance has no users
- open public self-registration is not the default production model
- after the first admin exists, additional users are created by an authenticated admin through the Nodepilot UI

This keeps the initial release controlled and avoids treating a server operations panel like a public self-service signup surface.

## User Management And Recovery

Nodepilot v1 supports operator-managed account administration through the admin panel.

- only admins can manage user accounts through the UI
- accounts can be created, updated, activated, and deactivated without deleting the historical user record
- inactive users cannot access the admin panel even if they still know their password
- admins can reset another user's MFA secret and recovery codes for legitimate lockout recovery, which forces that user through MFA setup again at the next sign-in
- the panel prevents operators from removing the last active admin account, so there is always at least one active administrative recovery path
- the user model remains intentionally small for v1; more granular roles and rights are future work

## Public Versus Authenticated Surfaces

Nodepilot v1 keeps the public HTTP surface intentionally small.

- the public home page at `/` is informational only
- the admin login page is public so interactive users can start a session
- the password reset request page is public so signed-out users can recover access
- the password reset completion page is public only for callers presenting a valid reset token
- the runtime telemetry push ingest endpoint at `POST /api/servers/{server-slug}/runtime-telemetry` is intentionally not tied to a panel session, but it still requires the per-server bearer token and only accepts servers configured for push reporting
- all other `/admin/*` pages, resources, profile flows, and server management actions require an authenticated panel session
- required MFA setup only becomes usable after the user has completed the first-factor login step; guests are redirected back to the login flow

## Multi-Factor Authentication

Nodepilot v1 requires app-based multi-factor authentication for all interactive users in the admin panel.

- users sign in with their password first and are then redirected to the required MFA setup flow until they enable a TOTP authenticator app
- recovery codes are generated as part of setup and act as the supported break-glass path if the authenticator device is unavailable
- this keeps the first-login bootstrap simple while still ensuring the panel is not usable without a second factor after authentication

## Password Recovery

Nodepilot v1 supports password reset for panel users through the Filament authentication flow.

- signed-out users can request a reset link from the admin login screen
- reset tokens are stored in `password_reset_tokens` and are handled through Laravel's standard password broker
- once a password changes, existing authenticated panel sessions are rejected on the next request because the session password hash no longer matches
- production deployments must configure real mail delivery, including `MAIL_MAILER`, the chosen transport settings, and `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME`
- local development can continue to use the `log` mailer, but that is not a valid production recovery path

## Session Security

Nodepilot v1 keeps the panel authentication model simple, but the production expectations are now explicit:

- login attempts are rate limited by the Filament authentication flow
- the optional `remember me` flow remains available, but interactive users are still subject to MFA and panel access checks
- panel sessions keep the existing `120` minute idle timeout and do not expire solely because the browser window closes
- session payloads are encrypted by default and production deployments should serve the panel over HTTPS so secure session cookies can be enforced
- `SameSite=Lax` remains the default session cookie policy for the panel
- changing a password or email through the profile flow requires the current password
- password changes invalidate existing authenticated panel sessions on the next request because the session password hash no longer matches

## Future Extensions

This model is intentionally small for v1.
If the project later needs more granular permissions, the next step should be to extend the policy surface first and only then consider a more detailed permission system.
