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

## Troubleshooting

When push telemetry stops arriving, separate the failure into one of these categories before changing the agent installation.

### ngrok Or Ingress Is Offline

If the monitored server receives an HTML error page from `ngrok` or the endpoint reports an `ERR_NGROK_3200` style error, the request is not reaching Nodepilot at all.

In that case:

- restore the `ngrok` tunnel or other ingress first
- keep the agent running; it will continue retrying with local backoff
- once ingress is back, the agent should resume pushing on its next retry window

### Ingress Is Up But Blocking The Client

If `ngrok` returns an error such as `403` while the tunnel itself is online, the monitored server is reaching the ingress layer but is not allowed through.

Common causes:

- the server public IP is missing from the ingress allow-list
- an ingress traffic policy limit or rule is invalid

Fix the ingress policy and then let the agent retry, or restart the service to force an immediate new attempt.

### Wrong URL, Wrong Slug, Or Wrong Endpoint

If the agent logs repeated `HTTP 404 Not Found`, the request is reaching an HTTP server but not the expected Nodepilot ingest resource.

Verify:

- `NODEPILOT_URL` points at the live Nodepilot ingress URL
- `NODEPILOT_SERVER_SLUG` matches the server slug stored in Nodepilot exactly
- the agent is sending `POST /api/servers/{server-slug}/runtime-telemetry`

The endpoint is not a browser page and should not be tested with a plain `GET` request alone.

### Paused Or Stopped Push Lifecycle

The local agent process and the Nodepilot-side lifecycle are separate.

- if Nodepilot cannot accept pushes repeatedly, it can mark a server as `paused`
- after more repeated failures, it can mark the server as `stopped`
- the agent keeps running locally and follows the control response that Nodepilot returns

Recovery path:

- `paused` usually resumes automatically after the pause window expires
- `stopped` requires the operator to use `Reset Push Reporting Lifecycle` on the server view in Nodepilot

### Force An Immediate Retry

If you do not want to wait for the current backoff window, restart the local agent service:

```bash
sudo systemctl restart nodepilot-runtime-telemetry-agent.service
sudo journalctl -u nodepilot-runtime-telemetry-agent.service -n 50 --no-pager
```

That is the fastest way to confirm whether a fixed ingress path, slug, or token now allows successful pushes again.

## Evaluation Goal

This prototype is successful only if it materially improves at least one of these areas:

- telemetry freshness at sub-minute cadence
- lower control-plane overhead than repeated SSH polling
- better scaling behavior as server count grows

If it does not improve those outcomes enough, Nodepilot should keep SSH as the active runtime telemetry transport and stop expanding the agent role.