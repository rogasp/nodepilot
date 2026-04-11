#!/usr/bin/env python3

import json
import os
import sys
import time
from datetime import datetime, timezone
from urllib import error, request
from urllib.parse import urlparse


AGENT_VERSION = "1.1.0"
TOKEN = os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_TOKEN", "")
NODEPILOT_URL = os.environ.get("NODEPILOT_URL", "")
SERVER_SLUG = os.environ.get("NODEPILOT_SERVER_SLUG", "")
INTERVAL_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_INTERVAL", "60"))
TIMEOUT_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_TIMEOUT", "5"))
MAX_BACKOFF_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_MAX_BACKOFF", "900"))
PAUSED_POLL_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_PAUSED_POLL", "300"))
STATE_DIRECTORY = "/run/nodepilot-runtime-telemetry-agent"
STATE_PATH = f"{STATE_DIRECTORY}/state.json"

DEFAULT_SETTINGS = {
    "interval_seconds": INTERVAL_SECONDS,
    "timeout_seconds": TIMEOUT_SECONDS,
    "max_backoff_seconds": MAX_BACKOFF_SECONDS,
    "paused_poll_seconds": PAUSED_POLL_SECONDS,
}


def log(message: str) -> None:
    timestamp = datetime.now(timezone.utc).isoformat()
    sys.stderr.write(f"[{timestamp}] {message}\n")
    sys.stderr.flush()


def sanitize_settings(settings: dict[str, object] | None) -> dict[str, int]:
    source = settings or {}

    return {
        "interval_seconds": max(5, int(source.get("interval_seconds", DEFAULT_SETTINGS["interval_seconds"]))),
        "timeout_seconds": max(1, int(source.get("timeout_seconds", DEFAULT_SETTINGS["timeout_seconds"]))),
        "max_backoff_seconds": max(30, int(source.get("max_backoff_seconds", DEFAULT_SETTINGS["max_backoff_seconds"]))),
        "paused_poll_seconds": max(30, int(source.get("paused_poll_seconds", DEFAULT_SETTINGS["paused_poll_seconds"]))),
    }


def load_state() -> dict[str, object]:
    state: dict[str, object] = {
        "settings_revision": None,
        "settings": sanitize_settings(None),
        "control_state": "active",
        "agent_previously_paused": False,
    }

    try:
        with open(STATE_PATH, "r", encoding="utf-8") as handle:
            raw = json.load(handle)
    except FileNotFoundError:
        return state
    except Exception as exception:
        log(f"Unable to read cached agent state: {exception}")
        return state

    if isinstance(raw, dict):
        state["settings_revision"] = raw.get("settings_revision")
        state["settings"] = sanitize_settings(raw.get("settings") if isinstance(raw.get("settings"), dict) else None)
        state["control_state"] = str(raw.get("control_state", "active"))
        state["agent_previously_paused"] = bool(raw.get("agent_previously_paused", False))

    return state


def save_state(state: dict[str, object]) -> None:
    try:
        os.makedirs(STATE_DIRECTORY, exist_ok=True)

        with open(STATE_PATH, "w", encoding="utf-8") as handle:
            json.dump({
                "settings_revision": state.get("settings_revision"),
                "settings": sanitize_settings(state.get("settings") if isinstance(state.get("settings"), dict) else None),
                "control_state": state.get("control_state", "active"),
                "agent_previously_paused": bool(state.get("agent_previously_paused", False)),
            }, handle)
    except Exception as exception:
        log(f"Unable to persist agent state: {exception}")


def current_settings(state: dict[str, object]) -> dict[str, int]:
    return sanitize_settings(state.get("settings") if isinstance(state.get("settings"), dict) else None)


def read_uptime_seconds() -> int:
    with open("/proc/uptime", "r", encoding="utf-8") as handle:
        return int(float(handle.read().split()[0]))


def read_load() -> tuple[float, float, float]:
    with open("/proc/loadavg", "r", encoding="utf-8") as handle:
        parts = handle.read().split()

    return float(parts[0]), float(parts[1]), float(parts[2])


def read_memory() -> tuple[int, int]:
    meminfo = {}

    with open("/proc/meminfo", "r", encoding="utf-8") as handle:
        for line in handle:
            key, value = line.split(":", 1)
            meminfo[key] = int(value.strip().split()[0])

    total_mb = meminfo.get("MemTotal", 0) // 1024
    available_mb = meminfo.get("MemAvailable", 0) // 1024
    used_mb = max(0, total_mb - available_mb)

    return total_mb, used_mb


def read_disk() -> tuple[int, int, str, str]:
    stats = os.statvfs("/")
    total_kb = (stats.f_blocks * stats.f_frsize) // 1024
    available_kb = (stats.f_bavail * stats.f_frsize) // 1024
    used_kb = max(0, total_kb - available_kb)

    return total_kb, used_kb, "rootfs", "/"


def build_endpoint() -> str:
    if not NODEPILOT_URL:
        raise RuntimeError("NODEPILOT_URL is required")

    if not SERVER_SLUG:
        raise RuntimeError("NODEPILOT_SERVER_SLUG is required")

    return f"{NODEPILOT_URL.rstrip('/')}/api/servers/{SERVER_SLUG}/runtime-telemetry"


def uses_ngrok(endpoint: str) -> bool:
    hostname = urlparse(endpoint).hostname or ""

    return hostname.endswith("ngrok.dev") or ".ngrok." in hostname


def collect_payload(state: dict[str, object]) -> dict[str, object]:
    started_at = time.monotonic()
    uptime_seconds = read_uptime_seconds()
    cpu_load_1, cpu_load_5, cpu_load_15 = read_load()
    memory_total_mb, memory_used_mb = read_memory()
    disk_total_kb, disk_used_kb, filesystem, mount_point = read_disk()
    duration_ms = int((time.monotonic() - started_at) * 1000)

    return {
        "uptime_seconds": uptime_seconds,
        "cpu_load_1": cpu_load_1,
        "cpu_load_5": cpu_load_5,
        "cpu_load_15": cpu_load_15,
        "memory_total_mb": memory_total_mb,
        "memory_used_mb": memory_used_mb,
        "disk_total_kb": disk_total_kb,
        "disk_used_kb": disk_used_kb,
        "filesystem": filesystem,
        "mount_point": mount_point,
        "agent_version": AGENT_VERSION,
        "settings_revision": state.get("settings_revision"),
        "collection_duration_ms": duration_ms,
        "collection_complete": True,
        "collection_errors": [],
        "agent_control_state": str(state.get("control_state", "active")),
        "agent_previously_paused": bool(state.get("agent_previously_paused", False)),
    }


def parse_error_payload(exception: error.HTTPError) -> dict[str, object]:
    try:
        raw = exception.read().decode("utf-8")
    except Exception:
        return {}

    try:
        parsed = json.loads(raw)
    except ValueError:
        return {}

    return parsed if isinstance(parsed, dict) else {}


def compute_failure_backoff(consecutive_failures: int, state: dict[str, object]) -> int:
    failures = max(1, consecutive_failures)
    settings = current_settings(state)

    return max(1, min(settings["max_backoff_seconds"], settings["interval_seconds"] * (2 ** (failures - 1))))


def apply_settings_from_response(payload: dict[str, object], state: dict[str, object]) -> None:
    if not isinstance(payload.get("settings"), dict):
        return

    previous_revision = state.get("settings_revision")
    next_revision = payload.get("settings_revision")
    state["settings_revision"] = str(next_revision) if isinstance(next_revision, str) and next_revision else previous_revision
    state["settings"] = sanitize_settings(payload.get("settings"))

    if state.get("settings_revision") != previous_revision:
        log(f"Applied updated Nodepilot agent settings revision {state.get('settings_revision')}")


def push_once(endpoint: str, state: dict[str, object]) -> dict[str, object]:
    settings = current_settings(state)
    body = json.dumps(collect_payload(state)).encode("utf-8")
    headers = {
        "Content-Type": "application/json",
        "Accept": "application/json",
        "User-Agent": "NodepilotRuntimeTelemetryAgent/1.0",
    }

    if TOKEN:
        headers["Authorization"] = f"Bearer {TOKEN}"

    if uses_ngrok(endpoint):
        headers["ngrok-skip-browser-warning"] = "true"

    response = request.urlopen(
        request.Request(endpoint, data=body, headers=headers, method="POST"),
        timeout=max(1, settings["timeout_seconds"]),
    )

    status_code = getattr(response, "status", response.getcode())

    if status_code != 202:
        raise RuntimeError(f"Unexpected Nodepilot response status: {status_code}")

    try:
        payload = json.loads(response.read().decode("utf-8"))
    except Exception:
        payload = {}

    return payload if isinstance(payload, dict) else {}


def main() -> int:
    endpoint = build_endpoint()
    consecutive_failures = 0
    state = load_state()

    log(f"Starting runtime telemetry push loop to {endpoint}")

    while True:
        try:
            payload = push_once(endpoint, state)
            apply_settings_from_response(payload, state)
            consecutive_failures = 0
            sleep_seconds = max(1, current_settings(state)["interval_seconds"])
            state["control_state"] = "active"
            state["agent_previously_paused"] = False
            save_state(state)
        except error.HTTPError as exception:
            payload = parse_error_payload(exception)
            control_state = str(payload.get("control_state", "")).lower()
            retry_after = int(payload.get("retry_after_seconds", 0) or 0)
            reason = payload.get("reason")
            apply_settings_from_response(payload, state)

            if control_state in {"paused", "stopped"}:
                settings = current_settings(state)
                sleep_seconds = retry_after if retry_after > 0 else (settings["paused_poll_seconds"] if control_state == "paused" else settings["max_backoff_seconds"])
                state["control_state"] = control_state
                state["agent_previously_paused"] = True
                save_state(state)
                log(
                    f"Push reporting {control_state} by Nodepilot"
                    + (f": {reason}" if isinstance(reason, str) and reason else "")
                    + f". Next check in {sleep_seconds} seconds."
                )
            else:
                consecutive_failures += 1
                sleep_seconds = compute_failure_backoff(consecutive_failures, state)
                state["control_state"] = "backing_off"
                save_state(state)
                log(f"Push failed with HTTP {exception.code}: {exception.reason}. Backing off for {sleep_seconds} seconds.")
        except error.URLError as exception:
            consecutive_failures += 1
            sleep_seconds = compute_failure_backoff(consecutive_failures, state)
            state["control_state"] = "backing_off"
            save_state(state)
            log(f"Push failed with connection error: {exception.reason}. Backing off for {sleep_seconds} seconds.")
        except Exception as exception:
            consecutive_failures += 1
            sleep_seconds = compute_failure_backoff(consecutive_failures, state)
            state["control_state"] = "backing_off"
            save_state(state)
            log(f"Push failed with unexpected error: {exception}. Backing off for {sleep_seconds} seconds.")

        time.sleep(max(1, sleep_seconds))


if __name__ == "__main__":
    raise SystemExit(main())