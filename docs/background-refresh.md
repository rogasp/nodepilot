# Background Refresh

## Purpose

Nodepilot now has a scheduler-driven background refresh path for active servers.
This keeps the operator view reasonably current without depending entirely on manual `Test Connection` runs.

## Current Implementation

The implementation now has two background refresh lanes.

It works like this:

1. A scheduled command dispatches lightweight runtime telemetry jobs for active servers.
2. A second scheduled command dispatches the broader status refresh jobs.
3. The runtime telemetry jobs refresh uptime, load, memory, and disk through a narrower probe.
4. The broader status jobs still reuse the existing `RefreshServerStatusService` flow.
5. If Docker is detected during the broader refresh, the latest `container_snapshots` set is also refreshed.
6. The jobs are system-initiated, so resulting `server_actions` rows keep `user_id = null`.

Push-enabled runtime telemetry servers are excluded from the SSH-backed runtime telemetry scheduler lane.
Those servers are expected to keep lightweight runtime fields fresh through the push ingest path instead of an extra SSH runtime probe.

This means Nodepilot now has an implemented fast runtime lane while broader inventory and capability fields still ride on the existing full refresh flow.

## Current Cadence

The current scheduler cadence is:

- every `1 minute` for lightweight runtime telemetry
- every `15 minutes` for the broader SSH-backed status refresh lane

That is a deliberate split:

- frequent enough to keep CPU, memory, uptime, and disk feeling alive
- conservative enough to avoid unnecessary SSH churn on hosts that already push lightweight runtime data
- simple to reason about while the slower inventory and capability paths are still being split further

## Why The Cadence Is Split

The profile design work recommends separate runtime, inventory, and capability refresh paths.
That split has now started, but only the runtime lane has been separated so far.

Until the remaining command boundaries are split further, the broader SSH-backed lane is intentionally slower than the lightweight runtime lane. Operators can still use `Test Connection` whenever they need an immediate full refresh outside the scheduled cadence.

## Queue Safety

Background refresh uses queue jobs and adds a uniqueness lock per server.
That prevents the same server from accumulating overlapping status refresh jobs in the queue when scheduler runs happen faster than the fleet can drain.

The current uniqueness scope is:

- one queued or running `RefreshServerStatusJob` per server at a time
- one queued or running `RefreshRuntimeTelemetryJob` per server at a time

Background refresh now also adds a shared execution lock per server across both job classes.
That means a runtime telemetry probe and a broader status probe can no longer open overlapping SSH sessions against the same host at the same time.

This change was added after investigating intermittent `kex_exchange_identification: read: Connection reset by peer` failures during background collection.
The most likely Nodepilot-side trigger was overlapping SSH connection churn against the same server:

- the runtime telemetry lane and the broader status lane run on overlapping cadences
- uniqueness was previously enforced only per job class, not across all SSH-backed refresh work for a server
- the broader status lane can also trigger a follow-up Docker inventory probe after the initial status probe succeeds

That does not prove every reset comes from Nodepilot alone, but it does make the application-side failure mode clear enough to address first.
If resets continue after this serialization, the remaining suspects are remote SSH limits, network behavior, or host-side resource pressure.

Background refresh now also applies bounded retry and backoff for known transient SSH transport failures.
The current retry policy is:

- retry only when the failure message matches a known transient SSH transport pattern such as connection reset, timeout, broken pipe, or banner exchange churn
- release the job back to the queue after `30 seconds` on the first transient failure
- release the job back to the queue after `120 seconds` on the second transient failure
- fail the job normally after that, or immediately for non-transient errors such as invalid probe output or missing key material

This keeps retry behavior explicit and bounded while still surfacing persistent or structural problems clearly in failed jobs and audit history.

When a broader status refresh succeeds but the follow-on Docker container inventory fails with a known transient SSH transport error, Nodepilot now keeps the server status refresh result, preserves the previously known container snapshot set, and avoids failing the whole refresh cycle on that transient Docker inventory read alone.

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
- both services now use `restart: unless-stopped` so they recover automatically if the worker process exits

That means `./vendor/bin/sail up -d` is enough to keep background refresh advancing locally, as long as the containers are actually up.

The admin dashboard now also includes an operations monitor that surfaces queue backlog, failed jobs, lock count, and recent scheduler / queue heartbeats so stalls are visible earlier.

That monitor now also derives two higher-level operator signals from those raw metrics:

- a `Background Refresh` state that distinguishes `Healthy`, `Degraded`, and `Stopped`
- a failed-job signal that distinguishes recent active failures from older historical residue

Queue metrics also distinguish between:

- ready jobs that can run immediately
- delayed jobs that are intentionally scheduled for a future `available_at`
- in-flight jobs that are currently reserved by a worker

The operations widget also shows a small live sample of ready jobs, delayed jobs, and failed jobs so operators can see the job type, related server, queue name, and timing metadata without dropping to SQL or the terminal.

Each list is height-limited and scrollable, and clicking a job opens a detail modal. Failed-job details include a one-click retry action that re-queues the failed job by UUID.

Queue and scheduler service cards also expose on-demand log visibility from `docker compose logs`, shown in a modal with fixed header/footer controls and a scrollable log body.

The refresh controls at the top of the operations widget now group polling interval, current refresh mode, and immediate actions more explicitly, with separate states for manual mode, auto paused, and auto running.

This makes it clearer when a simple worker restart is a reasonable first response and when deeper investigation is more appropriate.

That monitor also exposes one-click start, stop, and restart controls for the local `queue` and `scheduler` services when Docker Compose access is available from the app runtime.

## Next Step

This is the first background refresh implementation, not the end state.

The intended next refinement is to move from the shared full refresh job toward the documented refresh profiles:

- slower Docker inventory cadence
- slow capability/version cadence

The fast runtime cadence is now implemented first, which keeps the remaining roadmap focused on splitting inventory and capability refresh out of the broader status path.

That later split should build on the current scheduler path rather than replace it entirely.