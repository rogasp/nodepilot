# Operational Decisions: 2026-04

## Purpose

This document records important operational decisions, scope adjustments, and process lessons from the April 2026 debugging and hardening work.
It exists so future work can stay deliberate instead of re-discovering context through chat history.

## Decisions Recorded

### 1. All project test runs must go through Sail

Decision:

- run project tests through Laravel Sail only

Reason:

- local host PHP and extension state must not drift from the application runtime used by Nodepilot

Operational rule:

```bash
./vendor/bin/sail artisan test
```

## 2. Managed SSH host keys are application state and must be cleaned up explicitly

Decision:

- Nodepilot treats `storage/app/private/ssh/known_hosts` as managed application state
- server deletion now performs best-effort cleanup of that managed `known_hosts` entry

Reason:

- recycled IP addresses caused `REMOTE HOST IDENTIFICATION HAS CHANGED!`
- deleting a server record without cleaning its managed host key leaves stale trust state behind

Consequence:

- host-key mismatches are now expected to be handled in two ways:
  - automatically on server delete
  - manually with `ssh-keygen -R <host>` when an active server is reassigned a recycled IP

## 3. Full SSH-backed background refresh is intentionally slower now

Decision:

- `nodepilot:dispatch-background-refresh` runs every 15 minutes
- `nodepilot:dispatch-runtime-telemetry-refresh` remains every 1 minute

Reason:

- push telemetry already provides frequent lightweight runtime data
- the broader SSH-backed lane was causing unnecessary control-plane churn

Consequence:

- broader status changes may appear less quickly unless an operator triggers `Test Connection`
- queue heartbeat freshness must be interpreted differently when the queue is idle

## 4. Queue heartbeat thresholds were not changed during the cadence reduction

Decision:

- keep queue heartbeat threshold at 120 seconds
- keep scheduler heartbeat threshold at 90 seconds
- improve idle queue messaging instead of immediately retuning thresholds

Reason:

- the first goal was to remove misleading UI behavior, not to re-tune every monitor threshold without observation time

Consequence:

- the operations view should show an idle queue as idle rather than implying a stuck worker
- threshold changes should only happen after observing the new 15-minute SSH cadence in normal use

## 5. Push-agent installation may include package upgrade, so install timeout must reflect that

Decision:

- automatic and manual push-agent installation can run `apt-get update` and `apt-get upgrade`
- install timeout is longer when package upgrade is enabled

Reason:

- a 120 second SSH process timeout was too short for package upgrade flows
- the installation failure was timeout-related even though SSH connectivity itself was healthy

Consequence:

- package-upgrade installs are slower but much less likely to fail prematurely

## 6. Jobs targeting deleted or inactive servers must fail closed without noisy retries

Decision:

- relevant queued jobs use `deleteWhenMissingModels = true`
- relevant queued jobs no-op when the target server is inactive

Reason:

- when inventory changes overlap with queued refresh/install work, the queue should not keep acting on stale server records

Consequence:

- background jobs are less likely to create confusing noise after a server is deleted or deactivated

## 7. Failed-job history is operationally useful, but it must be easy to clear after triage

Decision:

- the operations UI includes a `Clear Failed` action

Reason:

- historical failed jobs were being mistaken for current live queue activity

Consequence:

- operators can keep failure history meaningful instead of letting old incidents distort the current state

## Process Deviations And Lessons

### What went wrong in the workflow

- several operational concerns were debugged in parallel
- decisions were made correctly, but some were only captured in chat until after the fact
- UI symptoms, runtime incidents, and product decisions started to overlap in one stream

### What to do next time

When an operational thread starts branching, explicitly lock the work into this order:

1. identify the active symptom
2. prove the current root cause with one concrete check
3. fix only that root cause
4. verify the fix in the live path
5. document the decision if the fix changes product behavior or operator expectations
6. only then move to the next symptom

### Guardrails for future work

- do not mix incident response, product design, and cleanup work unless the ordering is explicit
- when a runtime fix becomes a product rule, add it to `docs/` before moving on
- when a change affects operations visibility, capture both the implementation and the interpretation rule
- prefer a short decision log entry over relying on chat history

## Current Baseline After These Decisions

- tests run through Sail
- stale managed SSH host keys are cleaned on delete
- recycled active IPs may still require manual `known_hosts` cleanup
- full SSH refresh runs every 15 minutes
- runtime telemetry refresh remains every 1 minute
- idle queue messaging is preferred over immediate heartbeat threshold retuning
- push-agent install timeout is longer when package upgrade is enabled
