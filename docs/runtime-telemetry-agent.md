# Runtime Telemetry Push Prototype

## Purpose

This prototype evaluates a push path for high-frequency runtime telemetry only.
It does not replace SSH.

SSH remains required for:

- first contact and bootstrap
- setup and scripted installation work
- break-glass fallback when the agent path is unavailable
- every broader workflow outside lightweight runtime telemetry

## Current Shape

Nodepilot exposes a runtime telemetry ingest endpoint.
The monitored server runs a lightweight client that POSTs telemetry into Nodepilot.

This keeps the prototype narrow:

- same parsed runtime telemetry fields
- no internet-exposed endpoint on the monitored server
- SSH remains the bootstrap, fallback, and action path

## Server Configuration

Each server now has optional runtime telemetry prototype settings:

- `Telemetry transport`: `SSH only` or `Push agent to Nodepilot`
- `Ingest token`: a bearer token used by the monitored server when it pushes runtime telemetry into Nodepilot

When the transport is left on `SSH only`, Nodepilot behaves exactly as before.

When the transport is switched to `Push agent to Nodepilot`, the monitored server should POST to:

```text
POST /api/servers/{server-slug}/runtime-telemetry
Authorization: Bearer {ingest-token}
```

The final URL is the Nodepilot base URL plus that path.

## Expected Push Payload

The monitored server must send a JSON object with these fields:

```json
{
  "uptime_seconds": 7123,
  "cpu_load_1": 0.15,
  "cpu_load_5": 0.22,
  "cpu_load_15": 0.31,
  "memory_total_mb": 15926,
  "memory_used_mb": 2483,
  "disk_total_kb": 51475008,
  "disk_used_kb": 12538880,
  "filesystem": "/dev/vda1",
  "mount_point": "/"
}
```

Additional fields are allowed, but Nodepilot currently ignores them.

## Reference Agent

A simple reference implementation is included at `docs/examples/runtime-telemetry-agent.py`.
It is intentionally minimal and should be treated as a prototype only.

The reference agent:

- reads uptime, load, memory, and disk directly from the local host
- POSTs a small JSON payload to the Nodepilot API
- authenticates with a bearer token
- does not require the monitored server to expose a public listener

## Evaluation Goal

This prototype is successful only if it materially improves at least one of these areas:

- telemetry freshness at sub-minute cadence
- lower control-plane overhead than repeated SSH polling
- better scaling behavior as server count grows

If it does not improve those outcomes enough, Nodepilot should keep SSH as the active runtime telemetry transport and stop expanding the agent role.