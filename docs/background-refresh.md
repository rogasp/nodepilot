# Background Refresh

## Purpose

Nodepilot now has a scheduler-driven background refresh path for active servers.
This keeps the operator view reasonably current without depending entirely on manual `Test Connection` runs.

## Current Implementation

The first implementation is intentionally conservative.

It works like this:

1. A scheduled command dispatches refresh jobs for active servers.
2. Each job reuses the existing `RefreshServerStatusService` flow.
3. If Docker is detected during that refresh, the latest `container_snapshots` set is also refreshed.
4. The jobs are system-initiated, so resulting `server_actions` rows keep `user_id = null`.

This means the background path currently uses the existing full refresh flow rather than already-separated profile-specific probe commands.

## Current Cadence

The initial scheduler cadence is:

- every `5 minutes`

That is a deliberate compromise:

- frequent enough to keep a small fleet from feeling stale
- conservative enough for the current shared full-probe implementation
- simple to reason about until profile-specific background jobs are introduced

## Why The Cadence Is Conservative

The profile design work recommends separate runtime, inventory, and capability refresh paths.
However, the current implementation still uses the existing combined refresh service.

Until those command boundaries are split further, a shared `5 minute` cadence is the safer operational starting point.

## Queue Safety

Background refresh uses queue jobs and adds a uniqueness lock per server.
That prevents the same server from accumulating overlapping status refresh jobs in the queue when scheduler runs happen faster than the fleet can drain.

The current uniqueness scope is:

- one queued or running `RefreshServerStatusJob` per server at a time

## Operator-Facing Behavior

Background refresh does not replace manual refresh.

`Test Connection` remains the explicit full operator-triggered probe and is still the correct tool when an operator wants an immediate verification run.

The existing freshness indicators in the UI continue to reflect the latest collected snapshot, so stale data remains visible when background refresh stops running or falls behind.

## Operational Requirements

For background refresh to work in production, the application must run both:

- a Laravel queue worker
- the Laravel scheduler

Typical examples:

```bash
php artisan queue:work
php artisan schedule:run
```

The exact production process model is deployment-specific, but both responsibilities must exist.

## Local Sail Behavior

The local Sail stack now includes dedicated long-running services for both responsibilities:

- `queue` runs `php artisan queue:work --sleep=1 --tries=1 --timeout=0`
- `scheduler` runs `php artisan schedule:work --no-interaction`

That means `./vendor/bin/sail up -d` is enough to keep background refresh advancing locally, as long as the containers are actually up.

## Next Step

This is the first background refresh implementation, not the end state.

The intended next refinement is to move from the shared full refresh job toward the documented refresh profiles:

- faster runtime cadence
- slower Docker inventory cadence
- slow capability/version cadence

That later split should build on the current scheduler path rather than replace it entirely.