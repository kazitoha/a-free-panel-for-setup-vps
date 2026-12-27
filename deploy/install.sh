#!/usr/bin/env bash
#
# panel-install — one-command installer for the VPS Panel.
#
# Fresh Ubuntu/Debian server:
#   curl -fsSL https://raw.githubusercontent.com/kazitoha/a-free-panel-for-setup-vps/main/deploy/install.sh | sudo bash
#
# Unattended:
#   curl -fsSL .../install.sh -o install.sh
#   sudo bash install.sh --domain panel.example.com --email me@example.com --yes
#
# Re-running upgrades the code in place; it never touches an existing .env,
# admin password or the panel database.
#
set -Eeuo pipefail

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
PORT_SET=0
ALLOW_FROM=""
ASSUME_YES=0
NON_INTERACTIVE=0
RESET_PASSWORD=0
SKIP_FIREWALL=0
UPGRADE=0
CREATED_ADMIN=0
SKIP_ADMIN=0
SRC_DIR=""
TMP_DIR=""
WITH_MYSQL=0
WITH_PHPMYADMIN=0
WITH_FAIL2BAN=0
WITH_POWERDNS=0
OPT_MYSQL=""
OPT_PHPMYADMIN=""
OPT_FAIL2BAN=""
OPT_POWERDNS=""
PMA_PORT="8081"
PMA_PORT_SET=0
PMA_USER="dbadmin"
PMA_PASS=""
PMA_HASH=""
MYSQL_WEB_USER="panel_web"
MYSQL_WEB_PASS=""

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
  --with-phpmyadmin        Install phpMyAdmin behind basic auth (default on fresh installs)
  --no-phpmyadmin          Do not install phpMyAdmin
  --phpmyadmin-port <port> phpMyAdmin port in IP mode (default: 8081)
  --with-powerdns          Install PowerDNS authoritative DNS with API (default on fresh installs)
  --no-powerdns            Do not install PowerDNS
  --with-fail2ban          Install fail2ban with an sshd jail (default on fresh installs)
  --no-fail2ban            Do not install fail2ban
  --reset-password         Reset the password when the admin already exists
  --skip-firewall          Do not open web ports in UFW
  --yes, -y                Accept defaults, no prompts
  --non-interactive        Never prompt; missing values must come from flags
  --help, -h               Show this help

Environment: PANEL_REPO_URL, PANEL_BRANCH.
EOF
}

# --------------------------------------------------------------- helpers ----
have() { command -v "$1" >/dev/null 2>&1; }

on_tty() { [[ -r /dev/tty ]]; }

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

    if (( NON_INTERACTIVE )) || ! on_tty; then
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

port_busy() { ss -ltnH 2>/dev/null | awk '{print $4}' | grep -qE "[:.]$1$"; }

save_credentials() {
    local file="$1"; shift
    {
        printf '%s\n' "$@"
        echo
        echo "Delete this file after you have saved the values."
    } > "$file"
    chmod 600 "$file"
}

run_as_www() { ( cd "$APP_DIR" && sudo -u www-data "$PHP_BIN" artisan "$@" ); }

# --------------------------------------------------------------- options ----
while (( $# )); do
    case "$1" in
        --domain)          DOMAIN="${2:-}"; shift 2 ;;
        --port)            PORT="${2:-}"; PORT_SET=1; shift 2 ;;
        --allow-from)      ALLOW_FROM="${2:-}"; shift 2 ;;
        --email)           ACME_EMAIL="${2:-}"; shift 2 ;;
        --admin-email)     ADMIN_EMAIL="${2:-}"; shift 2 ;;
        --admin-password)  ADMIN_PASSWORD="${2:-}"; shift 2 ;;
        --admin-name)      ADMIN_NAME="${2:-}"; shift 2 ;;
        --timezone)        TIMEZONE="${2:-}"; shift 2 ;;
        --dir)             APP_DIR="${2:-}"; shift 2 ;;
        --php)             PHP_VER="${2:-}"; shift 2 ;;
        --branch)          BRANCH="${2:-}"; shift 2 ;;
        --no-tls)          TLS=0; shift ;;
        --with-mysql)      OPT_MYSQL=1; shift ;;
        --no-mysql)        OPT_MYSQL=0; shift ;;
        --with-phpmyadmin) OPT_PHPMYADMIN=1; shift ;;
        --no-phpmyadmin)   OPT_PHPMYADMIN=0; shift ;;
        --phpmyadmin-port) PMA_PORT="${2:-}"; PMA_PORT_SET=1; shift 2 ;;
        --with-powerdns)   OPT_POWERDNS=1; shift ;;
        --no-powerdns)     OPT_POWERDNS=0; shift ;;
        --with-fail2ban)   OPT_FAIL2BAN=1; shift ;;
        --no-fail2ban)     OPT_FAIL2BAN=0; shift ;;
        --reset-password)  RESET_PASSWORD=1; shift ;;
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
    apt-get update -qq && apt-get install -y -qq curl ca-certificates >/dev/null
fi

APP_DIR="${APP_DIR:-$DEFAULT_APP_DIR}"

# When the script lives inside a checkout, install from it instead of Git.
if [[ -n "${BASH_SOURCE[0]:-}" && -f "${BASH_SOURCE[0]}" ]]; then
    candidate="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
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

PUBLIC_IP="$(curl -4 -fsS --max-time 8 https://api.ipify.org 2>/dev/null || true)"
[[ -n "$PUBLIC_IP" ]] || PUBLIC_IP="$(curl -4 -fsS --max-time 8 https://ifconfig.me 2>/dev/null || true)"
[[ -n "$PUBLIC_IP" ]] && ok "Public IP: $PUBLIC_IP"

read_mem_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)"
read_disk_gb="$(df -Pk /var 2>/dev/null | awk 'NR==2 {print int($4/1024/1024)}' || echo 0)"
(( read_mem_mb >= 900 )) || warn "Only ${read_mem_mb} MB RAM; the panel may be tight but can still run."
(( read_disk_gb >= 2 )) || warn "Only ${read_disk_gb} GB free on /var."

if [[ -f "$APP_DIR/.env" ]]; then
    UPGRADE=1
    ok "Existing installation found; upgrade mode (existing .env and database are kept)"
fi

# Optional components: on by default for fresh installs, untouched on upgrades
# unless explicitly requested with --with-* / --no-*.
if (( UPGRADE )); then
    WITH_MYSQL="${OPT_MYSQL:-0}"
    WITH_PHPMYADMIN="${OPT_PHPMYADMIN:-0}"
    WITH_FAIL2BAN="${OPT_FAIL2BAN:-0}"
    WITH_POWERDNS="${OPT_POWERDNS:-0}"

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
    if [[ -z "$OPT_POWERDNS" ]] && have pdns_server; then
        WITH_POWERDNS=1
    fi
else
    WITH_MYSQL="${OPT_MYSQL:-1}"
    WITH_PHPMYADMIN="${OPT_PHPMYADMIN:-1}"
    WITH_FAIL2BAN="${OPT_FAIL2BAN:-1}"
    WITH_POWERDNS="${OPT_POWERDNS:-1}"
fi

# phpMyAdmin cannot work without a MySQL server.
(( WITH_PHPMYADMIN )) && WITH_MYSQL=1

# ---------------------------------------------------------------- inputs ----
step "Panel settings"

if (( UPGRADE )); then
    [[ -z "$DOMAIN" ]] && DOMAIN="$(sed -n 's|^APP_URL=https\?://\([^/]*\).*|\1|p' "$APP_DIR/.env" | head -1)"
    [[ -z "$ADMIN_EMAIL" ]] && ADMIN_EMAIL="$(sed -n 's|^PANEL_ADMIN_EMAIL=||p' "$APP_DIR/.env" | head -1)"
fi

if [[ -z "$DOMAIN" ]]; then
    DOMAIN="$(ask 'Panel domain (blank = serve http://<server-ip>:8080): ' '')"
fi

# Accept "host:port" typed into the prompt.
if [[ "$DOMAIN" =~ ^([^:]+):([0-9]{1,5})$ ]]; then
    DOMAIN="${BASH_REMATCH[1]}"
    PORT="${BASH_REMATCH[2]}"
    PORT_SET=1
fi

# No domain, or a bare IP: serve over plain HTTP on a port.
if [[ -z "$DOMAIN" ]]; then
    if [[ -z "$PUBLIC_IP" ]]; then
        PUBLIC_IP="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="src") { print $(i+1); exit }}')"
    fi

    [[ -n "$PUBLIC_IP" ]] || die "Could not detect the server IP. Pass --domain panel.example.com."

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
if (( TLS )); then
    ok "URL:    https://${DOMAIN}/admin (TLS enabled)"
elif [[ -n "$PORT" ]]; then
    ok "URL:    http://${DOMAIN}:${PORT}/admin (plain HTTP, no domain)"
else
    ok "URL:    http://${DOMAIN}/admin (plain HTTP)"
fi
(( SKIP_ADMIN )) || ok "Admin:  $ADMIN_EMAIL"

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

if have nginx || have apache2; then
    if have caddy; then
        warn "nginx/apache is also installed; Caddy will use 80/443."
    else
        die "nginx/apache is installed and holds port 80/443. Remove it (or stop it) and re-run."
    fi
fi

if have ss; then
    listeners="$(ss -ltnH 2>/dev/null | awk '{print $4}' | grep -E ':(80|443)$' || true)"
    if [[ -n "$listeners" ]] && ! have caddy; then
        die "Ports 80/443 are already in use: $(echo "$listeners" | tr '\n' ' ')"
    fi
fi

# ------------------------------------------------------------- packages -----
step "Installing base packages"

export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq \
    ca-certificates curl git unzip rsync cron procps util-linux sudo iproute2 openssl ufw \
    gnupg apt-transport-https software-properties-common \
    >/dev/null

systemctl enable --now cron >/dev/null 2>&1 || true
ok "Base tools ready"

add_php_repository() {
    info "Adding the deb.sury.org PHP repository"

    # The old ppa:ondrej/php PPA is frozen; Ubuntu (Jammy, Noble, Resolute) and
    # Debian releases both use packages.sury.org with the deb822 source file.
    local codename="${VERSION_CODENAME:-}"
    [[ -n "$codename" ]] || die "Cannot detect the OS codename."

    if ! curl -fsSL https://packages.sury.org/debsuryorg-archive-keyring.deb \
        -o "$TMP_DIR/debsuryorg-archive-keyring.deb"; then
        rm -f "$TMP_DIR/debsuryorg-archive-keyring.deb"
        warn "Could not download the PHP repository keyring"
        return
    fi

    if ! dpkg -i "$TMP_DIR/debsuryorg-archive-keyring.deb" >/dev/null 2>&1; then
        rm -f "$TMP_DIR/debsuryorg-archive-keyring.deb"
        warn "Could not install the PHP repository keyring"
        return
    fi
    rm -f "$TMP_DIR/debsuryorg-archive-keyring.deb"

    # Drop the deprecated PPA / old keyring source if present from an older run.
    rm -f /etc/apt/sources.list.d/php.list \
        /etc/apt/sources.list.d/sury-php.list \
        /etc/apt/sources.list.d/ondrej-ubuntu-php.list \
        /etc/apt/sources.list.d/ondrej-ubuntu-php.sources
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
    add_php_repository

    if ! apt-get update -qq; then
        warn "Could not refresh the PHP repository; falling back to distribution packages"
        rm -f /etc/apt/sources.list.d/php.sources /etc/apt/sources.list.d/php.list
        apt-get update -qq
    fi
}

install_php() {
    step "Installing PHP"

    if [[ -n "$PHP_VER" ]]; then
        [[ "$PHP_VER" =~ ^[0-9]+\.[0-9]+$ ]] || die "Invalid --php version: $PHP_VER (use e.g. 8.4)"
        dpkg --compare-versions "$PHP_VER" ge "8.3" || die "PHP 8.3+ is required (got $PHP_VER)"
    fi

    if [[ -z "$PHP_VER" ]] && have php; then
        local v
        v="$(php -r 'echo PHP_VERSION;')"
        if dpkg --compare-versions "$v" ge "8.3"; then
            PHP_VER="${v%.*}"
        fi
    fi

    # Prefer PHP 8.4 / 8.3 from the already configured repositories.
    if [[ -z "$PHP_VER" ]]; then
        PHP_VER="$(preferred_php_series || true)"
    fi

    # Explicit --php series, or nothing suitable locally: add deb.sury.org.
    if [[ -z "$PHP_VER" ]] || { ! have "php${PHP_VER}" && ! php_series_available "$PHP_VER"; }; then
        refresh_php_repository
    fi

    if [[ -z "$PHP_VER" ]]; then
        PHP_VER="$(preferred_php_series || true)"
    fi

    # Newer distribution releases (e.g. Ubuntu 26.04) may only ship PHP 8.5+.
    if [[ -z "$PHP_VER" ]]; then
        PHP_VER="$(latest_php_series || true)"
    fi

    [[ -n "$PHP_VER" ]] || die "PHP 8.3+ is not available from apt."

    if ! have "php${PHP_VER}"; then
        info "Installing php${PHP_VER} and extensions"
        apt-get install -y -qq "php${PHP_VER}-cli" "php${PHP_VER}-fpm" >/dev/null
    fi

    for ext in mbstring xml curl zip sqlite3 mysql intl bcmath gd; do
        if ! "php${PHP_VER}" -m | grep -qi "^${ext}$"; then
            apt-get install -y -qq "php${PHP_VER}-${ext}" >/dev/null 2>&1 || warn "Could not install php${PHP_VER}-${ext}"
        fi
    done

    PHP_BIN="/usr/bin/php${PHP_VER}"
    [[ -x "$PHP_BIN" ]] || die "PHP binary not found: $PHP_BIN"

    for mod in mbstring xml curl pdo_sqlite pdo_mysql zip; do
        "$PHP_BIN" -m | grep -qi "^${mod}$" || die "Required PHP module missing: ${mod}"
    done

    systemctl enable --now "php${PHP_VER}-fpm" >/dev/null 2>&1 || true
    ok "PHP ${PHP_VER} ($PHP_BIN)"
}

install_composer() {
    if have composer; then
        ok "Composer already installed ($(composer --version 2>/dev/null | awk '{print $3}'))"
        return
    fi

    step "Installing Composer"
    local sig
    sig="$(curl -fsS https://composer.github.io/installer.sig)"
    curl -fsS https://getcomposer.org/installer -o "$TMP_DIR/composer-setup.php"
    "$PHP_BIN" -r "if (hash_file('sha384', '$TMP_DIR/composer-setup.php') !== '$sig') { fwrite(STDERR, 'Composer signature mismatch'.PHP_EOL); exit(1); }"
    "$PHP_BIN" "$TMP_DIR/composer-setup.php" --install-dir=/usr/local/bin --filename=composer --quiet
    rm -f "$TMP_DIR/composer-setup.php"
    ok "Composer installed"
}

install_caddy() {
    if have caddy; then
        ok "Caddy already installed ($(caddy version 2>/dev/null | head -1))"
    else
        step "Installing Caddy"
        curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/gpg.key \
            | gpg --batch --yes --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
        curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt \
            > /etc/apt/sources.list.d/caddy-stable.list
        apt-get update -qq
        apt-get install -y -qq caddy >/dev/null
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
trap 'rm -rf "$TMP_DIR"' EXIT

install_php
install_composer
install_caddy

# ---------------------------------------------------------------- source ----
step "Fetching the panel code"

if [[ -n "$SRC_DIR" ]]; then
    if [[ "$SRC_DIR" == "$APP_DIR" ]]; then
        info "Using the current checkout at $APP_DIR"
    else
        [[ -d "$APP_DIR" ]] || mkdir -p "$APP_DIR"
        info "Copying $SRC_DIR → $APP_DIR"
        rsync -a \
            --exclude '.git' --exclude 'vendor' --exclude 'node_modules' \
            --exclude '.env' --exclude 'database/*.sqlite*' \
            --exclude 'public/build' --exclude 'storage/logs/*' \
            "$SRC_DIR/" "$APP_DIR/"
    fi
elif [[ -d "$APP_DIR/.git" ]]; then
    info "Updating $APP_DIR from origin/$BRANCH"
    git -C "$APP_DIR" remote set-url origin "$REPO_URL"
    git -C "$APP_DIR" fetch --depth 1 origin "$BRANCH"
    git -C "$APP_DIR" reset --hard "origin/$BRANCH"
elif [[ -f "$APP_DIR/.env" ]]; then
    die "$APP_DIR has an .env but no .git checkout; refusing to overwrite it. Move it away or use --dir."
else
    info "Cloning $REPO_URL ($BRANCH) → $APP_DIR"
    rm -rf "$APP_DIR"
    git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$APP_DIR"
fi

[[ -f "$APP_DIR/artisan" ]] || die "Panel checkout is incomplete: $APP_DIR/artisan is missing."
ok "Code ready"

step "Installing PHP dependencies"
( cd "$APP_DIR" && COMPOSER_ALLOW_SUPERUSER=1 "$PHP_BIN" /usr/local/bin/composer install \
    --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress )
ok "Composer dependencies installed"

# ------------------------------------------------------------------ .env ----
step "Configuring the environment"

if [[ -f "$APP_DIR/.env" ]]; then
    ok "Keeping the existing .env"
else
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

    ( cd "$APP_DIR" && "$PHP_BIN" artisan key:generate --force --no-interaction >/dev/null )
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
step "Building front-end assets"

ensure_node() {
    if have node; then
        local v
        v="$(node -p 'process.versions.node' 2>/dev/null || echo 0)"
        if dpkg --compare-versions "$v" ge "20.19"; then
            return 0
        fi
        info "Node $v is too old for Vite 8; installing Node 22"
    fi

    curl -fsSL https://deb.nodesource.com/setup_22.x | bash - >/dev/null 2>&1
    apt-get install -y -qq nodejs >/dev/null
    have node || die "Node.js installation failed."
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
    ( cd "$APP_DIR" && npm ci --no-audit --no-fund --loglevel=error && npm run build --silent )
    assets_hash > "$APP_DIR/public/build/.panel-assets-hash"
    ok "Assets built"
else
    ok "Assets are up to date"
fi

# ------------------------------------------------------------- permissions --
step "Setting permissions"

chown -R root:www-data "$APP_DIR"
chmod -R u+rwX,g+rX,o-rwx "$APP_DIR"
chown -R www-data:www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" "$APP_DIR/database"
chmod -R ug+rwX "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" "$APP_DIR/database"
chown root:www-data "$APP_DIR/.env"
chmod 640 "$APP_DIR/.env"
[[ -L "$APP_DIR/public/storage" ]] || run_as_www storage:link >/dev/null 2>&1 || true
ok "Ownership: root:www-data, runtime dirs owned by www-data"

# --------------------------------------------------------------- database ---
step "Preparing the database"

run_as_www migrate --force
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

# ---------------------------------------------------------------- helpers ---
step "Installing privileged helpers"

for helper in panel-upgrade panel-firewall panel-caddy; do
    [[ -f "$APP_DIR/deploy/$helper" ]] || continue
    install -o root -g root -m 0755 "$APP_DIR/deploy/$helper" "/usr/local/bin/$helper"
    ok "Installed /usr/local/bin/$helper"
done

if [[ -f "$APP_DIR/deploy/panel-upgrade.allowlist" && ! -f /etc/panel-upgrade.allowlist ]]; then
    install -o root -g root -m 0644 "$APP_DIR/deploy/panel-upgrade.allowlist" /etc/panel-upgrade.allowlist
    sed -i "s/^php[0-9.]\+-\*/php${PHP_VER}-*/" /etc/panel-upgrade.allowlist
    ok "Installed /etc/panel-upgrade.allowlist"
fi

for sudoers in panel-sudoers panel-firewall.sudoers panel-caddy.sudoers; do
    [[ -f "$APP_DIR/deploy/$sudoers" ]] || continue
    if visudo -cf "$APP_DIR/deploy/$sudoers" >/dev/null 2>&1; then
        install -o root -g root -m 0440 "$APP_DIR/deploy/$sudoers" "/etc/sudoers.d/${sudoers%.sudoers}"
        ok "Installed /etc/sudoers.d/${sudoers%.sudoers}"
    else
        warn "Invalid sudoers file skipped: $sudoers"
    fi
done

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
        apt-get install -y -qq "$pkg" >/dev/null
        systemctl enable --now "$svc" >/dev/null 2>&1 \
            || systemctl enable --now mysql >/dev/null 2>&1 \
            || systemctl enable --now mariadb >/dev/null 2>&1 \
            || true
    fi

    for _ in $(seq 1 30); do
        mysqladmin ping --silent >/dev/null 2>&1 && break
        sleep 1
    done

    if ! mysql_admin_ok; then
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

    mysql_admin <<SQL
CREATE USER IF NOT EXISTS '${user_sql}'@'localhost' IDENTIFIED BY '${pass_sql}';
CREATE USER IF NOT EXISTS '${user_sql}'@'127.0.0.1' IDENTIFIED BY '${pass_sql}';
ALTER USER '${user_sql}'@'localhost' IDENTIFIED BY '${pass_sql}';
ALTER USER '${user_sql}'@'127.0.0.1' IDENTIFIED BY '${pass_sql}';
GRANT SELECT, SHOW VIEW, PROCESS ON *.* TO '${user_sql}'@'localhost';
GRANT SELECT, SHOW VIEW, PROCESS ON *.* TO '${user_sql}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

    set_env DB_READONLY_USERNAME "$user"
    set_env DB_READONLY_PASSWORD "$pass"

    save_credentials /root/panel-db-readonly.txt \
        "MySQL read-only user for the panel Database pages" \
        "Host:     127.0.0.1" \
        "User:     ${user}" \
        "Password: ${pass}" \
        "Grants:   SELECT, SHOW VIEW, PROCESS"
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

    mysql_admin <<SQL
CREATE USER IF NOT EXISTS '${admin_user_sql}'@'localhost' IDENTIFIED BY '${admin_pass_sql}';
CREATE USER IF NOT EXISTS '${admin_user_sql}'@'127.0.0.1' IDENTIFIED BY '${admin_pass_sql}';
ALTER USER '${admin_user_sql}'@'localhost' IDENTIFIED BY '${admin_pass_sql}';
ALTER USER '${admin_user_sql}'@'127.0.0.1' IDENTIFIED BY '${admin_pass_sql}';
GRANT ALL PRIVILEGES ON *.* TO '${admin_user_sql}'@'localhost' WITH GRANT OPTION;
GRANT ALL PRIVILEGES ON *.* TO '${admin_user_sql}'@'127.0.0.1' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL

    set_env DB_ADMIN_USERNAME "$admin_user"
    set_env DB_ADMIN_PASSWORD "$admin_pass"

    save_credentials /root/panel-db-admin.txt \
        "MySQL admin user for the panel Databases / Backups pages" \
        "Host:     127.0.0.1" \
        "User:     ${admin_user}" \
        "Password: ${admin_pass}" \
        "Grants:   ALL PRIVILEGES WITH GRANT OPTION (system databases are protected in the panel)"
    ok "MySQL admin user '${admin_user}' configured (see /root/panel-db-admin.txt)"
}

install_phpmyadmin() {
    step "Installing phpMyAdmin"

    local creds="/root/phpmyadmin-credentials.txt"
    if [[ -f "$creds" ]]; then
        [[ -n "$PMA_PASS" ]] || PMA_PASS="$(sed -n 's/^Basic pass: *//p' "$creds" | head -1)"
        [[ -n "$MYSQL_WEB_PASS" ]] || MYSQL_WEB_PASS="$(sed -n 's/^MySQL pass: *//p' "$creds" | head -1)"
    fi

    [[ -n "$PMA_PASS" ]] || PMA_PASS="$(random_password)"
    [[ -n "$MYSQL_WEB_PASS" ]] || MYSQL_WEB_PASS="$(random_password)"

    # phpMyAdmin needs a MySQL account that can log in from the web UI.
    if mysql_admin_ok; then
        local web_pass_sql
        web_pass_sql="$(sql_escape "$MYSQL_WEB_PASS")"
        mysql_admin <<SQL
CREATE USER IF NOT EXISTS '${MYSQL_WEB_USER}'@'localhost' IDENTIFIED BY '${web_pass_sql}';
CREATE USER IF NOT EXISTS '${MYSQL_WEB_USER}'@'127.0.0.1' IDENTIFIED BY '${web_pass_sql}';
ALTER USER '${MYSQL_WEB_USER}'@'localhost' IDENTIFIED BY '${web_pass_sql}';
ALTER USER '${MYSQL_WEB_USER}'@'127.0.0.1' IDENTIFIED BY '${web_pass_sql}';
GRANT ALL PRIVILEGES ON *.* TO '${MYSQL_WEB_USER}'@'localhost' WITH GRANT OPTION;
GRANT ALL PRIVILEGES ON *.* TO '${MYSQL_WEB_USER}'@'127.0.0.1' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL
        ok "Created MySQL admin user '${MYSQL_WEB_USER}' for phpMyAdmin"
    else
        warn "Could not create a MySQL user for phpMyAdmin; use an existing MySQL admin login."
    fi

    local url="https://files.phpmyadmin.net/phpMyAdmin/5.2.2/phpMyAdmin-5.2.2-all-languages.tar.gz"
    mkdir -p /var/www/phpmyadmin /var/lib/phpmyadmin/tmp
    if [[ ! -f /var/www/phpmyadmin/index.php ]]; then
        info "Downloading phpMyAdmin 5.2.2"
        curl -fsSL "$url" -o "$TMP_DIR/phpmyadmin.tar.gz"
        tar -xzf "$TMP_DIR/phpmyadmin.tar.gz" --strip-components=1 -C /var/www/phpmyadmin
        rm -rf /var/www/phpmyadmin/setup /var/www/phpmyadmin/examples
        rm -f "$TMP_DIR/phpmyadmin.tar.gz"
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
        sed -i "s|__SECRET__|${secret}|" /var/www/phpmyadmin/config.inc.php
    fi

    PMA_HASH="$(caddy hash-password --plaintext "$PMA_PASS")"

    chown -R www-data:www-data /var/www/phpmyadmin /var/lib/phpmyadmin
    chmod 640 /var/www/phpmyadmin/config.inc.php
    chmod 700 /var/lib/phpmyadmin/tmp

    save_credentials "$creds" \
        "phpMyAdmin" \
        "Basic user: ${PMA_USER}" \
        "Basic pass: ${PMA_PASS}" \
        "MySQL user: ${MYSQL_WEB_USER}" \
        "MySQL pass: ${MYSQL_WEB_PASS}"

    ok "phpMyAdmin files ready (credentials: ${creds})"
}

install_powerdns() {
    step "Installing PowerDNS"

    if ! have pdns_server; then
        apt-get install -y -qq pdns-server pdns-backend-mysql >/dev/null
    fi
    have pdns_server || die "PowerDNS installation failed."

    local conf="/etc/powerdns/pdns.conf"
    [[ -f "$conf" ]] || touch "$conf"

    local pdns_db pdns_user pdns_pass pdns_pass_sql schema has_tables
    pdns_db="$(awk -F= '/^gmysql-dbname=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    pdns_user="$(awk -F= '/^gmysql-user=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    pdns_pass="$(awk -F= '/^gmysql-password=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    pdns_db="${pdns_db:-pdns}"
    pdns_user="${pdns_user:-pdns_user}"

    if mysql_admin_ok; then
        [[ -n "$pdns_pass" ]] || pdns_pass="$(random_password)"
        pdns_pass_sql="$(sql_escape "$pdns_pass")"
        mysql_admin <<SQL
CREATE DATABASE IF NOT EXISTS \`${pdns_db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${pdns_user}'@'localhost' IDENTIFIED BY '${pdns_pass_sql}';
CREATE USER IF NOT EXISTS '${pdns_user}'@'127.0.0.1' IDENTIFIED BY '${pdns_pass_sql}';
ALTER USER '${pdns_user}'@'localhost' IDENTIFIED BY '${pdns_pass_sql}';
ALTER USER '${pdns_user}'@'127.0.0.1' IDENTIFIED BY '${pdns_pass_sql}';
GRANT ALL PRIVILEGES ON \`${pdns_db}\`.* TO '${pdns_user}'@'localhost';
GRANT ALL PRIVILEGES ON \`${pdns_db}\`.* TO '${pdns_user}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
        has_tables="$(mysql_admin -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${pdns_db}' AND TABLE_NAME='domains'" 2>/dev/null || echo 0)"
        if [[ "${has_tables:-0}" == "0" ]]; then
            schema="$(dpkg -L pdns-backend-mysql 2>/dev/null | grep -E 'schema\.mysql\.sql(\.gz)?$' | head -1 || true)"
            if [[ -n "$schema" ]]; then
                if [[ "$schema" == *.gz ]]; then
                    gzip -dc "$schema" | mysql_admin "$pdns_db"
                else
                    mysql_admin "$pdns_db" < "$schema"
                fi
                ok "PowerDNS database schema loaded into '${pdns_db}'"
            else
                warn "Could not locate the PowerDNS MySQL schema; import it manually."
            fi
        fi
    elif [[ -z "$pdns_pass" ]]; then
        warn "MySQL admin login unavailable; configure the PowerDNS backend manually."
    fi

    if ! grep -qE '^launch=' "$conf"; then
        if [[ -n "$pdns_pass" ]] && mysql_admin_ok; then
            cat >> "$conf" <<PDNSCONF
launch=gmysql
gmysql-host=127.0.0.1
gmysql-port=3306
gmysql-user=${pdns_user}
gmysql-password=${pdns_pass}
gmysql-dbname=${pdns_db}
PDNSCONF
            ok "Configured the PowerDNS gmysql backend"
        else
            warn "PowerDNS has no launch= backend; configure ${conf} before creating zones."
        fi
    fi

    local api_port api_key
    api_port="$(read_env PDNS_API_URL | sed -n 's|.*:\([0-9]\{2,5\}\)/*$|\1|p')"
    api_port="${api_port:-8081}"
    api_key="$(read_env PDNS_API_KEY)"
    if [[ -z "$api_key" ]]; then
        api_key="$(awk -F= '/^api-key=/{print $2; exit}' "$conf" 2>/dev/null || true)"
    fi
    if [[ -z "$api_key" ]]; then
        api_key="$(random_password)$(random_password)"
    fi

    pdns_set() {
        local k="$1" v="$2"
        if grep -qE "^#?${k}=" "$conf" 2>/dev/null; then
            sed -i "s|^#\?${k}=.*|${k}=$(sed_escape "$v")|" "$conf"
        else
            printf '%s=%s\n' "$k" "$v" >> "$conf"
        fi
    }
    pdns_set api yes
    pdns_set api-key "$api_key"
    pdns_set webserver yes
    pdns_set webserver-address 127.0.0.1
    pdns_set webserver-port "$api_port"
    pdns_set webserver-allow-from "127.0.0.1,::1"

    set_env PDNS_API_URL "http://127.0.0.1:${api_port}"
    set_env PDNS_API_KEY "$api_key"
    [[ -z "$(read_env PDNS_SERVER_ID)" ]] && set_env PDNS_SERVER_ID localhost
    if [[ -z "$(read_env PDNS_DEFAULT_NAMESERVERS)" ]]; then
        local ns_base="${DOMAIN#*.}"
        [[ -n "$ns_base" ]] || ns_base="$DOMAIN"
        set_env PDNS_DEFAULT_NAMESERVERS "ns1.${ns_base},ns2.${ns_base}"
    fi

    save_credentials /root/powerdns-api.txt \
        "PowerDNS API (loopback only)" \
        "URL: http://127.0.0.1:${api_port}" \
        "API key: ${api_key}"

    systemctl enable pdns >/dev/null 2>&1 || true
    if systemctl restart pdns; then
        ok "PowerDNS restarted with API on 127.0.0.1:${api_port}"
    else
        warn "PowerDNS failed to restart: journalctl -u pdns -n 50"
    fi
}

install_fail2ban() {
    step "Installing fail2ban"

    apt-get install -y -qq fail2ban python3-systemd >/dev/null

    local banaction="iptables-multiport"
    if have ufw && ufw status 2>/dev/null | grep -q "Status: active"; then
        banaction="ufw"
    fi

    cat > /etc/fail2ban/jail.d/panel-sshd.local <<EOF
[sshd]
enabled = true
backend = systemd
maxretry = 5
findtime = 10m
bantime = 1h
banaction = ${banaction}
EOF
    chmod 644 /etc/fail2ban/jail.d/panel-sshd.local

    systemctl enable fail2ban >/dev/null 2>&1 || true
    if systemctl restart fail2ban; then
        ok "fail2ban is running with an sshd jail (banaction: ${banaction})"
    else
        warn "fail2ban could not start; check: journalctl -u fail2ban -n 50"
    fi
}

(( WITH_MYSQL )) && install_mysql
(( WITH_PHPMYADMIN )) && install_phpmyadmin
(( WITH_POWERDNS )) && install_powerdns
(( WITH_FAIL2BAN )) && install_fail2ban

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

[[ -f /etc/caddy/Caddyfile ]] || mkdir -p /etc/caddy && touch /etc/caddy/Caddyfile

if ! grep -qE '^[[:space:]]*[^#[:space:]].*\{' /etc/caddy/Caddyfile 2>/dev/null; then
    cat > /etc/caddy/Caddyfile <<CADDYEOF
{
    email ${ACME_EMAIL:-admin@${DOMAIN}}
}
CADDYEOF
    ok "Created a minimal Caddyfile"
elif grep -qE '^[[:space:]]*(:80|:443)[[:space:]]*\{' /etc/caddy/Caddyfile 2>/dev/null; then
    die "The Caddyfile already defines a :80/:443 site. Remove or comment that block in /etc/caddy/Caddyfile, then re-run."
fi

if [[ -n "$PORT" ]]; then
    if ! [[ "$PORT" =~ ^[0-9]{1,5}$ ]] || (( PORT < 1 || PORT > 65535 )); then
        die "Invalid port: $PORT"
    fi

    if port_busy "$PORT"; then
        if (( PORT_SET )); then
            die "Port ${PORT} is already in use."
        fi

        busy_port="$PORT"
        for candidate in 8080 8081 8082 8083 8084 8085 8086 8087 8088 8089; do
            if ! port_busy "$candidate"; then
                PORT="$candidate"
                break
            fi
        done

        [[ "$PORT" == "$busy_port" ]] && die "No free port found around ${busy_port}."
        info "Port ${busy_port} is busy — using ${PORT} instead"
    fi
fi

if (( TLS )); then
    site_addr="$DOMAIN"
elif [[ -n "$PORT" ]]; then
    site_addr=":${PORT}"
else
    site_addr=":80"
fi

# phpMyAdmin: under /phpmyadmin on the TLS site, or on its own port without TLS.
PMA_URL=""
pma_handle=""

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
        basic_auth {
            ${PMA_USER} ${PMA_HASH}
        }
        root * /var/www/phpmyadmin
        php_fastcgi unix//run/php/php${PHP_VER}-fpm.sock
        file_server
    }
CADDYEOF
)"
            PMA_URL="https://${DOMAIN}/phpmyadmin/"
        else
            if ! [[ "$PMA_PORT" =~ ^[0-9]{1,5}$ ]] || (( PMA_PORT < 1 || PMA_PORT > 65535 )); then
                die "Invalid --phpmyadmin-port: $PMA_PORT"
            fi

            if [[ -n "$PORT" && "$PMA_PORT" == "$PORT" ]]; then
                if (( PMA_PORT_SET )); then
                    die "phpMyAdmin port must differ from the panel port (${PORT})."
                fi
                for candidate in 8082 8083 8084 8085 8086 8087 8088 8089 8090; do
                    if [[ "$candidate" != "$PORT" ]] && ! port_busy "$candidate"; then
                        PMA_PORT="$candidate"
                        break
                    fi
                done
            fi

            if port_busy "$PMA_PORT"; then
                if (( PMA_PORT_SET )); then
                    die "Port ${PMA_PORT} is already in use for phpMyAdmin."
                fi
                busy_pma="$PMA_PORT"
                for candidate in 8081 8082 8083 8084 8085 8086 8087 8088 8089 8090; do
                    if ! port_busy "$candidate"; then
                        PMA_PORT="$candidate"
                        break
                    fi
                done
                [[ "$PMA_PORT" == "$busy_pma" ]] && die "No free port found for phpMyAdmin."
                info "Port ${busy_pma} is busy — phpMyAdmin uses ${PMA_PORT}"
            fi

            cat > /etc/caddy/phpmyadmin.caddy <<CADDYEOF
:${PMA_PORT} {
    basic_auth {
        ${PMA_USER} ${PMA_HASH}
    }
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

if (( WITH_PHPMYADMIN )) && [[ -n "$PMA_URL" && -z "$(read_env PHPMYADMIN_URL)" ]]; then
    set_env PHPMYADMIN_URL "$PMA_URL"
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

caddy fmt --overwrite /etc/caddy/Caddyfile >/dev/null 2>&1 || true
if ! caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null 2>&1; then
    caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile || true
    die "Caddyfile is invalid; fix /etc/caddy/Caddyfile"
fi

systemctl enable --now caddy >/dev/null 2>&1 || true
systemctl restart caddy
ok "Caddy restarted"

# ---------------------------------------------------------------- scheduler -
step "Configuring the scheduler"

cron_tmp="$(mktemp)"
crontab -u www-data -l 2>/dev/null | grep -v 'artisan schedule:run' > "$cron_tmp" || true
printf '* * * * * cd %s && %s artisan schedule:run >> /dev/null 2>&1\n' "$APP_DIR" "$PHP_BIN" >> "$cron_tmp"
crontab -u www-data "$cron_tmp"
rm -f "$cron_tmp"
ok "Cron runs the scheduler every minute as www-data"

# ---------------------------------------------------------------- firewall --
if (( ! SKIP_FIREWALL )) && have ufw && ufw status 2>/dev/null | grep -q "Status: active"; then
    step "Configuring UFW"

    if [[ -n "$ALLOW_FROM" ]] && (( TLS )); then
        warn "--allow-from is ignored with TLS: Let's Encrypt needs port 80 open."
    fi

    if [[ -n "$ALLOW_FROM" ]] && (( ! TLS )); then
        [[ "$ALLOW_FROM" =~ ^[0-9a-fA-F.:/]+$ ]] || die "Invalid --allow-from value: $ALLOW_FROM"
        ufw allow from "$ALLOW_FROM" to any port "${PORT:-80}" proto tcp >/dev/null 2>&1 || true
        if (( WITH_PHPMYADMIN )); then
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
fi

# ---------------------------------------------------------------- optimize --
step "Caching configuration"

run_as_www config:cache
run_as_www route:cache
run_as_www view:cache
run_as_www filament:optimize >/dev/null 2>&1 || warn "filament:optimize skipped"
ok "Configuration cached"

# ------------------------------------------------------------- healthcheck --
step "Verifying the panel"

local_port="${PORT:-80}"
local_url="http://127.0.0.1:${local_port}/admin/login"
code="$(curl -sS -o /dev/null -m 10 -w '%{http_code}' -H "Host: ${DOMAIN}" "$local_url" || true)"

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
    pma_code="$(curl -sS -o /dev/null -m 8 -w '%{http_code}' "$PMA_URL" 2>/dev/null || true)"
    case "$pma_code" in
        401) ok "phpMyAdmin: 401 (basic auth required)" ;;
        200) warn "phpMyAdmin answered 200 without basic auth — check /etc/caddy/phpmyadmin.caddy" ;;
        *)   warn "phpMyAdmin check returned ${pma_code:-no response}" ;;
    esac
fi

# ---------------------------------------------------------------- summary ---
if (( WITH_PHPMYADMIN )) && [[ -n "$PMA_URL" && -f /root/phpmyadmin-credentials.txt ]]; then
    printf '\nURL: %s\n' "$PMA_URL" >> /root/phpmyadmin-credentials.txt
fi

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

if (( WITH_MYSQL )); then
    echo "  MySQL:    read-only panel user in /root/panel-db-readonly.txt"
fi
if (( WITH_PHPMYADMIN )) && [[ -n "$PMA_URL" ]]; then
    echo "  phpMyAdmin: $PMA_URL (basic + MySQL login in /root/phpmyadmin-credentials.txt)"
fi
if (( WITH_FAIL2BAN )); then
    echo "  fail2ban: sshd jail (fail2ban-client status sshd)"
fi

if (( ! TLS )); then
    echo
    warn "This panel is on plain HTTP — the login and cookies are not encrypted."
    warn "Add a domain later by re-running: sudo bash install.sh --domain panel.example.com"
fi

echo
echo "Next steps:"
echo "  1. Log in and open Settings to add Telegram / email alerts."
echo "  2. Add sites on the Sites page."
echo "  3. Optional: configure Google Drive backups in .env and re-run 'php artisan optimize'."
echo "  4. Re-run this script any time to update the panel."
