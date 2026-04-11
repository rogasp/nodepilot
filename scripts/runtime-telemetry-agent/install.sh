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
RUN_PACKAGE_UPGRADE="0"

LINUX_DISTRO_ID=""
LINUX_DISTRO_LIKE=""
LINUX_FAMILY=""
PACKAGE_MANAGER=""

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

read_os_release() {
    if [[ ! -r /etc/os-release ]]; then
        echo "/etc/os-release is required to detect the Linux distribution." >&2
        exit 1
    fi

    # shellcheck disable=SC1091
    source /etc/os-release

    LINUX_DISTRO_ID="${ID:-}"
    LINUX_DISTRO_LIKE="${ID_LIKE:-}"
}

contains_word() {
    local haystack="$1"
    local needle="$2"

    [[ " ${haystack} " == *" ${needle} "* ]]
}

detect_linux_family() {
    local searchable="${LINUX_DISTRO_ID} ${LINUX_DISTRO_LIKE}"

    if contains_word "$searchable" "debian" || contains_word "$searchable" "ubuntu"; then
        LINUX_FAMILY="debian"
        PACKAGE_MANAGER="apt-get"
        return
    fi

    if contains_word "$searchable" "fedora" || contains_word "$searchable" "rhel" || contains_word "$searchable" "centos" || contains_word "$searchable" "rocky" || contains_word "$searchable" "alma"; then
        LINUX_FAMILY="redhat"
        PACKAGE_MANAGER="dnf"
        return
    fi

    if contains_word "$searchable" "opensuse" || contains_word "$searchable" "suse" || contains_word "$searchable" "sles"; then
        LINUX_FAMILY="suse"
        PACKAGE_MANAGER="zypper"
        return
    fi

    echo "Unsupported Linux distribution for Nodepilot bootstrap. Detected ID='${LINUX_DISTRO_ID:-unknown}' ID_LIKE='${LINUX_DISTRO_LIKE:-unknown}'." >&2
    echo "Supported families currently include Debian/Ubuntu, Fedora/RHEL-compatible distributions, and openSUSE/SUSE." >&2
    exit 1
}

ensure_required_command() {
    local command_name="$1"
    local purpose="$2"

    if ! command -v "$command_name" >/dev/null 2>&1; then
        echo "$command_name is required to ${purpose} on this server." >&2
        exit 1
    fi
}

run_package_upgrade() {
    case "$PACKAGE_MANAGER" in
        apt-get)
            export DEBIAN_FRONTEND=noninteractive
            apt-get update
            apt-get upgrade -y
            ;;
        dnf)
            dnf makecache
            dnf upgrade -y
            ;;
        zypper)
            zypper --non-interactive refresh
            zypper --non-interactive update
            ;;
        *)
            echo "Package upgrades are not supported for the detected Linux family '${LINUX_FAMILY:-unknown}'." >&2
            exit 1
            ;;
    esac
}

system_user_shell() {
    if [[ -x /usr/sbin/nologin ]]; then
        echo "/usr/sbin/nologin"
        return
    fi

    if [[ -x /sbin/nologin ]]; then
        echo "/sbin/nologin"
        return
    fi

    if [[ -x /usr/bin/false ]]; then
        echo "/usr/bin/false"
        return
    fi

    if [[ -x /bin/false ]]; then
        echo "/bin/false"
        return
    fi

    echo "Unable to find a non-login shell for the Nodepilot agent user." >&2
    exit 1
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
        --package-upgrade|--apt-upgrade)
            RUN_PACKAGE_UPGRADE="1"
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

read_os_release
detect_linux_family

ensure_required_command install "install the Nodepilot agent bundle"
ensure_required_command systemctl "manage the Nodepilot systemd service"
ensure_required_command useradd "create the dedicated Nodepilot agent user"

if [[ "$RUN_PACKAGE_UPGRADE" == "1" ]]; then
    ensure_required_command "$PACKAGE_MANAGER" "perform package updates for the detected Linux family"
    run_package_upgrade
fi

if ! id "$AGENT_USER" >/dev/null 2>&1; then
    useradd --system --user-group --home /nonexistent --shell "$(system_user_shell)" "$AGENT_USER"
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