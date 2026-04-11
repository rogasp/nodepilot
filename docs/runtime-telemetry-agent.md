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

When the monitored server can only reach Nodepilot through a special ingress path, set:

```text
NODEPILOT_RUNTIME_TELEMETRY_PUBLIC_URL=https://rogasp.ngrok.dev
```

This setting is intentionally separate from `APP_URL` so the agent can use a Contabo-only ingress URL without changing the rest of the application.

When the agent targets an `ngrok` hostname, it automatically sends an `ngrok-skip-browser-warning: true` header together with a dedicated `User-Agent` so that machine-to-machine push traffic is less likely to be blocked by the ingress layer.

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

The agent also reports diagnostic metadata together with the runtime sample, including:

- `agent_version`
- `settings_revision`
- `collection_duration_ms`
- `collection_complete`
- `collection_errors`
- `agent_control_state`
- `agent_previously_paused`

Nodepilot responds with the desired push-agent settings and a `settings_revision` hash so the agent can detect and apply updated polling behavior safely without a fresh SSH reinstall.

## Installable Agent Bundle

An installable agent bundle is included at `scripts/runtime-telemetry-agent/`.

The bundle contains:

- `nodepilot-runtime-telemetry-agent.py`
- `nodepilot-runtime-telemetry-agent.service`
- `install.sh`

The agent:

- reads uptime, load, memory, and disk directly from the local host
- POSTs a small JSON payload to the Nodepilot API
- authenticates with a bearer token
- reports an explicit agent version and collection diagnostics with each successful push
- uses local backoff when Nodepilot is unreachable or returns errors
- respects explicit `paused` and `stopped` control responses from Nodepilot
- caches Nodepilot-provided settings revisions under `/run/nodepilot-runtime-telemetry-agent/state.json`
- does not require the monitored server to expose a public listener

When Nodepilot is temporarily unavailable, the agent backs off locally instead of retrying at the full steady-state interval.
When Nodepilot explicitly pauses or stops push reporting for a server, the agent logs that control response and reduces its check-in frequency until the lifecycle is reset or resumes.

## Installation

### First-Time Bootstrap Over SSH As Root

If the monitored server does not already have a local Nodepilot checkout, the first installation can be bootstrapped directly from the Nodepilot UI over SSH as `root`.

The `Install Push Agent` action on the server view now:

- connects to the monitored server over the configured SSH access
- uploads the bundled agent files into `/tmp/nodepilot-runtime-telemetry-agent`
- runs `install.sh` on the monitored server

For newly provisioned provider-backed servers, Nodepilot now treats early SSH unavailability as expected bootstrap behavior for a bounded window.
When the server is still in `awaiting_ssh`, automatic bootstrap retries the install job up to 5 times before giving up quietly and marking the server as `bootstrap_pending` instead of recording a hard failed job immediately.
If that retry budget is exhausted, the operator can use the `Install Push Agent` action again once SSH is known to be ready.

This is intended as the temporary first-install path.
After that, the agent runs locally as the dedicated `nodepilot-agent` user.

From a checked-out Nodepilot repository on the monitored server, run:

```bash
sudo ./scripts/runtime-telemetry-agent/install.sh \
  --nodepilot-url https://nodepilot.example.com \
  --server-slug my-server \
  --token your-ingest-token \
  --interval 60
```

If you want the installer to refresh system packages first, pass:

```bash
--package-upgrade
```

This installer will:

- detect the Linux family from `/etc/os-release`
- support Debian/Ubuntu through `apt-get`
- support Fedora, Rocky, AlmaLinux, and other RHEL-compatible families through `dnf`
- support openSUSE and SUSE-style families through `zypper`
- create the `nodepilot-agent` system user if it does not exist
- install the Python agent to `/opt/nodepilot/bin/nodepilot-runtime-telemetry-agent.py`
- write the environment file to `/etc/nodepilot/runtime-telemetry-agent.env`
- install `nodepilot-runtime-telemetry-agent.service`
- run `systemctl enable nodepilot-runtime-telemetry-agent.service`
- restart the existing service if it is already running so updated agent code and settings take effect immediately
- otherwise start the service for first-time installs

If the installer detects an unsupported Linux distribution, it fails early with a clear message instead of assuming Debian-style package and user-management behavior.

If you are using a restricted inbound path such as your current `ngrok` setup, that is fine.
The monitored server only needs outbound HTTPS access to the Nodepilot URL.

To inspect the running service:

```bash
systemctl status nodepilot-runtime-telemetry-agent.service
journalctl -u nodepilot-runtime-telemetry-agent.service -f
```

## Evaluation Goal

This prototype is successful only if it materially improves at least one of these areas:

- telemetry freshness at sub-minute cadence
- lower control-plane overhead than repeated SSH polling
- better scaling behavior as server count grows

If it does not improve those outcomes enough, Nodepilot should keep SSH as the active runtime telemetry transport and stop expanding the agent role.