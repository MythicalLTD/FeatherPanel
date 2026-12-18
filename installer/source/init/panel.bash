#!/bin/bash
# LEGACY: only installer/install.bash still runs this. FeatherCli installs, updates and removes
# source installs natively (cli/Installer/Services/SourcePanelService.cs); change both until install.bash is retired.

set -euo pipefail

export DEBIAN_FRONTEND=noninteractive
APT_LOCK_TIMEOUT="${APT_LOCK_TIMEOUT:-900}"
APT_RETRY_COUNT="${APT_RETRY_COUNT:-5}"
APT_RETRY_DELAY="${APT_RETRY_DELAY:-5}"

PANEL_DIR="${PANEL_DIR:-/var/www/featherpanel}"
PANEL_REPO="${PANEL_REPO:-https://github.com/mythicalltd/featherpanel.git}"
PANEL_GIT_REF_TYPE="${PANEL_GIT_REF_TYPE:-branch}"
PANEL_GIT_REF="${PANEL_GIT_REF:-develop}"
BACKEND_DIR="${BACKEND_DIR:-${PANEL_DIR}/backend}"
FRONTEND_DIR="${FRONTEND_DIR:-${PANEL_DIR}/frontendv2}"
FRONTEND_MODE="${FRONTEND_MODE:-build}"
PANEL_DOMAIN="${PANEL_DOMAIN:-}"
ENABLE_SSL="${ENABLE_SSL:-}"
SSL_EMAIL="${SSL_EMAIL:-}"
CF_TUNNEL_SETUP="${CF_TUNNEL_SETUP:-}"
CF_TUNNEL_TOKEN="${CF_TUNNEL_TOKEN:-}"
CF_TUNNEL_LOCAL_PORT="${CF_TUNNEL_LOCAL_PORT:-8080}"

DB_NAME="${DB_NAME:-featherpanel}"
DB_USER="${DB_USER:-featherpanel}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
# Empty: reuse the password from an existing .env, else generate one.
DB_PASSWORD="${DB_PASSWORD:-}"
DB_ENCRYPTION="${DB_ENCRYPTION:-xchacha20}"
# Empty: reuse the password from the existing .env or redis.conf, else generate one.
REDIS_PASSWORD="${REDIS_PASSWORD:-}"
REDIS_HOST="${REDIS_HOST:-127.0.0.1}"
REDIS_CONF="${REDIS_CONF:-/etc/redis/redis.conf}"
MARIADB_ROOT_PASSWORD="${MARIADB_ROOT_PASSWORD:-}"

CRON_FILE="/etc/cron.d/featherpanel"
CRON_RUNNER_BASH="* * * * * www-data bash ${BACKEND_DIR}/storage/cron/runner.bash >/dev/null 2>&1"
CRON_RUNNER_PHP="* * * * * www-data php ${BACKEND_DIR}/storage/cron/runner.php >/dev/null 2>&1"
NGINX_SITE_NAME="FeatherPanel.conf"
NGINX_SITE_FILE="/etc/nginx/sites-available/${NGINX_SITE_NAME}"
NEXT_SERVICE_NAME="featherpanel-next"
NEXT_SERVICE_FILE="/etc/systemd/system/${NEXT_SERVICE_NAME}.service"
RUNNER_DIR="${RUNNER_DIR:-${PANEL_DIR}/runner}"
RUNNER_SERVICE_NAME="featherpanel-async-runner"
RUNNER_SERVICE_FILE="/etc/systemd/system/${RUNNER_SERVICE_NAME}.service"
VNC_PROXY_PORT="${VNC_PROXY_PORT:-9100}"
NEXT_PORT="${NEXT_PORT:-3000}"
MCP_DIR="${MCP_DIR:-${PANEL_DIR}/mcp}"
MCP_PORT="${MCP_PORT:-3001}"
MCP_DATA_DIR="${MCP_DATA_DIR:-/var/lib/featherpanel/mcp}"
MCP_SERVICE_NAME="featherpanel-mcp"
MCP_SERVICE_FILE="/etc/systemd/system/${MCP_SERVICE_NAME}.service"
# Node major the frontend is built and tested with (installed by universal.bash).
NODE_VERSION="${NODE_VERSION:-24}"
# V8 heap for "next build": Node's default limit (sized from RAM) is too small for
# this frontend on common VPS sizes ("JavaScript heap out of memory").
FRONTEND_BUILD_HEAP_MB="${FRONTEND_BUILD_HEAP_MB:-4096}"
NVM_DIR_ROOT="/root/.nvm"
# 1 = never ask on the terminal (FeatherCli runs this script with its output captured).
FP_NONINTERACTIVE="${FP_NONINTERACTIVE:-0}"

step() {
    echo ""
    echo "======================================================================"
    echo " [SOURCE][PANEL] $1"
    echo "======================================================================"
}

banner() {
    echo ""
    echo "######################################################################"
    echo "#                  FEATHERPANEL SOURCE PANEL INSTALL                 #"
    echo "######################################################################"
}

require_root() {
    if [ "${EUID:-$(id -u)}" -ne 0 ]; then
        echo "This script must be run as root." >&2
        exit 1
    fi
}

apt_get() {
    local attempt=1
    local max_attempts="$APT_RETRY_COUNT"
    while [ "$attempt" -le "$max_attempts" ]; do
        if apt-get -o "DPkg::Lock::Timeout=${APT_LOCK_TIMEOUT}" "$@"; then
            return 0
        fi
        if [ "$attempt" -ge "$max_attempts" ]; then
            break
        fi
        echo "apt-get failed (attempt ${attempt}/${max_attempts}). Retrying in ${APT_RETRY_DELAY}s..."
        sleep "$APT_RETRY_DELAY"
        attempt=$((attempt + 1))
    done
    return 1
}

run_as_www_data() {
    local cmd="$1"
    bash -lc "$cmd"
}

run_frontend_with_nvm() {
    local cmd="$1"
    run_as_www_data "export NVM_DIR=\"${NVM_DIR_ROOT}\" && [ -s \"\$NVM_DIR/nvm.sh\" ] && . \"\$NVM_DIR/nvm.sh\" && nvm use --silent ${NODE_VERSION} && ${cmd}"
}

ensure_node_toolchain() {
    if [ ! -s "${NVM_DIR_ROOT}/nvm.sh" ]; then
        echo "nvm not found at ${NVM_DIR_ROOT}: run installer/source/universal.bash first." >&2
        exit 1
    fi
    run_as_www_data "export NVM_DIR=\"${NVM_DIR_ROOT}\" && . \"\$NVM_DIR/nvm.sh\" && { nvm use --silent ${NODE_VERSION} >/dev/null 2>&1 || nvm install ${NODE_VERSION}; } && { command -v pnpm >/dev/null 2>&1 || npm install -g pnpm@12; } && node -v && pnpm -v"
}

# True when a question can be asked on the terminal. Opening /dev/tty is the
# real test: "-r /dev/tty" is true even for processes without a terminal.
can_prompt() {
    [ "$FP_NONINTERACTIVE" != "1" ] || return 1
    { : </dev/tty; } 2>/dev/null
}

prompt_if_empty() {
    local var_name="$1"
    local prompt_text="$2"
    local current_value="${!var_name:-}"
    if [ -z "$current_value" ]; then
        if can_prompt; then
            read -r -p "$prompt_text" current_value </dev/tty || current_value=""
        else
            current_value=""
        fi
        printf -v "$var_name" "%s" "$current_value"
    fi
}

prompt_yes_no_default_no() {
    local prompt_text="$1"
    local reply=""
    if can_prompt; then
        read -r -p "$prompt_text" reply </dev/tty || reply=""
    fi
    if [[ "$reply" =~ ^[yY]([eE][sS])?$ ]]; then
        echo "true"
    else
        echo "false"
    fi
}

detect_public_ipv4() {
    { curl -4 -s --max-time 10 ifconfig.me 2>/dev/null || curl -4 -s --max-time 10 ipinfo.io/ip 2>/dev/null; } | tr -d '[:space:]' | head -n1
}

detect_public_ipv6() {
    { curl -6 -s --max-time 10 ifconfig.co 2>/dev/null || true; } | tr -d '[:space:]' | head -n1
}

show_dns_setup_instructions() {
    local domain="$1"
    local ipv4=""
    local ipv6=""
    ipv4="$(detect_public_ipv4)"
    ipv6="$(detect_public_ipv6)"

    echo ""
    echo "---------------------------------------------------------------------"
    echo " DNS SETUP REQUIRED FOR SSL"
    echo "---------------------------------------------------------------------"
    echo "Create DNS records for: ${domain}"
    if [ -n "$ipv4" ]; then
        echo "  - A record:    ${domain} -> ${ipv4}"
    fi
    if [ -n "$ipv6" ]; then
        echo "  - AAAA record: ${domain} -> ${ipv6}"
    fi
    if [ -z "$ipv4" ] && [ -z "$ipv6" ]; then
        echo "  - Could not detect server public IP automatically."
        echo "  - Create A/AAAA records manually for this server."
    fi
    echo "Wait for DNS propagation before continuing (can take 5-60 min)."
    echo "---------------------------------------------------------------------"
}

domain_has_dns_record() {
    local domain="$1"
    if getent ahosts "$domain" >/dev/null 2>&1; then
        return 0
    fi
    return 1
}

upsert_env_var() {
    local file="$1"
    local key="$2"
    local value="$3"
    if rg -q "^${key}=" "$file"; then
        sed -i "s|^${key}=.*|${key}=${value}|" "$file"
    else
        printf "%s=%s\n" "$key" "$value" >>"$file"
    fi
}

set_runtime_permissions() {
    step "Applying writable runtime permissions (www-data)..."
    mkdir -p \
        "${BACKEND_DIR}/storage/logs" \
        "${BACKEND_DIR}/storage/caches" \
        "${BACKEND_DIR}/storage/config" \
        "${BACKEND_DIR}/public/attachments" \
        "${BACKEND_DIR}/public/addons" \
        "${BACKEND_DIR}/public/components"

    chown -R www-data:www-data \
        "${BACKEND_DIR}/storage" \
        "${BACKEND_DIR}/public/attachments" \
        "${BACKEND_DIR}/public/addons" \
        "${BACKEND_DIR}/public/components"

    chmod -R u+rwX,g+rwX,o-rwx "${BACKEND_DIR}/storage"
    chown -R www-data:www-data /var/www/featherpanel/*
}

sync_repo() {
    mkdir -p /var/www
    if [ -d "${PANEL_DIR}/.git" ]; then
        git -C "$PANEL_DIR" fetch --all --prune
        if [ "$PANEL_GIT_REF_TYPE" = "tag" ]; then
            git -C "$PANEL_DIR" fetch --tags --force
            git -C "$PANEL_DIR" checkout "tags/$PANEL_GIT_REF"
        else
            git -C "$PANEL_DIR" checkout "$PANEL_GIT_REF"
            git -C "$PANEL_DIR" pull --ff-only origin "$PANEL_GIT_REF"
        fi
    elif [ ! -d "$PANEL_DIR" ] || [ -z "$(ls -A "$PANEL_DIR")" ]; then
        git clone --branch "$PANEL_GIT_REF" "$PANEL_REPO" "$PANEL_DIR"
    else
        # The directory already holds files (install.bash writes install.log and
        # .install_mode there before calling this script, and keeps writing the
        # log): check the repository out in place instead of deleting it.
        git -C "$PANEL_DIR" init -q
        git -C "$PANEL_DIR" remote add origin "$PANEL_REPO" 2>/dev/null || git -C "$PANEL_DIR" remote set-url origin "$PANEL_REPO"
        if [ "$PANEL_GIT_REF_TYPE" = "tag" ]; then
            git -C "$PANEL_DIR" fetch --tags origin
            git -C "$PANEL_DIR" checkout -f "tags/$PANEL_GIT_REF"
        else
            git -C "$PANEL_DIR" fetch origin "$PANEL_GIT_REF"
            git -C "$PANEL_DIR" checkout -f -B "$PANEL_GIT_REF" "origin/$PANEL_GIT_REF"
            git -C "$PANEL_DIR" branch --set-upstream-to="origin/$PANEL_GIT_REF" "$PANEL_GIT_REF" >/dev/null
        fi
    fi
    chown -R root:root "$PANEL_DIR"
}

install_backend_deps() {
    if [ ! -f "${BACKEND_DIR}/composer.json" ]; then
        echo "Backend directory is missing composer.json: ${BACKEND_DIR}" >&2
        exit 1
    fi
    run_as_www_data "cd '${BACKEND_DIR}' && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --optimize-autoloader"
}

install_frontend_deps() {
    if [ ! -f "${FRONTEND_DIR}/package.json" ]; then
        echo "Frontend directory is missing package.json: ${FRONTEND_DIR}" >&2
        exit 1
    fi
    run_frontend_with_nvm "cd '${FRONTEND_DIR}' && pnpm install --frozen-lockfile=false"
}

build_mcp() {
    if [ ! -f "${MCP_DIR}/package.json" ]; then
        echo "MCP package not found in ${MCP_DIR}; skipping the MCP server."
        return 0
    fi
    run_frontend_with_nvm "cd '${MCP_DIR}' && pnpm install --frozen-lockfile=false && pnpm build"
}

# Re-running the installer must not change credentials or keys: reuse what
# the existing .env has, generate only what is missing.
env_value() {
    local file="$1" key="$2"
    [ -r "$file" ] || return 0
    sed -n "s/^${key}=//p" "$file" | tail -n 1 | sed 's/^["'"'"']//; s/["'"'"']$//'
}

resolve_db_password() {
    local env_file="${BACKEND_DIR}/storage/config/.env"
    if [ -z "$DB_PASSWORD" ]; then
        DB_PASSWORD="$(env_value "$env_file" DATABASE_PASSWORD)"
    fi
    if [ -z "$DB_PASSWORD" ] || [ "$DB_PASSWORD" = "change-me" ]; then
        DB_PASSWORD="$(openssl rand -hex 24)"
        echo "Generated a random database password (stored in ${env_file})."
    fi
}

resolve_redis_password() {
    local env_file="${BACKEND_DIR}/storage/config/.env"
    if [ -z "$REDIS_PASSWORD" ]; then
        REDIS_PASSWORD="$(env_value "$env_file" REDIS_PASSWORD)"
    fi
    if [ -z "$REDIS_PASSWORD" ] && [ -r "$REDIS_CONF" ]; then
        REDIS_PASSWORD="$(sed -n 's/^[[:space:]]*requirepass[[:space:]]\{1,\}//p' "$REDIS_CONF" | tail -n 1 | sed 's/^"//; s/"$//')"
    fi
    if [ -z "$REDIS_PASSWORD" ]; then
        REDIS_PASSWORD="$(openssl rand -hex 24)"
        echo "Generated a random Redis password (stored in ${env_file} and ${REDIS_CONF})."
    fi
}

# The panel and the async runner authenticate with REDIS_PASSWORD, so the local
# redis-server must require exactly that password or Redis stays unusable.
configure_redis() {
    local _
    if [ "$REDIS_HOST" != "127.0.0.1" ] && [ "$REDIS_HOST" != "localhost" ]; then
        echo "REDIS_HOST=${REDIS_HOST} is not local; leaving redis-server configuration alone."
        return 0
    fi
    if [ ! -f "$REDIS_CONF" ]; then
        echo "Redis config not found at ${REDIS_CONF}: set requirepass to REDIS_PASSWORD from ${BACKEND_DIR}/storage/config/.env yourself." >&2
        return 0
    fi
    if grep -qxF "requirepass ${REDIS_PASSWORD}" "$REDIS_CONF"; then
        :
    elif grep -Eq '^[[:space:]]*requirepass[[:space:]]' "$REDIS_CONF"; then
        # awk reads the password from the environment, so |, & and \ in it are written as they are.
        local tmp
        tmp="$(mktemp "${REDIS_CONF}.XXXXXX")"
        FP_REDIS_PASSWORD="$REDIS_PASSWORD" awk '
            /^[[:space:]]*requirepass[[:space:]]/ { print "requirepass " ENVIRON["FP_REDIS_PASSWORD"]; next }
            { print }
        ' "$REDIS_CONF" >"$tmp" && cat "$tmp" >"$REDIS_CONF"
        rm -f "$tmp"
    else
        printf '\n# Set by the FeatherPanel source installer (must match REDIS_PASSWORD in the panel .env).\nrequirepass %s\n' "$REDIS_PASSWORD" >>"$REDIS_CONF"
    fi
    systemctl enable redis-server >/dev/null 2>&1 || true
    systemctl restart redis-server
    if ! command -v redis-cli >/dev/null 2>&1; then
        return 0
    fi
    for _ in $(seq 1 10); do
        if [ "$(REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli -h 127.0.0.1 ping 2>/dev/null)" = "PONG" ]; then
            return 0
        fi
        sleep 1
    done
    echo "redis-server does not accept the configured password; check ${REDIS_CONF}." >&2
    exit 1
}

setup_application_database_connection() {
    local env_file="${BACKEND_DIR}/storage/config/.env"
    local encryption_key=""

    if [ "$DB_ENCRYPTION" != "xchacha20" ]; then
        echo "Invalid DB_ENCRYPTION: ${DB_ENCRYPTION}. Allowed: xchacha20" >&2
        exit 1
    fi

    mkdir -p "$(dirname "$env_file")"
    touch "$env_file"

    # Never replace an existing key: everything encrypted with it would be lost.
    encryption_key="$(env_value "$env_file" DATABASE_ENCRYPTION_KEY)"
    if [ -z "$encryption_key" ]; then
        encryption_key="$(php -r 'echo base64_encode(sodium_crypto_secretbox_keygen());')"
    fi
    if [ -z "$encryption_key" ]; then
        echo "Failed to generate DATABASE_ENCRYPTION_KEY (is the PHP sodium extension installed?)." >&2
        exit 1
    fi

    upsert_env_var "$env_file" "DATABASE_HOST" "$DB_HOST"
    upsert_env_var "$env_file" "DATABASE_PORT" "$DB_PORT"
    upsert_env_var "$env_file" "DATABASE_USER" "$DB_USER"
    upsert_env_var "$env_file" "DATABASE_PASSWORD" "$DB_PASSWORD"
    upsert_env_var "$env_file" "DATABASE_DATABASE" "$DB_NAME"
    upsert_env_var "$env_file" "DATABASE_ENCRYPTION" "$DB_ENCRYPTION"
    upsert_env_var "$env_file" "DATABASE_ENCRYPTION_KEY" "$encryption_key"
    upsert_env_var "$env_file" "REDIS_PASSWORD" "$REDIS_PASSWORD"
    upsert_env_var "$env_file" "REDIS_HOST" "$REDIS_HOST"
    chown root:root "$env_file"
}

run_database_migrations() {
    run_as_www_data "cd '${PANEL_DIR}' && php app migrate"
}

warn_if_low_memory_for_build() {
    local have needed
    have="$(awk '/^(MemTotal|SwapTotal):/ { kb += $2 } END { print int(kb / 1024) }' /proc/meminfo 2>/dev/null || echo 0)"
    needed=$((FRONTEND_BUILD_HEAP_MB + 1024))
    if [ "${have:-0}" -gt 0 ] && [ "$have" -lt "$needed" ]; then
        echo "WARNING: ${have} MB of RAM + swap; building the frontend needs about ${needed} MB." >&2
        echo "         If the build is killed, add swap (e.g. a 4 GB swap file) and run again." >&2
    fi
}

build_or_watch_frontend() {
    case "$FRONTEND_MODE" in
        build)
            warn_if_low_memory_for_build
            run_frontend_with_nvm "cd '${FRONTEND_DIR}' && NODE_OPTIONS=--max-old-space-size=${FRONTEND_BUILD_HEAP_MB} pnpm build"
            prepare_standalone_frontend
            ;;
        skip)
            echo "Skipping frontend build (FRONTEND_MODE=skip)."
            ;;
        *)
            echo "Invalid FRONTEND_MODE: ${FRONTEND_MODE}. Use build or skip." >&2
            exit 1
            ;;
    esac
}

# next.config.ts builds with output: 'standalone'. Its server.js serves
# .next/static and public only when they sit next to it (the Docker image
# copies them the same way).
prepare_standalone_frontend() {
    local standalone="${FRONTEND_DIR}/.next/standalone"
    if [ ! -f "${standalone}/server.js" ]; then
        echo "Standalone build missing: ${standalone}/server.js (did pnpm build succeed?)" >&2
        exit 1
    fi
    rm -rf "${standalone}/.next/static" "${standalone}/public"
    mkdir -p "${standalone}/.next"
    cp -a "${FRONTEND_DIR}/.next/static" "${standalone}/.next/static"
    cp -a "${FRONTEND_DIR}/public" "${standalone}/public"
}

setup_next_service() {
    if [ ! -f "${FRONTEND_DIR}/.next/standalone/server.js" ]; then
        if [ "$FRONTEND_MODE" = "skip" ]; then
            echo "No frontend build yet (FRONTEND_MODE=skip): not installing ${NEXT_SERVICE_NAME}."
            return 0
        fi
        echo "Cannot create Next service, standalone build missing: ${FRONTEND_DIR}/.next/standalone/server.js" >&2
        exit 1
    fi

    # The build uses output: 'standalone', which "next start" does not serve
    # (see prepare_standalone_frontend). Listen on localhost only: nginx is the
    # public entry point.
    cat >"$NEXT_SERVICE_FILE" <<EOF
[Unit]
Description=FeatherPanel Next.js Frontend
After=network.target featherpanel-backend.service

[Service]
Type=simple
User=root
Group=root
WorkingDirectory=${FRONTEND_DIR}/.next/standalone
Environment=NODE_ENV=production
Environment=PORT=${NEXT_PORT}
Environment=HOSTNAME=127.0.0.1
Environment=INTERNAL_API_URL=http://127.0.0.1:8721
Environment=TRANSLATIONS_DIR=${BACKEND_DIR}/public/translations
ExecStart=/bin/bash -c 'export NVM_DIR=${NVM_DIR_ROOT} && . "\$NVM_DIR/nvm.sh" && nvm use --silent ${NODE_VERSION} && exec node server.js'
Restart=always
RestartSec=5
KillSignal=SIGINT
TimeoutStopSec=30

[Install]
WantedBy=multi-user.target
EOF

    systemctl daemon-reload
    systemctl enable "${NEXT_SERVICE_NAME}"
    systemctl restart "${NEXT_SERVICE_NAME}"
}

setup_mcp_service() {
    if [ ! -f "${MCP_DIR}/dist/index.js" ]; then
        echo "MCP server not built (${MCP_DIR}/dist/index.js missing); skipping its service."
        return 0
    fi
    mkdir -p "$MCP_DATA_DIR"
    chmod 0700 "$MCP_DATA_DIR"

    cat >"$MCP_SERVICE_FILE" <<EOF
[Unit]
Description=FeatherPanel MCP server
After=network.target featherpanel-backend.service

[Service]
Type=simple
User=root
Group=root
WorkingDirectory=${MCP_DIR}
Environment=NODE_ENV=production
Environment=FEATHERPANEL_URL=http://127.0.0.1:8721
Environment=MCP_HOST=127.0.0.1
Environment=MCP_PORT=${MCP_PORT}
Environment=MCP_OAUTH_STORE_PATH=${MCP_DATA_DIR}/oauth-store.json
ExecStart=/bin/bash -c 'export NVM_DIR=${NVM_DIR_ROOT} && . "\$NVM_DIR/nvm.sh" && nvm use --silent ${NODE_VERSION} && exec node dist/index.js'
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF

    systemctl daemon-reload
    systemctl enable "${MCP_SERVICE_NAME}"
    systemctl restart "${MCP_SERVICE_NAME}"
}

configure_database() {
    local auth_args=()
    if [ -n "$MARIADB_ROOT_PASSWORD" ]; then
        auth_args=(-uroot "-p${MARIADB_ROOT_PASSWORD}")
    else
        auth_args=(-uroot)
    fi

    mariadb "${auth_args[@]}" <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\`;
CREATE USER IF NOT EXISTS '${DB_USER}'@'${DB_HOST}' IDENTIFIED BY '${DB_PASSWORD}';
ALTER USER '${DB_USER}'@'${DB_HOST}' IDENTIFIED BY '${DB_PASSWORD}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'${DB_HOST}';
FLUSH PRIVILEGES;
SQL

    mariadb -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" "-p${DB_PASSWORD}" "$DB_NAME" -e "SELECT 1;" >/dev/null
}

configure_cron() {
    step "Configuring cron jobs to run as www-data..."
    cat >"$CRON_FILE" <<EOF
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
$CRON_RUNNER_BASH
$CRON_RUNNER_PHP
EOF
    chmod 0644 "$CRON_FILE"
}

install_nginx_tools() {
    apt_get update -y
    apt_get install -y nginx
    systemctl enable nginx >/dev/null 2>&1 || true
}

install_ssl_tools() {
    apt_get update -y
    apt_get install -y certbot python3-certbot-nginx
}

install_cloudflared() {
    if command -v cloudflared >/dev/null 2>&1; then
        return 0
    fi
    apt_get update -y
    apt_get install -y curl ca-certificates gnupg
    install -m 0755 -d /usr/share/keyrings
    curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg | gpg --dearmor -o /usr/share/keyrings/cloudflare-main.gpg
    echo "deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared any main" >/etc/apt/sources.list.d/cloudflared.list
    apt_get update -y
    apt_get install -y cloudflared
}

resolve_cargo_bin() {
    local user_home=""
    if command -v cargo >/dev/null 2>&1; then
        command -v cargo
        return 0
    fi

    if [ -n "${SUDO_USER:-}" ]; then
        user_home="$(getent passwd "${SUDO_USER}" | cut -d: -f6)"
        if [ -n "$user_home" ] && [ -x "${user_home}/.cargo/bin/cargo" ]; then
            echo "${user_home}/.cargo/bin/cargo"
            return 0
        fi
    fi

    if [ -x "/root/.cargo/bin/cargo" ]; then
        echo "/root/.cargo/bin/cargo"
        return 0
    fi
    if [ -x "/var/www/.cargo/bin/cargo" ]; then
        echo "/var/www/.cargo/bin/cargo"
        return 0
    fi

    echo "cargo not found. Ensure Rust is installed before building runner." >&2
    exit 1
}

ensure_rust_toolchain_healthy() {
    local cargo_bin="$1"
    local rustup_bin=""
    local rustc_bin=""

    rustup_bin="$(dirname "$cargo_bin")/rustup"
    rustc_bin="$(dirname "$cargo_bin")/rustc"

    if [ ! -x "$rustc_bin" ]; then
        rustc_bin="$(command -v rustc 2>/dev/null || true)"
    fi

    if [ -n "$rustc_bin" ] && "$rustc_bin" -vV >/dev/null 2>&1; then
        return 0
    fi

    step "Rust toolchain looks corrupted. Attempting automatic repair..."
    if [ ! -x "$rustup_bin" ]; then
        rustup_bin="$(command -v rustup 2>/dev/null || true)"
    fi

    if [ -z "$rustup_bin" ]; then
        echo "rustup not found, cannot auto-repair Rust toolchain." >&2
        exit 1
    fi

    "$rustup_bin" toolchain uninstall stable >/dev/null 2>&1 || true
    "$rustup_bin" toolchain install stable
    "$rustup_bin" default stable

    if [ -n "$rustc_bin" ] && "$rustc_bin" -vV >/dev/null 2>&1; then
        return 0
    fi

    rustc_bin="$(dirname "$cargo_bin")/rustc"
    if "$rustc_bin" -vV >/dev/null 2>&1; then
        return 0
    fi

    echo "Rust toolchain repair failed. Please check disk/filesystem health and retry." >&2
    exit 1
}

build_runner_binary() {
    local cargo_bin=""
    if [ ! -f "${RUNNER_DIR}/Cargo.toml" ]; then
        echo "Runner Cargo.toml not found: ${RUNNER_DIR}" >&2
        exit 1
    fi

    cargo_bin="$(resolve_cargo_bin)"
    ensure_rust_toolchain_healthy "$cargo_bin"
    (cd "$RUNNER_DIR" && "$cargo_bin" build --release)

    if [ ! -x "${RUNNER_DIR}/target/release/async-runner" ]; then
        echo "Runner binary build failed: ${RUNNER_DIR}/target/release/async-runner" >&2
        exit 1
    fi

    chown -R root:root "${RUNNER_DIR}/target"
}

setup_runner_service() {
    local runner_service_template="${RUNNER_DIR}/featherpanel-async-runner.service"
    local panel_env_file="${BACKEND_DIR}/storage/config/.env"

    if [ -f "$runner_service_template" ]; then
        cp "$runner_service_template" "$RUNNER_SERVICE_FILE"
        if rg -q "^EnvironmentFile=" "$RUNNER_SERVICE_FILE"; then
            sed -i "s|^EnvironmentFile=.*|EnvironmentFile=${panel_env_file}|" "$RUNNER_SERVICE_FILE"
        else
            sed -i "/^Environment=\"RUST_LOG=.*\"/a EnvironmentFile=${panel_env_file}" "$RUNNER_SERVICE_FILE"
        fi
        # The VNC proxy defaults to 0.0.0.0; nginx proxies /vnc-proxy/ to it locally.
        sed -i "/^Environment=\"RUST_LOG=.*\"/a Environment=\"VNC_PROXY_LISTEN=127.0.0.1:${VNC_PROXY_PORT}\"\nEnvironment=\"LOG_DIR=${BACKEND_DIR}/storage/logs\"" "$RUNNER_SERVICE_FILE"
    else
        cat >"$RUNNER_SERVICE_FILE" <<EOF
[Unit]
Description=FeatherPanel Async Runner
After=network.target mysql.service redis.service

[Service]
Type=simple
User=root
Group=root
WorkingDirectory=${RUNNER_DIR}
Environment="RUST_LOG=info"
Environment="VNC_PROXY_LISTEN=127.0.0.1:${VNC_PROXY_PORT}"
Environment="LOG_DIR=${BACKEND_DIR}/storage/logs"
EnvironmentFile=${panel_env_file}
ExecStart=${RUNNER_DIR}/target/release/async-runner
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF
    fi

    systemctl daemon-reload
    systemctl enable "${RUNNER_SERVICE_NAME}"
    systemctl restart "${RUNNER_SERVICE_NAME}"
}

# Locations shared by every panel server block (HTTP, HTTPS, Cloudflare tunnel).
nginx_panel_locations() {
    cat <<EOF
    client_max_body_size 100m;
    client_body_timeout 120s;
    sendfile off;

    add_header X-Content-Type-Options nosniff;
    add_header X-XSS-Protection "1; mode=block";
    add_header Referrer-Policy same-origin;
    proxy_hide_header X-Powered-By;
    proxy_hide_header Server;

    # Live updates (Mercure, served by FrankenPHP): an unbuffered event stream.
    location /api/mercure {
        proxy_pass http://127.0.0.1:8721;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_buffering off;
        proxy_cache off;
        proxy_read_timeout 1h;
    }

    location /api {
        proxy_pass http://127.0.0.1:8721;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }

    location /pma {
        proxy_pass http://127.0.0.1:8721;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }

    location /webmail {
        proxy_pass http://127.0.0.1:8721;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }

    location ^~ /attachments/ {
        root ${BACKEND_DIR}/public;
        # Uploaded files: raster images display inline, everything else is a download.
        add_header X-Content-Type-Options "nosniff" always;
        add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
        add_header Content-Disposition "attachment" always;
        location ~* (\.php\$|\.secret\$|/\.ht) {
            deny all;
            return 403;
        }
        location ~* \.(png|jpe?g|gif|webp|bmp|ico)\$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
        }
    }

    location ^~ /addons/ {
        alias ${BACKEND_DIR}/public/addons/;
    }

    location ^~ /components/ {
        alias ${BACKEND_DIR}/public/components/;
    }

    # Proxmox VNC console websocket, served by the async runner (VNC_PROXY_LISTEN).
    location ^~ /vnc-proxy/ {
        proxy_pass http://127.0.0.1:${VNC_PROXY_PORT};
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_read_timeout 1h;
    }

    # FeatherPanel MCP server (Streamable HTTP + its OAuth endpoints), as in the Docker Caddyfile.
    location ~ ^/(mcp|\.well-known/oauth-protected-resource|\.well-known/oauth-authorization-server|authorize|token|register|revoke|oauth)(/|\$) {
        proxy_pass http://127.0.0.1:${MCP_PORT};
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_buffering off;
        proxy_read_timeout 24h;
    }

    location / {
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        # Next.js Link preload headers (fonts/CSS) exceed default 4k/8k upstream header buffer
        proxy_buffer_size 128k;
        proxy_buffers 8 128k;
        proxy_busy_buffers_size 256k;
        proxy_pass http://127.0.0.1:${NEXT_PORT};
    }
EOF
}

write_nginx_config_no_ssl() {
    cat >"$NGINX_SITE_FILE" <<EOF
server {
    listen 80;
    server_name ${PANEL_DOMAIN};

$(nginx_panel_locations)
}
EOF
}

write_nginx_config_cloudflare_tunnel() {
    cat >"$NGINX_SITE_FILE" <<EOF
server {
    listen 127.0.0.1:${CF_TUNNEL_LOCAL_PORT};
    server_name localhost;

$(nginx_panel_locations)
}
EOF
}

write_nginx_config_ssl() {
    cat >"$NGINX_SITE_FILE" <<EOF
server {
    listen 80;
    server_name ${PANEL_DOMAIN};
    return 301 https://\$server_name\$request_uri;
}

server {
    listen 443 ssl http2;
    server_name ${PANEL_DOMAIN};

    ssl_certificate /etc/letsencrypt/live/${PANEL_DOMAIN}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/${PANEL_DOMAIN}/privkey.pem;
    ssl_session_cache shared:SSL:10m;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers "ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305";
    ssl_prefer_server_ciphers on;

$(nginx_panel_locations)
}
EOF
}

enable_and_reload_nginx() {
    rm -f /etc/nginx/sites-enabled/default
    ln -sf "$NGINX_SITE_FILE" "/etc/nginx/sites-enabled/${NGINX_SITE_NAME}"
    nginx -t
    systemctl restart nginx
}

obtain_ssl_certificate() {
    if [ -z "$SSL_EMAIL" ]; then
        SSL_EMAIL="admin@${PANEL_DOMAIN}"
    fi
    certbot certonly --nginx -d "$PANEL_DOMAIN" --non-interactive --agree-tos -m "$SSL_EMAIL"
}

configure_cloudflare_tunnel() {
    if [ -z "$CF_TUNNEL_TOKEN" ]; then
        if can_prompt; then
            read -r -p "Enter Cloudflare Tunnel token: " CF_TUNNEL_TOKEN </dev/tty || CF_TUNNEL_TOKEN=""
        fi
    fi
    if [ -z "$CF_TUNNEL_TOKEN" ]; then
        echo "CF_TUNNEL_TOKEN is required for Cloudflare tunnel mode." >&2
        exit 1
    fi

    install_cloudflared

    local unit="/etc/systemd/system/cloudflared.service"
    if [ -f "$unit" ] && grep -Fq -- "--token ${CF_TUNNEL_TOKEN}" "$unit" 2>/dev/null; then
        echo "cloudflared service already uses this tunnel token; restarting it."
    else
        if [ -f "$unit" ] || [ -f /etc/systemd/system/cloudflared-update.service ] || [ -f /etc/systemd/system/cloudflared-update.timer ]; then
            echo "Existing cloudflared systemd service detected; replacing it for the new tunnel token..."
            systemctl stop cloudflared cloudflared-update.service cloudflared-update.timer >/dev/null 2>&1 || true
            cloudflared service uninstall >/dev/null 2>&1 || true
            rm -f /etc/systemd/system/cloudflared.service \
                /etc/systemd/system/cloudflared-update.service \
                /etc/systemd/system/cloudflared-update.timer
            rm -rf /etc/systemd/system/cloudflared.service.d
            systemctl daemon-reload >/dev/null 2>&1 || true
        fi
        cloudflared service install "$CF_TUNNEL_TOKEN"
    fi

    systemctl enable cloudflared >/dev/null 2>&1 || true
    systemctl restart cloudflared
    echo ""
    echo "---------------------------------------------------------------------"
    echo " CLOUDFLARE TUNNEL NEXT STEP"
    echo "---------------------------------------------------------------------"
    echo "In Cloudflare Zero Trust, configure a Public Hostname for your panel."
    echo "Recommended service target: http://127.0.0.1:${CF_TUNNEL_LOCAL_PORT}"
    echo "Your DNS record must point to the tunnel hostname (CNAME)."
    echo "---------------------------------------------------------------------"
}

configure_nginx() {
    install_nginx_tools

    if [ -z "$CF_TUNNEL_SETUP" ]; then
        CF_TUNNEL_SETUP="$(prompt_yes_no_default_no "Use Cloudflare Tunnel mode (frontend only via tunnel)? (y/n): ")"
    fi

    if [ "$CF_TUNNEL_SETUP" = "true" ]; then
        write_nginx_config_cloudflare_tunnel
        enable_and_reload_nginx
        configure_cloudflare_tunnel
    else
        prompt_if_empty PANEL_DOMAIN "Enter panel domain (e.g. panel.example.com): "
        if [ -z "$PANEL_DOMAIN" ]; then
            echo "PANEL_DOMAIN cannot be empty." >&2
            exit 1
        fi

        if [ -z "$ENABLE_SSL" ]; then
            if [ "$(prompt_yes_no_default_no "Enable SSL with Let's Encrypt? (y/n): ")" = "true" ]; then
                ENABLE_SSL="y"
            else
                ENABLE_SSL="n"
            fi
        fi

        write_nginx_config_no_ssl
        enable_and_reload_nginx

        if [ "$ENABLE_SSL" = "y" ] || [ "$ENABLE_SSL" = "Y" ] || [ "$ENABLE_SSL" = "yes" ] || [ "$ENABLE_SSL" = "YES" ]; then
            install_ssl_tools
            show_dns_setup_instructions "$PANEL_DOMAIN"
            if can_prompt; then
                read -r -p "Press Enter after DNS records are created and propagated..." _ </dev/tty || true
            fi

            if ! domain_has_dns_record "$PANEL_DOMAIN"; then
                echo "DNS for ${PANEL_DOMAIN} is not resolving yet."
                if ! can_prompt; then
                    echo "Continuing without SSL. Add it later from the installer SSL menu once DNS resolves."
                    return 0
                fi
                if [ "$(prompt_yes_no_default_no "Continue without SSL for now? (y/n): ")" = "true" ]; then
                    echo "Continuing without SSL. You can add SSL later from installer SSL menu."
                    return 0
                fi
                echo "Aborting to allow DNS setup. Re-run install when DNS is ready."
                exit 1
            fi

            if obtain_ssl_certificate; then
                write_nginx_config_ssl
                enable_and_reload_nginx
            else
                echo "Certificate issuance failed."
                if ! can_prompt || [ "$(prompt_yes_no_default_no "Continue without SSL for now? (y/n): ")" = "true" ]; then
                    echo "Continuing without SSL. You can add SSL later from installer SSL menu."
                else
                    exit 1
                fi
            fi
        fi
    fi
}

load_frankenphp_lib() {
    local lib="${PANEL_DIR}/installer/source/lib/frankenphp.bash"
    if [ ! -f "$lib" ]; then
        echo "Missing ${lib}: the checked-out panel version predates the FrankenPHP installer." >&2
        exit 1
    fi
    # shellcheck source=/dev/null
    . "$lib"
}

main() {
    require_root
    banner
    step "Syncing panel repository..."
    sync_repo
    load_frankenphp_lib
    set_runtime_permissions
    step "Checking Node.js toolchain (Node ${NODE_VERSION}, pnpm)..."
    ensure_node_toolchain
    step "Installing backend dependencies..."
    install_backend_deps
    step "Installing frontend dependencies..."
    install_frontend_deps
    step "Configuring database user and schema..."
    resolve_db_password
    configure_database
    step "Configuring Redis password..."
    resolve_redis_password
    configure_redis
    step "Writing application environment configuration..."
    setup_application_database_connection
    set_runtime_permissions
    step "Running database migrations..."
    run_database_migrations
    step "Installing FrankenPHP backend (worker mode, Mercure, OPcache)..."
    fp_setup_backend "$BACKEND_DIR"
    set_runtime_permissions
    fp_start_backend
    step "Building async runner..."
    build_runner_binary
    step "Installing async runner service..."
    setup_runner_service
    step "Configuring Nginx / Cloudflare tunnel integration..."
    configure_nginx
    configure_cron
    step "Building frontend..."
    build_or_watch_frontend
    step "Installing frontend service..."
    setup_next_service
    step "Building MCP server..."
    build_mcp
    set_runtime_permissions
    step "Installing MCP service..."
    setup_mcp_service
    step "Panel source installation completed."
}

main "$@"
