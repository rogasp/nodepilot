#!/usr/bin/env bash

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
AGENT_USER="nodepilot-agent"
INSTALL_DIR="/opt/nodepilot/bin"
CONFIG_DIR="/etc/nodepilot"
SERVICE_PATH="/etc/systemd/system/nodepilot-runtime-telemetry-agent.service"
ENV_PATH="${CONFIG_DIR}/runtime-telemetry-agent.env"
AGENT_PATH="${INSTALL_DIR}/nodepilot-runtime-telemetry-agent.py"

NODEPILOT_URL=""
SERVER_SLUG=""
TOKEN=""
INTERVAL_SECONDS="60"
TIMEOUT_SECONDS="5"
RUN_APT_UPGRADE="0"

usage() {
    cat <<'USAGE'
Usage:
  sudo ./scripts/runtime-telemetry-agent/install.sh \
    --nodepilot-url https://nodepilot.example.com \
    --server-slug my-server \
    --token my-ingest-token \
        [--interval 60] \
    [--timeout 5]
USAGE
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --nodepilot-url)
            NODEPILOT_URL="$2"
            shift 2
            ;;
        --server-slug)
            SERVER_SLUG="$2"
            shift 2
            ;;
        --token)
            TOKEN="$2"
            shift 2
            ;;
        --interval)
            INTERVAL_SECONDS="$2"
            shift 2
            ;;
        --timeout)
            TIMEOUT_SECONDS="$2"
            shift 2
            ;;
        --apt-upgrade)
            RUN_APT_UPGRADE="1"
            shift
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        *)
            echo "Unknown argument: $1" >&2
            usage
            exit 1
            ;;
    esac
done

if [[ $EUID -ne 0 ]]; then
    echo "Run this installer as root." >&2
    exit 1
fi

if [[ -z "$NODEPILOT_URL" || -z "$SERVER_SLUG" || -z "$TOKEN" ]]; then
    echo "--nodepilot-url, --server-slug, and --token are required." >&2
    usage
    exit 1
fi

if ! command -v python3 >/dev/null 2>&1; then
    echo "python3 is required on the monitored server." >&2
    exit 1
fi

if [[ "$RUN_APT_UPGRADE" == "1" ]]; then
    if ! command -v apt-get >/dev/null 2>&1; then
        echo "apt-get is required to run package upgrades on the monitored server." >&2
        exit 1
    fi

    export DEBIAN_FRONTEND=noninteractive
    apt-get update
    apt-get upgrade -y
fi

if ! id "$AGENT_USER" >/dev/null 2>&1; then
    useradd --system --home /nonexistent --shell /usr/sbin/nologin "$AGENT_USER"
fi

install -d -m 0755 "$INSTALL_DIR"
install -d -m 0750 "$CONFIG_DIR"
install -m 0755 "$SCRIPT_DIR/nodepilot-runtime-telemetry-agent.py" "$AGENT_PATH"
install -m 0644 "$SCRIPT_DIR/nodepilot-runtime-telemetry-agent.service" "$SERVICE_PATH"

cat > "$ENV_PATH" <<EOF
NODEPILOT_URL=${NODEPILOT_URL}
NODEPILOT_SERVER_SLUG=${SERVER_SLUG}
NODEPILOT_RUNTIME_TELEMETRY_TOKEN=${TOKEN}
NODEPILOT_RUNTIME_TELEMETRY_INTERVAL=${INTERVAL_SECONDS}
NODEPILOT_RUNTIME_TELEMETRY_TIMEOUT=${TIMEOUT_SECONDS}
EOF

chown root:"$AGENT_USER" "$ENV_PATH"
chmod 0640 "$ENV_PATH"

systemctl daemon-reload
systemctl enable nodepilot-runtime-telemetry-agent.service

if systemctl is-active --quiet nodepilot-runtime-telemetry-agent.service; then
    systemctl restart nodepilot-runtime-telemetry-agent.service
else
    systemctl start nodepilot-runtime-telemetry-agent.service
fi

echo "Installed Nodepilot runtime telemetry agent."
echo "Service: nodepilot-runtime-telemetry-agent.service"
echo "Config:  $ENV_PATH"
echo "Binary:  $AGENT_PATH"