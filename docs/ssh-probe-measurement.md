# SSH Probe Measurement

## Purpose

Nodepilot should choose background refresh cadences from observed probe cost, not guesswork.
This document describes how to measure the current SSH-backed probe durations against real servers and how to interpret the results.

## Why Measure First

The current refresh path combines several kinds of work:

- lightweight runtime reads such as uptime, load, memory, and disk
- Docker capability detection during the status probe
- Docker container inventory collection through `docker ps -a`
- bounded log reads for on-demand operator inspection

These are not equally expensive and should not automatically share the same cadence.

## Measurement Command

Run the built-in measurement command against a real server record:

```bash
./vendor/bin/sail artisan nodepilot:measure-probes <server-id-or-slug> --iterations=5 --with-logs
```

The command:

1. runs the current read-only status probe repeatedly
2. runs Docker container inventory repeatedly for Docker-enabled servers
3. optionally samples bounded log reads against one known container snapshot
4. derives durations from `server_actions.started_at` and `server_actions.finished_at`, with wall-clock time as a fallback
5. prints per-iteration timings and a summary with median and p95 values

If audit timestamps are rounded to whole seconds on the current database/runtime path, the command falls back to wall-clock timings for cadence recommendations while still printing both values.

## What To Look For

Use the results to answer four questions:

1. Is the base status probe consistently fast enough for near-real-time refresh?
2. Is Docker inventory materially slower than the base status probe?
3. How much variance appears across repeated runs on the same host?
4. Do log reads confirm that some probe types should remain on-demand only?

## Starting Interpretation Rules

Use these as starting heuristics until the fleet grows or transport changes:

- If the status probe p95 stays below roughly `1500 ms`, a `1-5 minute` cadence is a reasonable starting point on a small fleet.
- If the status probe p95 lands closer to `2-5 seconds`, start around `5 minutes` and watch queue behavior before tightening.
- If Docker inventory median time is at least `2x` the base status median, split it into a slower inventory cadence instead of polling it with every runtime refresh.
- Keep bounded container log reads on-demand only.
- Move low-change fields such as OS release, kernel, Docker version, and Compose version into a slower profile even when runtime metrics are refreshed often.

## Recommended Direction After Measurement

The intended next design step is to split refresh into profiles:

- fast runtime profile: last-seen, uptime, load, memory, disk
- slower inventory profile: Docker container inventory
- slow capability profile: OS, kernel, Docker version, Compose version
- manual full probe: `Test Connection`

This keeps the current SSH transport viable for longer and creates a better evidence base for any later agent-based transport evaluation.

## Current Baseline Observation

Initial live measurement was run on `2026-04-06` against server `WWW Test 1` (`184.174.38.217`) with:

```bash
./vendor/bin/sail artisan nodepilot:measure-probes 2 --iterations=3 --with-logs
```

Observed timings on that host were roughly:

- status probe wall time: about `994-1096 ms`, median about `1015 ms`
- Docker inventory wall time: about `904-1012 ms`, median about `979 ms`
- bounded log read wall time: about `880-1137 ms`, median about `1042 ms`

Key takeaways from that first live run:

- status and Docker inventory were close enough that a shared cadence is plausible for a very small fleet
- bounded log reads still belong on-demand only
- the current audit timestamps were rounded to whole seconds during measurement, so cadence decisions should prefer the wall-clock values printed by the command until audit precision is improved

This is only a starting point, not a universal fleet-wide truth. Re-run the measurement command across additional hosts before locking in a final scheduler cadence.