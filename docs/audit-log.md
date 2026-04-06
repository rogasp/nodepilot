# Audit Log Foundation

## Purpose

The `server_actions` table stores the lifecycle of privileged and operational actions executed against managed servers.
It is the foundation for traceability, debugging, and later operator-facing action history views.

## Stored Data

| Field | Type | Purpose |
| --- | --- | --- |
| `id` | bigint | Primary key |
| `server_id` | foreign key | Server the action was executed against |
| `user_id` | nullable foreign key | User who initiated the action, when available |
| `action_type` | string | Stable action identifier such as `server.refresh_status` |
| `target_type` | string | Domain target category such as `server`, `container`, or `compose_project` |
| `target_name` | string | Human-readable target identifier |
| `parameters_json` | json, nullable | Serialized action parameters |
| `status` | string | Action lifecycle status |
| `output_text` | text, nullable | Short success or command output summary |
| `error_text` | text, nullable | Short failure summary |
| `started_at` | timestamp, nullable | When execution started |
| `finished_at` | timestamp, nullable | When execution finished |
| `created_at` / `updated_at` | timestamps | Standard Laravel timestamps |

## Status Lifecycle

The current model supports these statuses:

- `pending`
- `running`
- `succeeded`
- `failed`

The initial logging service currently starts actions in the `running` state and can transition them to either `succeeded` or `failed`.
The `pending` status exists so queued or deferred actions can use the same model later without changing the schema.

## Service Entry Point

`App\Domain\Actions\AuditLogService` is the current write entry point.
It provides a thin application-facing API for:

- starting an action log entry
- marking an action as succeeded
- marking an action as failed

This keeps future server and Docker services from directly managing audit log persistence details.

## Design Notes

- `user_id` is nullable so system-initiated actions can still be recorded.
- `parameters_json` is intentionally flexible because different action types will need different payloads.
- `output_text` and `error_text` are intentionally short-form fields for operator context, not full log archives.
- `target_type` and `target_name` allow one table to support server, container, and compose actions without schema churn.

## Current Operator Surface

The server view now consumes recent `server_actions` rows directly in its `Action History` tab.
That operator-facing view is intentionally scoped to the current server and emphasizes:

- recent action type and target context
- visual status distinction for succeeded, failed, and running work
- initiating user versus system-initiated background activity
- a compact overview first, with full `error_text` and `output_text` available through the per-action `View` drilldown
