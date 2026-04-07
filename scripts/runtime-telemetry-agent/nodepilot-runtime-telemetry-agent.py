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


def push_once(endpoint: str) -> None:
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


def main() -> int:
    endpoint = build_endpoint()

    log(f"Starting runtime telemetry push loop to {endpoint}")

    while True:
        try:
            push_once(endpoint)
        except error.HTTPError as exception:
            log(f"Push failed with HTTP {exception.code}: {exception.reason}")
        except error.URLError as exception:
            log(f"Push failed with connection error: {exception.reason}")
        except Exception as exception:
            log(f"Push failed with unexpected error: {exception}")

        time.sleep(max(1, INTERVAL_SECONDS))


if __name__ == "__main__":
    raise SystemExit(main())