#!/usr/bin/env python3

import json
import os
import sys
import time
from datetime import datetime, timezone
from urllib import error, request
from urllib.parse import urlparse


TOKEN = os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_TOKEN", "")
NODEPILOT_URL = os.environ.get("NODEPILOT_URL", "")
SERVER_SLUG = os.environ.get("NODEPILOT_SERVER_SLUG", "")
INTERVAL_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_INTERVAL", "60"))
TIMEOUT_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_TIMEOUT", "5"))
MAX_BACKOFF_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_MAX_BACKOFF", "900"))
PAUSED_POLL_SECONDS = int(os.environ.get("NODEPILOT_RUNTIME_TELEMETRY_PAUSED_POLL", "300"))


def log(message: str) -> None:
    timestamp = datetime.now(timezone.utc).isoformat()
    sys.stderr.write(f"[{timestamp}] {message}\n")
    sys.stderr.flush()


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


def collect_payload() -> dict[str, int | float | str]:
    uptime_seconds = read_uptime_seconds()
    cpu_load_1, cpu_load_5, cpu_load_15 = read_load()
    memory_total_mb, memory_used_mb = read_memory()
    disk_total_kb, disk_used_kb, filesystem, mount_point = read_disk()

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


def compute_failure_backoff(consecutive_failures: int) -> int:
    failures = max(1, consecutive_failures)

    return max(1, min(MAX_BACKOFF_SECONDS, INTERVAL_SECONDS * (2 ** (failures - 1))))


def push_once(endpoint: str) -> dict[str, object]:
    body = json.dumps(collect_payload()).encode("utf-8")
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
        timeout=max(1, TIMEOUT_SECONDS),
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

    log(f"Starting runtime telemetry push loop to {endpoint}")

    while True:
        try:
            push_once(endpoint)
            consecutive_failures = 0
            sleep_seconds = max(1, INTERVAL_SECONDS)
        except error.HTTPError as exception:
            payload = parse_error_payload(exception)
            control_state = str(payload.get("control_state", "")).lower()
            retry_after = int(payload.get("retry_after_seconds", 0) or 0)
            reason = payload.get("reason")

            if control_state in {"paused", "stopped"}:
                sleep_seconds = retry_after if retry_after > 0 else (PAUSED_POLL_SECONDS if control_state == "paused" else MAX_BACKOFF_SECONDS)
                log(
                    f"Push reporting {control_state} by Nodepilot"
                    + (f": {reason}" if isinstance(reason, str) and reason else "")
                    + f". Next check in {sleep_seconds} seconds."
                )
            else:
                consecutive_failures += 1
                sleep_seconds = compute_failure_backoff(consecutive_failures)
                log(f"Push failed with HTTP {exception.code}: {exception.reason}. Backing off for {sleep_seconds} seconds.")
        except error.URLError as exception:
            consecutive_failures += 1
            sleep_seconds = compute_failure_backoff(consecutive_failures)
            log(f"Push failed with connection error: {exception.reason}. Backing off for {sleep_seconds} seconds.")
        except Exception as exception:
            consecutive_failures += 1
            sleep_seconds = compute_failure_backoff(consecutive_failures)
            log(f"Push failed with unexpected error: {exception}. Backing off for {sleep_seconds} seconds.")

        time.sleep(max(1, sleep_seconds))


if __name__ == "__main__":
    raise SystemExit(main())