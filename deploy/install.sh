#!/usr/bin/env bash
#
# panel-install — one-command installer for the VPS Panel.
#
# Fresh Ubuntu/Debian server (auto-detects the public IP, no prompts):
#   curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh | sudo bash -s -- --yes
#
# Piped installs never prompt: the same command without flags also defaults to
# IP + port mode (http://<server-ip>:8080) and generates an admin password.
#
# Interactive (asks for a domain; leave it blank for IP + port mode). Download
# the script first so stdin stays attached to your terminal:
#   curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh -o install.sh
#   sudo bash install.sh
#
# Unattended with a domain:
#   curl -fsSL .../install.sh -o install.sh
#   sudo bash install.sh --domain panel.example.com --email me@example.com --yes
#
# Re-running upgrades the code in place; an existing .env, admin password and
# the panel database are kept. Passing --domain later moves an IP install to
# HTTPS and updates APP_URL automatically.
#
set -Eeuo pipefail

SCRIPT_PATH="${BASH_SOURCE[0]:-}"

REPO_URL="${PANEL_REPO_URL:-https://github.com/kazitoha/a-free-panel-for-setup-vps.git}"
BRANCH="${PANEL_BRANCH:-main}"
DEFAULT_APP_DIR="/var/www/panel"
LOG_FILE="/var/log/panel-install.log"

APP_DIR=""
DOMAIN=""
ACME_EMAIL=""
ADMIN_EMAIL=""
ADMIN_PASSWORD=""
ADMIN_NAME="Panel Admin"
TIMEZONE="UTC"
PHP_VER=""
PUBLIC_IP=""
PHP_BIN=""
TLS=1
IS_IP=0
PORT=""
PORT_EXPLICIT=0
DOMAIN_EXPLICIT=0
NO_TLS_EXPLICIT=0
ALLOW_FROM=""
ASSUME_YES=0
NON_INTERACTIVE=0
RESET_PASSWORD=0
SKIP_FIREWALL=0
COMPONENTS_ONLY=0
UPGRADE=0
CREATED_ADMIN=0
SKIP_ADMIN=0
SRC_DIR=""
TMP_DIR=""
WITH_MYSQL=0
WITH_PHPMYADMIN=0
WITH_FAIL2BAN=0
WITH_POSTGRESQL=0
WITH_POWERDNS=0
WITH_MAILU=0
OPT_MYSQL=""
OPT_PHPMYADMIN=""
OPT_FAIL2BAN=""
OPT_POSTGRESQL=""
OPT_POWERDNS=""
OPT_MAILU=""
PDNS_NAMESERVERS="${PANEL_PDNS_NAMESERVERS:-}"
MAIL_HOSTNAME=""
MAIL_DOMAIN=""
MAIL_ADMIN_PASSWORD=""
MAILU_VERSION=""
MAILU_SUBNET=""
MAILU_DIR=""
MAILU_ENV_FILE=""
EXISTING_MAILU=0
MAILU_DEFAULT_VERSION="2.0.38"
MAILU_DEFAULT_SUBNET="172.28.90.0/24"
PMA_PORT="8081"
PMA_PORT_SET=0
EXISTING_APP_URL=""
EXISTING_SCHEME=""
EXISTING_URL_HOST=""
EXISTING_PANEL_PORT=""
EXISTING_PMA_PORT=""
EXISTING_PDNS_PORT=""
PMA_URL=""

export DEBIAN_FRONTEND=noninteractive
export NEEDRESTART_MODE=a
export APT_LISTCHANGES_FRONTEND=none
export COMPOSER_ALLOW_SUPERUSER=1
export COMPOSER_MEMORY_LIMIT=-1
export COMPOSER_PROCESS_TIMEOUT=900

# ---------------------------------------------------------------- output ----
if [[ -t 1 ]]; then
    C_RESET=$'\e[0m'; C_BOLD=$'\e[1m'
    C_OK=$'\e[32m'; C_WARN=$'\e[33m'; C_ERR=$'\e[31m'; C_INFO=$'\e[36m'
else
    C_RESET=""; C_BOLD=""; C_OK=""; C_WARN=""; C_ERR=""; C_INFO=""
fi

step()  { printf '\n%s==> %s%s\n' "$C_BOLD$C_INFO" "$*" "$C_RESET"; }
ok()    { printf '%s  ✓%s %s\n' "$C_OK" "$C_RESET" "$*"; }
info()  { printf '%s  ·%s %s\n' "$C_INFO" "$C_RESET" "$*"; }
warn()  { printf '%s  !%s %s\n' "$C_WARN" "$C_RESET" "$*" >&2; }
die()   { printf '%s  ✗ %s%s\n' "$C_ERR" "$*" "$C_RESET" >&2; exit 1; }
trap 'die "Installer failed at ${BASH_SOURCE[0]}:${LINENO} (see ${LOG_FILE})"' ERR

usage() {
    cat <<'EOF'
Usage: bash install.sh [options]

  --domain <domain>        Panel domain, e.g. panel.example.com
                           (omit it to serve http://<server-ip>:8080 instead)
  --port <port>            Port for IP / --no-tls mode (default: 8080, or 80 with a domain)
                           Re-running with --domain moves an existing IP install to HTTPS
  --allow-from <ip/cidr>   When UFW is active, only allow this source IP to reach the panel
  --email <email>          Let's Encrypt / ACME contact email
  --admin-email <email>    First admin login (default: admin@<domain>)
  --admin-password <pw>    Admin password (default: random, printed once)
  --admin-name <name>      Admin display name (default: "Panel Admin")
  --timezone <tz>          APP_TIMEZONE (default: UTC)
  --dir <path>             Install directory (default: /var/www/panel)
  --php <version>          Force a PHP version, e.g. 8.4
  --branch <branch>        Git branch to install (default: main)
  --no-tls                 Serve plain HTTP (no certificate)
  --with-mysql             Install MySQL (default on fresh installs)
  --no-mysql               Do not install MySQL
  --with-phpmyadmin        Install phpMyAdmin with panel single sign-on (default on fresh installs)
  --no-phpmyadmin          Do not install phpMyAdmin
  --phpmyadmin-port <port> phpMyAdmin port in IP mode (default: 8081)
  --with-powerdns          Install PowerDNS authoritative DNS with API (default on fresh installs)
  --no-powerdns            Do not install PowerDNS
  --nameservers <ns1,ns2>  Public PowerDNS nameserver hostnames (default: ns1/ns2.<domain> in domain mode)
                           Also set with PANEL_PDNS_NAMESERVERS; prompted on interactive installs
  --with-fail2ban          Install fail2ban with an sshd jail (default on fresh installs)
  --no-fail2ban            Do not install fail2ban
  --with-postgresql        Install PostgreSQL and create the panel admin role
  --no-postgresql          Do not install PostgreSQL
  --with-mailu             Install Mailu mail server with Docker (default on fresh installs with a domain)
  --no-mailu               Do not install Mailu / skip Mailu auto-connect
  --mail-hostname <host>   Mailu webmail/admin hostname (default mail.<base domain>)
  --mail-domain <domain>   Mail domain handled by Mailu (default derived from the mail hostname)
  --mail-admin-password <pw> Initial Mailu admin password (default: random)
  --mailu-version <ver>    Mailu image tag (default: 2.0.38)
  --mailu-dir <path>       Mailu install directory (default: /mailu)
  --mailu-subnet <cidr>    Docker subnet for Mailu (default: 172.28.90.0/24)
  --reset-password         Reset the password when the admin already exists
  --components-only        Existing install: run only optional component installs (panel-setup helper)
  --skip-firewall          Do not open web ports in UFW
  --yes, -y                Accept defaults, no prompts (generates a random admin password)
  --non-interactive        Never prompt; missing values must come from flags
  --help, -h               Show this help

Environment: PANEL_REPO_URL, PANEL_BRANCH, PANEL_PUBLIC_IP (override IP detection).

Piped runs (curl ... | sudo bash) never prompt; they use the defaults (IP mode
on port 8080). Download the script first if you want interactive prompts.
EOF
}

# --------------------------------------------------------------- helpers ----
have() { command -v "$1" >/dev/null 2>&1; }

# `curl ... | sudo bash` pipes the script into bash, and sudo's use_pty option
# can make the child's stdin look like a TTY anyway. Require both a real tty
# and that this script came from a file (downloaded, then `sudo bash install.sh`)
# before prompting; piped installs take the defaults instead of hanging.
on_tty() { [[ -n "$SCRIPT_PATH" && -f "$SCRIPT_PATH" && -t 0 ]]; }

apt_update() {
    local attempt
    for attempt in 1 2 3; do
        if apt-get -o DPkg::Lock::Timeout=120 update -qq; then
            return 0
        fi
        warn "apt-get update failed (attempt ${attempt}/3)"
        sleep "$((attempt * 2))" || true
    done

    return 1
}

apt_install() {
    local attempt
    for attempt in 1 2 3; do
        if apt-get -o DPkg::Lock::Timeout=120 \
            -o Dpkg::Options::=--force-confdef \
            -o Dpkg::Options::=--force-confold \
            install -y -qq "$@" >/dev/null; then
            return 0
        fi
        warn "apt-get install failed (attempt ${attempt}/3): $*"
        dpkg --configure -a >/dev/null 2>&1 || true
        sleep "$((attempt * 2))" || true
    done

    return 1
}

curl_retry() {
    curl -fsSL --retry 3 --retry-delay 2 --retry-connrefused --connect-timeout 15 "$@"
}

port_busy() {
    local port="$1"
    ss -ltnH 2>/dev/null | awk '{print $4}' | grep -qE "[:.]${port}$"
}

port_busy_by_caddy() {
    local port="$1"
    ss -ltnpH 2>/dev/null | awk -v port="${port}" '$4 ~ ("[:.]" port "$")' | grep -q 'caddy'
}

port_available_for_upgrade() {
    local port="$1" existing="${2:-}"

    if ! port_busy "$port"; then
        return 0
    fi

    if [[ -n "$existing" && "$port" == "$existing" ]] \
        && (( UPGRADE )) \
        && systemctl is-active --quiet caddy 2>/dev/null \
        && port_busy_by_caddy "$port"; then
        return 0
    fi

    return 1
}

pick_free_port() {
    local start="$1" end="$2" skip1="${3:-}" skip2="${4:-}" candidate

    for candidate in $(seq "$start" "$end"); do
        [[ -n "$skip1" && "$candidate" == "$skip1" ]] && continue
        [[ -n "$skip2" && "$candidate" == "$skip2" ]] && continue
        if ! port_busy "$candidate"; then
            printf '%s' "$candidate"
            return 0
        fi
    done

    return 1
}

url_host() {
    local url="$1"
    if [[ "$url" =~ ^[a-zA-Z]+://(\[[^]]+\]|[^/:]+) ]]; then
        printf '%s' "${BASH_REMATCH[1]}"
    fi
}

url_port() {
    local url="$1"
    if [[ "$url" =~ ^[a-zA-Z]+://(\[[^]]+\]|[^/:]+):([0-9]{1,5})(/|$) ]]; then
        printf '%s' "${BASH_REMATCH[2]}"
    fi
}

url_scheme() {
    local url="$1"
    if [[ "$url" =~ ^([a-zA-Z]+):// ]]; then
        printf '%s' "${BASH_REMATCH[1],,}"
    fi
}

ask() {
    local prompt="$1" default="${2:-}" reply=""

    if (( ASSUME_YES || NON_INTERACTIVE )) || ! on_tty; then
        printf '%s' "$default"
        return 0
    fi

    printf '%s' "$prompt" >/dev/tty
    IFS= read -r reply < /dev/tty || true
    printf '%s' "${reply:-$default}"
}

ask_secret() {
    local prompt="$1" reply=""

    if (( ASSUME_YES || NON_INTERACTIVE )) || ! on_tty; then
        return 0
    fi

    printf '%s' "$prompt" >/dev/tty
    IFS= read -r -s reply < /dev/tty || true
    printf '\n' >/dev/tty
    printf '%s' "$reply"
}

confirm() {
    local prompt="$1" default="${2:-Y}" reply

    if (( ASSUME_YES || NON_INTERACTIVE )) || ! on_tty; then
        [[ "$default" == [Yy]* ]]
        return
    fi

    reply="$(ask "$prompt [${default}] " "$default")"
    [[ "$reply" == [Yy]* ]]
}

valid_domain()  { [[ "$1" =~ ^([a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$ ]]; }
valid_email()   { [[ "$1" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]]; }
valid_timezone(){ [[ -f "/usr/share/zoneinfo/$1" ]]; }

normalize_nameservers() {
    local raw="$1" clean="" ns
    local -a parts=()

    raw="$(printf '%s' "$raw" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')"
    [[ -n "$raw" ]] || { printf '%s' ""; return 0; }

    IFS=',' read -r -a parts <<< "$raw"
    for ns in "${parts[@]}"; do
        [[ -n "$ns" ]] || continue
        valid_domain "$ns" || die "Invalid DNS nameserver: $ns"
        clean="${clean:+${clean},}${ns}"
    done

    printf '%s' "$clean"
}

is_ip_embedded_domain() {
    case "${1,,}" in
        *.sslip.io|*.nip.io|*.xip.io) return 0 ;;
        *) return 1 ;;
    esac
}

default_domain_base() {
    local domain="$1"
    local IFS=.
    local -a labels=()
    read -r -a labels <<< "$domain"
    local count=${#labels[@]}

    if (( count < 2 )); then
        printf '%s' "$domain"
        return 0
    fi

    if (( count >= 3 )); then
        case "${labels[count - 2]}" in
            co|com|net|org|gov|ac|edu)
                printf '%s.%s.%s' "${labels[count - 3]}" "${labels[count - 2]}" "${labels[count - 1]}"
                return 0
                ;;
        esac
    fi

    printf '%s.%s' "${labels[count - 2]}" "${labels[count - 1]}"
}

random_password() {
    if have openssl; then
        openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | cut -c1-20
    else
        head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | cut -c1-20
    fi
}

sed_escape() { printf '%s' "$1" | sed -e 's/[\\&|]/\\&/g'; }

sql_escape() { printf '%s' "$1" | sed "s/'/''/g"; }

read_env() { sed -n "s|^$1=||p" "$APP_DIR/.env" 2>/dev/null | head -1; }

set_env() {
    local key="$1" value="$2"
    if grep -q "^${key}=" "$APP_DIR/.env" 2>/dev/null; then
        sed -i "s|^${key}=.*|${key}=$(sed_escape "$value")|" "$APP_DIR/.env"
    else
        # Some .env files have no trailing newline; never glue a new key onto
        # the previous value.
        if [[ -s "$APP_DIR/.env" && -n "$(tail -c 1 "$APP_DIR/.env" 2>/dev/null)" ]]; then
            printf '\n' >> "$APP_DIR/.env"
        fi
        printf '%s=%s\n' "$key" "$(sed_escape "$value")" >> "$APP_DIR/.env"
    fi
}

save_credentials() {
    local file="$1"; shift
    {
        printf '%s\n' "$@"
        echo
        echo "Delete this file after you have saved the values."
    } > "$file"
    chmod 600 "$file"
}

find_mailu_env() {
    local candidate
    for candidate in /mailu/mailu.env /opt/mailu/mailu.env /srv/mailu/mailu.env \
        /etc/mailu/mailu.env /mailu/.env /opt/mailu/.env /srv/mailu/.env; do
        if [[ -f "$candidate" ]]; then
            printf '%s' "$candidate"
            return 0
        fi
    done
    return 1
}

mailu_env_value() {
    local key="$1" file="$2" value
    value="$(sed -n "s/^${key}=//p" "$file" 2>/dev/null | head -1 | tr -d '\r')"
    value="${value#\"}"; value="${value%\"}"
    value="${value#\'}"; value="${value%\'}"
    printf '%s' "$value"
}

run_as_www() { ( cd "$APP_DIR" && sudo -u www-data "$PHP_BIN" artisan "$@" ); }

# --------------------------------------------------------------- options ----
while (( $# )); do
    case "$1" in
        --domain)          DOMAIN="${2:-}"; DOMAIN_EXPLICIT=1; shift 2 ;;
        --port)            PORT="${2:-}"; PORT_EXPLICIT=1; shift 2 ;;
        --allow-from)      ALLOW_FROM="${2:-}"; shift 2 ;;
        --email)           ACME_EMAIL="${2:-}"; shift 2 ;;
        --admin-email)     ADMIN_EMAIL="${2:-}"; shift 2 ;;
        --admin-password)  ADMIN_PASSWORD="${2:-}"; shift 2 ;;
        --admin-name)      ADMIN_NAME="${2:-}"; shift 2 ;;
        --timezone)        TIMEZONE="${2:-}"; shift 2 ;;
        --dir)             APP_DIR="${2:-}"; shift 2 ;;
        --php)             PHP_VER="${2:-}"; shift 2 ;;
        --branch)          BRANCH="${2:-}"; shift 2 ;;
        --no-tls)          TLS=0; NO_TLS_EXPLICIT=1; shift ;;
        --with-mysql)      OPT_MYSQL=1; shift ;;
        --no-mysql)        OPT_MYSQL=0; shift ;;
        --with-phpmyadmin) OPT_PHPMYADMIN=1; shift ;;
        --no-phpmyadmin)   OPT_PHPMYADMIN=0; shift ;;
        --phpmyadmin-port) PMA_PORT="${2:-}"; PMA_PORT_SET=1; shift 2 ;;
        --with-powerdns)   OPT_POWERDNS=1; shift ;;
        --no-powerdns)     OPT_POWERDNS=0; shift ;;
        --nameservers)     PDNS_NAMESERVERS="${2:-}"; shift 2 ;;
        --with-fail2ban)   OPT_FAIL2BAN=1; shift ;;
        --no-fail2ban)     OPT_FAIL2BAN=0; shift ;;
        --with-postgresql) OPT_POSTGRESQL=1; shift ;;
        --no-postgresql)   OPT_POSTGRESQL=0; shift ;;
        --with-mailu)      OPT_MAILU=1; shift ;;
        --no-mailu)        OPT_MAILU=0; shift ;;
        --mail-hostname)   MAIL_HOSTNAME="${2:-}"; shift 2 ;;
        --mail-domain)     MAIL_DOMAIN="${2:-}"; shift 2 ;;
        --mail-admin-password) MAIL_ADMIN_PASSWORD="${2:-}"; shift 2 ;;
        --mailu-version)   MAILU_VERSION="${2:-}"; shift 2 ;;
        --mailu-dir)       MAILU_DIR="${2:-}"; shift 2 ;;
        --mailu-subnet)    MAILU_SUBNET="${2:-}"; shift 2 ;;
        --reset-password)  RESET_PASSWORD=1; shift ;;
        --components-only) COMPONENTS_ONLY=1; shift ;;
        --skip-firewall)   SKIP_FIREWALL=1; shift ;;
        --yes|-y)          ASSUME_YES=1; shift ;;
        --non-interactive) NON_INTERACTIVE=1; shift ;;
        --help|-h)         usage; exit 0 ;;
        *)                 die "Unknown option: $1 (try --help)" ;;
    esac
done

# ---------------------------------------------------------------- prelude ---
[[ $EUID -eq 0 ]] || die "Run as root: sudo bash install.sh"

mkdir -p "$(dirname "$LOG_FILE")"
touch "$LOG_FILE"
chmod 600 "$LOG_FILE"
exec > >(tee -a "$LOG_FILE") 2>&1

if ! have curl; then
    apt_update || die "Could not refresh apt package lists."
    apt_install curl ca-certificates || die "Could not install curl."
fi

APP_DIR="${APP_DIR:-$DEFAULT_APP_DIR}"

# When the script lives inside a checkout, install from it instead of Git.
if [[ -n "$SCRIPT_PATH" && -f "$SCRIPT_PATH" ]]; then
    candidate="$(cd "$(dirname "$SCRIPT_PATH")/.." && pwd)"
    [[ -f "$candidate/artisan" && -f "$candidate/composer.json" ]] && SRC_DIR="$candidate"
fi

step "VPS Panel installer"
info "Log: $LOG_FILE"
info "Source: ${SRC_DIR:-$REPO_URL ($BRANCH)}"
info "Target: $APP_DIR"

# ------------------------------------------------------------ detection -----
step "Checking the system"

[[ -f /etc/os-release ]] || die "Unsupported system: /etc/os-release is missing."
# shellcheck disable=SC1091
. /etc/os-release
case "${ID:-}" in
    ubuntu|debian) ;;
    *) die "This installer supports Ubuntu and Debian. Detected: ${ID:-unknown}" ;;
esac
have apt-get || die "apt-get is required."
ok "OS: ${PRETTY_NAME:-$ID}"

ARCH="$(uname -m)"
case "$ARCH" in
    x86_64|aarch64) ok "Architecture: $ARCH" ;;
    *) warn "Untested architecture: $ARCH" ;;
esac

PUBLIC_IP="${PANEL_PUBLIC_IP:-}"
if [[ -z "$PUBLIC_IP" ]]; then
    for ip_service in \
        https://api.ipify.org \
        https://ipv4.icanhazip.com \
        https://ifconfig.me/ip \
        https://ifconfig.co/ip; do
        candidate_ip="$(curl -4 -fsS --max-time 6 --retry 1 --retry-delay 1 "$ip_service" 2>/dev/null | tr -d '[:space:]' || true)"
        if [[ "$candidate_ip" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]]; then
            PUBLIC_IP="$candidate_ip"
            break
        fi
    done
fi
if [[ -z "$PUBLIC_IP" ]]; then
    PUBLIC_IP="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="src") { print $(i+1); exit }}' || true)"
fi
if [[ -n "$PUBLIC_IP" ]]; then
    ok "Public IP: $PUBLIC_IP"
else
    warn "Could not detect the public IP; pass --domain or set PANEL_PUBLIC_IP."
fi

read_mem_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)"
read_disk_gb="$(df -Pk /var 2>/dev/null | awk 'NR==2 {print int($4/1024/1024)}' || echo 0)"
(( read_mem_mb >= 900 )) || warn "Only ${read_mem_mb} MB RAM; the panel may be tight but can still run."
(( read_disk_gb >= 2 )) || warn "Only ${read_disk_gb} GB free on /var."

if (( COMPONENTS_ONLY )) && [[ ! -f "$APP_DIR/.env" || ! -f "$APP_DIR/artisan" ]]; then
    die "--components-only requires an existing panel installation at $APP_DIR."
fi

if [[ -f "$APP_DIR/.env" && -f "$APP_DIR/artisan" ]]; then
    UPGRADE=1
    EXISTING_APP_URL="$(read_env APP_URL)"
    EXISTING_SCHEME="$(url_scheme "$EXISTING_APP_URL")"
    EXISTING_URL_HOST="$(url_host "$EXISTING_APP_URL")"
    EXISTING_PANEL_PORT="$(url_port "$EXISTING_APP_URL")"
    EXISTING_PMA_PORT="$(url_port "$(read_env PHPMYADMIN_URL)")"
    EXISTING_PDNS_PORT="$(url_port "$(read_env PDNS_API_URL)")"
    ok "Existing installation found; upgrade mode (existing .env and database are kept)"
elif [[ -f "$APP_DIR/.env" ]]; then
    warn "$APP_DIR has an .env but no artisan file; it will be backed up before installing."
fi

existing_mailu_env="$(find_mailu_env || true)"
if [[ -n "$existing_mailu_env" ]]; then
    EXISTING_MAILU=1
    MAILU_ENV_FILE="$existing_mailu_env"
    [[ -n "$MAILU_DIR" ]] || MAILU_DIR="$(dirname "$existing_mailu_env")"
fi
MAILU_DIR="${MAILU_DIR:-/mailu}"

# Optional components: on by default for fresh installs, untouched on upgrades
# unless explicitly requested with --with-* / --no-*.
if (( UPGRADE )); then
    WITH_MYSQL="${OPT_MYSQL:-0}"
    WITH_PHPMYADMIN="${OPT_PHPMYADMIN:-0}"
    WITH_FAIL2BAN="${OPT_FAIL2BAN:-0}"
    WITH_POSTGRESQL="${OPT_POSTGRESQL:-0}"
    WITH_POWERDNS="${OPT_POWERDNS:-0}"
    WITH_MAILU="${OPT_MAILU:-0}"

    # On an existing server keep already-installed services in the run unless
    # the user explicitly turned them off.
    if [[ -z "$OPT_MYSQL" ]] && { systemctl is-active --quiet mysql 2>/dev/null || systemctl is-active --quiet mariadb 2>/dev/null; }; then
        WITH_MYSQL=1
    fi
    if [[ -z "$OPT_PHPMYADMIN" ]] && [[ -d /var/www/phpmyadmin ]]; then
        WITH_PHPMYADMIN=1
    fi
    if [[ -z "$OPT_FAIL2BAN" ]] && systemctl is-active --quiet fail2ban 2>/dev/null; then
        WITH_FAIL2BAN=1
    fi
    if [[ -z "$OPT_POSTGRESQL" ]] && { have psql || systemctl is-active --quiet postgresql 2>/dev/null; }; then
        WITH_POSTGRESQL=1
    fi
    if [[ -z "$OPT_POWERDNS" ]] && have pdns_server; then
        WITH_POWERDNS=1
    fi
    if [[ -z "$OPT_MAILU" ]] && (( EXISTING_MAILU )); then
        WITH_MAILU=1
    fi
else
    WITH_MYSQL="${OPT_MYSQL:-1}"
    WITH_PHPMYADMIN="${OPT_PHPMYADMIN:-1}"
    WITH_FAIL2BAN="${OPT_FAIL2BAN:-1}"
    WITH_POSTGRESQL="${OPT_POSTGRESQL:-0}"
    WITH_POWERDNS="${OPT_POWERDNS:-1}"
    WITH_MAILU="${OPT_MAILU:-1}"
fi

# phpMyAdmin cannot work without a MySQL server. Respect an explicit
# --no-mysql instead of silently turning MySQL back on.
if (( WITH_PHPMYADMIN )) && (( ! WITH_MYSQL )); then
    if [[ "${OPT_MYSQL:-}" == "0" ]]; then
        warn "phpMyAdmin requires MySQL; disabling phpMyAdmin because --no-mysql was given."
        WITH_PHPMYADMIN=0
    else
        WITH_MYSQL=1
    fi
fi

# ---------------------------------------------------------------- inputs ----
step "Panel settings"

if (( UPGRADE )); then
    [[ -z "$DOMAIN" ]] && DOMAIN="$EXISTING_URL_HOST"
    [[ -z "$ADMIN_EMAIL" ]] && ADMIN_EMAIL="$(read_env PANEL_ADMIN_EMAIL)"
    if [[ "$TIMEZONE" == "UTC" ]]; then
        existing_timezone="$(read_env APP_TIMEZONE)"
        [[ -n "$existing_timezone" ]] && TIMEZONE="$existing_timezone"
    fi

    # Preserve the existing scheme/port unless the user explicitly changed it.
    if (( ! NO_TLS_EXPLICIT )) && [[ "$EXISTING_SCHEME" == "http" ]]; then
        if (( DOMAIN_EXPLICIT )) && [[ -n "$DOMAIN" && "$DOMAIN" != "$EXISTING_URL_HOST" ]]; then
            # Moving an existing plain-HTTP/IP install to a real domain
            # enables TLS unless --no-tls was also passed.
            TLS=1
        else
            TLS=0
        fi
    fi
    if (( ! TLS )) && [[ -z "$PORT" && -n "$EXISTING_PANEL_PORT" ]]; then
        PORT="$EXISTING_PANEL_PORT"
    fi
fi

if [[ -z "$DOMAIN" ]]; then
    if ! on_tty && (( ! ASSUME_YES && ! NON_INTERACTIVE )); then
        info "No interactive terminal; using default IP mode (http://<server-ip>:8080)."
    fi
    DOMAIN="$(ask 'Panel domain (blank = serve http://<server-ip>:8080): ' '')"
fi

# Accept "host:port" typed into the prompt.
if [[ "$DOMAIN" =~ ^([^:]+):([0-9]{1,5})$ ]]; then
    DOMAIN="${BASH_REMATCH[1]}"
    PORT="${BASH_REMATCH[2]}"
    PORT_EXPLICIT=1
fi

# No domain, or a bare IP: serve over plain HTTP on a port.
if [[ -z "$DOMAIN" ]]; then
    if [[ -z "$PUBLIC_IP" ]]; then
        PUBLIC_IP="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="src") { print $(i+1); exit }}')"
    fi

    [[ -n "$PUBLIC_IP" ]] || die "Could not detect the server IP. Pass --domain panel.example.com or set PANEL_PUBLIC_IP."

    DOMAIN="$PUBLIC_IP"
    IS_IP=1
    TLS=0
    PORT="${PORT:-8080}"
    info "No domain: the panel will run at http://${DOMAIN}:${PORT} (plain HTTP)"
elif [[ "$DOMAIN" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]; then
    IS_IP=1
    TLS=0
    PORT="${PORT:-8080}"
    info "IP address given: the panel will run at http://${DOMAIN}:${PORT} (plain HTTP)"
elif [[ "$DOMAIN" == *:* ]]; then
    die "IPv6 addresses are not supported yet. Use an IPv4 address or a domain."
fi

if [[ -n "$PORT" ]]; then
    if ! [[ "$PORT" =~ ^[0-9]{1,5}$ ]] || (( PORT < 1 || PORT > 65535 )); then
        die "Invalid port: $PORT"
    fi
fi

if (( TLS )) && [[ -n "$PORT" ]]; then
    warn "--port is ignored when TLS is enabled (Caddy uses 443)."
    PORT=""
fi

[[ "$DOMAIN" == *" "* ]] && die "The host must not contain spaces."
if (( TLS )); then
    valid_domain "$DOMAIN" || die "Invalid domain: $DOMAIN"
fi

if (( TLS )) && [[ -z "$ACME_EMAIL" ]]; then
    ACME_EMAIL="$(ask "Email for Let's Encrypt notices [admin@${DOMAIN}]: " "admin@${DOMAIN}")"
fi
if [[ -n "$ACME_EMAIL" ]]; then
    valid_email "$ACME_EMAIL" || die "Invalid email: $ACME_EMAIL"
fi

default_admin_email="admin@${DOMAIN}"
(( IS_IP )) && default_admin_email="admin@panel.local"

if [[ -z "$ADMIN_EMAIL" ]]; then
    if (( UPGRADE )) && (( ! RESET_PASSWORD )); then
        # Upgrading an existing panel: never guess a different admin account.
        SKIP_ADMIN=1
    else
        ADMIN_EMAIL="$(ask "Admin login email [${default_admin_email}]: " "$default_admin_email")"
    fi
fi

if (( ! SKIP_ADMIN )); then
    valid_email "$ADMIN_EMAIL" || die "Invalid admin email: $ADMIN_EMAIL"
fi

if [[ -z "$ADMIN_PASSWORD" ]] && { (( ! UPGRADE )) || (( RESET_PASSWORD )); }; then
    ADMIN_PASSWORD="$(ask_secret "Admin password (blank = generate one): ")"
fi

if [[ -z "$ADMIN_PASSWORD" ]] && { (( ! UPGRADE )) || (( RESET_PASSWORD )); }; then
    ADMIN_PASSWORD="$(random_password)"
    info "Generated an admin password"
fi

if [[ -n "$ADMIN_PASSWORD" ]] && (( ${#ADMIN_PASSWORD} < 8 )); then
    die "The admin password must be at least 8 characters."
fi

if (( ! UPGRADE )); then
    ADMIN_NAME="$(ask "Admin display name [$ADMIN_NAME]: " "$ADMIN_NAME")"
else
    ADMIN_NAME="$(sed -n 's|^PANEL_ADMIN_NAME=||p' "$APP_DIR/.env" | head -1)"
    ADMIN_NAME="${ADMIN_NAME:-Panel Admin}"
fi

valid_timezone "$TIMEZONE" || die "Unknown timezone: $TIMEZONE"

# ---------------------------------------------------------------- powerdns ---
if (( WITH_POWERDNS )); then
    pdns_ns_default="$(read_env PDNS_DEFAULT_NAMESERVERS)"
    if [[ -z "$pdns_ns_default" ]] && (( ! IS_IP )) && valid_domain "$DOMAIN" && ! is_ip_embedded_domain "$DOMAIN"; then
        pdns_ns_base="$(default_domain_base "$DOMAIN")"
        pdns_ns_default="ns1.${pdns_ns_base},ns2.${pdns_ns_base}"
    fi

    PDNS_NAMESERVERS="$(normalize_nameservers "$PDNS_NAMESERVERS")"
    if [[ -z "$PDNS_NAMESERVERS" ]]; then
        PDNS_NAMESERVERS="$(ask "PowerDNS nameserver hostnames (comma separated, e.g. ns1.example.com,ns2.example.com) [${pdns_ns_default:-none}]: " "$pdns_ns_default")"
        PDNS_NAMESERVERS="$(normalize_nameservers "$PDNS_NAMESERVERS")"
    fi

    if [[ -n "$PDNS_NAMESERVERS" ]]; then
        ok "PowerDNS nameservers: ${PDNS_NAMESERVERS}"
    elif (( IS_IP )); then
        warn "No PowerDNS nameservers set yet. Pass --nameservers ns1.example.com,ns2.example.com (or set PDNS_DEFAULT_NAMESERVERS in .env) before creating DNS zones."
    else
        warn "No PowerDNS nameservers set yet; DNS zones cannot be created until PDNS_DEFAULT_NAMESERVERS is set."
    fi
fi

# --------------------------------------------------------------- mailu ------
MAIL_HOSTNAME="$(printf '%s' "$MAIL_HOSTNAME" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')"
MAIL_DOMAIN="$(printf '%s' "$MAIL_DOMAIN" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')"

if (( EXISTING_MAILU )); then
    if [[ -z "$MAIL_HOSTNAME" ]]; then
        MAIL_HOSTNAME="$(mailu_env_value HOSTNAMES "$MAILU_ENV_FILE")"
        MAIL_HOSTNAME="${MAIL_HOSTNAME%%,*}"
    fi
    [[ -n "$MAIL_HOSTNAME" ]] || MAIL_HOSTNAME="$(mailu_env_value HOSTNAME "$MAILU_ENV_FILE")"
    [[ -n "$MAIL_DOMAIN" ]] || MAIL_DOMAIN="$(mailu_env_value DOMAIN "$MAILU_ENV_FILE")"
    [[ -n "$MAILU_VERSION" ]] || MAILU_VERSION="$(mailu_env_value VERSION "$MAILU_ENV_FILE")"
    [[ -n "$MAILU_SUBNET" ]] || MAILU_SUBNET="$(mailu_env_value SUBNET "$MAILU_ENV_FILE")"
    [[ -n "$MAIL_ADMIN_PASSWORD" ]] || MAIL_ADMIN_PASSWORD="$(mailu_env_value INITIAL_ADMIN_PW "$MAILU_ENV_FILE")"
fi

if (( WITH_MAILU )); then
    if [[ -z "$MAIL_HOSTNAME" ]] && (( ! IS_IP )) && [[ -n "$DOMAIN" ]] && valid_domain "$DOMAIN"; then
        MAIL_HOSTNAME="mail.$(default_domain_base "$DOMAIN")"
    fi

    if [[ -z "$MAIL_HOSTNAME" ]] || ! valid_domain "$MAIL_HOSTNAME"; then
        if [[ "${OPT_MAILU:-}" == "1" ]]; then
            die "Mailu needs a valid mail hostname: pass --mail-hostname mail.example.com with a DNS A record pointing here."
        fi
        warn "Mailu skipped: no mail hostname available (pass --mail-hostname mail.example.com to enable it)."
        WITH_MAILU=0
    fi
fi

if (( WITH_MAILU )); then
    [[ -n "$MAIL_DOMAIN" ]] || MAIL_DOMAIN="$(default_domain_base "$MAIL_HOSTNAME")"
    valid_domain "$MAIL_DOMAIN" || die "Invalid Mailu mail domain: $MAIL_DOMAIN"
    [[ -n "$MAILU_VERSION" ]] || MAILU_VERSION="$MAILU_DEFAULT_VERSION"
    [[ -n "$MAILU_SUBNET" ]] || MAILU_SUBNET="$MAILU_DEFAULT_SUBNET"
    [[ "$MAILU_VERSION" =~ ^[A-Za-z0-9._-]+$ ]] || die "Invalid Mailu version: $MAILU_VERSION"
    [[ "$MAILU_SUBNET" =~ ^[0-9./]+$ ]] || die "Invalid Mailu subnet: $MAILU_SUBNET"
    if [[ -z "$MAIL_ADMIN_PASSWORD" ]]; then
        MAIL_ADMIN_PASSWORD="$(random_password)"
    fi
    if (( ! EXISTING_MAILU )); then
        if (( ${#MAIL_ADMIN_PASSWORD} < 8 )); then
            die "The Mailu admin password must be at least 8 characters."
        fi
        [[ "$MAIL_ADMIN_PASSWORD" =~ ^[A-Za-z0-9._-]+$ ]] || die "The Mailu admin password may only contain letters, digits, dots, dashes and underscores."
    fi
    MAILU_ENV_FILE="${MAILU_ENV_FILE:-${MAILU_DIR}/mailu.env}"
    ok "Mailu: ${MAIL_HOSTNAME} (domain ${MAIL_DOMAIN})"
fi

# DNS preflight (warning only; DNS may still be propagating).
if (( TLS )) && [[ -n "$PUBLIC_IP" ]]; then
    resolved="$(getent ahostsv4 "$DOMAIN" 2>/dev/null | awk 'NR==1 {print $1}' || true)"
    if [[ -n "$resolved" && "$resolved" != "$PUBLIC_IP" ]]; then
        warn "$DOMAIN resolves to $resolved, but this server looks like $PUBLIC_IP."
        warn "TLS will fail until the A record points here."
        confirm "Continue anyway?" "N" || die "Aborted. Fix DNS and re-run."
    elif [[ -z "$resolved" ]]; then
        warn "$DOMAIN does not resolve yet; TLS will wait for DNS."
    else
        ok "DNS: $DOMAIN → $resolved"
    fi
fi

# ------------------------------------------------------------ web server ----
step "Web server"

# Only ports 80/443 matter in TLS mode or when a domain is served on port 80.
# IP + port installs can coexist with nginx/apache on 80/443.
if (( TLS )) || [[ -z "$PORT" ]]; then
    if { have nginx && systemctl is-active --quiet nginx 2>/dev/null; } \
        || { have apache2 && systemctl is-active --quiet apache2 2>/dev/null; }; then
        warn "nginx/apache is active; Caddy needs ports 80/443. Stop it if Caddy cannot bind."
    fi
fi

# ------------------------------------------------------------- packages -----
step "Installing base packages"

apt_update || die "Could not refresh apt package lists."
if (( ! COMPONENTS_ONLY )); then
    apt_install \
        ca-certificates curl git unzip rsync cron procps util-linux sudo iproute2 openssl ufw \
        gnupg apt-transport-https software-properties-common \
        || die "Could not install base packages."
fi

systemctl enable --now cron >/dev/null 2>&1 || true
ok "Base tools ready"

if (( TLS )) || [[ -z "$PORT" ]]; then
    if (( TLS )); then
        required_ports="80 443"
        label="Ports 80/443"
    else
        required_ports="80"
        label="Port 80"
    fi
    for required_port in $required_ports; do
        if port_busy "$required_port" && ! port_busy_by_caddy "$required_port"; then
            die "${label} already in use by another service (port ${required_port}). Stop it or use IP + port mode."
        fi
    done
fi

# ---------------------------------------------------------- port selection --
step "Selecting ports"

if [[ -n "$PORT" ]]; then
    if ! port_available_for_upgrade "$PORT" "$EXISTING_PANEL_PORT"; then
        if (( PORT_EXPLICIT )); then
            die "Port ${PORT} is already in use."
        fi

        busy_port="$PORT"
        PORT="$(pick_free_port 8080 8099 || true)"
        [[ -n "$PORT" ]] || die "No free port found around ${busy_port}."
        info "Port ${busy_port} is busy — using ${PORT} instead"
    fi
fi

if (( WITH_PHPMYADMIN )) && (( ! TLS )); then
    panel_port_effective="${PORT:-80}"

    if (( ! PMA_PORT_SET )) && [[ -n "$EXISTING_PMA_PORT" ]]; then
        PMA_PORT="$EXISTING_PMA_PORT"
    fi

    if ! [[ "$PMA_PORT" =~ ^[0-9]{1,5}$ ]] || (( PMA_PORT < 1 || PMA_PORT > 65535 )); then
        die "Invalid --phpmyadmin-port: $PMA_PORT"
    fi

    if [[ "$PMA_PORT" == "$panel_port_effective" ]]; then
        if (( PMA_PORT_SET )); then
            die "phpMyAdmin port must differ from the panel port (${panel_port_effective})."
        fi
        PMA_PORT="$(pick_free_port 8081 8100 "$panel_port_effective" || true)"
        [[ -n "$PMA_PORT" ]] || die "No free port found for phpMyAdmin."
    elif ! port_available_for_upgrade "$PMA_PORT" "$EXISTING_PMA_PORT"; then
        if (( PMA_PORT_SET )); then
            die "Port ${PMA_PORT} is already in use for phpMyAdmin."
        fi

        busy_pma="$PMA_PORT"
        PMA_PORT="$(pick_free_port 8081 8100 "$panel_port_effective" || true)"
        [[ -n "$PMA_PORT" ]] || die "No free port found for phpMyAdmin."
        info "Port ${busy_pma} is busy — phpMyAdmin uses ${PMA_PORT}"
    fi
fi

if (( TLS )); then
    ok "URL:    https://${DOMAIN}/admin (TLS enabled)"
elif [[ -n "$PORT" ]]; then
    ok "URL:    http://${DOMAIN}:${PORT}/admin (plain HTTP, no domain)"
else
    ok "URL:    http://${DOMAIN}/admin (plain HTTP)"
fi
(( SKIP_ADMIN )) || ok "Admin:  $ADMIN_EMAIL"

add_php_repository() {
    info "Adding the deb.sury.org PHP repository"

    # The old ppa:ondrej/php PPA is frozen; Ubuntu (Jammy, Noble, Resolute) and
    # Debian releases both use packages.sury.org with the deb822 source file.
    local codename="${VERSION_CODENAME:-}"
    [[ -n "$codename" ]] || die "Cannot detect the OS codename."

    if ! curl_retry https://packages.sury.org/debsuryorg-archive-keyring.deb \
        -o "$TMP_DIR/debsuryorg-archive-keyring.deb"; then
        rm -f "$TMP_DIR/debsuryorg-archive-keyring.deb"
        warn "Could not download the PHP repository keyring"
        return 1
    fi

    if ! dpkg -i "$TMP_DIR/debsuryorg-archive-keyring.deb" >/dev/null 2>&1; then
        rm -f "$TMP_DIR/debsuryorg-archive-keyring.deb"
        warn "Could not install the PHP repository keyring"
        return 1
    fi
    rm -f "$TMP_DIR/debsuryorg-archive-keyring.deb"

    # Drop the deprecated PPA / old keyring source if present from an older run.
    rm -f /etc/apt/sources.list.d/php.list \
        /etc/apt/sources.list.d/sury-php.list \
        /etc/apt/sources.list.d/ondrej-ubuntu-php.list \
        /etc/apt/sources.list.d/ondrej-ubuntu-php.sources
    mkdir -p /etc/apt/sources.list.d
    cat > /etc/apt/sources.list.d/php.sources <<EOF
Types: deb
URIs: https://packages.sury.org/php/
Suites: ${codename}
Components: main
Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg
EOF
}

php_series_available() {
    apt-cache show "php${1}-cli" >/dev/null 2>&1
}

php_fpm_available() {
    apt-cache show "php${1}-fpm" >/dev/null 2>&1
}

preferred_php_series() {
    local candidate

    for candidate in 8.4 8.3; do
        if php_series_available "$candidate"; then
            printf '%s' "$candidate"
            return 0
        fi
    done

    return 1
}

latest_php_series() {
    local candidate

    while IFS= read -r candidate; do
        if php_series_available "$candidate"; then
            printf '%s' "$candidate"
            return 0
        fi
    done < <(
        apt-cache pkgnames 2>/dev/null \
            | sed -n 's/^php\([0-9]\+\.[0-9]\+\)-cli$/\1/p' \
            | sort -rVu
    )

    return 1
}

refresh_php_repository() {
    if ! add_php_repository; then
        warn "PHP repository setup failed; trying the distribution packages."
        return 0
    fi

    if ! apt_update; then
        warn "Could not refresh the PHP repository; falling back to distribution packages"
        rm -f /etc/apt/sources.list.d/php.sources /etc/apt/sources.list.d/php.list
        apt_update || die "Could not refresh apt package lists."
    fi
}

php_pkg_installed() {
    local status
    status="$(dpkg-query -W -f='${Status}' "$1" 2>/dev/null || true)"
    [[ "$status" == "install ok installed" ]]
}

# Avoid grep -q causing a pipefail false negative when PHP closes stdout early.
php_has_module() {
    local php_bin="$1" module="$2" modules
    modules="$("$php_bin" -m 2>/dev/null || true)"
    printf '%s\n' "$modules" | grep -qi "^${module}$"
}

php_extension_modules() {
    case "$1" in
        sqlite3) printf '%s\n' sqlite3 pdo_sqlite ;;
        mysql)   printf '%s\n' mysqli pdo_mysql ;;
        xml)     printf '%s\n' dom simplexml xml xmlreader xmlwriter ;;
        *)       printf '%s\n' "$1" ;;
    esac
}

php_extension_loaded() {
    local php_bin="$1" ext="$2" module
    while IFS= read -r module; do
        php_has_module "$php_bin" "$module" || return 1
    done < <(php_extension_modules "$ext")
}

enable_php_extension() {
    local version="$1" ext="$2" module
    have phpenmod || return 0
    while IFS= read -r module; do
        phpenmod -v "$version" "$module" >/dev/null 2>&1 || true
    done < <(php_extension_modules "$ext")
}

install_php() {
    step "Installing PHP"

    if [[ -n "$PHP_VER" ]]; then
        [[ "$PHP_VER" =~ ^[0-9]+\.[0-9]+$ ]] || die "Invalid --php version: $PHP_VER (use e.g. 8.4)"
        dpkg --compare-versions "$PHP_VER" ge "8.3" || die "PHP 8.3+ is required (got $PHP_VER)"
    fi

    if [[ -z "$PHP_VER" ]] && have php; then
        local v
        v="$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo 0)"
        if dpkg --compare-versions "$v" ge "8.3" 2>/dev/null; then
            PHP_VER="${v%.*}"
        fi
    fi

    # Prefer PHP 8.4 / 8.3 from the already configured repositories.
    if [[ -z "$PHP_VER" ]]; then
        PHP_VER="$(preferred_php_series || true)"
    fi

    # Explicit --php series, or nothing suitable locally: add deb.sury.org.
    if [[ -z "$PHP_VER" ]] || { { ! php_pkg_installed "php${PHP_VER}-cli" || ! php_pkg_installed "php${PHP_VER}-fpm"; } \
        && { ! php_series_available "$PHP_VER" || ! php_fpm_available "$PHP_VER"; }; }; then
        refresh_php_repository
    fi

    if [[ -z "$PHP_VER" ]]; then
        PHP_VER="$(preferred_php_series || true)"
    fi

    # Newer distribution releases (e.g. Ubuntu 26.04) may only ship PHP 8.5+.
    if [[ -z "$PHP_VER" ]]; then
        PHP_VER="$(latest_php_series || true)"
    fi

    # If the added repository does not carry a PHP 8.3+ package for this OS,
    # fall back to the distribution repositories instead of failing outright.
    if [[ -z "$PHP_VER" && -f /etc/apt/sources.list.d/php.sources ]]; then
        warn "No PHP 8.3+ package in the added repository; trying distribution packages."
        rm -f /etc/apt/sources.list.d/php.sources /etc/apt/sources.list.d/php.list
        apt_update || die "Could not refresh distribution package lists."
        PHP_VER="$(preferred_php_series || latest_php_series || true)"
    fi

    [[ -n "$PHP_VER" ]] || die "PHP 8.3+ is not available from apt."

    if ! php_pkg_installed "php${PHP_VER}-cli" || ! php_pkg_installed "php${PHP_VER}-fpm"; then
        info "Installing php${PHP_VER} CLI and FPM"
        apt_install "php${PHP_VER}-cli" "php${PHP_VER}-fpm" || die "Could not install php${PHP_VER} CLI/FPM."
    fi

    local php_bin="/usr/bin/php${PHP_VER}"
    if [[ ! -x "$php_bin" ]]; then
        php_bin="$(command -v "php${PHP_VER}" || true)"
    fi
    [[ -n "$php_bin" && -x "$php_bin" ]] || die "PHP binary not found: php${PHP_VER}"

    local extensions=(mbstring xml curl zip sqlite3 mysql intl bcmath gd)
    local missing=() packages=() ext pkg
    for ext in "${extensions[@]}"; do
        if ! php_extension_loaded "$php_bin" "$ext"; then
            if apt-cache show "php${PHP_VER}-${ext}" >/dev/null 2>&1; then
                missing+=("$ext")
                packages+=("php${PHP_VER}-${ext}")
            else
                warn "PHP extension package php${PHP_VER}-${ext} is not available from apt."
            fi
        fi
    done

    if (( ${#missing[@]} )); then
        info "Installing PHP extensions: ${packages[*]}"
        if ! apt_install "${packages[@]}"; then
            warn "Batch PHP extension install failed; retrying one package at a time."
            for pkg in "${packages[@]}"; do
                apt_install "$pkg" || warn "Could not install ${pkg}."
            done
        fi
        dpkg --configure -a >/dev/null 2>&1 || true
    fi

    # Packages from a partial run may be installed without their module ini
    # files enabled (or left half-configured). Enable and reinstall as needed.
    for ext in "${extensions[@]}"; do
        enable_php_extension "$PHP_VER" "$ext"
    done

    for ext in "${extensions[@]}"; do
        php_extension_loaded "$php_bin" "$ext" && continue
        pkg="php${PHP_VER}-${ext}"
        if php_pkg_installed "$pkg"; then
            warn "PHP extension ${ext} is installed via ${pkg} but not loaded; reinstalling."
            apt_install --reinstall "$pkg" || warn "Could not reinstall ${pkg}."
            dpkg --configure -a >/dev/null 2>&1 || true
            enable_php_extension "$PHP_VER" "$ext"
        fi
    done

    PHP_BIN="$php_bin"
    local required_ext
    for required_ext in mbstring xml curl zip sqlite3 mysql; do
        php_extension_loaded "$PHP_BIN" "$required_ext" \
            || die "Required PHP extension missing: ${required_ext} (php${PHP_VER}-${required_ext}). Check: ${PHP_BIN} -m; dpkg -l 'php${PHP_VER}-*'"
    done

    systemctl enable "php${PHP_VER}-fpm" >/dev/null 2>&1 || true
    systemctl start "php${PHP_VER}-fpm" >/dev/null 2>&1 || warn "PHP-FPM did not start yet; it will be restarted after configuration."
    ok "PHP ${PHP_VER} ($PHP_BIN)"
}

composer_ready() {
    have composer && composer --version 2>/dev/null | grep -qE 'Composer version 2\.'
}

install_composer() {
    if composer_ready; then
        ok "Composer already installed ($(composer --version 2>/dev/null | awk '{print $3}'))"
        return
    fi

    step "Installing Composer"
    local attempt sig installed=0
    for attempt in 1 2 3; do
        sig="$(curl_retry https://composer.github.io/installer.sig 2>/dev/null || true)"
        if [[ -n "$sig" ]] \
            && curl_retry https://getcomposer.org/installer -o "$TMP_DIR/composer-setup.php" \
            && "$PHP_BIN" -r "if (hash_file('sha384', '$TMP_DIR/composer-setup.php') !== '$sig') { fwrite(STDERR, 'Composer signature mismatch'.PHP_EOL); exit(1); }" \
            && "$PHP_BIN" "$TMP_DIR/composer-setup.php" --install-dir=/usr/local/bin --filename=composer --quiet; then
            installed=1
            break
        fi
        warn "Composer installation failed (attempt ${attempt}/3)"
        rm -f "$TMP_DIR/composer-setup.php"
        sleep "$((attempt * 2))" || true
    done
    rm -f "$TMP_DIR/composer-setup.php"
    hash -r 2>/dev/null || true
    if (( ! installed )) || ! composer_ready; then
        die "Could not install Composer."
    fi
    ok "Composer installed ($(composer --version 2>/dev/null | awk '{print $3}'))"
}

install_caddy() {
    if have caddy; then
        ok "Caddy already installed ($(caddy version 2>/dev/null | head -1))"
    else
        step "Installing Caddy"
        local attempt installed=0
        mkdir -p /usr/share/keyrings /etc/apt/sources.list.d
        for attempt in 1 2 3; do
            if curl_retry https://dl.cloudsmith.io/public/caddy/stable/gpg.key -o "$TMP_DIR/caddy.key" \
                && gpg --batch --yes --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg < "$TMP_DIR/caddy.key" \
                && curl_retry https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt -o /etc/apt/sources.list.d/caddy-stable.list \
                && apt_update \
                && apt_install caddy; then
                installed=1
                break
            fi
            warn "Caddy installation failed (attempt ${attempt}/3)"
            sleep "$((attempt * 2))" || true
        done
        rm -f "$TMP_DIR/caddy.key"
        (( installed )) || die "Could not install Caddy."
        systemctl enable --now caddy >/dev/null 2>&1 || true
        ok "Caddy installed"
    fi

    # Caddy must read the app and connect to the www-data FPM socket.
    if id caddy >/dev/null 2>&1 && ! id -nG caddy | tr ' ' '\n' | grep -qx www-data; then
        usermod -aG www-data caddy
        ok "Added the caddy user to the www-data group"
    fi
}

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR:-}"' EXIT

install_php
if (( ! COMPONENTS_ONLY )); then
    install_composer
fi
install_caddy

# ---------------------------------------------------------------- source ----
if (( COMPONENTS_ONLY )); then
    [[ -f "$APP_DIR/artisan" && -f "$APP_DIR/.env" ]] \
        || die "--components-only requires an existing panel installation at $APP_DIR."
    info "Components-only mode: keeping the existing panel code at $APP_DIR"
    ok "Code ready"
else
step "Fetching the panel code"

source_tarball_url() {
    local slug="${REPO_URL#https://github.com/}"
    slug="${slug%.git}"

    if [[ "$REPO_URL" == https://github.com/* && "$slug" == */* && "$slug" != */*/* ]]; then
        printf 'https://codeload.github.com/%s/tar.gz/refs/heads/%s' "$slug" "$BRANCH"
    fi
}

fetch_source_into() {
    local dest="$1" attempt tarball

    mkdir -p "$(dirname "$dest")"
    rm -rf "$dest"

    for attempt in 1 2 3; do
        if git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$dest" >/dev/null 2>&1; then
            return 0
        fi
        warn "git clone failed (attempt ${attempt}/3)"
        rm -rf "$dest"
        sleep "$((attempt * 3))" || true
    done

    tarball="$(source_tarball_url || true)"
    if [[ -n "$tarball" ]]; then
        info "Falling back to the GitHub source archive"
        mkdir -p "$dest"
        if curl_retry "$tarball" -o "$TMP_DIR/panel-source.tar.gz" \
            && tar -xzf "$TMP_DIR/panel-source.tar.gz" --strip-components=1 -C "$dest"; then
            rm -f "$TMP_DIR/panel-source.tar.gz"
            return 0
        fi
        rm -rf "$dest" "$TMP_DIR/panel-source.tar.gz"
    fi

    return 1
}

sync_source_tree() {
    local source="$1"

    # Keep server-only state and installed dependency/build directories. Do
    # not use --delete: files placed in public/ by the operator (verification
    # HTML, uploads) must survive an upgrade.
    rsync -a \
        --exclude '/.git/' \
        --exclude '/.env' \
        --exclude '/.env.backup' \
        --exclude '/.env.production' \
        --exclude '/database/*.sqlite*' \
        --exclude '/storage/' \
        --exclude '/public/build/' \
        --exclude '/public/storage' \
        --exclude '/vendor/' \
        --exclude '/node_modules/' \
        "$source/" "$APP_DIR/"
}

if [[ -n "$SRC_DIR" ]]; then
    if [[ "$SRC_DIR" == "$APP_DIR" ]]; then
        info "Using the current checkout at $APP_DIR"
    else
        mkdir -p "$APP_DIR"
        info "Copying $SRC_DIR → $APP_DIR"
        rsync -a \
            --exclude '/.git/' \
            --exclude '/.env' \
            --exclude '/.env.backup' \
            --exclude '/.env.production' \
            --exclude '/database/*.sqlite*' \
            --exclude '/storage/' \
            --exclude '/public/build/' \
            --exclude '/public/storage' \
            --exclude '/vendor/' \
            --exclude '/node_modules/' \
            "$SRC_DIR/" "$APP_DIR/"
    fi
elif [[ -d "$APP_DIR/.git" ]]; then
    info "Updating $APP_DIR from origin/$BRANCH"
    git -C "$APP_DIR" remote set-url origin "$REPO_URL" >/dev/null 2>&1 || true
    git_ok=0
    for attempt in 1 2 3; do
        if git -C "$APP_DIR" fetch --depth 1 origin "$BRANCH"; then
            git_ok=1
            break
        fi
        warn "git fetch failed (attempt ${attempt}/3)"
        sleep "$((attempt * 3))" || true
    done
    if (( git_ok )); then
        git -C "$APP_DIR" reset --hard "origin/$BRANCH" || die "Could not reset $APP_DIR to origin/$BRANCH."
    else
        warn "git fetch failed; syncing from a fresh source copy instead."
        fetch_source_into "$TMP_DIR/source" || die "Could not fetch the panel source."
        sync_source_tree "$TMP_DIR/source"
    fi
elif [[ -f "$APP_DIR/.env" && -f "$APP_DIR/artisan" ]]; then
    info "Existing installation has no .git checkout; syncing code while keeping .env, database and storage"
    fetch_source_into "$TMP_DIR/source" || die "Could not fetch the panel source."
    sync_source_tree "$TMP_DIR/source"
else
    if [[ -z "$APP_DIR" || "$APP_DIR" == "/" ]]; then
        die "Refusing to install into '$APP_DIR'. Pass a valid --dir."
    fi
    if [[ -d "$APP_DIR" && -n "$(ls -A "$APP_DIR" 2>/dev/null)" ]]; then
        preinstall_backup="${APP_DIR}.pre-install.$(date -u +%Y%m%d%H%M%S)"
        mv "$APP_DIR" "$preinstall_backup"
        warn "Existing non-panel directory moved to ${preinstall_backup}"
    else
        rm -rf "$APP_DIR"
    fi
    info "Cloning $REPO_URL ($BRANCH) → $APP_DIR"
    fetch_source_into "$APP_DIR" || die "Could not fetch the panel source."
fi

[[ -f "$APP_DIR/artisan" ]] || die "Panel checkout is incomplete: $APP_DIR/artisan is missing."
ok "Code ready"
fi

if (( ! COMPONENTS_ONLY )); then
# Old config/route caches can mask new .env values or new config keys during
# composer scripts and migrations.
rm -f "$APP_DIR/bootstrap/cache/config.php" \
    "$APP_DIR/bootstrap/cache/routes-v7.php" \
    "$APP_DIR/bootstrap/cache/routes.php" \
    "$APP_DIR/bootstrap/cache/events.php" 2>/dev/null || true

step "Installing PHP dependencies"
composer_bin="$(command -v composer || true)"
[[ -n "$composer_bin" ]] || die "Composer is not available."
composer_ok=0
for attempt in 1 2 3; do
    if ( cd "$APP_DIR" && "$PHP_BIN" "$composer_bin" install \
        --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress ); then
        composer_ok=1
        break
    fi
    warn "Composer install failed (attempt ${attempt}/3); retrying..."
    sleep "$((attempt * 3))" || true
done
(( composer_ok )) || die "Composer install failed after 3 attempts (see $LOG_FILE)."
ok "Composer dependencies installed"
fi

# ------------------------------------------------------------------ .env ----
step "Configuring the environment"

if (( TLS )); then
    APP_URL="https://${DOMAIN}"
elif [[ -n "$PORT" ]]; then
    APP_URL="http://${DOMAIN}:${PORT}"
else
    APP_URL="http://${DOMAIN}"
fi

mail_domain="$DOMAIN"
(( IS_IP )) && mail_domain="panel.local"

secure_cookie=true
(( TLS )) || secure_cookie=false

if [[ -f "$APP_DIR/.env" ]]; then
    existing_url_now="$(read_env APP_URL)"
    if [[ "$existing_url_now" != "$APP_URL" ]]; then
        set_env APP_URL "$APP_URL"
        info "Updated APP_URL to $APP_URL"
    fi

    existing_cookie="$(read_env SESSION_SECURE_COOKIE)"
    if [[ "$existing_cookie" != "$secure_cookie" ]]; then
        set_env SESSION_SECURE_COOKIE "$secure_cookie"
        info "Updated SESSION_SECURE_COOKIE to $secure_cookie"
    fi

    if [[ -z "$(read_env APP_KEY)" ]]; then
        ( cd "$APP_DIR" && "$PHP_BIN" artisan key:generate --force --no-interaction >/dev/null ) \
            || die "Could not generate APP_KEY in $APP_DIR/.env."
    fi

    ok "Keeping the existing .env"
else
    mkdir -p "$APP_DIR/database"
    touch "$APP_DIR/database/database.sqlite"

    cat > "$APP_DIR/.env" <<'ENVEOF'
APP_NAME="VPS Panel"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=__APP_URL__
APP_TIMEZONE=__TIMEZONE__
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=en_US
APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=warning
DB_CONNECTION=sqlite
DB_DATABASE=__DB_PATH__
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=__SECURE_COOKIE__
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=database
CACHE_STORE=database
MAIL_MAILER=log
MAIL_SCHEME=null
MAIL_HOST=127.0.0.1
MAIL_PORT=2525
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_FROM_ADDRESS="panel@__MAIL_DOMAIN__"
MAIL_FROM_NAME="${APP_NAME}"
VITE_APP_NAME="${APP_NAME}"
PANEL_ADMIN_EMAIL=__ADMIN_EMAIL__
PANEL_ADMIN_NAME="__ADMIN_NAME__"

# Read-only MySQL access for the Database pages (optional).
# DB_READONLY_USERNAME=
# DB_READONLY_PASSWORD=

# MySQL admin access for Databases / Backups (written by the installer).
# DB_ADMIN_USERNAME=
# DB_ADMIN_PASSWORD=

# PowerDNS API for the DNS zones page (written by the installer).
# PDNS_API_URL=http://127.0.0.1:8081
# PDNS_API_KEY=
# PDNS_SERVER_ID=localhost
# PDNS_DEFAULT_NAMESERVERS=ns1.example.com,ns2.example.com

# Optional Cloudflare DNS fallback token (Zone:DNS:Edit).
# CLOUDFLARE_API_TOKEN=

# Server IP used for default A records, local backup retention.
# PANEL_SERVER_IP=
# PANEL_BACKUP_RETENTION_DAYS=14
# PHPMYADMIN_URL=/phpmyadmin/

# Google Drive backups (optional).
# GOOGLE_DRIVE_CLIENT_ID=
# GOOGLE_DRIVE_CLIENT_SECRET=
# GOOGLE_DRIVE_FOLDER_ID=
# GOOGLE_DRIVE_BACKUP_RETENTION_DAYS=30
ENVEOF

    sed -i \
        -e "s|__APP_URL__|$(sed_escape "$APP_URL")|g" \
        -e "s|__TIMEZONE__|$(sed_escape "$TIMEZONE")|g" \
        -e "s|__DB_PATH__|$(sed_escape "${APP_DIR}/database/database.sqlite")|g" \
        -e "s|__SECURE_COOKIE__|${secure_cookie}|g" \
        -e "s|__MAIL_DOMAIN__|$(sed_escape "$mail_domain")|g" \
        -e "s|__ADMIN_EMAIL__|$(sed_escape "$ADMIN_EMAIL")|g" \
        -e "s|__ADMIN_NAME__|$(sed_escape "$ADMIN_NAME")|g" \
        -e "s|__DOMAIN__|$(sed_escape "$DOMAIN")|g" \
        "$APP_DIR/.env"

    ( cd "$APP_DIR" && "$PHP_BIN" artisan key:generate --force --no-interaction >/dev/null ) \
        || die "Could not generate APP_KEY in $APP_DIR/.env."
    ok "Created $APP_DIR/.env (SQLite)"
fi

mkdir -p "$APP_DIR/database" "$APP_DIR/storage/framework/cache" \
    "$APP_DIR/storage/framework/sessions" "$APP_DIR/storage/framework/views" \
    "$APP_DIR/storage/logs" "$APP_DIR/bootstrap/cache"
[[ -f "$APP_DIR/database/database.sqlite" ]] || touch "$APP_DIR/database/database.sqlite"

if [[ -z "$(read_env PANEL_SERVER_IP)" && -n "$PUBLIC_IP" ]]; then
    set_env PANEL_SERVER_IP "$PUBLIC_IP"
fi
if [[ -z "$(read_env PANEL_BACKUP_RETENTION_DAYS)" ]]; then
    set_env PANEL_BACKUP_RETENTION_DAYS 14
fi

# --------------------------------------------------------------- assets -----
if (( ! COMPONENTS_ONLY )); then
step "Building front-end assets"

node_version_ok() {
    have node || return 1

    local v
    v="$(node -p 'process.versions.node' 2>/dev/null || echo 0)"
    dpkg --compare-versions "$v" ge "20.19" 2>/dev/null
}

install_node_tarball() {
    local arch base sums file expected actual

    case "$ARCH" in
        x86_64) arch=x64 ;;
        aarch64) arch=arm64 ;;
        *) warn "No Node.js archive fallback for architecture $ARCH"; return 1 ;;
    esac

    base="https://nodejs.org/dist/latest-v22.x"
    sums="$(curl_retry "$base/SHASUMS256.txt" 2>/dev/null || true)"
    file="$(printf '%s\n' "$sums" | awk -v suffix="linux-${arch}.tar.gz" '$2 ~ suffix"$" {print $2; exit}')"
    expected="$(printf '%s\n' "$sums" | awk -v name="$file" '$2 == name {print $1; exit}')"

    if [[ -z "$file" || -z "$expected" ]]; then
        warn "Could not resolve a Node.js download from nodejs.org."
        return 1
    fi

    if ! curl_retry "$base/$file" -o "$TMP_DIR/$file"; then
        rm -f "$TMP_DIR/$file"
        return 1
    fi

    actual="$(sha256sum "$TMP_DIR/$file" | awk '{print $1}')"
    if [[ "$actual" != "$expected" ]]; then
        warn "Node.js archive checksum mismatch."
        rm -f "$TMP_DIR/$file"
        return 1
    fi

    rm -rf /usr/local/lib/nodejs
    mkdir -p /usr/local/lib/nodejs
    if ! tar -xzf "$TMP_DIR/$file" --strip-components=1 -C /usr/local/lib/nodejs; then
        rm -f "$TMP_DIR/$file"
        return 1
    fi
    rm -f "$TMP_DIR/$file"

    ln -sf /usr/local/lib/nodejs/bin/node /usr/local/bin/node
    ln -sf /usr/local/lib/nodejs/bin/npm /usr/local/bin/npm
    ln -sf /usr/local/lib/nodejs/bin/npx /usr/local/bin/npx
    hash -r 2>/dev/null || true

    node_version_ok && have npm
}

ensure_node() {
    if node_version_ok && have npm; then
        return 0
    fi

    if ! node_version_ok || ! have npm; then
        if ! node_version_ok && have node; then
            info "Node $(node -v) is too old for Vite 8; installing Node 22"
        elif ! node_version_ok; then
            info "Node.js is not installed; installing Node 22"
        else
            info "npm is missing; reinstalling Node 22"
        fi

        apt_update || warn "Could not refresh apt lists before installing Node.js."
        node_source_ok=0
        if curl_retry https://deb.nodesource.com/setup_22.x -o "$TMP_DIR/nodesource_setup.sh" \
            && bash "$TMP_DIR/nodesource_setup.sh" >/dev/null 2>&1 \
            && apt_install nodejs; then
            node_source_ok=1
        fi
        rm -f "$TMP_DIR/nodesource_setup.sh"

        if (( ! node_source_ok )) || ! node_version_ok || ! have npm; then
            warn "NodeSource setup did not provide Node 22 with npm; trying the official Node.js archive."
            install_node_tarball || die "Could not install Node.js 22."
        fi
    fi

    node_version_ok || die "Node.js 20.19+ is required but could not be installed."
    have npm || die "npm is not available after installing Node.js."
    ok "Node $(node -v)"
}

assets_hash() {
    (
        cd "$APP_DIR" || exit 1
        cat package.json package-lock.json vite.config.js 2>/dev/null || true
        find resources -type f -print0 2>/dev/null | sort -z | xargs -0 -r cat 2>/dev/null || true
    ) | sha256sum | awk '{print $1}'
}

assets_stale() {
    local current built
    current="$(assets_hash)"
    built="$(cat "$APP_DIR/public/build/.panel-assets-hash" 2>/dev/null || true)"
    [[ ! -f "$APP_DIR/public/build/manifest.json" || "$current" != "$built" ]]
}

if assets_stale; then
    ensure_node

    npm_ok=0
    for attempt in 1 2 3; do
        if ( cd "$APP_DIR" && npm ci --no-audit --no-fund --loglevel=error ); then
            npm_ok=1
            break
        fi
        warn "npm ci failed (attempt ${attempt}/3); retrying..."
        sleep "$((attempt * 3))" || true
    done

    if (( ! npm_ok )); then
        warn "npm ci failed; trying npm install without rewriting the lockfile."
        ( cd "$APP_DIR" && npm install --no-package-lock --no-audit --no-fund --loglevel=error ) \
            || die "Could not install front-end dependencies."
    fi

    build_ok=0
    for attempt in 1 2 3; do
        if ( cd "$APP_DIR" && npm run build ); then
            build_ok=1
            break
        fi
        warn "npm run build failed (attempt ${attempt}/3); retrying..."
        sleep "$((attempt * 3))" || true
    done
    (( build_ok )) || die "Front-end asset build failed."
    [[ -f "$APP_DIR/public/build/manifest.json" ]] || die "Asset build finished but public/build/manifest.json is missing."
    assets_hash > "$APP_DIR/public/build/.panel-assets-hash"
    ok "Assets built"
else
    ok "Assets are up to date"
fi
fi

# ------------------------------------------------------------- permissions --
if (( ! COMPONENTS_ONLY )); then
step "Setting permissions"

chown -R root:www-data "$APP_DIR"
chmod -R u+rwX,g+rX,o-rwx "$APP_DIR"
chown -R www-data:www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" "$APP_DIR/database"
chmod -R ug+rwX "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" "$APP_DIR/database"
chown root:www-data "$APP_DIR/.env"
chmod 640 "$APP_DIR/.env"

mkdir -p "$APP_DIR/storage/app/public"
if [[ ! -e "$APP_DIR/public/storage" ]]; then
    if [[ -L "$APP_DIR/public/storage" ]]; then
        rm -f "$APP_DIR/public/storage"
    fi
    if ! { ln -s ../storage/app/public "$APP_DIR/public/storage" \
        && chown -h root:www-data "$APP_DIR/public/storage"; }; then
        warn "Could not create public/storage symlink."
    fi
fi
ok "Ownership: root:www-data, runtime dirs owned by www-data"

# --------------------------------------------------------------- database ---
step "Preparing the database"

run_as_www optimize:clear >/dev/null 2>&1 || true
run_as_www migrate --force || die "Database migration failed. Check $APP_DIR/storage/logs and $LOG_FILE."
ok "Migrations applied"

install_args=(panel:install --name="$ADMIN_NAME" --skip-migrate --email="$ADMIN_EMAIL")
if (( RESET_PASSWORD )); then
    install_args+=(--force)
fi
if [[ -n "$ADMIN_PASSWORD" ]]; then
    install_args+=(--password="$ADMIN_PASSWORD")
fi

if (( ! UPGRADE )) || (( RESET_PASSWORD )); then
    CREATED_ADMIN=1
fi

if (( ! SKIP_ADMIN )); then
    if ! run_as_www "${install_args[@]}"; then
        die "Admin creation failed. Run: cd $APP_DIR && $PHP_BIN artisan panel:install --email=$ADMIN_EMAIL"
    fi
else
    info "Existing admin kept (pass --reset-password to set a new one)"
fi
fi

# ---------------------------------------------------------------- helpers ---
if (( ! COMPONENTS_ONLY )); then
step "Installing privileged helpers"

for helper in panel-upgrade panel-firewall panel-caddy panel-service panel-connect panel-setup panel-update panel-files panel-node panel-sftp panel-deploy; do
    [[ -f "$APP_DIR/deploy/$helper" ]] || continue
    install -o root -g root -m 0755 "$APP_DIR/deploy/$helper" "/usr/local/bin/$helper"
    ok "Installed /usr/local/bin/$helper"
done

# Keep a root-owned copy of this installer for the panel-setup helper. The
# app directory can be writable by www-data, so executing its copy as root
# would be unsafe.
if [[ -f "$APP_DIR/deploy/install.sh" ]]; then
    install -d -o root -g root -m 0755 /usr/local/lib/panel
    install -o root -g root -m 0755 "$APP_DIR/deploy/install.sh" /usr/local/lib/panel/panel-install.sh
    printf 'PANEL_APP_DIR=%s\n' "$APP_DIR" > /etc/panel-setup.conf
    chown root:root /etc/panel-setup.conf
    chmod 0644 /etc/panel-setup.conf
    ok "Installed panel component installer"
fi

# The panel self-update helper reads its checkout path from this root-owned file
# instead of accepting a path on the command line.
printf 'APP_DIR="%s"\nBRANCH="%s"\n' "$APP_DIR" "$BRANCH" > /etc/panel-update.conf
chown root:root /etc/panel-update.conf
chmod 0644 /etc/panel-update.conf
ok "Installed /etc/panel-update.conf"

if [[ -f "$APP_DIR/deploy/panel-upgrade.allowlist" && ! -f /etc/panel-upgrade.allowlist ]]; then
    install -o root -g root -m 0644 "$APP_DIR/deploy/panel-upgrade.allowlist" /etc/panel-upgrade.allowlist
    sed -i "s/^php[0-9.]\+-\*/php${PHP_VER}-*/" /etc/panel-upgrade.allowlist
    ok "Installed /etc/panel-upgrade.allowlist"
fi

for sudoers in panel-sudoers panel-firewall.sudoers panel-caddy.sudoers panel-service.sudoers panel-connect.sudoers panel-setup.sudoers panel-update.sudoers panel-files.sudoers panel-node.sudoers panel-sftp.sudoers; do
    [[ -f "$APP_DIR/deploy/$sudoers" ]] || continue
    if visudo -cf "$APP_DIR/deploy/$sudoers" >/dev/null 2>&1; then
        install -o root -g root -m 0440 "$APP_DIR/deploy/$sudoers" "/etc/sudoers.d/${sudoers%.sudoers}"
        ok "Installed /etc/sudoers.d/${sudoers%.sudoers}"
    else
        warn "Invalid sudoers file skipped: $sudoers"
    fi
done

# Caddy access logs for domain traffic metrics.
if id caddy >/dev/null 2>&1; then
    install -d -o caddy -g www-data -m 0775 /var/log/caddy
else
    install -d -o www-data -g www-data -m 0775 /var/log/caddy
fi

# ------------------------------------------------------------ server sync ---
step "Preparing Server Connect sync"

install -d -o root -g root -m 0755 /var/lib/panel-connect
install -d -o root -g root -m 0700 /var/lib/panel-connect/mysql-backups /var/lib/panel-connect/tmp

sync_probe=""
if [[ -x /usr/local/bin/panel-connect ]]; then
    sync_probe="$(/usr/local/bin/panel-connect syncthing-ensure </dev/null 2>&1 || true)"
fi

if printf '%s' "$sync_probe" | grep -q '"ok":true'; then
    ok "Syncthing is installed and running; Server Connect only needs pairing"
else
    warn "Could not prepare Syncthing for Server Connect."
    [[ -n "$sync_probe" ]] && info "panel-connect: $sync_probe"
fi
fi

# ------------------------------------------------------- optional components
mysql_admin() {
    if mysql --protocol=socket -uroot -e 'SELECT 1' >/dev/null 2>&1; then
        mysql --protocol=socket -uroot "$@"
    elif [[ -r /etc/mysql/debian.cnf ]] && mysql --defaults-file=/etc/mysql/debian.cnf -e 'SELECT 1' >/dev/null 2>&1; then
        mysql --defaults-file=/etc/mysql/debian.cnf "$@"
    else
        return 1
    fi
}
mysql_admin_ok() { mysql_admin -e 'SELECT 1' >/dev/null 2>&1; }
mysql_root_ok() { mysql_admin_ok; }

install_mysql() {
    step "Installing MySQL"

    if have mysql && { systemctl is-active --quiet mysql 2>/dev/null || systemctl is-active --quiet mariadb 2>/dev/null; }; then
        ok "MySQL is already running"
    else
        local pkg="mysql-server" svc="mysql"
        if [[ "${ID:-}" != "ubuntu" ]]; then
            pkg="default-mysql-server"
            svc="mariadb"
        fi

        info "Installing ${pkg}"
        apt_install "$pkg" || { warn "Could not install ${pkg}."; return 1; }
        systemctl enable --now "$svc" >/dev/null 2>&1 \
            || systemctl enable --now mysql >/dev/null 2>&1 \
            || systemctl enable --now mariadb >/dev/null 2>&1 \
            || true
    fi

    local _ready=0
    for _ in $(seq 1 30); do
        if mysql_admin_ok; then
            _ready=1
            break
        fi
        sleep 1
    done

    if (( ! _ready )); then
        if ! systemctl is-active --quiet mysql 2>/dev/null && ! systemctl is-active --quiet mariadb 2>/dev/null; then
            warn "MySQL server is not running."
            return 1
        fi
        warn "Could not log in to MySQL as root (socket) or via /etc/mysql/debian.cnf."
        warn "Skipped MySQL panel users. Add DB_READONLY_* / DB_ADMIN_* to .env yourself."
        return 0
    fi

    local user pass user_sql pass_sql
    user="$(read_env DB_READONLY_USERNAME)"
    pass="$(read_env DB_READONLY_PASSWORD)"
    [[ -n "$user" ]] || user="panel_ro"
    if [[ -z "$pass" && -f /root/panel-db-readonly.txt ]]; then
        pass="$(sed -n 's/^Password: *//p' /root/panel-db-readonly.txt | head -1)"
    fi
    [[ -n "$pass" ]] || pass="$(random_password)"
    user_sql="$(sql_escape "$user")"
    pass_sql="$(sql_escape "$pass")"

    mysql_admin <<SQL || { warn "Could not create the MySQL read-only panel user."; return 1; }
CREATE USER IF NOT EXISTS '${user_sql}'@'localhost' IDENTIFIED BY '${pass_sql}';
CREATE USER IF NOT EXISTS '${user_sql}'@'127.0.0.1' IDENTIFIED BY '${pass_sql}';
ALTER USER '${user_sql}'@'localhost' IDENTIFIED BY '${pass_sql}';
ALTER USER '${user_sql}'@'127.0.0.1' IDENTIFIED BY '${pass_sql}';
GRANT SELECT, SHOW VIEW, PROCESS ON *.* TO '${user_sql}'@'localhost';
GRANT SELECT, SHOW VIEW, PROCESS ON *.* TO '${user_sql}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

    set_env DB_READONLY_USERNAME "$user" || { warn "Could not write DB_READONLY_USERNAME to .env."; return 1; }
    set_env DB_READONLY_PASSWORD "$pass" || { warn "Could not write DB_READONLY_PASSWORD to .env."; return 1; }

    save_credentials /root/panel-db-readonly.txt \
        "MySQL read-only user for the panel Database pages" \
        "Host:     127.0.0.1" \
        "User:     ${user}" \
        "Password: ${pass}" \
        "Grants:   SELECT, SHOW VIEW, PROCESS" || { warn "Could not save /root/panel-db-readonly.txt."; return 1; }
    ok "MySQL ready; read-only user '${user}' configured (see /root/panel-db-readonly.txt)"

    local admin_user admin_pass admin_user_sql admin_pass_sql
    admin_user="$(read_env DB_ADMIN_USERNAME)"
    admin_pass="$(read_env DB_ADMIN_PASSWORD)"
    [[ -n "$admin_user" ]] || admin_user="panel_dba"
    if [[ -z "$admin_pass" && -f /root/panel-db-admin.txt ]]; then
        admin_pass="$(sed -n 's/^Password: *//p' /root/panel-db-admin.txt | head -1)"
    fi
    [[ -n "$admin_pass" ]] || admin_pass="$(random_password)"
    admin_user_sql="$(sql_escape "$admin_user")"
    admin_pass_sql="$(sql_escape "$admin_pass")"

    mysql_admin <<SQL || { warn "Could not create the MySQL admin panel user."; return 1; }
CREATE USER IF NOT EXISTS '${admin_user_sql}'@'localhost' IDENTIFIED BY '${admin_pass_sql}';
CREATE USER IF NOT EXISTS '${admin_user_sql}'@'127.0.0.1' IDENTIFIED BY '${admin_pass_sql}';
ALTER USER '${admin_user_sql}'@'localhost' IDENTIFIED BY '${admin_pass_sql}';
ALTER USER '${admin_user_sql}'@'127.0.0.1' IDENTIFIED BY '${admin_pass_sql}';
GRANT ALL PRIVILEGES ON *.* TO '${admin_user_sql}'@'localhost' WITH GRANT OPTION;
GRANT ALL PRIVILEGES ON *.* TO '${admin_user_sql}'@'127.0.0.1' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL

    set_env DB_ADMIN_USERNAME "$admin_user" || { warn "Could not write DB_ADMIN_USERNAME to .env."; return 1; }
    set_env DB_ADMIN_PASSWORD "$admin_pass" || { warn "Could not write DB_ADMIN_PASSWORD to .env."; return 1; }

    save_credentials /root/panel-db-admin.txt \
        "MySQL admin user for the panel Databases / Backups pages" \
        "Host:     127.0.0.1" \
        "User:     ${admin_user}" \
        "Password: ${admin_pass}" \
        "Grants:   ALL PRIVILEGES WITH GRANT OPTION (system databases are protected in the panel)" \
        || { warn "Could not save /root/panel-db-admin.txt."; return 1; }
    ok "MySQL admin user '${admin_user}' configured (see /root/panel-db-admin.txt)"
}

install_phpmyadmin() {
    step "Installing phpMyAdmin"

    local url="https://files.phpmyadmin.net/phpMyAdmin/5.2.2/phpMyAdmin-5.2.2-all-languages.tar.gz"
    mkdir -p /var/www/phpmyadmin /var/lib/phpmyadmin/tmp || { warn "Could not create phpMyAdmin directories."; return 1; }
    if [[ ! -f /var/www/phpmyadmin/index.php ]]; then
        info "Downloading phpMyAdmin 5.2.2"
        local downloaded=0
        for attempt in 1 2 3; do
            if curl_retry "$url" -o "$TMP_DIR/phpmyadmin.tar.gz" \
                && tar -xzf "$TMP_DIR/phpmyadmin.tar.gz" --strip-components=1 -C /var/www/phpmyadmin; then
                downloaded=1
                break
            fi
            warn "phpMyAdmin download failed (attempt ${attempt}/3); retrying..."
            rm -f "$TMP_DIR/phpmyadmin.tar.gz"
            sleep "$((attempt * 3))" || true
        done
        rm -f "$TMP_DIR/phpmyadmin.tar.gz"
        if (( ! downloaded )) || [[ ! -f /var/www/phpmyadmin/index.php ]]; then
            warn "Could not download or extract phpMyAdmin."
            return 1
        fi
        rm -rf /var/www/phpmyadmin/setup /var/www/phpmyadmin/examples
    fi

    if [[ ! -f /var/www/phpmyadmin/config.inc.php ]]; then
        local secret
        secret="$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | cut -c1-32)"

        cat > /var/www/phpmyadmin/config.inc.php <<'PHPEOF'
<?php

$cfg['blowfish_secret'] = '__SECRET__';
$cfg['TempDir'] = '/var/lib/phpmyadmin/tmp';
$cfg['Servers'] = [];

$i = 0;
$i++;
$cfg['Servers'][$i]['auth_type'] = 'cookie';
$cfg['Servers'][$i]['host'] = '127.0.0.1';
$cfg['Servers'][$i]['compress'] = false;
$cfg['Servers'][$i]['AllowNoPassword'] = false;
PHPEOF
        sed -i "s|__SECRET__|${secret}|" /var/www/phpmyadmin/config.inc.php \
            || { warn "Could not write phpMyAdmin config."; return 1; }
    fi

    chown -R www-data:www-data /var/www/phpmyadmin /var/lib/phpmyadmin \
        || { warn "Could not set phpMyAdmin ownership."; return 1; }
    chmod 640 /var/www/phpmyadmin/config.inc.php || { warn "Could not set phpMyAdmin config permissions."; return 1; }
    chmod 700 /var/lib/phpmyadmin/tmp || { warn "Could not set phpMyAdmin temp permissions."; return 1; }

    ok "phpMyAdmin files ready (single sign-on is configured below)"
}

free_powerdns_port_53() {
    local udp_busy tcp_busy
    udp_busy="$(ss -H -lun '( sport = :53 )' 2>/dev/null || true)"
    tcp_busy="$(ss -H -ltn '( sport = :53 )' 2>/dev/null || true)"

    if [[ -z "$udp_busy" && -z "$tcp_busy" ]]; then
        return 0
    fi

    if systemctl is-active --quiet systemd-resolved 2>/dev/null; then
        info "Freeing port 53 from systemd-resolved"
        mkdir -p /etc/systemd/resolved.conf.d
        cat > /etc/systemd/resolved.conf.d/panel-pdns.conf <<'RESOLVEDEOF'
[Resolve]
DNSStubListener=no
RESOLVEDEOF
        systemctl restart systemd-resolved >/dev/null 2>&1 || true
        if [[ -L /etc/resolv.conf ]] && readlink -f /etc/resolv.conf 2>/dev/null | grep -q 'stub-resolv\.conf$'; then
            ln -sf /run/systemd/resolve/resolv.conf /etc/resolv.conf || true
        fi
        sleep 1
        udp_busy="$(ss -H -lun '( sport = :53 )' 2>/dev/null || true)"
        tcp_busy="$(ss -H -ltn '( sport = :53 )' 2>/dev/null || true)"
    fi

    if [[ -n "$udp_busy" || -n "$tcp_busy" ]]; then
        warn "Port 53 is already used by another DNS service; PowerDNS cannot bind:"
        [[ -n "$udp_busy" ]] && printf '%s\n' "$udp_busy" >&2
        [[ -n "$tcp_busy" ]] && printf '%s\n' "$tcp_busy" >&2
        return 1
    fi
}

install_powerdns() {
    step "Installing PowerDNS"

    if ! have pdns_server; then
        apt_install pdns-server pdns-backend-mysql \
            || { warn "Could not install PowerDNS packages."; return 1; }
    fi
    have pdns_server || { warn "PowerDNS installation failed."; return 1; }

    local conf="/etc/powerdns/pdns.conf"
    [[ -f "$conf" ]] || touch "$conf" || { warn "Could not create ${conf}."; return 1; }

    if ! mysql_admin_ok; then
        warn "PowerDNS needs a working MySQL admin login; skipping PowerDNS."
        return 1
    fi

    pdns_set() {
        local k="$1" v="$2"
        if grep -qE "^#?${k}=" "$conf" 2>/dev/null; then
            sed -i "s|^#\?${k}=.*|${k}=$(sed_escape "$v")|" "$conf"
        else
            printf '%s=%s\n' "$k" "$v" >> "$conf"
        fi
    }

    local pdns_db pdns_user pdns_pass pdns_pass_sql schema has_tables
    pdns_db="$(awk -F= '/^gmysql-dbname=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    pdns_user="$(awk -F= '/^gmysql-user=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    pdns_pass="$(awk -F= '/^gmysql-password=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    pdns_db="${pdns_db:-pdns}"
    pdns_user="${pdns_user:-pdns_user}"
    [[ -n "$pdns_pass" ]] || pdns_pass="$(random_password)"
    pdns_pass_sql="$(sql_escape "$pdns_pass")"

    mysql_admin <<SQL || { warn "Could not prepare the PowerDNS database/user."; return 1; }
CREATE DATABASE IF NOT EXISTS \`${pdns_db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${pdns_user}'@'localhost' IDENTIFIED BY '${pdns_pass_sql}';
CREATE USER IF NOT EXISTS '${pdns_user}'@'127.0.0.1' IDENTIFIED BY '${pdns_pass_sql}';
ALTER USER '${pdns_user}'@'localhost' IDENTIFIED BY '${pdns_pass_sql}';
ALTER USER '${pdns_user}'@'127.0.0.1' IDENTIFIED BY '${pdns_pass_sql}';
GRANT ALL PRIVILEGES ON \`${pdns_db}\`.* TO '${pdns_user}'@'localhost';
GRANT ALL PRIVILEGES ON \`${pdns_db}\`.* TO '${pdns_user}'@'127.0.0.1';
GRANT CONNECTION_ADMIN ON *.* TO '${pdns_user}'@'localhost';
GRANT CONNECTION_ADMIN ON *.* TO '${pdns_user}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

    has_tables="$(mysql_admin -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${pdns_db}' AND TABLE_NAME='domains'" 2>/dev/null || echo 0)"
    if [[ "${has_tables:-0}" == "0" ]]; then
        # Match the base schema file only: the package also ships migration
        # files such as 4.1.0_to_4.2.0_schema.mysql.sql which fail on an empty DB.
        schema="$(dpkg -L pdns-backend-mysql 2>/dev/null | grep -E '^/usr/share/(pdns-backend-mysql/schema|doc/pdns-backend-mysql)/schema\.mysql\.sql(\.gz)?$' | head -1 || true)"
        if [[ -n "$schema" ]]; then
            if [[ "$schema" == *.gz ]]; then
                gzip -dc "$schema" | mysql_admin "$pdns_db" \
                    || { warn "Could not load the PowerDNS schema."; return 1; }
            else
                mysql_admin "$pdns_db" < "$schema" \
                    || { warn "Could not load the PowerDNS schema."; return 1; }
            fi
            ok "PowerDNS database schema loaded into '${pdns_db}'"
        else
            warn "Could not locate the PowerDNS MySQL schema; skipping PowerDNS."
            return 1
        fi
    fi

    # The Ubuntu package ships an active empty "launch=" line, so always
    # write the backend settings explicitly instead of only when missing.
    pdns_set launch gmysql || { warn "Could not configure the PowerDNS backend."; return 1; }
    pdns_set gmysql-host 127.0.0.1 || return 1
    pdns_set gmysql-port 3306 || return 1
    pdns_set gmysql-user "$pdns_user" || return 1
    pdns_set gmysql-password "$pdns_pass" || return 1
    pdns_set gmysql-dbname "$pdns_db" || return 1
    ok "Configured the PowerDNS gmysql backend"

    local api_port api_key reserved_pma=""
    if [[ "$EXISTING_PDNS_PORT" =~ ^[0-9]{1,5}$ ]] \
        && (( EXISTING_PDNS_PORT >= 1 && EXISTING_PDNS_PORT <= 65535 )); then
        api_port="$EXISTING_PDNS_PORT"
    else
        if (( WITH_PHPMYADMIN )) && (( ! TLS )); then
            reserved_pma="$PMA_PORT"
        fi
        api_port="$(pick_free_port 8081 8100 "$PORT" "$reserved_pma" || true)"
        if [[ -z "$api_port" ]]; then
            warn "No free loopback port found for the PowerDNS API."
            return 1
        fi
    fi

    api_key="$(read_env PDNS_API_KEY)"
    if [[ -z "$api_key" ]]; then
        api_key="$(awk -F= '/^api-key=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    fi
    if [[ -z "$api_key" ]]; then
        api_key="$(random_password)$(random_password)"
    fi

    pdns_set api yes || { warn "Could not write PowerDNS API settings."; return 1; }
    pdns_set api-key "$api_key" || return 1
    pdns_set local-address 0.0.0.0 || return 1
    pdns_set local-port 53 || return 1
    pdns_set webserver yes || return 1
    pdns_set webserver-address 127.0.0.1 || return 1
    pdns_set webserver-port "$api_port" || return 1
    pdns_set webserver-allow-from "127.0.0.1,::1" || return 1

    set_env PDNS_API_URL "http://127.0.0.1:${api_port}" || { warn "Could not write PDNS_API_URL to .env."; return 1; }
    set_env PDNS_API_KEY "$api_key" || { warn "Could not write PDNS_API_KEY to .env."; return 1; }
    [[ -n "$(read_env PDNS_SERVER_ID)" ]] || set_env PDNS_SERVER_ID localhost || return 1
    if [[ -n "$PDNS_NAMESERVERS" ]]; then
        set_env PDNS_DEFAULT_NAMESERVERS "$PDNS_NAMESERVERS" \
            || { warn "Could not write PDNS_DEFAULT_NAMESERVERS to .env."; return 1; }
    elif [[ -z "$(read_env PDNS_DEFAULT_NAMESERVERS)" ]]; then
        if (( IS_IP )) || is_ip_embedded_domain "$DOMAIN"; then
            info "IP/wildcard mode: DNS zones will use ns1/ns2.<domain> automatically."
        else
            local ns_base
            ns_base="$(default_domain_base "$DOMAIN")"
            set_env PDNS_DEFAULT_NAMESERVERS "ns1.${ns_base},ns2.${ns_base}" \
                || { warn "Could not write PDNS_DEFAULT_NAMESERVERS to .env."; return 1; }
            PDNS_NAMESERVERS="ns1.${ns_base},ns2.${ns_base}"
        fi
    fi

    local pdns_ns_saved pdns_server_id runtime_file runtime_tmp
    pdns_ns_saved="$(read_env PDNS_DEFAULT_NAMESERVERS)"
    pdns_server_id="$(read_env PDNS_SERVER_ID)"

    # Mirror the API connection to a file both root and PHP-FPM can read so the
    # panel connects automatically even if a key is ever missing from .env.
    runtime_file="/etc/powerdns/panel-api.env"
    runtime_tmp="${runtime_file}.tmp.$$"
    if {
        printf 'PDNS_API_URL=http://127.0.0.1:%s\n' "$api_port"
        printf 'PDNS_API_KEY=%s\n' "$api_key"
        printf 'PDNS_SERVER_ID=%s\n' "${pdns_server_id:-localhost}"
        if [[ -n "$pdns_ns_saved" ]]; then
            printf 'PDNS_DEFAULT_NAMESERVERS=%s\n' "$pdns_ns_saved"
        fi
    } > "$runtime_tmp" \
        && chown root:www-data "$runtime_tmp" \
        && chmod 640 "$runtime_tmp" \
        && mv -f "$runtime_tmp" "$runtime_file"; then
        ok "PowerDNS connection saved for the panel"
    else
        rm -f "$runtime_tmp" 2>/dev/null || true
        warn "Could not write ${runtime_file}; the panel will use .env instead."
    fi

    save_credentials /root/powerdns-api.txt \
        "PowerDNS API (loopback only)" \
        "URL: http://127.0.0.1:${api_port}" \
        "API key: ${api_key}" \
        "Nameservers: ${pdns_ns_saved:-not set}" \
        "Server IP: ${PUBLIC_IP:-unknown}" \
        "Point your domain's NS (and glue) records at these nameservers." \
        || { warn "Could not save PowerDNS credentials."; return 1; }

    free_powerdns_port_53 || return 1

    systemctl enable pdns >/dev/null 2>&1 || true
    systemctl reset-failed pdns >/dev/null 2>&1 || true
    if systemctl restart pdns; then
        ok "PowerDNS restarted with API on 127.0.0.1:${api_port} (DNS on 0.0.0.0:53)"
        if [[ -n "$pdns_ns_saved" ]]; then
            info "Set your domain's NS records to: ${pdns_ns_saved} (server IP ${PUBLIC_IP:-unknown})"
        fi
    else
        warn "PowerDNS failed to restart: journalctl -u pdns -n 50"
        return 1
    fi

    local api_ready=0
    for _ in $(seq 1 10); do
        if curl -fsS -m 3 -H "X-API-Key: ${api_key}" \
            "http://127.0.0.1:${api_port}/api/v1/servers/localhost" >/dev/null 2>&1; then
            api_ready=1
            break
        fi
        sleep 1
    done

    if (( api_ready )); then
        ok "PowerDNS API verified on 127.0.0.1:${api_port}; the panel is connected"
    else
        warn "PowerDNS API did not answer on 127.0.0.1:${api_port}: journalctl -u pdns -n 50"
        return 1
    fi
}

install_postgresql() {
    step "Installing PostgreSQL"

    apt_install postgresql postgresql-contrib || { warn "Could not install PostgreSQL."; return 1; }
    systemctl enable --now postgresql >/dev/null 2>&1 || { warn "Could not start PostgreSQL."; return 1; }

    local pg_password pg_ready
    pg_password="$(openssl rand -hex 16 2>/dev/null || tr -dc 'A-Za-z0-9' </dev/urandom | head -c 24)"
    for _ in 1 2 3 4 5; do
        pg_ready="$(su - postgres -c "psql -tAc 'SELECT 1'" 2>/dev/null | tr -d '[:space:]')" && [[ "$pg_ready" == "1" ]] && break
        sleep 1
    done
    if [[ "$pg_ready" != "1" ]]; then
        warn "PostgreSQL did not become ready."
        return 1
    fi

    if ! su - postgres -c "psql -tAc \"SELECT 1 FROM pg_roles WHERE rolname='panel_dba_pg'\"" 2>/dev/null | grep -q 1; then
        su - postgres -c "psql -c \"CREATE ROLE panel_dba_pg LOGIN CREATEDB CREATEROLE PASSWORD '${pg_password}'\"" >/dev/null 2>&1 || {
            warn "Could not create the PostgreSQL admin role."
            return 1
        }
    else
        su - postgres -c "psql -c \"ALTER ROLE panel_dba_pg LOGIN CREATEDB CREATEROLE PASSWORD '${pg_password}'\"" >/dev/null 2>&1 || true
    fi

    if [[ -f "$APP_DIR/.env" ]]; then
        if ! grep -q '^DB_PGSQL_ADMIN_USERNAME=' "$APP_DIR/.env"; then
            {
                printf '\nDB_PGSQL_ADMIN_HOST=127.0.0.1\n'
                printf 'DB_PGSQL_ADMIN_PORT=5432\n'
                printf 'DB_PGSQL_ADMIN_DATABASE=postgres\n'
                printf 'DB_PGSQL_ADMIN_USERNAME=panel_dba_pg\n'
                printf 'DB_PGSQL_ADMIN_PASSWORD=%s\n' "$pg_password"
            } >> "$APP_DIR/.env"
        fi
    fi

    umask 077
    cat > /root/panel-postgres-admin.txt <<EOF
PostgreSQL admin role for VPS Panel
Host: 127.0.0.1
Port: 5432
Database: postgres
Username: panel_dba_pg
Password: ${pg_password}
EOF
    chmod 600 /root/panel-postgres-admin.txt
    umask 022

    ok "PostgreSQL ready (admin role panel_dba_pg; credentials in /root/panel-postgres-admin.txt)"
}

install_fail2ban() {
    step "Installing fail2ban"

    apt_install fail2ban python3-systemd || { warn "Could not install fail2ban."; return 1; }

    local ssh_port banaction="iptables-multiport"
    ssh_port="$(sshd -T 2>/dev/null | awk '$1 == "port" { print $2; exit }' || true)"
    ssh_port="${ssh_port:-22}"
    if ! [[ "$ssh_port" =~ ^[0-9]{1,5}$ ]]; then
        ssh_port=22
    fi

    if have ufw && [[ -f /etc/fail2ban/action.d/ufw.conf ]] \
        && ufw status 2>/dev/null | grep -q "Status: active"; then
        banaction="ufw"
    fi

    mkdir -p /etc/fail2ban/jail.d || { warn "Could not create fail2ban jail directory."; return 1; }
    cat > /etc/fail2ban/jail.d/panel-sshd.local <<EOF || { warn "Could not write the fail2ban sshd jail."; return 1; }
[sshd]
enabled = true
backend = systemd
port = ${ssh_port}
maxretry = 5
findtime = 10m
bantime = 1h
banaction = ${banaction}
EOF
    chmod 644 /etc/fail2ban/jail.d/panel-sshd.local || return 1

    systemctl enable fail2ban >/dev/null 2>&1 || true
    if systemctl restart fail2ban; then
        ok "fail2ban is running with an sshd jail on port ${ssh_port} (banaction: ${banaction})"
    else
        warn "fail2ban could not start; check: journalctl -u fail2ban -n 50"
        return 1
    fi
}

install_docker() {
    step "Installing Docker"

    if ! have docker; then
        local docker_distro="${ID:-ubuntu}"
        local codename="${VERSION_CODENAME:-}"
        [[ -n "$codename" ]] || { warn "Cannot detect the OS codename for Docker."; return 1; }

        install -m 0755 -d /etc/apt/keyrings || return 1
        if ! curl_retry "https://download.docker.com/linux/${docker_distro}/gpg" -o /etc/apt/keyrings/docker.asc; then
            warn "Could not download the Docker repository key."
            return 1
        fi
        chmod a+r /etc/apt/keyrings/docker.asc
        printf 'deb [arch=%s signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/%s %s stable\n' \
            "$(dpkg --print-architecture)" "$docker_distro" "$codename" \
            > /etc/apt/sources.list.d/docker.list

        if ! apt_update || ! apt_install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin; then
            warn "Docker CE packages could not be installed from the official repository; trying distribution packages."
            if ! apt_install docker.io docker-compose-v2 && ! apt_install docker.io docker-compose; then
                warn "Could not install Docker."
                return 1
            fi
        fi
    fi

    systemctl enable --now docker >/dev/null 2>&1 || true
    if ! docker compose version >/dev/null 2>&1; then
        apt_install docker-compose-plugin >/dev/null 2>&1 || true
    fi
    if ! docker compose version >/dev/null 2>&1; then
        warn "Docker Compose plugin is not available."
        return 1
    fi
    ok "Docker $(docker --version 2>/dev/null | awk '{print $3}' | tr -d ',') ready"
}

install_mailu() {
    if (( ! WITH_MAILU )); then
        return 0
    fi

    step "Installing Mailu mail server"

    if (( EXISTING_MAILU )); then
        if have docker; then
            systemctl enable --now docker >/dev/null 2>&1 || true
        fi
        ok "Existing Mailu installation kept at ${MAILU_DIR}"
        return 0
    fi

    local p
    for p in 25 143 465 587 993 8090 8443; do
        if port_busy "$p"; then
            warn "Port ${p} is already in use; Mailu needs it."
            return 1
        fi
    done

    if ! install_docker; then
        return 1
    fi

    local cert_dir="/var/lib/caddy/.local/share/caddy/certificates/acme-v02.api.letsencrypt.org-directory/${MAIL_HOSTNAME}"
    local mailu_secret
    mailu_secret="$(random_password)$(random_password)"

    mkdir -p "$MAILU_DIR"/{data,dkim,filter,mail,mailqueue,redis,webmail} \
        "$MAILU_DIR"/overrides/{nginx,dovecot,postfix,rspamd,roundcube} \
        || { warn "Could not create the Mailu directories."; return 1; }

    # Docker must not create the certificate bind-mount as root before Caddy
    # can write the certificate for the mail hostname into it.
    mkdir -p "$cert_dir" 2>/dev/null || true
    if id caddy >/dev/null 2>&1; then
        chown caddy:caddy "$cert_dir" 2>/dev/null || true
        chmod 700 "$cert_dir" 2>/dev/null || true
    fi

    cat > "$MAILU_DIR/docker-compose.yml" <<COMPOSEEOF || { warn "Could not write the Mailu compose file."; return 1; }
services:

  front:
    image: ghcr.io/mailu/nginx:\${VERSION}
    restart: always
    env_file: .env
    logging:
      driver: journald
      options:
        tag: mailu-front
    ports:
      - "25:25"
      - "143:143"
      - "465:465"
      - "587:587"
      - "993:993"
      - "127.0.0.1:8090:80"
      - "127.0.0.1:8443:443"
    volumes:
      - "${cert_dir}:/certs:ro"
      - "./overrides/nginx:/overrides:ro"

  redis:
    image: redis:alpine
    restart: always
    volumes:
      - "./redis:/data"

  imap:
    image: ghcr.io/mailu/dovecot:\${VERSION}
    restart: always
    env_file: .env
    logging:
      driver: journald
      options:
        tag: mailu-imap
    volumes:
      - "./mail:/mail"
      - "./overrides/dovecot:/overrides:ro"
    depends_on:
      - front

  smtp:
    image: ghcr.io/mailu/postfix:\${VERSION}
    restart: always
    env_file: .env
    logging:
      driver: journald
      options:
        tag: mailu-smtp
    volumes:
      - "./mailqueue:/queue"
      - "./overrides/postfix:/overrides:ro"
    depends_on:
      - front

  antispam:
    image: ghcr.io/mailu/rspamd:\${VERSION}
    restart: always
    env_file: .env
    logging:
      driver: journald
      options:
        tag: mailu-antispam
    volumes:
      - "./filter:/var/lib/rspamd"
      - "./dkim:/dkim:ro"
      - "./overrides/rspamd:/etc/rspamd/override.d:ro"
    depends_on:
      - front

  admin:
    image: ghcr.io/mailu/admin:\${VERSION}
    restart: always
    env_file: .env
    logging:
      driver: journald
      options:
        tag: mailu-admin
    volumes:
      - "./data:/data"
      - "./dkim:/dkim"
    depends_on:
      - redis

  webmail:
    image: ghcr.io/mailu/webmail:\${VERSION}
    restart: always
    env_file: .env
    volumes:
      - "./webmail:/data"
      - "./overrides/roundcube:/overrides:ro"
    depends_on:
      - imap

networks:
  default:
    driver: bridge
    ipam:
      driver: default
      config:
        - subnet: \${SUBNET}
COMPOSEEOF

    cat > "$MAILU_DIR/mailu.env" <<ENVEOF || { warn "Could not write the Mailu env file."; return 1; }
VERSION=${MAILU_VERSION}
SUBNET=${MAILU_SUBNET}

DOMAIN=${MAIL_DOMAIN}
HOSTNAMES=${MAIL_HOSTNAME}
POSTMASTER=postmaster

SECRET_KEY=${mailu_secret}
TLS_FLAVOR=mail
TLS_CERT_FILENAME=${MAIL_HOSTNAME}.crt
TLS_KEYPAIR_FILENAME=${MAIL_HOSTNAME}.key

WEB_ADMIN=/admin
WEB_WEBMAIL=/webmail
WEB_API=/api
WEBROOT_REDIRECT=/webmail
SITENAME=Mail
WEBSITE=https://${MAIL_DOMAIN}
WEBMAIL=roundcube
WEBDAV=none
ANTIVIRUS=none
ANTISPAM=true
ADMIN=true

REAL_IP_HEADER=X-Forwarded-For
REAL_IP_FROM=${MAILU_SUBNET}

TZ=${TIMEZONE}
MESSAGE_SIZE_LIMIT=52428800
LOG_LEVEL=WARNING

INITIAL_ADMIN_ACCOUNT=admin
INITIAL_ADMIN_DOMAIN=${MAIL_DOMAIN}
INITIAL_ADMIN_PW=${MAIL_ADMIN_PASSWORD}
INITIAL_ADMIN_MODE=ifmissing
ENVEOF

    cp -a "$MAILU_DIR/mailu.env" "$MAILU_DIR/.env" || return 1
    chmod 600 "$MAILU_DIR/mailu.env" "$MAILU_DIR/.env" || true

    set_env MAIL_MAILER smtp
    set_env MAIL_HOST 127.0.0.1
    set_env MAIL_PORT 25
    set_env MAIL_AUTO_TLS false
    set_env MAIL_FROM_ADDRESS "panel@${MAIL_DOMAIN}"

    save_credentials /root/mailu-credentials.txt \
        "Mailu mail server" \
        "Admin URL:  https://${MAIL_HOSTNAME}/admin" \
        "Webmail:    https://${MAIL_HOSTNAME}/webmail" \
        "Admin user: admin@${MAIL_DOMAIN}" \
        "Admin pass: ${MAIL_ADMIN_PASSWORD}" \
        "DNS: point ${MAIL_HOSTNAME} (A), @ (MX), SPF/DKIM/DMARC at your DNS provider" \
        || warn "Could not save Mailu credentials."

    local cert_file="${cert_dir}/${MAIL_HOSTNAME}.crt"
    info "Waiting for the Caddy certificate for ${MAIL_HOSTNAME} (up to 60s)"
    local cert_ready=0
    for _ in $(seq 1 30); do
        if [[ -f "$cert_file" ]]; then
            cert_ready=1
            break
        fi
        sleep 2
    done
    if (( cert_ready )); then
        ok "TLS certificate ready for ${MAIL_HOSTNAME}"
    else
        warn "Caddy has not issued the certificate for ${MAIL_HOSTNAME} yet."
        warn "Make sure its DNS A record points here; Mailu front will recover once the certificate exists."
    fi

    if ! ( cd "$MAILU_DIR" && docker compose pull ); then
        warn "Could not pull the Mailu images."
        return 1
    fi
    if ! ( cd "$MAILU_DIR" && docker compose up -d ); then
        warn "Could not start the Mailu containers."
        return 1
    fi

    sleep 3
    ok "Mailu containers started in ${MAILU_DIR}"
}

# Connect the panel to an existing Mailu installation automatically. The
# artisan command enables Mailu's REST API, generates a token when missing,
# restarts Mailu admin/front and writes MAILU_* into the panel .env. It is a
# no-op when Mailu is not installed on the server.
connect_mailu() {
    local env_file="${MAILU_ENV_FILE:-}"
    if [[ -z "$env_file" ]]; then
        env_file="$(find_mailu_env || true)"
    fi
    [[ -n "$env_file" && -f "$env_file" ]] || return 0

    step "Connecting Mailu mail server"
    if ( cd "$APP_DIR" && "$PHP_BIN" artisan panel:mailu-connect --no-interaction --env-file="$env_file" ); then
        ok "Mailu connection configured"
    else
        warn "Mailu auto-connect did not finish; check the output above."
    fi
}

if (( WITH_MYSQL )); then
    if ! install_mysql; then
        warn "MySQL setup incomplete; the panel will continue without the MySQL/phpMyAdmin features."
        WITH_MYSQL=0
    fi
fi
if (( WITH_PHPMYADMIN )) && (( ! WITH_MYSQL )); then
    warn "Skipping phpMyAdmin because MySQL is not available."
    WITH_PHPMYADMIN=0
fi
if (( WITH_PHPMYADMIN )); then
    if ! install_phpmyadmin; then
        warn "phpMyAdmin setup incomplete; continuing without phpMyAdmin."
        WITH_PHPMYADMIN=0
    fi
fi
if (( WITH_POWERDNS )); then
    if ! install_powerdns; then
        warn "PowerDNS setup incomplete; continuing without the DNS panel features."
        WITH_POWERDNS=0
    fi
fi
if (( WITH_FAIL2BAN )); then
    if ! install_fail2ban; then
        warn "fail2ban setup incomplete; continuing without fail2ban."
        WITH_FAIL2BAN=0
    fi
fi
if (( WITH_POSTGRESQL )); then
    if ! install_postgresql; then
        warn "PostgreSQL setup incomplete; continuing without PostgreSQL."
        WITH_POSTGRESQL=0
    fi
fi

# Components may have appended to .env; keep it readable only by root and the
# web group.
if [[ -f "$APP_DIR/.env" ]]; then
    chown root:www-data "$APP_DIR/.env"
    chmod 640 "$APP_DIR/.env"
fi

# --------------------------------------------------------------- php-fpm ----
step "Tuning PHP-FPM"

cat > "/etc/php/${PHP_VER}/fpm/conf.d/99-panel.ini" <<'INIEOF'
memory_limit = 256M
upload_max_filesize = 512M
post_max_size = 512M
max_execution_time = 120
disable_functions = exec,shell_exec,passthru,system,proc_open,popen,pcntl_exec
INIEOF

systemctl enable --now "php${PHP_VER}-fpm" >/dev/null 2>&1 || true
systemctl restart "php${PHP_VER}-fpm"
ok "PHP-FPM restarted (process execution disabled in FPM; CLI keeps it for the scheduler)"

# ----------------------------------------------------------------- caddy ----
step "Configuring Caddy"

mkdir -p /etc/caddy || die "Could not create /etc/caddy."
[[ -f /etc/caddy/Caddyfile ]] || touch /etc/caddy/Caddyfile || die "Could not create /etc/caddy/Caddyfile."

caddy_backup_dir="$TMP_DIR/caddy-original"
rm -rf "$caddy_backup_dir"
mkdir -p "$caddy_backup_dir" || die "Could not create temporary Caddy backup directory."
for caddy_file in Caddyfile panel.caddy phpmyadmin.caddy mailu.caddy; do
    if [[ -f "/etc/caddy/$caddy_file" ]]; then
        cp -a "/etc/caddy/$caddy_file" "$caddy_backup_dir/$caddy_file" \
            || die "Could not back up /etc/caddy/$caddy_file."
    fi
done

restore_caddy_files() {
    local caddy_file
    for caddy_file in Caddyfile panel.caddy phpmyadmin.caddy mailu.caddy; do
        if [[ -f "$caddy_backup_dir/$caddy_file" ]]; then
            cp -a "$caddy_backup_dir/$caddy_file" "/etc/caddy/$caddy_file" \
                || warn "Could not restore /etc/caddy/$caddy_file."
        else
            rm -f "/etc/caddy/$caddy_file" || true
        fi
    done
}

caddyfile_has_content() {
    [[ -f /etc/caddy/Caddyfile ]] \
        && grep -qE '^[[:space:]]*[^#[:space:]]' /etc/caddy/Caddyfile 2>/dev/null
}

caddyfile_is_stock() {
    [[ -f /etc/caddy/Caddyfile ]] || return 1
    grep -q 'import /etc/caddy/panel.caddy' /etc/caddy/Caddyfile 2>/dev/null && return 1

    local active
    active="$(sed -e 's/#.*//' -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' /etc/caddy/Caddyfile \
        | grep -v '^$' || true)"
    [[ -n "$active" ]] || return 1

    # The distro package ships a stock :80 site serving /usr/share/caddy (or
    # an equivalent "Hello, world!" response). Only replace it when every
    # active line belongs to that stock block.
    printf '%s\n' "$active" | grep -qE '^(root[[:space:]]+\*[[:space:]]+/usr/share/caddy|respond[[:space:]]+"Hello, world!")$' \
        || return 1
    ! printf '%s\n' "$active" | grep -qvE '^(\{|:80[[:space:]]*\{|\}|root[[:space:]]+\*[[:space:]]+/usr/share/caddy|file_server|respond[[:space:]]+"Hello, world!")$'
}

write_caddy_header() {
    {
        printf '# Managed by the VPS Panel installer.\n'
        if [[ -n "$ACME_EMAIL" ]]; then
            printf '{\n    email %s\n}\n' "$ACME_EMAIL"
        fi
    } > /etc/caddy/Caddyfile
}

if ! caddyfile_has_content; then
    write_caddy_header || die "Could not write /etc/caddy/Caddyfile."
    ok "Created a minimal Caddyfile"
elif caddyfile_is_stock; then
    stock_backup="/etc/caddy/Caddyfile.stock.$(date -u +%Y%m%d%H%M%S)"
    cp -a /etc/caddy/Caddyfile "$stock_backup" || die "Could not back up the stock Caddyfile."
    write_caddy_header || die "Could not write /etc/caddy/Caddyfile."
    info "Replaced the stock Caddyfile (backup: ${stock_backup})"
fi

# A bare :80/:443 site only conflicts when we need those ports (TLS or
# domain-on-port-80 mode). IP + port installs can coexist with one.
if (( TLS )) || [[ -z "$PORT" ]]; then
    if grep -qE '^[[:space:]]*(:80|:443)[[:space:]]*\{' /etc/caddy/Caddyfile 2>/dev/null; then
        die "The Caddyfile already defines a :80/:443 site. Move your site out of the way or use IP + port mode, then re-run."
    fi
fi

if (( TLS )); then
    site_addr="$DOMAIN"
elif [[ -n "$PORT" ]]; then
    site_addr=":${PORT}"
else
    site_addr=":80"
fi

# Detect a pre-existing site for this domain that the installer did not write
# (for example a hand-maintained Caddyfile on a live server). In that case we
# leave the Caddyfile and panel.caddy alone so we never create duplicate sites.
domain_re="${DOMAIN//./\\.}"
custom_panel_site=0
if ! { grep -q "import /etc/caddy/panel.caddy" /etc/caddy/Caddyfile 2>/dev/null && [[ -f /etc/caddy/panel.caddy ]]; }; then
    if grep -qE "^[[:space:]]*(https?://)?${domain_re}([[:space:],{]|$)" /etc/caddy/Caddyfile 2>/dev/null; then
        custom_panel_site=1
    fi
fi

# phpMyAdmin: under /phpmyadmin on the TLS site, or on its own port without TLS.
PMA_URL=""
pma_handle=""

if (( ! WITH_PHPMYADMIN )) && (( ! custom_panel_site )) \
    && [[ "${OPT_PHPMYADMIN:-}" == "0" || "${OPT_MYSQL:-}" == "0" ]]; then
    if grep -q '^import /etc/caddy/phpmyadmin.caddy$' /etc/caddy/Caddyfile 2>/dev/null; then
        rm -f /etc/caddy/phpmyadmin.caddy
        sed -i '\|^import /etc/caddy/phpmyadmin.caddy$|d' /etc/caddy/Caddyfile 2>/dev/null || true
        info "Removed the installer-managed phpMyAdmin Caddy site"
    fi
fi

if (( WITH_PHPMYADMIN )); then
    if (( custom_panel_site )); then
        warn "Existing Caddy site for ${DOMAIN} is not managed by the installer; leaving it unchanged."
        if (( TLS )) && grep -q '/phpmyadmin' /etc/caddy/Caddyfile 2>/dev/null; then
            PMA_URL="https://${DOMAIN}/phpmyadmin/"
        fi
    else
        # Remove a previous non-TLS phpMyAdmin site before deciding the new layout.
        rm -f /etc/caddy/phpmyadmin.caddy
        sed -i '\|^import /etc/caddy/phpmyadmin.caddy$|d' /etc/caddy/Caddyfile 2>/dev/null || true

        if (( TLS )); then
            pma_handle="$(cat <<CADDYEOF

    redir /phpmyadmin /phpmyadmin/ 301

    handle_path /phpmyadmin/* {
        root * /var/www/phpmyadmin
        php_fastcgi unix//run/php/php${PHP_VER}-fpm.sock
        file_server
    }
CADDYEOF
)"
            PMA_URL="https://${DOMAIN}/phpmyadmin/"
        else
            if [[ "$PMA_PORT" == "${PORT:-80}" ]]; then
                die "phpMyAdmin port must differ from the panel port (${PORT:-80})."
            fi

            cat > /etc/caddy/phpmyadmin.caddy <<CADDYEOF
:${PMA_PORT} {
    root * /var/www/phpmyadmin
    php_fastcgi unix//run/php/php${PHP_VER}-fpm.sock
    file_server
}
CADDYEOF

            if ! grep -q "import /etc/caddy/phpmyadmin.caddy" /etc/caddy/Caddyfile; then
                printf '\nimport /etc/caddy/phpmyadmin.caddy\n' >> /etc/caddy/Caddyfile
            fi

            PMA_URL="http://${DOMAIN}:${PMA_PORT}/"
        fi
    fi
fi

if (( WITH_PHPMYADMIN )) && [[ -n "$PMA_URL" ]]; then
    existing_pma_url="$(read_env PHPMYADMIN_URL)"
    if [[ "$existing_pma_url" != "$PMA_URL" ]]; then
        set_env PHPMYADMIN_URL "$PMA_URL" || die "Could not write PHPMYADMIN_URL to .env."
        if [[ -n "$existing_pma_url" ]]; then
            info "Updated PHPMYADMIN_URL to $PMA_URL"
        fi
    fi
fi

if (( custom_panel_site )); then
    ok "Keeping the existing Caddy site for ${DOMAIN} unchanged"
else
    if [[ -n "$pma_handle" ]]; then
        cat > /etc/caddy/panel.caddy <<CADDYEOF
${site_addr} {
    encode zstd gzip

    # Vite bundles and Filament assets carry a version/hash in the URL, so the
    # browser keeps them instead of revalidating every file on each navigation.
    @versionedAssets path /build/* /js/filament/* /css/filament/* /fonts/* /livewire-*/*
    header @versionedAssets Cache-Control "public, max-age=31536000, immutable"
${pma_handle}

    handle {
        root * ${APP_DIR}/public
        php_fastcgi unix//run/php/php${PHP_VER}-fpm.sock
        file_server {
            hide .*
        }
    }
}
CADDYEOF
    else
        cat > /etc/caddy/panel.caddy <<CADDYEOF
${site_addr} {
    encode zstd gzip

    # Vite bundles and Filament assets carry a version/hash in the URL, so the
    # browser keeps them instead of revalidating every file on each navigation.
    @versionedAssets path /build/* /js/filament/* /css/filament/* /fonts/* /livewire-*/*
    header @versionedAssets Cache-Control "public, max-age=31536000, immutable"

    root * ${APP_DIR}/public
    php_fastcgi unix//run/php/php${PHP_VER}-fpm.sock
    file_server {
        hide .*
    }
}
CADDYEOF
    fi

    if ! grep -q "import /etc/caddy/panel.caddy" /etc/caddy/Caddyfile; then
        printf '\nimport /etc/caddy/panel.caddy\n' >> /etc/caddy/Caddyfile
        ok "Added the panel site to the Caddyfile"
    fi
fi

if (( WITH_MAILU )); then
    mail_domain_re="${MAIL_HOSTNAME//./\\.}"
    if grep -q "import /etc/caddy/mailu.caddy" /etc/caddy/Caddyfile 2>/dev/null; then
        cat > /etc/caddy/mailu.caddy <<CADDYEOF
${MAIL_HOSTNAME} {
    encode zstd gzip
    reverse_proxy 127.0.0.1:8090
}
CADDYEOF
    elif grep -qE "^[[:space:]]*(https?://)?${mail_domain_re}([[:space:],{]|$)" /etc/caddy/Caddyfile 2>/dev/null; then
        ok "Keeping the existing Caddy site for ${MAIL_HOSTNAME} unchanged"
    else
        cat > /etc/caddy/mailu.caddy <<CADDYEOF
${MAIL_HOSTNAME} {
    encode zstd gzip
    reverse_proxy 127.0.0.1:8090
}
CADDYEOF
        printf '\nimport /etc/caddy/mailu.caddy\n' >> /etc/caddy/Caddyfile
        ok "Added the Mailu web/admin proxy for ${MAIL_HOSTNAME} to the Caddyfile"
    fi
fi

caddy fmt --overwrite /etc/caddy/Caddyfile >/dev/null 2>&1 || true
if ! caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null 2>&1; then
    caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile || true
    restore_caddy_files
    die "Caddyfile is invalid; previous Caddy configuration was restored."
fi

systemctl enable --now caddy >/dev/null 2>&1 || true
if ! systemctl restart caddy; then
    journalctl -u caddy -n 30 --no-pager >&2 || true
    restore_caddy_files
    systemctl restart caddy >/dev/null 2>&1 || true
    die "Caddy failed to restart; previous Caddy configuration was restored."
fi
ok "Caddy restarted"

# ---------------------------------------------------------------- scheduler -
step "Configuring the scheduler"

cron_tmp="$(mktemp)"
crontab -u www-data -l 2>/dev/null | grep -v 'artisan schedule:run' > "$cron_tmp" || true
printf '* * * * * cd %s && %s artisan schedule:run >> /dev/null 2>&1\n' "$APP_DIR" "$PHP_BIN" >> "$cron_tmp"
crontab -u www-data "$cron_tmp"
rm -f "$cron_tmp"
ok "Cron runs the scheduler every minute as www-data"

# ------------------------------------------------------- terminal worker ---
step "Configuring the file manager terminal worker"

cat > /etc/systemd/system/panel-terminal.service <<EOF
[Unit]
Description=VPS Panel terminal command worker
After=network.target mysql.service mariadb.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=$APP_DIR
ExecStart=$PHP_BIN $APP_DIR/artisan terminal:work
Restart=always
RestartSec=2
Nice=5

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable panel-terminal.service >/dev/null 2>&1 || true
if systemctl restart panel-terminal.service; then
    ok "Terminal worker running as www-data"
else
    warn "Could not start the terminal worker service"
fi

# ---------------------------------------------------------------- firewall --
ufw_active=0
if have ufw && ufw status 2>/dev/null | grep -q "Status: active"; then
    ufw_active=1
fi

if [[ -n "$ALLOW_FROM" ]]; then
    [[ "$ALLOW_FROM" =~ ^[0-9a-fA-F.:/]+$ ]] || die "Invalid --allow-from value: $ALLOW_FROM"
    if (( SKIP_FIREWALL )) || (( ! ufw_active )); then
        warn "--allow-from has no effect because UFW is not active (or --skip-firewall was used)."
    fi
fi

if (( ! SKIP_FIREWALL )) && (( ufw_active )); then
    step "Configuring UFW"

    if [[ -n "$ALLOW_FROM" ]] && (( TLS )); then
        warn "--allow-from is ignored with TLS: Let's Encrypt needs port 80 open."
    fi

    if [[ -n "$ALLOW_FROM" ]] && (( ! TLS )); then
        ufw allow from "$ALLOW_FROM" to any port "${PORT:-80}" proto tcp >/dev/null 2>&1 || true
        if (( WITH_PHPMYADMIN )) && (( ! TLS )); then
            ufw allow from "$ALLOW_FROM" to any port "$PMA_PORT" proto tcp >/dev/null 2>&1 || true
        fi
        ok "UFW allows only ${ALLOW_FROM} to the panel / phpMyAdmin ports"
    else
        (( TLS )) && { ufw allow 80/tcp >/dev/null 2>&1 || true; ufw allow 443/tcp >/dev/null 2>&1 || true; }
        [[ -n "$PORT" ]] && { ufw allow "$PORT"/tcp >/dev/null 2>&1 || true; }
        if (( WITH_PHPMYADMIN )) && (( ! TLS )); then
            ufw allow "$PMA_PORT"/tcp >/dev/null 2>&1 || true
        fi
        ok "UFW allows the web ports (SSH untouched)"
    fi

    if (( WITH_POWERDNS )); then
        ufw allow 53/udp >/dev/null 2>&1 || true
        ufw allow 53/tcp >/dev/null 2>&1 || true
        ok "UFW allows DNS (53/udp and 53/tcp) for PowerDNS"
    fi

    if (( WITH_MAILU )); then
        ufw allow 80/tcp >/dev/null 2>&1 || true
        ufw allow 443/tcp >/dev/null 2>&1 || true
        for mail_port in 25 143 465 587 993; do
            ufw allow "${mail_port}/tcp" >/dev/null 2>&1 || true
        done
        ok "UFW allows mail ports (25, 143, 465, 587, 993) and 80/443 for Mailu"
    fi
elif (( WITH_MYSQL )); then
    info "UFW is inactive; Server Connect database replication needs an active firewall (allow SSH first, then enable UFW)."
fi

# ------------------------------------------------------------------ mailu ---
if (( WITH_MAILU )); then
    if ! install_mailu; then
        warn "Mailu setup incomplete; continuing without the mail server."
        WITH_MAILU=0
    fi
fi

if (( WITH_MAILU )); then
    connect_mailu || warn "Mailu auto-connect skipped; set MAILU_* in .env manually if you use Mailu."
fi

if [[ -f "$APP_DIR/.env" ]]; then
    chown root:www-data "$APP_DIR/.env" 2>/dev/null || true
    chmod 640 "$APP_DIR/.env" 2>/dev/null || true
fi

# ---------------------------------------------------------------- optimize --
step "Caching configuration"

run_as_www config:cache
run_as_www route:cache
run_as_www view:cache
run_as_www filament:optimize >/dev/null 2>&1 || warn "filament:optimize skipped"
ok "Configuration cached"

if (( WITH_PHPMYADMIN )); then
    if run_as_www phpmyadmin:configure-login --no-interaction; then
        ok "phpMyAdmin single sign-on configured"
    else
        warn "phpMyAdmin single sign-on could not be configured; use its MySQL login."
    fi
    if run_as_www phpmyadmin:configure-caddy --no-interaction; then
        ok "phpMyAdmin Caddy route ready"
    else
        warn "phpMyAdmin Caddy route could not be updated."
    fi
fi

# ------------------------------------------------------------- healthcheck --
step "Verifying the panel"

local_port="${PORT:-80}"
local_url="http://127.0.0.1:${local_port}/admin/login"
code=""
for _ in $(seq 1 10); do
    code="$(curl -sS -o /dev/null -m 10 -w '%{http_code}' -H "Host: ${DOMAIN}" "$local_url" 2>/dev/null || true)"
    if [[ "$code" == "200" || "$code" == "301" || "$code" == "302" || "$code" == "308" ]]; then
        break
    fi
    sleep 1
done

if [[ "$code" != "200" && "$code" != "301" && "$code" != "302" && "$code" != "308" ]]; then
    warn "Local check returned ${code:-no response}. Check: journalctl -u caddy -n 50"
else
    ok "Local check: HTTP $code"
fi

if (( TLS )); then
    public_url="https://${DOMAIN}/admin/login"
elif [[ -n "$PORT" ]]; then
    public_url="http://${DOMAIN}:${PORT}/admin/login"
else
    public_url="http://${DOMAIN}/admin/login"
fi

if (( TLS )); then
    ok "Waiting for the certificate (up to 60s)"
fi

for _ in $(seq 1 20); do
    code="$(curl -sS -o /dev/null -m 8 -w '%{http_code}' "$public_url" 2>/dev/null || true)"
    [[ "$code" == "200" ]] && break
    if (( TLS )); then
        sleep 3
    else
        sleep 1
    fi
done

if [[ "$code" == "200" ]]; then
    ok "Public check: 200"
elif (( TLS )); then
    warn "HTTPS check returned ${code:-no response}; TLS may still be issuing."
else
    warn "Public check returned ${code:-no response}; the port may be blocked by the provider firewall."
fi

if (( WITH_PHPMYADMIN )) && [[ -n "$PMA_URL" ]]; then
    pma_code=""
    for _ in $(seq 1 5); do
        pma_code="$(curl -sS -o /dev/null -m 8 -w '%{http_code}' "$PMA_URL" 2>/dev/null || true)"
        [[ "$pma_code" == "401" || "$pma_code" == "200" ]] && break
        sleep 1
    done
    case "$pma_code" in
        302|303) ok "phpMyAdmin: redirects to panel sign-in" ;;
        200) ok "phpMyAdmin: 200" ;;
        401) warn "phpMyAdmin still asks for Caddy basic auth — run: sudo -u www-data php /var/www/panel.smaitbd.com/artisan phpmyadmin:configure-caddy" ;;
        *)   warn "phpMyAdmin check returned ${pma_code:-no response}" ;;
    esac
fi

# ---------------------------------------------------------------- summary ---

if (( CREATED_ADMIN )) && [[ -n "$ADMIN_PASSWORD" ]]; then
    creds="/root/panel-admin-credentials.txt"
    {
        echo "VPS Panel"
        echo "URL:      $public_url"
        echo "Admin:    $ADMIN_EMAIL"
        echo "Password: $ADMIN_PASSWORD"
        echo
        echo "Delete this file after the first login."
    } > "$creds"
    chmod 600 "$creds"
    ok "Credentials saved to $creds"
fi

echo
printf '%s%s Panel is ready %s\n' "$C_BOLD$C_OK" "✓" "$C_RESET"
echo "  URL:      $public_url"
echo "  Admin:    $ADMIN_EMAIL"
if (( CREATED_ADMIN )) && [[ -n "$ADMIN_PASSWORD" ]]; then
    echo "  Password: $ADMIN_PASSWORD"
fi
echo "  App dir:  $APP_DIR"
echo "  Log:      $LOG_FILE"

if (( WITH_MYSQL )) && [[ -f /root/panel-db-readonly.txt ]]; then
    echo "  MySQL:    read-only panel user in /root/panel-db-readonly.txt"
fi
if (( WITH_PHPMYADMIN )) && [[ -n "$PMA_URL" ]]; then
    echo "  phpMyAdmin: $PMA_URL (open from the panel Databases page; automatic sign-in)"
fi
if (( WITH_FAIL2BAN )); then
    echo "  fail2ban: sshd jail (fail2ban-client status sshd)"
fi
if (( WITH_MAILU )) && [[ -f /root/mailu-credentials.txt ]]; then
    echo "  Mailu:    https://${MAIL_HOSTNAME}/admin (admin + DNS checklist in /root/mailu-credentials.txt)"
fi

if (( ! TLS )); then
    echo
    warn "This panel is on plain HTTP — the login and cookies are not encrypted."
    warn "Add a domain later by re-running: sudo bash install.sh --domain panel.example.com"
fi

echo
echo "Next steps:"
echo "  1. Log in and open Settings to add Telegram / email alerts."
echo "  2. Add sites on the Domains page (or sync them from PowerDNS)."
if (( WITH_MAILU )); then
    echo "  3. For mail: point the A record for ${MAIL_HOSTNAME}, MX and SPF/DKIM/DMARC records at this server."
fi
echo "  4. Optional: configure Google Drive backups in .env and re-run 'php artisan optimize'."
echo "  5. Re-run this script any time to update the panel."
