#!/bin/bash
# FeatherPanel/FeatherWings Docker Installation Script
# Docker-only installer/uninstaller for Ubuntu/Debian

if [ "$EUID" -ne 0 ]; then
	echo -e "${RED}This installer must be run as root or with sudo.${NC}"
	echo "Please run: sudo $0"
	exit 1
fi

# Parse command-line arguments before any package manager work so bad/unknown
# flags (and --help) exit immediately without apt upgrade/purge side effects.
SKIP_OS_CHECK=false
FORCE_ARM=false
SKIP_INSTALL_CHECK=false
SKIP_VIRT_CHECK=false
SKIP_SYSTEM_UPDATE=false
CLI_SKIP_OS_CHECK_SET=false
USE_DEV=false
DEV_BRANCH=""
DEV_SHA=""
SHOW_CONFIG_MENU=false
REFRESH_DOCKER_UPDATER_ONLY=false
INSTALL_PANEL_COMMAND_ONLY=false
USE_CLI_INSTALLER=false
SYSTEM_CLEANUP=false
SCRIPT_VERSION="2.1.17-dev"

while [[ $# -gt 0 ]]; do
	case $1 in
	--skip-os-check)
		SKIP_OS_CHECK=true
		CLI_SKIP_OS_CHECK_SET=true
		shift
		;;
	--force-arm)
		FORCE_ARM=true
		shift
		;;
	--skip-install-check)
		SKIP_INSTALL_CHECK=true
		shift
		;;
	--skip-virt-check)
		SKIP_VIRT_CHECK=true
		shift
		;;
	--skip-system-update)
		SKIP_SYSTEM_UPDATE=true
		shift
		;;
	--system-cleanup)
		# Opt-in: apt purge (no packages) + autoremove after essentials.
		# Not run by default - risky on shared/production hosts with orphaned-but-in-use libs.
		SYSTEM_CLEANUP=true
		shift
		;;
	--dev)
		USE_DEV=true
		shift
		;;
	--dev-branch)
		USE_DEV=true
		DEV_BRANCH="$2"
		shift 2
		;;
	--dev-sha)
		USE_DEV=true
		DEV_SHA="$2"
		shift 2
		;;
	--config | -c)
		SHOW_CONFIG_MENU=true
		shift
		;;
	--refresh-docker-updater-only)
		REFRESH_DOCKER_UPDATER_ONLY=true
		shift
		;;
	--install-featherpanel-command-only)
		# Used by `feathercli install` to reuse the wrapper script below.
		INSTALL_PANEL_COMMAND_ONLY=true
		shift
		;;
	--cli-installer)
		# Experimental: install FeatherCLI, then hand over to `feathercli install`.
		USE_CLI_INSTALLER=true
		shift
		;;
	--wings-install-only)
		FP_COMPONENT=wings
		FP_ACTION=install
		FP_WINGS_SKIP_CONFIGURE=true
		shift
		;;
	--quilld-install-only)
		FP_COMPONENT=featherquilld
		FP_ACTION=install
		FP_QUILLD_SKIP_CONFIGURE=true
		shift
		;;
	--feathertail-install-only | --proxmox-install-only)
		FP_COMPONENT=feathertail
		FP_ACTION=install
		shift
		;;
	featherquilld | quilld)
		# Positional shorthand for panel-generated / documented quick install (step 1 only).
		FP_COMPONENT=featherquilld
		FP_ACTION=install
		FP_QUILLD_SKIP_CONFIGURE=true
		shift
		;;
	feathertail | proxmox | tail)
		FP_COMPONENT=feathertail
		FP_ACTION=install
		shift
		;;
	--help | -h)
		echo "FeatherPanel Installer"
		echo ""
		echo "Usage: $0 [OPTIONS] [featherquilld|quilld|feathertail|proxmox]"
		echo ""
		echo "Options:"
		echo "  --skip-os-check        Skip OS version compatibility checks"
		echo "  --force-arm            Skip the QEMU notice on 32-bit ARM (armv7/armv6); ARM64 never needs it"
		echo "  --skip-install-check   Skip check for existing installation"
		echo "  --skip-virt-check      Skip virtualization compatibility checks"
		echo "  --skip-system-update   Skip the optional apt update/upgrade prompt and essentials bootstrap"
		echo "  --system-cleanup       Opt-in apt purge + autoremove after essentials (risky on production hosts)"
		echo "  --refresh-docker-updater-only  Rewrite /etc/featherpanel host updater scripts only (no full install)"
		echo "  --install-featherpanel-command-only  Install the global 'featherpanel' command only"
		echo "  --cli-installer        EXPERIMENTAL: install FeatherCLI and run the new C# installer (feathercli install)"
		echo "                         Same as FEATHERPANEL_EXPERIMENTAL_INSTALLER=true (e.g. curl ... | FEATHERPANEL_EXPERIMENTAL_INSTALLER=true bash)"
		echo "  --wings-install-only   Install FeatherWings only (no setup wizard; for panel quick-setup step 1)"
		echo "  --quilld-install-only  Install FeatherQuilld only (no setup wizard; for panel quick-setup step 1)"
		echo "  --feathertail-install-only  Install FeatherTail only (APT on Proxmox node)"
		echo "  featherquilld|quilld   Same as --quilld-install-only"
		echo "  feathertail|proxmox    Same as --feathertail-install-only"
		echo "  Env for daemons:       FP_WINGS_METHOD = apt|direct  FP_WINGS_CHANNEL = stable|nightly"
		echo "                         FP_QUILLD_CHANNEL = stable|nightly  (FeatherQuilld is APT-only)"
		echo "                         FP_TAIL_CHANNEL = stable|nightly  (FeatherTail is APT-only)"
		echo "                         FP_CLI_METHOD = apt|direct  FP_CLI_CHANNEL = stable|nightly"
		echo "                         FP_SYSTEM_UPGRADE = yes|no  (optional full apt upgrade at start; default: ask / no if non-interactive)"
		echo "                         FP_COMPONENT=featherquilld FP_ACTION=install FP_QUILLD_SKIP_CONFIGURE=true"
		echo "  --dev                  Use latest dev release images"
		echo "  --dev-branch BRANCH    Use dev images for specific branch (e.g., develop, main)"
		echo "  --dev-sha SHA          Use dev images for specific commit SHA (requires --dev-branch)"
		echo "  --config, -c           Open configuration manager"
		echo "  --help, -h             Show this help message"
		echo ""
		echo "Dev Release Examples:"
		echo "  $0 --dev                           # Latest dev release"
		echo "  $0 --dev-branch develop                # Dev images from develop branch"
		echo "  $0 --dev-branch develop --dev-sha abc1234  # Specific commit from develop branch"
		echo ""
		echo "Warning: Using --skip-os-check, --force-arm, --skip-install-check, --skip-virt-check, or --skip-system-update"
		echo "may result in unsupported configurations. Use at your own risk."
		echo ""
		echo "Warning: Dev releases are development builds and may be unstable."
		echo ""
		echo "Support (install failures / tickets):"
		echo "  Failed installs may upload logs automatically - share those URLs in your ticket."
		echo "  Remote shell (sshx) is only for when FeatherPanel devs ask for access in an"
		echo "  active support ticket. See Admin → Settings → Support in the panel, or run"
		echo "  the installer until it fails to see sshx steps in the log output."
		exit 0
		;;
	*)
		echo "Unknown option: $1"
		echo "Use --help for usage information"
		exit 1
		;;
	esac
done

# Experimental C# installer, also switchable from the environment so `curl | bash` needs no flags:
#   curl -sSL https://get.featherpanel.com/installer.sh | FEATHERPANEL_EXPERIMENTAL_INSTALLER=true bash
# (the variable must be on the bash side of the pipe, or exported before).
case "$(printf '%s' "${FEATHERPANEL_EXPERIMENTAL_INSTALLER:-${FP_CLI_INSTALLER:-}}" | tr '[:upper:]' '[:lower:]')" in
1 | true | yes | on) USE_CLI_INSTALLER=true ;;
esac

# Offer the experimental C# installer only when this is an interactive run.
# Keep the supported Bash installer as the default and never block automation.
if [ "$USE_CLI_INSTALLER" = false ] && { [ -t 0 ] || { [ -t 1 ] && { : </dev/tty; } 2>/dev/null; }; }; then
	echo ""
	echo "FeatherPanel has a new experimental C# installer."
	echo "Would you like to try it? It may be less stable than this Bash installer."
	printf "Use the experimental C# installer? (y/N): "
	CLI_INSTALLER_CHOICE=""
	if [ -t 0 ]; then
		read -r CLI_INSTALLER_CHOICE || true
	else
		read -r CLI_INSTALLER_CHOICE </dev/tty || true
	fi
	case "$(printf '%s' "$CLI_INSTALLER_CHOICE" | tr '[:upper:]' '[:lower:]')" in
	y | yes) USE_CLI_INSTALLER=true ;;
	esac
fi

# Flags `feathercli install` understands, collected before load_config can change any of these variables.
CLI_FORWARD_ARGS=()
[ "$CLI_SKIP_OS_CHECK_SET" = true ] && CLI_FORWARD_ARGS+=(--skip-os-check)
[ "$SKIP_INSTALL_CHECK" = true ] && CLI_FORWARD_ARGS+=(--skip-install-check)
[ "$SKIP_VIRT_CHECK" = true ] && CLI_FORWARD_ARGS+=(--skip-virt-check)
[ "$SKIP_SYSTEM_UPDATE" = true ] && CLI_FORWARD_ARGS+=(--skip-system-update)
[ "$SYSTEM_CLEANUP" = true ] && CLI_FORWARD_ARGS+=(--system-cleanup)
if [ -n "$DEV_BRANCH" ]; then
	CLI_FORWARD_ARGS+=(--dev-branch "$DEV_BRANCH")
elif [ "$USE_DEV" = true ]; then
	CLI_FORWARD_ARGS+=(--dev)
fi
[ -n "$DEV_SHA" ] && CLI_FORWARD_ARGS+=(--dev-sha "$DEV_SHA")
CLI_SUBCOMMAND=()
case "${FP_COMPONENT:-}" in
wings) CLI_SUBCOMMAND=(wings --only) ;;
featherquilld) CLI_SUBCOMMAND=(quilld --only) ;;
feathertail) CLI_SUBCOMMAND=(tail) ;;
esac

LOG_DIR=/var/www/featherpanel
LOG_FILE=$LOG_DIR/install.log
BACKUP_DIR="/var/www/featherpanel/backups"
WINGS_BACKUP_DIR="/var/lib/featherpanel/wings_backup"
WINGS_MIGRATION_DIR="/var/lib/featherpanel/wings_migrations"
WINGS_CONFIG_FILE="/etc/featherpanel/config.yml"
WINGS_VOLUMES_DEFAULT="/var/lib/featherpanel/volumes"
WINGS_BACKUPS_DEFAULT="/var/lib/featherpanel/backups"
CONFIG_FILE="/var/www/featherpanel/.featherpanel.conf"
COMPOSE_FILE_PATH="$LOG_DIR/docker-compose.yml"

mkdir -p "$LOG_DIR"
touch "$LOG_FILE" 2>/dev/null || true

# Colors (use real ANSI escapes)
NC=$'\033[0m'
RED=$'\033[0;31m'
GREEN=$'\033[0;32m'
YELLOW=$'\033[0;33m'
BLUE=$'\033[0;34m'
CYAN=$'\033[0;36m'
BOLD=$'\033[1m'

log_init() {
	mkdir -p "$LOG_DIR"
	touch "$LOG_FILE"
	chmod 664 "$LOG_FILE" 2>/dev/null || true
	{
		echo "========================================"
		date '+%Y-%m-%d %H:%M:%S %Z' | sed 's/^/[START] /'
		echo "Script: FeatherPanel Installer"
		echo "========================================"
	} >>"$LOG_FILE" 2>&1
}

log_info() {
	echo -e "${BLUE}[INFO]${NC} $1"
	echo "[INFO] $1" >>"$LOG_FILE"
}
log_success() {
	echo -e "${GREEN}[ OK ]${NC} $1"
	echo "[OK] $1" >>"$LOG_FILE"
}
log_warn() {
	echo -e "${YELLOW}[WARN]${NC} $1"
	echo "[WARN] $1" >>"$LOG_FILE"
}
log_error() {
	echo -e "${RED}[FAIL]${NC} $1"
	echo "[ERROR] $1" >>"$LOG_FILE"
}
log_step() {
	echo -e "${CYAN}${BOLD}==> $1${NC}"
	echo "[STEP] $1" >>"$LOG_FILE"
}

run_with_spinner() {
	local start_message="$1"
	local success_message="$2"
	shift 2
	local show_elapsed="false"
	if [ "${1:-}" = "true" ] || [ "${1:-}" = "false" ]; then
		show_elapsed="$1"
		shift 1
	fi

	log_step "$start_message"

	"$@" >>"$LOG_FILE" 2>&1 &
	local cmd_pid=$!
	local spinner="|/-\\"
	local i=0
	local start_ts
	start_ts=$(date +%s)

	if [ -t 1 ]; then
		printf '  '
	fi

	while kill -0 "$cmd_pid" >/dev/null 2>&1; do
		if [ -t 1 ]; then
			local elapsed_str=""
			if [ "$show_elapsed" = "true" ]; then
				local elapsed=$(($(date +%s) - start_ts))
				if [ $elapsed -ge 60 ]; then
					local mins=$((elapsed / 60))
					local secs=$((elapsed % 60))
					elapsed_str=" (${mins}m ${secs}s)"
				fi
			fi
			printf '\r[%c] %s%s   ' "${spinner:i%${#spinner}:1}" "$start_message" "$elapsed_str"
		fi
		i=$(((i + 1) % ${#spinner}))
		sleep 0.15
	done

	wait "$cmd_pid"
	local exit_code=$?

	if [ -t 1 ]; then
		printf '\r\033[K'
	fi

	if [ $exit_code -eq 0 ]; then
		log_success "$success_message"
		return 0
	fi

	log_error "$start_message failed. Check $LOG_FILE for details."
	return $exit_code
}

support_hint() {
	echo -e "${YELLOW}Need help?${NC} Join Discord: ${BLUE}https://discord.mythical.systems${NC}  Docs: ${BLUE}https://docs.mythical.systems${NC}"
}

# Remote shell via sshx - only for users actively in a FeatherPanel dev support ticket.
show_sshx_support_hint() {
	echo ""
	echo -e "${RED}${BOLD}⚠️  Remote shell (sshx) - ticket-only${NC}"
	echo -e "${YELLOW}Use this ${BOLD}only${NC}${YELLOW} if you are ${BOLD}actively talking with FeatherPanel developers right now${NC}${YELLOW} in a support ticket${NC}"
	echo -e "${YELLOW}and they explicitly asked you to share shell access.${NC}"
	echo -e "${RED}An sshx link gives anyone full SSH access to this server. Do not share it outside that ticket.${NC}"
	echo ""
	echo -e "${BOLD}If a FeatherPanel dev requested remote access in your open ticket:${NC}"
	echo -e "  ${CYAN}1.${NC} Install: ${BOLD}curl -sSf https://sshx.io/get | sh${NC}"
	echo -e "  ${CYAN}2.${NC} Start:   ${BOLD}sshx${NC}"
	echo -e "  ${CYAN}3.${NC} Copy the ${BOLD}Link:${NC} URL from the output and paste it only in that ticket."
	echo -e "  ${CYAN}4.${NC} Press ${BOLD}Ctrl+C${NC} when support is done."
	echo -e "${BLUE}Panel guide:${NC} Admin → Settings → Support → Remote shell (sshx)"
	echo ""
}

ERROR_HANDLER_ACTIVE=0

upload_logs_on_fail() {
	if command -v curl >/dev/null 2>&1; then
		log_info "Uploading logs to MythicalSystems Paste for diagnostics..."
		# Build a bounded excerpt from the *end* of the log file:
		# - Line-based tails (e.g. last 4000 lines) drop the newest output when a few lines are huge
		#   (docker/build spam), so the failure never appears in the upload.
		# - Form-encoded POSTs can be truncated by limits; putting newest lines first (tac) keeps the
		#   actual error at the top of the paste if the body is cut off.
		# Paste API: https://pastes.mythicalsystems.org/log (mclo.gs-compatible; max ~10 MiB / 25k lines)
		TAIL_FILE="${LOG_FILE}.tail.tmp"
		rm -f "$TAIL_FILE" 2>/dev/null || true
		if [ -f "$LOG_FILE" ] && [ -r "$LOG_FILE" ]; then
			{
				echo "===== FeatherPanel installer log excerpt (most recent lines first below header) ====="
				date '+%Y-%m-%d %H:%M:%S %Z' 2>/dev/null || true
				echo "Source: $LOG_FILE"
				echo "====="
				if command -v tail >/dev/null 2>&1; then
					if command -v tac >/dev/null 2>&1; then
						tail -c 409600 "$LOG_FILE" 2>/dev/null | tac
					else
						tail -c 409600 "$LOG_FILE" 2>/dev/null
					fi
				else
					cat "$LOG_FILE" 2>/dev/null
				fi
			} >"$TAIL_FILE" 2>/dev/null || true
		else
			{
				echo "===== FeatherPanel installer log upload ====="
				echo "Log file missing or unreadable: $LOG_FILE"
				date '+%Y-%m-%d %H:%M:%S %Z' 2>/dev/null || true
			} >"$TAIL_FILE" 2>/dev/null || true
		fi
		if [ ! -s "$TAIL_FILE" ]; then
			echo "(empty upload payload)" >"$TAIL_FILE" 2>/dev/null || true
		fi
		RESPONSE=$(curl -s --max-time 60 -X POST \
			--data-urlencode "content@${TAIL_FILE}" \
			--data-urlencode "source=featherpanel-installer" \
			"https://pastes.mythicalsystems.org/log")
		rm -f "$TAIL_FILE" 2>/dev/null || true

		# Parse JSON response
		SUCCESS=$(echo "$RESPONSE" | grep -o '"success":[^,]*' | cut -d':' -f2 | tr -d '"' 2>/dev/null)
		if [ "$SUCCESS" = "true" ]; then
			URL=$(echo "$RESPONSE" | grep -o '"url":"[^"]*"' | cut -d'"' -f4 | sed 's/\\\//\//g' 2>/dev/null)
			RAW=$(echo "$RESPONSE" | grep -o '"raw":"[^"]*"' | cut -d'"' -f4 | sed 's/\\\//\//g' 2>/dev/null)
			log_success "Logs uploaded successfully!"
			echo -e "${GREEN}Logs URL:${NC} $URL"
			echo -e "${GREEN}Raw URL:${NC} $RAW"
		else
			log_warn "Failed to upload logs. Response: $RESPONSE"
		fi
	else
		log_warn "curl not available; cannot upload logs automatically."
	fi
	support_hint
	show_sshx_support_hint
}

handle_unexpected_error() {
	local exit_code=$?
	local line_no="${1:-unknown}"
	local failed_command="${2:-unknown}"

	# Prevent recursive ERR handling if diagnostics upload also fails.
	if [ "$ERROR_HANDLER_ACTIVE" -eq 1 ]; then
		exit "$exit_code"
	fi
	ERROR_HANDLER_ACTIVE=1
	trap - ERR

	log_error "Unexpected failure (exit code: $exit_code, line: $line_no)."
	log_error "Failing command: $failed_command"
	echo "[ERROR_CONTEXT] exit_code=$exit_code line=$line_no command=$failed_command" >>"$LOG_FILE"
	upload_logs_on_fail
	exit "$exit_code"
}

# Initialize logging before any traps or operations use it
log_init

set -o errtrace
trap 'handle_unexpected_error "${LINENO}" "${BASH_COMMAND}"' ERR
set -o pipefail

# ====================================================================
# Configuration Management Functions
# ====================================================================

# Initialize default configuration
init_config() {
	if [ ! -f "$CONFIG_FILE" ]; then
		mkdir -p "$(dirname "$CONFIG_FILE")"
		tee "$CONFIG_FILE" >/dev/null <<'EOF'
# FeatherPanel Configuration
# This file stores your preferences for the installer and panel

# Auto-update settings
AUTO_UPDATE=no
AUTO_UPDATE_SCHEDULE="daily"

# Development branch settings
PREFER_DEV=no
DEV_BRANCH="develop"

# Custom panel port setting (0 = use default 4831)
PANEL_PORT=0

# Installation preferences
SKIP_OS_CHECK=no
FORCE_ARM=no
BACKUP_BEFORE_UPDATE=yes
ENABLE_CLOUDFLARE_TUNNEL=no

# Email/Notification settings
NOTIFY_ON_UPDATE=no
NOTIFY_EMAIL=""

# Advanced settings - Image Registries
# Supported registries: docker (docker.io), ghcr (ghcr.io), quay (quay.io), custom
IMAGE_REGISTRY="ghcr"
# If using custom registry, specify the base URL (e.g., ghcr.io or custom.registry.com)
CUSTOM_REGISTRY_URL=""
CUSTOM_COMPOSE_URL=""
EOF
		chmod 600 "$CONFIG_FILE"
		log_success "Configuration file created at $CONFIG_FILE"
	fi
}

# Load configuration from file
load_config() {
	if [ -f "$CONFIG_FILE" ]; then
		# Source the config, but only load valid bash variable assignments
		set +e
		while IFS='=' read -r key value; do
			# Skip comments and empty lines
			[[ "$key" =~ ^#.*$ ]] && continue
			[[ -z "$key" ]] && continue

			# Only set if it's a valid variable name
			if [[ "$key" =~ ^[a-zA-Z_][a-zA-Z0-9_]*$ ]]; then
				# Remove leading/trailing quotes and spaces from value
				value=$(echo "$value" | sed 's/^[[:space:]]*//;s/[[:space:]]*$//' | sed 's/^"//;s/"$//' | sed "s/^'//;s/'$//")
				export "$key=$value"
			fi
		done <"$CONFIG_FILE"

		# Backward compatibility for older config files.
		if [ -n "${DOCKER_REGISTRY:-}" ] && [ -z "${IMAGE_REGISTRY:-}" ]; then
			case "$DOCKER_REGISTRY" in
			ghcr.io) IMAGE_REGISTRY="ghcr" ;;
			docker.io) IMAGE_REGISTRY="docker" ;;
			quay.io) IMAGE_REGISTRY="quay" ;;
			*)
				IMAGE_REGISTRY="custom"
				CUSTOM_REGISTRY_URL="$DOCKER_REGISTRY"
				;;
			esac
		fi

		# Ensure sensible defaults even if config is partial.
		[ -z "${IMAGE_REGISTRY:-}" ] && IMAGE_REGISTRY="ghcr"
		[ -z "${CUSTOM_REGISTRY_URL:-}" ] && CUSTOM_REGISTRY_URL=""

		# Migrate legacy FRONTEND_PORT to PANEL_PORT.
		if [ -z "${PANEL_PORT:-}" ] && [ -n "${FRONTEND_PORT:-}" ]; then
			PANEL_PORT="$FRONTEND_PORT"
		fi
		[ -z "${PANEL_PORT:-}" ] && PANEL_PORT=0

		set -e
	fi
}

get_panel_port() {
	local configured_port="${PANEL_PORT:-0}"
	if [[ "$configured_port" =~ ^[0-9]+$ ]] && [ "$configured_port" -ge 1 ] && [ "$configured_port" -le 65535 ]; then
		echo "$configured_port"
	else
		echo "4831"
	fi
}

sync_panel_port_env() {
	local panel_port
	panel_port="$(get_panel_port)"
	export FEATHERPANEL_PANEL_PORT="$panel_port"
}

ensure_docker_updater_env() {
	local env_file="/var/www/featherpanel/.env"
	local updater_token=""

	mkdir -p /var/www/featherpanel
	if [ ! -f "$env_file" ]; then
		touch "$env_file"
		chmod 600 "$env_file"
	fi

	if grep -q '^DOCKER_UPDATER_TOKEN=' "$env_file"; then
		updater_token=$(awk -F= '/^DOCKER_UPDATER_TOKEN=/{print $2; exit}' "$env_file" | tr -d '"' | tr -d "'")
	fi

	if [ -z "$updater_token" ]; then
		updater_token=$(head -c 48 /dev/urandom | base64 | tr -d '\n' | tr '/+' '_-' | cut -c1-64)
		if grep -q '^DOCKER_UPDATER_TOKEN=' "$env_file"; then
			sed -i "s|^DOCKER_UPDATER_TOKEN=.*|DOCKER_UPDATER_TOKEN=\"${updater_token}\"|g" "$env_file"
		else
			printf 'DOCKER_UPDATER_TOKEN="%s"\n' "$updater_token" >>"$env_file"
		fi
		log_info "Generated DOCKER_UPDATER_TOKEN in /var/www/featherpanel/.env"
	fi
}

configure_docker_updater_firewall() {
	# Containers reach the host updater on port 9418 through host-local addresses
	# (docker0 gateway or their own bridge gateway). Docker never inserts INPUT-chain
	# rules for container -> host traffic, so an active firewall with a deny policy
	# (e.g. ufw, the Ubuntu default) silently drops it and in-panel updates can never
	# reach the updater. 172.16.0.0/12 covers Docker's default address pool, including
	# compose networks (re)created later with fresh subnets.
	if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
		if ! ufw status 2>/dev/null | grep -qE "9418/tcp"; then
			if ufw allow from 172.16.0.0/12 to any port 9418 proto tcp comment 'FeatherPanel updater (docker networks)' >>"$LOG_FILE" 2>&1; then
				log_info "ufw: allowed Docker networks (172.16.0.0/12) to reach the panel updater on port 9418."
			else
				log_warn "Failed to allow updater port 9418 in ufw; in-panel updates may not reach the host updater."
			fi
		fi
	elif command -v iptables >/dev/null 2>&1; then
		if ! iptables -C INPUT -p tcp -s 172.16.0.0/12 --dport 9418 -j ACCEPT >/dev/null 2>&1; then
			if iptables -I INPUT -p tcp -s 172.16.0.0/12 --dport 9418 -j ACCEPT >>"$LOG_FILE" 2>&1; then
				log_info "iptables: allowed Docker networks (172.16.0.0/12) to reach the panel updater on port 9418."
			else
				log_warn "Failed to allow updater port 9418 in iptables; in-panel updates may not reach the host updater."
			fi
		fi
	fi
}

setup_host_docker_updater() {
	# The firewall rule is updater-implementation agnostic (socat fallback and the
	# FeatherCLI updater both listen on 9418), so configure it before either path.
	configure_docker_updater_firewall

	# FeatherCLI ships a hardened updater (bound to the Docker gateway, panel containers only,
	# async jobs with progress and branch switching). Prefer it when available.
	if command -v feathercli >/dev/null 2>&1 && feathercli install updater setup --help >/dev/null 2>&1; then
		if feathercli install updater setup >>"$LOG_FILE" 2>&1; then
			log_info "Host updater installed via FeatherCLI (panel containers only, port 9418)."
			return 0
		fi
		log_warn "FeatherCLI updater setup failed; falling back to the socat updater."
	fi

	local env_file="/var/www/featherpanel/.env"
	local updater_token=""
	local updater_dir="/etc/featherpanel"
	local runner_script="${updater_dir}/docker-updater-run.sh"
	local handler_script="${updater_dir}/docker-updater-handler.sh"
	local service_file="/etc/systemd/system/featherpanel-docker-updater.service"

	if [ -f "$env_file" ] && grep -q '^DOCKER_UPDATER_TOKEN=' "$env_file"; then
		updater_token=$(awk -F= '/^DOCKER_UPDATER_TOKEN=/{print $2; exit}' "$env_file" | tr -d '"' | tr -d "'")
	fi

	if [ -z "$updater_token" ]; then
		log_warn "DOCKER_UPDATER_TOKEN is missing, skipping host updater setup."
		return 0
	fi

	mkdir -p "$updater_dir"

	cat <<'EOF' >"$runner_script"
#!/bin/bash
# Host-side FeatherPanel stack refresh (invoked by docker-updater-handler over socat).
set -uo pipefail

PANEL_ROOT="/var/www/featherpanel"
COMPOSE_FILE="${PANEL_ROOT}/docker-compose.yml"
LOG_FILE="${PANEL_ROOT}/install.log"

log() {
	printf '%s %s\n' "$(date -u +"%Y-%m-%dT%H:%M:%SZ")" "$*" >>"$LOG_FILE" || true
}

refresh_host_updater_scripts() {
	local log_file="/var/www/featherpanel/install.log"
	local installer="/var/www/featherpanel/installer/install.bash"
	local cache_dir="/var/www/featherpanel/.featherpanel-installer-cache"
	local tmp branch="develop"

	mkdir -p /var/www/featherpanel "$cache_dir" || true
	touch "$log_file" 2>/dev/null || true

	if grep -q 'featherpanel-backend:dev-' /var/www/featherpanel/docker-compose.yml 2>/dev/null; then
		branch=$(grep -m1 'featherpanel-backend:dev-' /var/www/featherpanel/docker-compose.yml | sed -n 's/.*featherpanel-backend:dev-\([^-]*\).*/\1/p' || true)
		[ -z "$branch" ] && branch="develop"
	fi

	tmp="${cache_dir}/install.bash.tmp.$$"
	# Canonical installer is on GitHub; VMs often have no local installer path.
	if curl -fsSL -o "$tmp" "https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/refs/heads/${branch}/installer/install.bash"; then
		bash "$tmp" --refresh-docker-updater-only >>"$log_file" 2>&1 || true
		rm -f "$tmp"
		return 0
	fi
	rm -f "$tmp"

	if [ -f "$installer" ]; then
		bash "$installer" --refresh-docker-updater-only >>"$log_file" 2>&1 || true
	fi
}

refresh_compose_from_upstream() {
	local branch="develop"
	local upstream_name="docker-compose.yml"

	# Match installer get_compose_file_url: dev stacks use docker-compose.v2.dev.yml from GitHub.
	if grep -qE 'featherpanel-backend:dev|featherpanel-frontendv2:dev|featherpanel-async-runner:dev' "$COMPOSE_FILE" 2>/dev/null; then
		upstream_name="docker-compose.v2.dev.yml"
		if grep -q 'featherpanel-backend:dev-' "$COMPOSE_FILE" 2>/dev/null; then
			branch=$(grep -m1 'featherpanel-backend:dev-' "$COMPOSE_FILE" | sed -n 's/.*featherpanel-backend:dev-\([^-]*\).*/\1/p' || true)
			[ -z "$branch" ] && branch="develop"
		fi
	fi

	local url="https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/refs/heads/${branch}/${upstream_name}"
	log "featherpanel-docker-updater: fetching ${url}"
	if curl -fsSL -o "${COMPOSE_FILE}.new" "$url"; then
		mv -f "${COMPOSE_FILE}.new" "$COMPOSE_FILE"
		log "featherpanel-docker-updater: refreshed ${COMPOSE_FILE} from upstream (${upstream_name} @ ${branch})"
	else
		rm -f "${COMPOSE_FILE}.new"
		log "featherpanel-docker-updater: warning: could not download compose; keeping existing ${COMPOSE_FILE}"
	fi
}

log "featherpanel-docker-updater: starting compose cycle"

if ! command -v docker >/dev/null 2>&1; then
	log "featherpanel-docker-updater: ERROR docker not found in PATH"
	exit 1
fi

cd "$PANEL_ROOT" || {
	log "featherpanel-docker-updater: ERROR cannot cd to ${PANEL_ROOT}"
	exit 1
}

if [ ! -f "$COMPOSE_FILE" ]; then
	log "featherpanel-docker-updater: ERROR missing ${COMPOSE_FILE}"
	exit 1
fi

refresh_compose_from_upstream

PMA_BACKUP="${PANEL_ROOT}/.pma-update-backup"
rm -rf "$PMA_BACKUP"
DATA_BACKUP="${PANEL_ROOT}/.storage-data-update-backup"
rm -rf "$DATA_BACKUP"
if docker ps --format '{{.Names}}' 2>/dev/null | grep -qx featherpanel_backend; then
	if docker exec featherpanel_backend test -f /var/www/html/public/pma/index.php 2>/dev/null; then
		log "featherpanel-docker-updater: backing up phpMyAdmin before container recreate"
		mkdir -p "$PMA_BACKUP"
		if docker cp featherpanel_backend:/var/www/html/public/pma/. "$PMA_BACKUP/" >>"$LOG_FILE" 2>&1; then
			docker exec featherpanel_backend sh -c 'mkdir -p /var/www/html/storage/config && printf "%s\n" "preserved" > /var/www/html/storage/config/phpmyadmin.installed' >>"$LOG_FILE" 2>&1 || true
			log "featherpanel-docker-updater: phpMyAdmin backup ready at ${PMA_BACKUP}"
		else
			log "featherpanel-docker-updater: warning: phpMyAdmin backup failed (continuing)"
			rm -rf "$PMA_BACKUP"
		fi
	fi
	if docker exec featherpanel_backend test -d /var/www/html/storage/data 2>/dev/null; then
		log "featherpanel-docker-updater: backing up addon data before container recreate"
		mkdir -p "$DATA_BACKUP"
		if docker cp featherpanel_backend:/var/www/html/storage/data/. "$DATA_BACKUP/" >>"$LOG_FILE" 2>&1; then
			log "featherpanel-docker-updater: addon data backup ready at ${DATA_BACKUP}"
		else
			log "featherpanel-docker-updater: warning: addon data backup failed (continuing)"
			rm -rf "$DATA_BACKUP"
		fi
	fi
fi

{
	log "featherpanel-docker-updater: docker compose down"
	docker compose -f "$COMPOSE_FILE" down
} >>"$LOG_FILE" 2>&1 || log "featherpanel-docker-updater: warning: docker compose down exited non-zero (continuing)"

log "featherpanel-docker-updater: docker compose up (--pull always)"
if ! docker compose -f "$COMPOSE_FILE" up -d --pull always --remove-orphans >>"$LOG_FILE" 2>&1; then
	log "featherpanel-docker-updater: ERROR docker compose up failed (see ${LOG_FILE})"
	rm -rf "$PMA_BACKUP"
	rm -rf "$DATA_BACKUP"
	exit 1
fi

if [ -d "$DATA_BACKUP" ]; then
	log "featherpanel-docker-updater: restoring addon data into persisted volume"
	restored_data=0
	for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15; do
		if docker ps --format '{{.Names}}' 2>/dev/null | grep -qx featherpanel_backend; then
			if docker exec featherpanel_backend mkdir -p /var/www/html/storage/data >>"$LOG_FILE" 2>&1 \
				&& docker cp "$DATA_BACKUP/." featherpanel_backend:/var/www/html/storage/data/ >>"$LOG_FILE" 2>&1; then
				log "featherpanel-docker-updater: addon data restored successfully"
				restored_data=1
				break
			fi
		fi
		sleep 2
	done
	if [ "$restored_data" -ne 1 ]; then
		log "featherpanel-docker-updater: warning: could not restore addon data backup"
	fi
	rm -rf "$DATA_BACKUP"
fi

if [ -d "$PMA_BACKUP" ] && [ -f "$PMA_BACKUP/index.php" ]; then
	log "featherpanel-docker-updater: restoring phpMyAdmin into persisted volume"
	restored=0
	for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15; do
		if docker ps --format '{{.Names}}' 2>/dev/null | grep -qx featherpanel_backend; then
			if docker exec featherpanel_backend test -f /var/www/html/public/pma/index.php 2>/dev/null; then
				log "featherpanel-docker-updater: phpMyAdmin already present after recreate"
				restored=1
				break
			fi
			mkdir -p "$PMA_BACKUP"
			if docker exec featherpanel_backend mkdir -p /var/www/html/public/pma >>"$LOG_FILE" 2>&1 \
				&& docker cp "$PMA_BACKUP/." featherpanel_backend:/var/www/html/public/pma/ >>"$LOG_FILE" 2>&1; then
				docker exec featherpanel_backend sh -c 'mkdir -p /var/www/html/storage/config && printf "%s\n" "preserved" > /var/www/html/storage/config/phpmyadmin.installed' >>"$LOG_FILE" 2>&1 || true
				log "featherpanel-docker-updater: phpMyAdmin restored successfully"
				restored=1
				break
			fi
		fi
		sleep 2
	done
	if [ "$restored" -ne 1 ]; then
		log "featherpanel-docker-updater: warning: could not restore phpMyAdmin backup (marker left for boot ensure)"
	fi
	rm -rf "$PMA_BACKUP"
fi

log "featherpanel-docker-updater: pruning dangling Docker images (safe / not volumes)"
docker image prune -f >>"$LOG_FILE" 2>&1 || true

log "featherpanel-docker-updater: compose cycle finished OK"
refresh_host_updater_scripts
EOF
	chmod 700 "$runner_script"

	cat <<'EOF' >"$handler_script"
#!/bin/bash
set -euo pipefail

TOKEN_FILE="/var/www/featherpanel/.env"
RUNNER_SCRIPT="/etc/featherpanel/docker-updater-run.sh"

token_from_env() {
	if [ ! -f "$TOKEN_FILE" ]; then
		echo ""
		return
	fi
	awk -F= '/^DOCKER_UPDATER_TOKEN=/{print $2; exit}' "$TOKEN_FILE" | tr -d '"' | tr -d "'"
}

json_string_escape() {
	local text="$1"
	if command -v jq >/dev/null 2>&1; then
		printf '%s' "$text" | jq -Rs .
		return
	fi
	if command -v python3 >/dev/null 2>&1; then
		printf '%s' "$text" | python3 -c 'import json,sys; print(json.dumps(sys.stdin.read()))'
		return
	fi
	log_err="featherpanel-docker-updater-handler: install jq or python3 to encode JSON responses"
	logger -t featherpanel-docker-updater "$log_err" 2>/dev/null || printf '%s\n' "$log_err" >&2
	printf '"%s"' "$(printf '%s' "$text" | tr -d '\r\n' | sed 's/\\/\\\\/g;s/"/\\"/g')"
}

send_json_response() {
	local status_code="$1"
	local body="$2"
	printf 'HTTP/1.1 %s\r\n' "$status_code"
	printf 'Content-Type: application/json\r\n'
	printf 'Content-Length: %s\r\n' "${#body}"
	printf 'Connection: close\r\n'
	printf '\r\n'
	printf '%s' "$body"
}

request_line=""
if ! IFS= read -r request_line; then
	body='{"success":false,"message":"Empty request"}'
	send_json_response "400 Bad Request" "$body"
	exit 0
fi
request_line=${request_line%$'\r'}

auth_token=""
while IFS= read -r header_line; do
	header_line=${header_line%$'\r'}
	[ -z "$header_line" ] && break
	case "$header_line" in
	X-Featherpanel-Update-Token:*)
		auth_token=$(printf '%s' "${header_line#X-Featherpanel-Update-Token:}" | sed 's/^[[:space:]]*//')
		;;
	esac
done

expected_token="$(token_from_env)"
if [ -z "$expected_token" ] || [ "$auth_token" != "$expected_token" ]; then
	body='{"success":false,"message":"Invalid updater token"}'
	send_json_response "403 Forbidden" "$body"
	exit 0
fi

if [[ "$request_line" != "POST /update HTTP/"* ]]; then
	body='{"success":false,"message":"Not found"}'
	send_json_response "404 Not Found" "$body"
	exit 0
fi

output="$("$RUNNER_SCRIPT" 2>&1)" || {
	output_json=$(json_string_escape "$output")
	body=$(printf '{"success":false,"message":"Docker update command failed","data":{"output":%s}}' "$output_json")
	send_json_response "500 Internal Server Error" "$body"
	exit 0
}

ts="$(date -u +"%Y-%m-%dT%H:%M:%SZ")"
output_json=$(json_string_escape "$output")
body=$(printf '{"success":true,"message":"Docker update completed successfully","data":{"triggered_at":"%s","output":%s}}' "$ts" "$output_json")
send_json_response "200 OK" "$body"
EOF
	chmod 700 "$handler_script"

	# Listen on Docker's host-gateway address only (what host.docker.internal resolves to in the
	# panel container), not on every interface.
	local listen_opts="TCP-LISTEN:9418,reuseaddr,fork"
	local gateway_ip
	gateway_ip=$(docker network inspect bridge --format '{{range .IPAM.Config}}{{.Gateway}} {{end}}' 2>/dev/null | awk '{print $1}')
	if [[ "$gateway_ip" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
		listen_opts="TCP-LISTEN:9418,bind=${gateway_ip},reuseaddr,fork"
	fi

	cat <<EOF >"$service_file"
[Unit]
Description=FeatherPanel Docker updater host service
After=network.target docker.service
Requires=docker.service

[Service]
Type=simple
ExecStart=/usr/bin/socat ${listen_opts} EXEC:${handler_script}
Restart=always
RestartSec=2

[Install]
WantedBy=multi-user.target
EOF

	systemctl daemon-reload
	systemctl enable --now featherpanel-docker-updater.service >/dev/null 2>&1 || {
		log_warn "Failed to start featherpanel-docker-updater.service. Check: systemctl status featherpanel-docker-updater.service"
		return 0
	}

	log_info "Host Docker updater service is active on ${gateway_ip:-0.0.0.0}:9418."
	log_info "Host updater logs: journalctl -u featherpanel-docker-updater.service -e"
	log_info "Update runner log file: /var/www/featherpanel/install.log"
}

apply_panel_port_to_compose() {
	local compose_file="$1"
	local compose_port_template="\${FEATHERPANEL_PANEL_PORT:-4831}:80"
	local panel_port
	panel_port="$(get_panel_port)"
	sync_panel_port_env

	if [ ! -f "$compose_file" ]; then
		return 0
	fi

	# FeatherPanel only publishes the panel service externally. Keep container port 80 and
	# ensure compose always reads a sanitized, non-random host port value.
	sed -E -i "s#- \"\\$\\{(PANEL_PORT|FEATHERPANEL_PANEL_PORT):-4831\\}:80\"#- \"${compose_port_template}\"#g" "$compose_file"
	sed -E -i "s#- \"[0-9]{1,5}:80\"#- \"${panel_port}:80\"#g" "$compose_file"
	log_info "Applied panel port mapping: ${panel_port}:80 (effective env: FEATHERPANEL_PANEL_PORT=${FEATHERPANEL_PANEL_PORT})"
}

get_compose_file_path() {
	local configured_path="${COMPOSE_FILE_PATH:-/var/www/featherpanel/docker-compose.yml}"

	if [ -f "$configured_path" ]; then
		echo "$configured_path"
		return 0
	fi

	if [ -f "./docker-compose.yml" ]; then
		echo "./docker-compose.yml"
		return 0
	fi

	if [ -f "/var/www/featherpanel/docker-compose.yml" ]; then
		echo "/var/www/featherpanel/docker-compose.yml"
		return 0
	fi

	echo "$configured_path"
}

compose_logs() {
	local lines="${1:-50}"
	local compose_file
	compose_file="$(get_compose_file_path)"

	if docker compose version >/dev/null 2>&1; then
		docker compose -f "$compose_file" logs --tail "$lines"
		return $?
	fi

	if command -v docker-compose >/dev/null 2>&1 && docker-compose version >/dev/null 2>&1; then
		docker-compose -f "$compose_file" logs --tail "$lines"
		return $?
	fi

	echo "Docker Compose is not available. Install docker-compose-plugin (recommended) or docker-compose."
	return 1
}

compose_ps() {
	local compose_file
	compose_file="$(get_compose_file_path)"

	if docker compose version >/dev/null 2>&1; then
		docker compose -f "$compose_file" ps
		return $?
	fi

	if command -v docker-compose >/dev/null 2>&1 && docker-compose version >/dev/null 2>&1; then
		docker-compose -f "$compose_file" ps
		return $?
	fi

	echo "Docker Compose is not available. Install docker-compose-plugin (recommended) or docker-compose."
	return 1
}

# Save configuration to file
save_config() {
	tee "$CONFIG_FILE" >/dev/null <<EOF
# FeatherPanel Configuration
# This file stores your preferences for the installer and panel

# Auto-update settings
AUTO_UPDATE=$AUTO_UPDATE
AUTO_UPDATE_SCHEDULE=$AUTO_UPDATE_SCHEDULE

# Development branch settings
PREFER_DEV=$PREFER_DEV
DEV_BRANCH=$DEV_BRANCH

# Custom panel port setting (0 = use default 4831)
PANEL_PORT=$PANEL_PORT

# Installation preferences
SKIP_OS_CHECK=$SKIP_OS_CHECK
FORCE_ARM=$FORCE_ARM
BACKUP_BEFORE_UPDATE=$BACKUP_BEFORE_UPDATE
ENABLE_CLOUDFLARE_TUNNEL=$ENABLE_CLOUDFLARE_TUNNEL

# Email/Notification settings
NOTIFY_ON_UPDATE=$NOTIFY_ON_UPDATE
NOTIFY_EMAIL=$NOTIFY_EMAIL

# Advanced settings - Image Registries
IMAGE_REGISTRY=$IMAGE_REGISTRY
CUSTOM_REGISTRY_URL=$CUSTOM_REGISTRY_URL
CUSTOM_COMPOSE_URL=$CUSTOM_COMPOSE_URL
EOF
	chmod 600 "$CONFIG_FILE"
	log_success "Configuration saved"
}

# Display current configuration
show_config() {
	echo ""
	draw_hr
	echo -e "${BOLD}${CYAN}Current Configuration${NC}"
	draw_hr
	echo ""
	echo -e "${BOLD}Auto-Update Settings:${NC}"
	echo -e "  ${CYAN}•${NC} Auto Update: ${BLUE}$AUTO_UPDATE${NC} ${YELLOW}(Schedule: $AUTO_UPDATE_SCHEDULE)${NC}"
	echo ""
	echo -e "${BOLD}Development Settings:${NC}"
	echo -e "  ${CYAN}•${NC} Prefer Dev: ${BLUE}$PREFER_DEV${NC} ${YELLOW}(Branch: $DEV_BRANCH)${NC}"
	echo ""
	echo -e "${BOLD}Custom Panel Port:${NC}"
	echo -e "  ${CYAN}•${NC} Panel Port: ${BLUE}$(get_panel_port)${NC} ${YELLOW}(mapping: $(get_panel_port):80)${NC}"
	echo ""
	echo -e "${BOLD}Safety Settings:${NC}"
	echo -e "  ${CYAN}•${NC} Backup Before Update: ${BLUE}$BACKUP_BEFORE_UPDATE${NC}"
	echo -e "  ${CYAN}•${NC} Skip OS Check: ${BLUE}$SKIP_OS_CHECK${NC}"
	echo -e "  ${CYAN}•${NC} Force ARM: ${BLUE}$FORCE_ARM${NC}"
	echo ""
	echo -e "${BOLD}Notifications:${NC}"
	echo -e "  ${CYAN}•${NC} Notify on Update: ${BLUE}$NOTIFY_ON_UPDATE${NC} ${YELLOW}(Email: ${NOTIFY_EMAIL:-not set})${NC}"
	echo ""
	echo -e "${BOLD}Image Registry:${NC}"
	echo -e "  ${CYAN}•${NC} Registry Type: ${BLUE}$IMAGE_REGISTRY${NC}"
	if [ -n "$CUSTOM_REGISTRY_URL" ]; then
		echo -e "  ${CYAN}•${NC} Custom Registry: ${BLUE}$CUSTOM_REGISTRY_URL${NC}"
	fi
	draw_hr
	echo ""
}

# Configuration management menu
show_config_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}${CYAN}Configuration Manager${NC}"
	draw_hr
	echo ""
	echo -e "     ${BLUE}→ Manage your FeatherPanel preferences and settings${NC}"
	echo ""
	echo -e "  ${GREEN}[1]${NC} ${BOLD}View Current Configuration${NC}"
	echo -e "     ${BLUE}→ Show all current settings${NC}"
	echo ""
	echo -e "  ${GREEN}[2]${NC} ${BOLD}Auto-Update Settings${NC}"
	echo -e "     ${BLUE}→ Enable/disable automatic updates${NC}"
	echo ""
	echo -e "  ${GREEN}[3]${NC} ${BOLD}Development Branch Settings${NC}"
	echo -e "     ${BLUE}→ Configure dev build preferences${NC}"
	echo ""
	echo -e "  ${GREEN}[4]${NC} ${BOLD}Custom Panel Port${NC}"
	echo -e "     ${BLUE}→ Set host port for panel mapping (default 4831:80)${NC}"
	echo ""
	echo -e "  ${GREEN}[5]${NC} ${BOLD}Safety Settings${NC}"
	echo -e "     ${BLUE}→ Configure backup and safety options${NC}"
	echo ""
	echo -e "  ${GREEN}[6]${NC} ${BOLD}Notification Settings${NC}"
	echo -e "     ${BLUE}→ Configure update notifications${NC}"
	echo ""
	echo -e "  ${GREEN}[7]${NC} ${BOLD}Image Registry Settings${NC}"
	echo -e "     ${BLUE}→ Configure Docker image registry (ghcr.io, docker.io, etc)${NC}"
	echo ""
	echo -e "  ${YELLOW}[8]${NC} ${BOLD}Reset to Defaults${NC}"
	echo -e "     ${RED}→ Reset all settings to defaults${NC}"
	echo ""
	echo -e "  ${CYAN}[0]${NC} ${BOLD}Back to Main Menu${NC}"
	draw_hr
}

configure_auto_update() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}${CYAN}Auto-Update Configuration${NC}"
	draw_hr
	echo ""
	echo -e "${BLUE}Current Setting: Auto Update = ${BOLD}$AUTO_UPDATE${NC}"
	echo ""
	echo -e "${BOLD}Enable automatic updates?${NC}"
	echo -e "  ${GREEN}[1]${NC} Yes - Check for updates daily"
	echo -e "  ${GREEN}[2]${NC} No - Manual updates only"
	draw_hr

	choice=""
	prompt "${BOLD}Select option${NC} ${BLUE}(1/2)${NC}: " choice

	case $choice in
	1)
		AUTO_UPDATE="yes"
		log_success "Auto-Update enabled (daily)"
		;;
	2)
		AUTO_UPDATE="no"
		log_success "Auto-Update disabled"
		;;
	*)
		log_error "Invalid choice"
		return 1
		;;
	esac

	save_config
	sleep 2
}

configure_dev_branch() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}${CYAN}Development Branch Configuration${NC}"
	draw_hr
	echo ""
	echo -e "${BLUE}Current Setting: Prefer Dev = ${BOLD}$PREFER_DEV${NC}, Branch = ${BOLD}$DEV_BRANCH${NC}"
	echo ""
	echo -e "${BOLD}Configuration Options:${NC}"
	echo -e "  ${GREEN}[1]${NC} Use stable releases (recommended)"
	echo -e "  ${GREEN}[2]${NC} Always use development builds"
	echo -e "  ${GREEN}[3]${NC} Custom branch selection"
	draw_hr

	choice=""
	prompt "${BOLD}Select option${NC} ${BLUE}(1/2/3)${NC}: " choice

	case $choice in
	1)
		PREFER_DEV="no"
		DEV_BRANCH="develop"
		log_success "Set to use stable releases"
		;;
	2)
		PREFER_DEV="yes"
		DEV_BRANCH="develop"
		log_success "Set to always use development builds from develop"
		;;
	3)
		echo ""
		prompt "Enter branch name (develop, main, etc.): " DEV_BRANCH
		if [ -n "$DEV_BRANCH" ]; then
			PREFER_DEV="yes"
			log_success "Set to use branch: $DEV_BRANCH"
		else
			log_error "Branch name cannot be empty"
			return 1
		fi
		;;
	*)
		log_error "Invalid choice"
		return 1
		;;
	esac

	save_config
	sleep 2
}

configure_ports() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}${CYAN}Custom Panel Port Configuration${NC}"
	draw_hr
	echo ""
	echo -e "${BLUE}Current Panel Mapping:${NC}"
	echo -e "  ${BOLD}$(get_panel_port):80${NC}"
	echo ""
	echo -e "${BOLD}Port Configuration:${NC}"
	echo -e "  ${GREEN}[1]${NC} Set Panel Host Port"
	echo -e "  ${GREEN}[2]${NC} Reset to default (${BOLD}4831${NC})"
	draw_hr

	choice=""
	prompt "${BOLD}Select option${NC} ${BLUE}(1/2)${NC}: " choice

	case $choice in
	1)
		echo ""
		prompt "Enter panel host port (or press Enter for default 4831): " port
		if [ -z "$port" ]; then
			PANEL_PORT=0
			log_success "Panel port set to default (4831:80)"
		elif [[ "$port" =~ ^[0-9]+$ ]] && [ "$port" -ge 1 ] && [ "$port" -le 65535 ]; then
			PANEL_PORT=$port
			log_success "Panel port set to ${port}:80"
		else
			log_error "Invalid port number"
			return 1
		fi
		;;
	2)
		PANEL_PORT=0
		log_success "Panel port reset to default (4831:80)"
		;;
	*)
		log_error "Invalid choice"
		return 1
		;;
	esac

	if [ -f /var/www/featherpanel/docker-compose.yml ]; then
		apply_panel_port_to_compose "/var/www/featherpanel/docker-compose.yml"
	fi

	save_config
	sleep 2
}

configure_safety() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}${CYAN}Safety Settings${NC}"
	draw_hr
	echo ""
	echo -e "${BLUE}Current Settings:${NC}"
	echo -e "  Backup Before Update: ${BOLD}$BACKUP_BEFORE_UPDATE${NC}"
	echo -e "  Skip OS Check: ${BOLD}$SKIP_OS_CHECK${NC}"
	echo -e "  Force ARM: ${BOLD}$FORCE_ARM${NC}"
	echo ""
	echo -e "${BOLD}Options:${NC}"
	echo -e "  ${GREEN}[1]${NC} Toggle backup before update (${BACKUP_BEFORE_UPDATE})"
	echo -e "  ${GREEN}[2]${NC} Toggle skip OS check (${SKIP_OS_CHECK})"
	echo -e "  ${GREEN}[3]${NC} Toggle force ARM (${FORCE_ARM})"
	draw_hr

	choice=""
	prompt "${BOLD}Select option${NC} ${BLUE}(1/2/3)${NC}: " choice

	case $choice in
	1)
		[ "$BACKUP_BEFORE_UPDATE" = "yes" ] && BACKUP_BEFORE_UPDATE="no" || BACKUP_BEFORE_UPDATE="yes"
		log_success "Backup before update: $BACKUP_BEFORE_UPDATE"
		;;
	2)
		[ "$SKIP_OS_CHECK" = "yes" ] && SKIP_OS_CHECK="no" || SKIP_OS_CHECK="yes"
		log_success "Skip OS check: $SKIP_OS_CHECK"
		;;
	3)
		[ "$FORCE_ARM" = "yes" ] && FORCE_ARM="no" || FORCE_ARM="yes"
		log_success "Force ARM: $FORCE_ARM"
		;;
	*)
		log_error "Invalid choice"
		return 1
		;;
	esac

	save_config
	sleep 2
}

configure_notifications() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}${CYAN}Notification Settings${NC}"
	draw_hr
	echo ""
	echo -e "${BLUE}Current Settings:${NC}"
	echo -e "  Notify on Update: ${BOLD}$NOTIFY_ON_UPDATE${NC}"
	echo -e "  Email: ${BOLD}${NOTIFY_EMAIL:-not set}${NC}"
	echo ""
	echo -e "${BOLD}Options:${NC}"
	echo -e "  ${GREEN}[1]${NC} Toggle update notifications"
	echo -e "  ${GREEN}[2]${NC} Set notification email"
	draw_hr

	choice=""
	prompt "${BOLD}Select option${NC} ${BLUE}(1/2)${NC}: " choice

	case $choice in
	1)
		[ "$NOTIFY_ON_UPDATE" = "yes" ] && NOTIFY_ON_UPDATE="no" || NOTIFY_ON_UPDATE="yes"
		log_success "Update notifications: $NOTIFY_ON_UPDATE"
		;;
	2)
		echo ""
		prompt "Enter email address (or leave blank to disable): " email
		if [ -n "$email" ]; then
			if [[ "$email" =~ ^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$ ]]; then
				NOTIFY_EMAIL="$email"
				NOTIFY_ON_UPDATE="yes"
				log_success "Notification email set to: $email"
			else
				log_error "Invalid email format"
				return 1
			fi
		else
			NOTIFY_EMAIL=""
			NOTIFY_ON_UPDATE="no"
			log_success "Notifications disabled"
		fi
		;;
	*)
		log_error "Invalid choice"
		return 1
		;;
	esac

	save_config
	sleep 2
}

configure_image_registry() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}${CYAN}Image Registry Configuration${NC}"
	draw_hr
	echo ""
	echo -e "${BLUE}Current Registry: ${BOLD}$IMAGE_REGISTRY${NC}"
	if [ -n "$CUSTOM_REGISTRY_URL" ]; then
		echo -e "${BLUE}Custom URL: ${BOLD}$CUSTOM_REGISTRY_URL${NC}"
	fi
	echo ""
	echo -e "${BOLD}Select image registry:${NC}"
	echo -e "  ${GREEN}[1]${NC} Docker Hub (docker.io) - Official Docker images"
	echo -e "  ${GREEN}[2]${NC} GitHub Container Registry (ghcr.io) - GitHub Packages"
	echo -e "  ${GREEN}[3]${NC} Quay.io (quay.io) - RedHat Quay registry"
	echo -e "  ${GREEN}[4]${NC} Custom Registry URL"
	draw_hr

	choice=""
	prompt "${BOLD}Select option${NC} ${BLUE}(1/2/3/4)${NC}: " choice

	case $choice in
	1)
		IMAGE_REGISTRY="docker"
		CUSTOM_REGISTRY_URL=""
		log_success "Registry set to Docker Hub (docker.io)"
		;;
	2)
		IMAGE_REGISTRY="ghcr"
		CUSTOM_REGISTRY_URL=""
		log_success "Registry set to GitHub Container Registry (ghcr.io)"
		;;
	3)
		IMAGE_REGISTRY="quay"
		CUSTOM_REGISTRY_URL=""
		log_success "Registry set to Quay.io"
		;;
	4)
		echo ""
		prompt "Enter custom registry URL (e.g., registry.example.com): " registry_url
		if [ -n "$registry_url" ]; then
			IMAGE_REGISTRY="custom"
			CUSTOM_REGISTRY_URL="$registry_url"
			log_success "Custom registry set to: $registry_url"
		else
			log_error "Registry URL cannot be empty"
			return 1
		fi
		;;
	*)
		log_error "Invalid choice"
		return 1
		;;
	esac

	save_config
	sleep 2
}

# Main configuration menu handler
manage_configuration() {
	while true; do
		show_config_menu

		config_choice=""
		prompt "${BOLD}${CYAN}Select option${NC} ${BLUE}(0-8)${NC}: " config_choice

		case $config_choice in
		1)
			show_config
			echo ""
			prompt "Press Enter to continue..." __continue
			;;
		2)
			configure_auto_update
			;;
		3)
			configure_dev_branch
			;;
		4)
			configure_ports
			;;
		5)
			configure_safety
			;;
		6)
			configure_notifications
			;;
		7)
			configure_image_registry
			;;
		8)
			confirm=""
			prompt "${BOLD}${YELLOW}Reset ALL settings to defaults?${NC} ${BLUE}(y/n)${NC}: " confirm
			if [[ "$confirm" =~ ^[yY]$ ]]; then
				init_config
				load_config
				sync_panel_port_env
				log_success "Configuration reset to defaults"
				sleep 2
			fi
			;;
		0)
			break
			;;
		*)
			log_error "Invalid option"
			sleep 1
			;;
		esac
	done
}

print_banner() {
	echo -e "${CYAN}${BOLD}FeatherPanel${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⡀⠀⠀⣀⣀⡀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⣠⣤⣶⣿⣽⣶⣾⣿⣿⣿⣿⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⣠⠂⣰⣿⣿⡿⠟⠋⣿⣿⣿⣿⣿⣿⠏⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢠⣶⣿⣣⣾⡿⠛⢉⣤⣶⣿⣿⣿⣿⣿⡿⠃⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⠀⠀⠀⠀⠀⣠⡄⣿⣿⣿⠟⢁⣤⣾⣿⣿⣿⣿⣿⣭⠥⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⠀⠀⠀⣠⣾⣿⣷⡿⠋⣀⣴⣿⣿⣿⣿⣿⣷⠌⠉⠁⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⠀⢀⣼⣿⣿⣿⠟⢀⣼⣿⣿⣿⣿⣿⡿⠋⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⢀⣾⣿⣿⡿⠃⣰⣿⣿⣿⣿⣿⡿⠋⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠰⣄⣾⣿⣿⡿⠁⣼⣿⣿⣿⣿⣿⡟⠁⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⣀⢻⣿⣿⡟⢀⣾⣿⢻⣿⠻⡿⠋⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠙⢿⣿⡿⠀⣾⣿⣿⠈⠟⠃⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠀⣿⠃⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⢰⡏⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⣼⠁⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"
	echo -e "${CYAN}${BOLD}⠀⠀⠀⠉⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀${NC}"

	echo -e "${CYAN}${BOLD}Script Version: ${BLUE}${SCRIPT_VERSION}${NC}"

	echo -e "${CYAN}${BOLD}┌────────────────────────────────────────────────────────────┐${NC}"
	echo -e "${CYAN}${BOLD}${NC}  🌐 Website:  ${BLUE}www.mythical.systems${NC}           ${CYAN}${BOLD}${NC}"
	echo -e "${CYAN}${BOLD}${NC}  💻 Github:   ${BLUE}github.com/mythicalltd/featherpanel${NC}    ${CYAN}${BOLD}${NC}"
	echo -e "${CYAN}${BOLD}${NC}  💬 Discord:  ${BLUE}discord.mythical.systems${NC}                ${CYAN}${BOLD}${NC}"
	echo -e "${CYAN}${BOLD}${NC}  📚 Docs:     ${BLUE}docs.mythical.systems${NC}                   ${CYAN}${BOLD}${NC}"
	echo -e "${CYAN}${BOLD}└────────────────────────────────────────────────────────────┘${NC}"
}

draw_hr() {
	echo -e "${CYAN}────────────────────────────────────────────────────────${NC}"
}

# Helper: detect public IPv4 and IPv6 for DNS setup (forces correct protocol, trims output)
detect_public_ips() {
	PUBLIC_IPV4=$(
		{ curl -4 -s --max-time 10 ifconfig.me 2>/dev/null || curl -4 -s --max-time 10 ipinfo.io/ip 2>/dev/null; } |
			tr -d '[:space:]' || true
	)
	PUBLIC_IPV6=$(
		curl -6 -s --max-time 10 ifconfig.co 2>/dev/null |
			tr -d '[:space:]' || true
	)
	# Validate: A record must be IPv4 (no colons), AAAA must be IPv6 (has colons)
	# Use if-statements to avoid triggering set -e when the condition is false
	if [[ -n "$PUBLIC_IPV4" && "$PUBLIC_IPV4" == *:* ]]; then PUBLIC_IPV4=""; fi
	if [[ -n "$PUBLIC_IPV6" && "$PUBLIC_IPV6" != *:* ]]; then PUBLIC_IPV6=""; fi
}

# Helper: show DNS setup instructions (domain in $1, e.g. $domain or $panel_domain)
show_dns_setup_instructions() {
	local dns_domain="$1"
	echo -e "${BOLD}${YELLOW}DNS Setup Required${NC}"
	draw_hr
	echo -e "${BLUE}Before creating the SSL certificate, you must create DNS records:${NC}"
	echo ""
	if [ -n "$PUBLIC_IPV4" ]; then
		echo -e "${GREEN}Create an A record (IPv4):${NC}"
		echo -e "  ${BOLD}Name:${NC} $dns_domain"
		echo -e "  ${BOLD}Value:${NC} $PUBLIC_IPV4"
		echo -e "  ${BOLD}TTL:${NC} 300 (or Auto)"
		echo ""
	fi
	if [ -n "$PUBLIC_IPV6" ]; then
		echo -e "${GREEN}Create an AAAA record (IPv6):${NC}"
		echo -e "  ${BOLD}Name:${NC} $dns_domain"
		echo -e "  ${BOLD}Value:${NC} $PUBLIC_IPV6"
		echo -e "  ${BOLD}TTL:${NC} 300 (or Auto)"
		echo ""
	fi
	if [ -z "$PUBLIC_IPV4" ] && [ -z "$PUBLIC_IPV6" ]; then
		echo -e "${YELLOW}Could not detect your server's public IP. Create the appropriate DNS record manually.${NC}"
		echo ""
	else
		[ -z "$PUBLIC_IPV4" ] && echo -e "${YELLOW}IPv4 not detected (IPv6-only server). Create an AAAA record.${NC}" && echo ""
		[ -z "$PUBLIC_IPV6" ] && echo -e "${YELLOW}IPv6 not detected. An A record (IPv4) is sufficient.${NC}" && echo ""
	fi
	echo -e "${YELLOW}Please create these DNS records in your domain's DNS management panel.${NC}"
	echo -e "${YELLOW}DNS propagation can take 5-60 minutes depending on your DNS provider.${NC}"
	echo ""
}

# Helper function for centered, pretty messages
print_centered() {
	local text="$1"
	local color="${2:-$CYAN}"
	local width=60
	local padding=$(((width - ${#text}) / 2))
	printf "%*s${color}${BOLD}%s${NC}\n" $padding "" "$text"
}

print_info_box() {
	local title="$1"
	shift
	local messages=("$@")

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "$title" "$YELLOW"
	draw_hr
	echo ""
	for msg in "${messages[@]}"; do
		echo -e "  ${BLUE}${msg}${NC}"
	done
	echo ""
	draw_hr
}

get_panel_install_mode() {
	local mode_file="/var/www/featherpanel/.install_mode"
	local mode=""

	if [ -n "${FP_PANEL_MODE:-}" ]; then
		mode=$(echo "$FP_PANEL_MODE" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')
		if [ "$mode" = "docker" ] || [ "$mode" = "source" ]; then
			echo "$mode"
			return 0
		fi
	fi

	if [ -f "$mode_file" ]; then
		mode=$(tr -d '[:space:]' <"$mode_file" | tr '[:upper:]' '[:lower:]')
		if [ "$mode" = "docker" ] || [ "$mode" = "source" ]; then
			echo "$mode"
			return 0
		fi
	fi

	if [ -f /var/www/featherpanel/docker-compose.yml ]; then
		echo "docker"
		return 0
	fi

	if [ -f /var/www/featherpanel/.installed ] && command -v docker >/dev/null 2>&1; then
		if docker ps -a --format '{{.Names}}' 2>/dev/null | grep -q "^featherpanel_"; then
			echo "docker"
			return 0
		fi
	fi

	echo "unknown"
}

set_panel_install_mode() {
	local mode="$1"
	if [ "$mode" != "docker" ] && [ "$mode" != "source" ]; then
		return 1
	fi
	mkdir -p /var/www/featherpanel
	echo "$mode" >/var/www/featherpanel/.install_mode
}

get_source_scripts_branch() {
	if [ "${USE_DEV:-false}" = "true" ] || [ -n "${FP_DEV:-}" ]; then
		echo "${DEV_BRANCH:-develop}"
	else
		echo "main"
	fi
}

get_latest_panel_release_tag() {
	local latest_tag=""
	latest_tag=$(curl -fsSL "https://api.github.com/repos/MythicalLTD/FeatherPanel/releases/latest" | sed -n 's/.*"tag_name"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' | head -n1 || true)
	echo "$latest_tag"
}

select_source_release_mode() {
	if [ "$USE_DEV" != "true" ] && [ -z "${FP_DEV:-}" ]; then
		RELEASE_TYPE=""
		while [[ ! "$RELEASE_TYPE" =~ ^[1-3]$ ]]; do
			show_release_type_menu
			prompt "${BOLD}Enter release type${NC} ${BLUE}(1/2/3)${NC}: " RELEASE_TYPE
			if [[ ! "$RELEASE_TYPE" =~ ^[1-3]$ ]]; then
				echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC}, ${YELLOW}2${NC}, or ${YELLOW}3${NC}."
				sleep 1
			fi
		done

		case $RELEASE_TYPE in
		1)
			USE_DEV=false
			log_info "Stable release selected"
			;;
		2)
			USE_DEV=true
			DEV_BRANCH="develop"
			log_info "Development build from develop branch selected"
			;;
		3)
			USE_DEV=true
			prompt "${BOLD}Branch name${NC} ${BLUE}(e.g., develop, main)${NC}: " DEV_BRANCH
			if [ -z "$DEV_BRANCH" ]; then
				DEV_BRANCH="develop"
			fi
			log_info "Custom dev branch selected: $DEV_BRANCH"
			;;
		esac
	fi
}

show_source_mode_support_warning() {
	draw_hr
	echo -e "${YELLOW}${BOLD}⚠️  Source Mode Notice${NC}"
	draw_hr
	echo -e "${YELLOW}Support is not guaranteed for source-mode installs.${NC}"
	echo -e "${YELLOW}Because source files can be modified, behavior and features may differ from official support expectations.${NC}"
	echo ""
	echo -e "${RED}${BOLD}NOT SUPPORTED in source mode:${NC}"
	echo -e "  ${RED}•${NC} Panel backups via installer"
	echo -e "  ${RED}•${NC} Panel migration export/import to another VPS"
	echo -e "  ${RED}•${NC} Panel backup restore via installer"
	echo ""
	echo -e "${YELLOW}${BOLD}Proceed with care.${NC}"
	echo -e "${BLUE}Tip:${NC} FeatherCli installs from source natively: ${BOLD}feathercli install${NC} → Panel → Install from source."
	draw_hr
}

set_source_target_ref_env() {
	local latest_tag=""
	if [ "${USE_DEV:-false}" = "true" ]; then
		export PANEL_GIT_REF_TYPE="branch"
		export PANEL_GIT_REF="${DEV_BRANCH:-develop}"
	else
		latest_tag="$(get_latest_panel_release_tag)"
		if [ -z "$latest_tag" ]; then
			log_error "Failed to resolve latest stable release tag from GitHub."
			return 1
		fi
		export PANEL_GIT_REF_TYPE="tag"
		export PANEL_GIT_REF="$latest_tag"
	fi
	return 0
}

run_source_subscript_from_github() {
	local subscript="$1"
	local branch
	local script_url
	local tmp_script

	branch="$(get_source_scripts_branch)"
	script_url="https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/refs/heads/${branch}/installer/source/init/${subscript}.bash"
	tmp_script="/tmp/featherpanel-source-${subscript}.bash"

	log_info "Fetching source ${subscript} script from GitHub (${branch})"
	if ! curl -fsSL "$script_url" -o "$tmp_script"; then
		log_error "Failed to download source script: $script_url"
		return 1
	fi
	chmod +x "$tmp_script"
	if ! set_source_target_ref_env; then
		rm -f "$tmp_script"
		return 1
	fi
	log_info "Running source script: ${subscript}.bash (target: ${PANEL_GIT_REF_TYPE}=${PANEL_GIT_REF})"
	if ! "$tmp_script" 2>&1 | tee -a "$LOG_FILE"; then
		log_error "Source ${subscript} script failed."
		rm -f "$tmp_script"
		return 1
	fi
	rm -f "$tmp_script"
	log_success "Source ${subscript} script completed."
	return 0
}

run_source_prereq_script_from_github() {
	local script_name="$1"
	local branch
	local script_url
	local tmp_script

	branch="$(get_source_scripts_branch)"
	script_url="https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/refs/heads/${branch}/installer/source/${script_name}.bash"
	tmp_script="/tmp/featherpanel-source-${script_name}.bash"

	log_info "Fetching source prereq script from GitHub (${branch}): ${script_name}.bash"
	if ! curl -fsSL "$script_url" -o "$tmp_script"; then
		log_error "Failed to download source prereq script: $script_url"
		return 1
	fi
	chmod +x "$tmp_script"
	log_info "Running source prereq script: ${script_name}.bash"
	if ! "$tmp_script" 2>&1 | tee -a "$LOG_FILE"; then
		log_error "Source prereq script failed: ${script_name}.bash"
		rm -f "$tmp_script"
		return 1
	fi
	rm -f "$tmp_script"
	log_success "Source prereq script completed: ${script_name}.bash"
	return 0
}

run_source_prereqs_from_github() {
	local os_id=""

	if [ -f /etc/os-release ]; then
		# shellcheck source=/dev/null
		. /etc/os-release
		os_id="${ID:-}"
	fi

	case "$os_id" in
	debian)
		if ! run_source_prereq_script_from_github "debian"; then
			return 1
		fi
		;;
	ubuntu | ubuntu-server)
		if ! run_source_prereq_script_from_github "ubuntu"; then
			return 1
		fi
		;;
	*)
		log_error "Unsupported source install OS for prereq scripts: ${os_id:-unknown}"
		return 1
		;;
	esac

	if ! run_source_prereq_script_from_github "universal"; then
		return 1
	fi

	return 0
}

prompt_panel_install_mode() {
	local action_label="$1"
	local default_mode
	default_mode=$(get_panel_install_mode)

	PANEL_INSTALL_MODE="$default_mode"
	if [ -n "${FP_PANEL_MODE:-}" ]; then
		PANEL_INSTALL_MODE=$(echo "$FP_PANEL_MODE" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')
	fi

	if [ "$PANEL_INSTALL_MODE" != "docker" ] && [ "$PANEL_INSTALL_MODE" != "source" ]; then
		PANEL_INSTALL_MODE="unknown"
	fi

	# If mode is detected from disk/env, do not ask again.
	if [ "$PANEL_INSTALL_MODE" = "unknown" ] && [ -z "${FP_PANEL_MODE:-}" ]; then
		local mode_choice=""
		while [[ ! "$mode_choice" =~ ^[12]$ ]]; do
			if [ -t 1 ]; then clear; fi
			print_banner
			draw_hr
			echo -e "${BOLD}${CYAN}Panel ${action_label} Mode${NC}"
			draw_hr
			echo -e "  ${GREEN}[1]${NC} ${BOLD}Docker Mode${NC} ${BLUE}(recommended for ~80% of installs)${NC}"
			echo -e "     ${BLUE}→ Securely isolates FeatherPanel from the host${NC}"
			echo -e "     ${BLUE}→ You receive official updates from the official repo${NC}"
			echo -e "     ${BLUE}→ Better default protection if an exploit happens${NC}"
			echo -e "     ${YELLOW}→ Does not provide full panel source code on disk${NC}"
			echo ""
			echo -e "  ${YELLOW}[2]${NC} ${BOLD}Source Mode${NC}"
			echo -e "     ${BLUE}→ Full native runtime with a complete source code copy${NC}"
			echo -e "     ${BLUE}→ 100% control of panel files and behavior${NC}"
			echo -e "     ${YELLOW}→ More exposed than Docker; not recommended for non-developers${NC}"
			echo -e "     ${YELLOW}→ Consider only if Docker cannot work on your VM (e.g. some LXC/NAT setups)${NC}"
			draw_hr
			prompt "${BOLD}Select mode${NC} ${BLUE}(1/2)${NC}: " mode_choice
			if [[ ! "$mode_choice" =~ ^[12]$ ]]; then
				echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC} or ${YELLOW}2${NC}."
				sleep 1
			fi
		done
		if [ "$mode_choice" = "1" ]; then
			PANEL_INSTALL_MODE="docker"
		else
			PANEL_INSTALL_MODE="source"
		fi
	elif [ "$PANEL_INSTALL_MODE" = "unknown" ]; then
		log_warn "Could not detect panel install mode. Defaulting to docker."
		PANEL_INSTALL_MODE="docker"
	fi
}

require_docker_panel_mode() {
	local mode
	mode=$(get_panel_install_mode)
	if [ "$mode" != "docker" ]; then
		log_error "$1 is available only for Docker installs."
		return 1
	fi
	return 0
}

show_main_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Main Menu" "$YELLOW"
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Panel${NC} ${CYAN}Web Interface${NC}"
	echo -e "  ${BLUE}${BOLD}[2]${NC} ${BOLD}Wings${NC} ${CYAN}Game Server Daemon${NC}"
	echo -e "  ${CYAN}${BOLD}[3]${NC} ${BOLD}CLI${NC} ${CYAN}Migration & Server Management${NC}"
	echo -e "  ${YELLOW}${BOLD}[4]${NC} ${BOLD}SSL Certificates${NC} ${CYAN}Let's Encrypt Tools${NC}"
	echo -e "  ${MAGENTA}${BOLD}[5]${NC} ${BOLD}Databases${NC} ${CYAN}Remote MySQL/MariaDB Hosts${NC}"
	echo -e "  ${RED}${BOLD}[6]${NC} ${BOLD}FeatherTail${NC} ${CYAN}Proxmox Host Agent (APT)${NC}"
	echo -e "  ${MAGENTA}${BOLD}[7]${NC} ${BOLD}FeatherQuilld Daemon${NC} ${CYAN}WebHosting Daemon${NC}"
	echo -e "  ${GREEN}${BOLD}[8]${NC} ${BOLD}Configuration${NC} ${CYAN}Settings & Preferences${NC}"
	echo ""
	echo -e "  ${BLUE}Tip:${NC} ${YELLOW}Choose ${BOLD}8${NC}${YELLOW} to set defaults like panel port and prefer-dev behavior.${NC}"
	draw_hr
}

show_panel_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Panel Operations" "$CYAN"
	draw_hr
	echo ""
	local current_mode="${PANEL_INSTALL_MODE:-$(get_panel_install_mode)}"
	if [ "$current_mode" = "source" ]; then
		echo -e "  ${YELLOW}${BOLD}Current Panel Mode:${NC} ${YELLOW}Source${NC}"
		echo -e "  ${BLUE}Tip:${NC} Source mode uses GitHub-hosted installer sub-scripts."
	else
		echo -e "  ${GREEN}${BOLD}Current Panel Mode:${NC} ${GREEN}Docker${NC} ${BLUE}(recommended for most users)${NC}"
	fi
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Install Panel${NC}"
	if [ "$current_mode" = "source" ]; then
		echo -e "     ${BLUE}→ Install FeatherPanel from source using GitHub scripts${NC}"
	else
		echo -e "     ${BLUE}→ Install FeatherPanel web interface using Docker${NC}"
	fi
	echo -e "     ${BLUE}→ Choose access method (Cloudflare Tunnel, Nginx, Apache, Direct)${NC}"
	echo -e "     ${BLUE}→ Choose release type (Stable Release or Development Build)${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[2]${NC} ${BOLD}Uninstall Panel${NC}"
	if [ "$current_mode" = "source" ]; then
		echo -e "     ${YELLOW}⚠️  WARNING: This removes source services and configuration${NC}"
	else
		echo -e "     ${YELLOW}⚠️  WARNING: This will remove all Panel data and containers${NC}"
		echo -e "     ${BLUE}→ Stops and removes Docker containers${NC}"
		echo -e "     ${BLUE}→ Removes installation files and configuration${NC}"
	fi
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Update Panel${NC}"
	if [ "$current_mode" = "source" ]; then
		echo -e "     ${BLUE}→ Pull latest source and rebuild services${NC}"
	else
		echo -e "     ${BLUE}→ Pull latest Docker images${NC}"
		echo -e "     ${BLUE}→ Restart containers with new version${NC}"
		echo -e "     ${BLUE}→ Switch between release and dev builds${NC}"
	fi
	if [ "$current_mode" = "docker" ]; then
		echo ""
		echo -e "  ${CYAN}${BOLD}[4]${NC} ${BOLD}Backup Manager${NC}"
		echo -e "     ${BLUE}→ Create, list, restore, and manage backups${NC}"
		echo -e "     ${BLUE}→ Backup database, volumes, and configuration${NC}"
		echo -e "     ${BLUE}→ Export/Import for migrating to another server${NC}"
		echo ""
		echo -e "  ${MAGENTA}${BOLD}[5]${NC} ${BOLD}Panel Info${NC}"
		echo -e "     ${BLUE}→ Live CPU, RAM, load, uptime, container health, and storage usage${NC}"
		echo ""
		echo -e "  ${GREEN}${BOLD}[6]${NC} ${BOLD}Firewall Manager${NC}"
		echo -e "     ${BLUE}→ Detect ufw/iptables and allow required Panel ports automatically${NC}"
		echo -e "     ${BLUE}→ Smart port detection based on Panel config and reverse proxy${NC}"
		echo ""
		echo -e "  ${BLUE}${BOLD}[7]${NC} ${BOLD}Web Server${NC}"
		echo -e "     ${BLUE}→ Reapply Nginx/Apache reverse proxy config from latest templates${NC}"
		echo -e "     ${BLUE}→ Useful after Panel updates (e.g. proxy buffer fixes)${NC}"
		echo ""
	fi
	draw_hr
}

show_panel_info() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Panel Runtime Information" "$CYAN"
	draw_hr
	echo ""

	local panel_port
	panel_port=$(get_panel_port)
	local compose_file="/var/www/featherpanel/docker-compose.yml"
	echo -e "${BOLD}${CYAN}FeatherPanel Endpoint:${NC} ${GREEN}${panel_port}:80${NC}"
	echo ""

	if command -v docker >/dev/null 2>&1; then
		if [ ! -f "$compose_file" ]; then
			echo -e "${YELLOW}FeatherPanel compose file not found at ${compose_file}.${NC}"
			echo ""
			draw_hr
			prompt "Press Enter to continue..." __continue
			return 0
		fi

		local container_ids
		container_ids=$(cd /var/www/featherpanel && docker compose ps -q 2>/dev/null | tr '\n' ' ')
		local -a container_name_arr=()
		local cid
		for cid in $container_ids; do
			local cname
			cname=$(docker inspect -f '{{.Name}}' "$cid" 2>/dev/null | sed 's#^/##')
			if [ -n "$cname" ]; then
				container_name_arr+=("$cname")
			fi
		done

		if [ ${#container_name_arr[@]} -eq 0 ]; then
			while IFS= read -r cname; do
				[ -n "$cname" ] && container_name_arr+=("$cname")
			done < <(docker ps -a --format '{{.Names}}' | grep '^featherpanel_' || true)
		fi

		local container_count=0
		local running_count=0
		local healthy_count=0
		local oldest_started_epoch=0
		local now_epoch
		now_epoch=$(date +%s)

		if [ ${#container_name_arr[@]} -gt 0 ]; then
			for container in "${container_name_arr[@]}"; do
				container_count=$((container_count + 1))
				run_state=$(docker inspect -f '{{.State.Status}}' "$container" 2>/dev/null || echo "unknown")
				health_state=$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}n/a{{end}}' "$container" 2>/dev/null || echo "unknown")
				if [ "$run_state" = "running" ]; then
					running_count=$((running_count + 1))
					started_at=$(docker inspect -f '{{.State.StartedAt}}' "$container" 2>/dev/null || true)
					if [ -n "$started_at" ] && [ "$started_at" != "0001-01-01T00:00:00Z" ]; then
						started_epoch=$(date -d "$started_at" +%s 2>/dev/null || echo 0)
						if [ "$oldest_started_epoch" -eq 0 ] || [ "$started_epoch" -lt "$oldest_started_epoch" ]; then
							oldest_started_epoch=$started_epoch
						fi
					fi
				fi
				if [ "$health_state" = "healthy" ]; then
					healthy_count=$((healthy_count + 1))
				fi
			done
		fi

		local stack_uptime="n/a"
		if [ "$oldest_started_epoch" -gt 0 ] && [ "$now_epoch" -ge "$oldest_started_epoch" ]; then
			uptime_seconds=$((now_epoch - oldest_started_epoch))
			days=$((uptime_seconds / 86400))
			hours=$(((uptime_seconds % 86400) / 3600))
			mins=$(((uptime_seconds % 3600) / 60))
			if [ "$days" -gt 0 ]; then
				stack_uptime="${days}d ${hours}h ${mins}m"
			elif [ "$hours" -gt 0 ]; then
				stack_uptime="${hours}h ${mins}m"
			else
				stack_uptime="${mins}m"
			fi
		fi

		local stats_raw=""
		local total_cpu="0"
		local mem_bytes="0"
		local net_bytes="0"
		local block_bytes="0"

		to_bytes() {
			local raw="$1"
			raw=$(echo "$raw" | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')
			if [ -z "$raw" ] || [ "$raw" = "0" ] || [ "$raw" = "0B" ]; then
				echo 0
				return
			fi

			if command -v numfmt >/dev/null 2>&1; then
				converted=$(numfmt --from=auto "$raw" 2>/dev/null || true)
				if [[ "$converted" =~ ^[0-9]+$ ]]; then
					echo "$converted"
					return
				fi
			fi

			local number unit unit_lc mult
			number=$(echo "$raw" | sed -E 's/^([0-9]+(\.[0-9]+)?).*/\1/')
			unit=$(echo "$raw" | sed -E 's/^[0-9]+(\.[0-9]+)?//')
			unit_lc=$(echo "$unit" | tr '[:upper:]' '[:lower:]')
			case "$unit_lc" in
			"" | "b") mult=1 ;;
			"k" | "kb" | "kib") mult=1024 ;;
			"m" | "mb" | "mib") mult=1048576 ;;
			"g" | "gb" | "gib") mult=1073741824 ;;
			"t" | "tb" | "tib") mult=1099511627776 ;;
			*) mult=1 ;;
			esac
			awk -v n="$number" -v m="$mult" 'BEGIN { printf "%.0f", n*m }'
		}

		if [ ${#container_name_arr[@]} -gt 0 ]; then
			stats_raw=$(docker stats --no-stream --format '{{.Name}};{{.CPUPerc}};{{.MemUsage}};{{.NetIO}};{{.BlockIO}}' "${container_name_arr[@]}" 2>/dev/null || true)
			if [ -n "$stats_raw" ]; then
				while IFS=';' read -r _name cpu_pct mem_usage net_io block_io; do
					cpu_val=$(echo "$cpu_pct" | tr -d '%' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')
					if [ -n "$cpu_val" ]; then
						total_cpu=$(awk -v a="$total_cpu" -v b="$cpu_val" 'BEGIN { printf "%.2f", a+b }')
					fi

					mem_left=$(echo "$mem_usage" | awk -F'/' '{print $1}')
					mem_bytes=$((mem_bytes + $(to_bytes "$mem_left")))

					net_rx=$(echo "$net_io" | awk -F'/' '{print $1}')
					net_tx=$(echo "$net_io" | awk -F'/' '{print $2}')
					net_bytes=$((net_bytes + $(to_bytes "$net_rx") + $(to_bytes "$net_tx")))

					blk_r=$(echo "$block_io" | awk -F'/' '{print $1}')
					blk_w=$(echo "$block_io" | awk -F'/' '{print $2}')
					block_bytes=$((block_bytes + $(to_bytes "$blk_r") + $(to_bytes "$blk_w")))
				done <<<"$stats_raw"
			fi
		fi

		echo -e "${MAGENTA}${BOLD}FeatherPanel Total Usage Summary${NC}"
		echo -e "  ${CYAN}•${NC} Containers: ${BLUE}${running_count}/${container_count}${NC} running | ${GREEN}${healthy_count}${NC} healthy"
		echo -e "  ${CYAN}•${NC} Stack Uptime: ${BLUE}${stack_uptime}${NC}"
		echo -e "  ${CYAN}•${NC} CPU Total: ${BLUE}${total_cpu}%${NC}"
		if command -v numfmt >/dev/null 2>&1; then
			mem_human=$(numfmt --to=iec --suffix=B "$mem_bytes" 2>/dev/null || echo "${mem_bytes}B")
			net_human=$(numfmt --to=iec --suffix=B "$net_bytes" 2>/dev/null || echo "${net_bytes}B")
			block_human=$(numfmt --to=iec --suffix=B "$block_bytes" 2>/dev/null || echo "${block_bytes}B")
		else
			mem_human="${mem_bytes}B"
			net_human="${net_bytes}B"
			block_human="${block_bytes}B"
		fi
		echo -e "  ${CYAN}•${NC} RAM In Use: ${BLUE}${mem_human}${NC}"
		echo -e "  ${CYAN}•${NC} Network I/O (total): ${BLUE}${net_human}${NC}"
		echo -e "  ${CYAN}•${NC} Block I/O (total): ${BLUE}${block_human}${NC}"
		echo ""

		echo -e "${BOLD}Container Status:${NC}"
		(cd /var/www/featherpanel && docker compose ps) 2>/dev/null || echo "docker compose status unavailable"
		echo ""

		echo -e "${BOLD}Container Resource Usage:${NC}"
		if [ ${#container_name_arr[@]} -gt 0 ]; then
			docker stats --no-stream --format "table {{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}\t{{.MemPerc}}\t{{.NetIO}}\t{{.BlockIO}}" "${container_name_arr[@]}" 2>/dev/null || echo "docker stats unavailable"
		else
			echo "No FeatherPanel containers found."
		fi
		echo ""

		echo -e "${BOLD}Health Summary:${NC}"
		if [ ${#container_name_arr[@]} -gt 0 ]; then
			for container in "${container_name_arr[@]}"; do
				run_state=$(docker inspect -f '{{.State.Status}}' "$container" 2>/dev/null || echo "unknown")
				health_state=$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}n/a{{end}}' "$container" 2>/dev/null || echo "unknown")
				echo -e "  ${CYAN}•${NC} ${container}: run=${run_state}, health=${health_state}"
			done
		else
			echo -e "  ${YELLOW}•${NC} No FeatherPanel containers found"
		fi
		echo ""

		echo -e "${BOLD}FeatherPanel Storage Usage:${NC}"
		local image_total_bytes=0
		local volume_total_bytes=0
		local image
		for image in $(cd /var/www/featherpanel && docker compose config --images 2>/dev/null | awk '!seen[$0]++'); do
			img_size=$(docker image inspect -f '{{.Size}}' "$image" 2>/dev/null || echo 0)
			if [[ "$img_size" =~ ^[0-9]+$ ]]; then
				image_total_bytes=$((image_total_bytes + img_size))
			fi
		done
		local volume
		for volume in $(docker volume ls --format '{{.Name}}' | grep '^featherpanel_'); do
			mountpoint=$(docker volume inspect -f '{{.Mountpoint}}' "$volume" 2>/dev/null || true)
			if [ -n "$mountpoint" ] && [ -d "$mountpoint" ]; then
				v_size=$(du -sb "$mountpoint" 2>/dev/null | awk '{print $1}')
				if [[ "$v_size" =~ ^[0-9]+$ ]]; then
					volume_total_bytes=$((volume_total_bytes + v_size))
				fi
			fi
		done
		if command -v numfmt >/dev/null 2>&1; then
			image_total_human=$(numfmt --to=iec --suffix=B "$image_total_bytes" 2>/dev/null || echo "${image_total_bytes}B")
			volume_total_human=$(numfmt --to=iec --suffix=B "$volume_total_bytes" 2>/dev/null || echo "${volume_total_bytes}B")
		else
			image_total_human="${image_total_bytes}B"
			volume_total_human="${volume_total_bytes}B"
		fi
		total_disk_bytes=$((image_total_bytes + volume_total_bytes))
		if command -v numfmt >/dev/null 2>&1; then
			total_disk_human=$(numfmt --to=iec --suffix=B "$total_disk_bytes" 2>/dev/null || echo "${total_disk_bytes}B")
		else
			total_disk_human="${total_disk_bytes}B"
		fi
		echo -e "  ${CYAN}•${NC} FeatherPanel images total: ${BLUE}${image_total_human}${NC}"
		echo -e "  ${CYAN}•${NC} FeatherPanel volumes total: ${BLUE}${volume_total_human}${NC}"
		echo -e "  ${CYAN}•${NC} FeatherPanel disk total: ${BLUE}${total_disk_human}${NC}"
	else
		echo -e "${YELLOW}Docker is not available on this system.${NC}"
	fi

	echo ""
	draw_hr
	prompt "Press Enter to continue..." __continue
}

manage_panel_firewall() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Panel Firewall Manager" "$CYAN"
	draw_hr
	echo ""

	local panel_port
	panel_port=$(get_panel_port)
	local reverse_proxy_detected=false
	local reverse_proxy_details="none"

	# Detect actual reverse-proxy forwarding config for FeatherPanel.
	if [ -f /etc/nginx/sites-enabled/featherpanel ] || [ -f /etc/nginx/sites-available/featherpanel ]; then
		reverse_proxy_detected=true
		reverse_proxy_details="nginx"
	fi
	if [ -f /etc/apache2/sites-enabled/featherpanel.conf ] || [ -f /etc/apache2/sites-available/featherpanel.conf ]; then
		reverse_proxy_detected=true
		if [ "$reverse_proxy_details" = "none" ]; then
			reverse_proxy_details="apache2"
		else
			reverse_proxy_details="${reverse_proxy_details}+apache2"
		fi
	fi

	local ports_to_open=""
	if [ "$reverse_proxy_detected" = true ]; then
		ports_to_open="80 443"
	else
		ports_to_open="$panel_port"
	fi

	local unique_ports
	unique_ports=$(echo "$ports_to_open" | tr ' ' '\n' | grep -E '^[0-9]+$' | awk '!seen[$1]++' | tr '\n' ' ')

	local ufw_available=false
	local ufw_active=false
	local iptables_available=false
	if command -v ufw >/dev/null 2>&1; then
		ufw_available=true
		if ufw status 2>/dev/null | grep -q "Status: active"; then
			ufw_active=true
		fi
	fi
	if command -v iptables >/dev/null 2>&1; then
		iptables_available=true
	fi

	echo -e "${BOLD}Detected Firewall Tools:${NC}"
	echo -e "  ${CYAN}•${NC} ufw available: ${BLUE}${ufw_available}${NC}"
	echo -e "  ${CYAN}•${NC} ufw active: ${BLUE}${ufw_active}${NC}"
	echo -e "  ${CYAN}•${NC} iptables available: ${BLUE}${iptables_available}${NC}"
	echo ""
	echo -e "${BOLD}Reverse Proxy Detection:${NC} ${CYAN}${reverse_proxy_detected}${NC} (${reverse_proxy_details})"
	if [ "$reverse_proxy_detected" = true ]; then
		echo -e "${BLUE}Detected reverse proxy config, so this manager will allow only 80/443 and block ${panel_port}/tcp.${NC}"
	else
		echo -e "${BLUE}No reverse proxy config detected, so this manager will allow only ${panel_port}/tcp.${NC}"
	fi
	echo ""
	echo -e "${BOLD}Ports to allow (TCP):${NC} ${CYAN}${unique_ports}${NC}"
	echo -e "${BLUE}Policy:${NC} never enables firewall services; only updates existing ufw/iptables rules"
	echo ""

	if [ "$ufw_available" = false ] && [ "$iptables_available" = false ]; then
		log_error "No supported firewall tool detected (ufw or iptables)."
		return 1
	fi

	apply_fw=""
	prompt "${BOLD}Apply these firewall rules now?${NC} ${BLUE}(y/n)${NC}: " apply_fw
	if [[ ! "$apply_fw" =~ ^[yY]$ ]]; then
		log_info "Firewall changes cancelled."
		return 0
	fi

	for port in $unique_ports; do
		if [ "$ufw_active" = true ]; then
			ufw allow "${port}/tcp" >>"$LOG_FILE" 2>&1 || log_warn "ufw failed to allow ${port}/tcp"
		fi

		if [ "$iptables_available" = true ]; then
			iptables -C INPUT -p tcp --dport "$port" -j ACCEPT >/dev/null 2>&1 ||
				iptables -I INPUT -p tcp --dport "$port" -j ACCEPT >/dev/null 2>&1 ||
				log_warn "iptables failed to allow ${port}/tcp"
		fi
	done

	if [ "$reverse_proxy_detected" = true ]; then
		# Enforce proxy-only access by blocking direct panel port.
		if [ "$ufw_active" = true ]; then
			ufw deny "${panel_port}/tcp" >>"$LOG_FILE" 2>&1 || log_warn "ufw failed to block ${panel_port}/tcp"
		fi

		if [ "$iptables_available" = true ]; then
			# Remove broad ACCEPT rule for panel port if present, then add DROP.
			while iptables -C INPUT -p tcp --dport "$panel_port" -j ACCEPT >/dev/null 2>&1; do
				iptables -D INPUT -p tcp --dport "$panel_port" -j ACCEPT >/dev/null 2>&1 || break
			done
			iptables -C INPUT -p tcp --dport "$panel_port" -j DROP >/dev/null 2>&1 ||
				iptables -I INPUT -p tcp --dport "$panel_port" -j DROP >/dev/null 2>&1 ||
				log_warn "iptables failed to block ${panel_port}/tcp"
		fi
		log_success "Direct panel port ${panel_port}/tcp blocked because reverse proxy forwarding is configured."
	fi

	log_success "Firewall rules applied for TCP ports: ${unique_ports}"
	if [ "$iptables_available" = true ]; then
		log_warn "If your distro does not persist iptables rules automatically, persist them manually (iptables-save)."
	fi

	echo ""
	draw_hr
	prompt "Press Enter to continue..." __continue
}

show_backup_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Backup Manager" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Create Backup${NC}"
	echo -e "     ${BLUE}→ Create a full backup of Panel data and configuration${NC}"
	echo -e "     ${BLUE}→ Includes database, volumes, and config files${NC}"
	echo ""
	echo -e "  ${BLUE}${BOLD}[2]${NC} ${BOLD}List Backups${NC}"
	echo -e "     ${BLUE}→ View all available backups${NC}"
	echo -e "     ${BLUE}→ Shows backup size, date, and details${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Restore Backup${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This will replace current data with backup${NC}"
	echo -e "     ${BLUE}→ Restore Panel from a previous backup${NC}"
	echo -e "     ${BLUE}→ Stops containers, restores data, then restarts${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[4]${NC} ${BOLD}Delete Backup${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This will permanently delete the backup${NC}"
	echo -e "     ${BLUE}→ Remove a backup file from disk${NC}"
	echo ""
	echo -e "  ${CYAN}${BOLD}[5]${NC} ${BOLD}Export for Migration${NC}"
	echo -e "     ${BLUE}→ Create migration package to move Panel to another server${NC}"
	echo -e "     ${BLUE}→ Includes all data, config, and transfer instructions${NC}"
	echo ""
	echo -e "  ${GREEN}${BOLD}[6]${NC} ${BOLD}Import Migration${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This will replace current installation${NC}"
	echo -e "     ${BLUE}→ Import Panel data from another server${NC}"
	echo -e "     ${BLUE}→ Restores complete Panel installation from migration package${NC}"
	echo ""
	draw_hr
}

show_webserver_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Web Server Manager" "$CYAN"
	draw_hr
	echo ""

	local nginx_status="not configured"
	local apache_status="not configured"
	local nginx_site
	nginx_site="$(find_featherpanel_nginx_site || true)"
	if [ -n "$nginx_site" ]; then
		nginx_status="configured (${nginx_site})"
	elif command -v nginx >/dev/null 2>&1; then
		nginx_status="installed (no FeatherPanel site)"
	fi
	if [ -f /etc/apache2/sites-available/featherpanel.conf ] || [ -f /etc/apache2/sites-enabled/featherpanel.conf ]; then
		apache_status="configured"
	elif command -v apache2 >/dev/null 2>&1 || command -v apachectl >/dev/null 2>&1; then
		apache_status="installed (no FeatherPanel site)"
	fi

	echo -e "  ${BOLD}Nginx:${NC}  ${CYAN}${nginx_status}${NC}"
	echo -e "  ${BOLD}Apache:${NC} ${CYAN}${apache_status}${NC}"
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Reapply Nginx Config${NC}"
	echo -e "     ${BLUE}→ Download latest Nginx reverse proxy template and reload${NC}"
	echo -e "     ${BLUE}→ Keeps your domain; uses SSL template if a cert exists${NC}"
	echo -e "     ${YELLOW}→ Overwrites /etc/nginx/sites-available/featherpanel (backup created)${NC}"
	echo ""
	echo -e "  ${BLUE}${BOLD}[2]${NC} ${BOLD}Reapply Apache Config${NC}"
	echo -e "     ${BLUE}→ Download latest Apache reverse proxy template and reload${NC}"
	echo -e "     ${BLUE}→ Keeps your domain; uses SSL template if a cert exists${NC}"
	echo -e "     ${YELLOW}→ Overwrites /etc/apache2/sites-available/featherpanel.conf (backup created)${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Patch Nginx Proxy Buffers Only${NC}"
	echo -e "     ${BLUE}→ Safe fix for large Next.js Link headers (502 / too big header)${NC}"
	echo -e "     ${BLUE}→ Does not replace your full Nginx site config${NC}"
	echo ""
	draw_hr
}

# Detect domain from an existing FeatherPanel reverse-proxy site config.
detect_reverse_proxy_domain() {
	local site_file="$1"
	local domain=""

	if [ -f "$site_file" ]; then
		domain="$(
			grep -E '^\s*server_name\s+' "$site_file" 2>/dev/null |
				awk '{print $2}' |
				sed 's/;$//' |
				grep -E '[^[:space:]]' |
				grep -Ev '^(localhost|_)$' |
				head -n 1 || true
		)"
		# Apache uses ServerName
		if [ -z "$domain" ]; then
			domain="$(
				grep -Ei '^\s*ServerName\s+' "$site_file" 2>/dev/null |
					awk '{print $2}' |
					sed 's/;$//' |
					grep -E '[^[:space:]]' |
					grep -Ev '^(localhost|_)$' |
					head -n 1 || true
			)"
		fi
		# Fall back to Let's Encrypt path in the site file
		if [ -z "$domain" ]; then
			domain="$(
				grep -Eo '/etc/letsencrypt/live/[^/]+/' "$site_file" 2>/dev/null |
					sed -E 's|.*/live/([^/]+)/.*|\1|' |
					grep -E '[^[:space:]]' |
					head -n 1 || true
			)"
		fi
	fi

	# Last resort: single cert under /etc/letsencrypt/live
	if [ -z "$domain" ] && [ -d /etc/letsencrypt/live ]; then
		local cert_dirs
		cert_dirs="$(find /etc/letsencrypt/live -mindepth 1 -maxdepth 1 -type d ! -name 'README' 2>/dev/null | wc -l)"
		if [ "$cert_dirs" = "1" ]; then
			domain="$(basename "$(find /etc/letsencrypt/live -mindepth 1 -maxdepth 1 -type d ! -name 'README' | head -n 1)")"
		fi
	fi

	echo "$domain"
}

detect_reverse_proxy_has_ssl() {
	local domain="$1"
	local site_file="$2"

	if [ -n "$domain" ] && [ -f "/etc/letsencrypt/live/${domain}/fullchain.pem" ]; then
		echo "true"
		return 0
	fi
	if [ -f "$site_file" ] && grep -Eqi 'ssl_certificate|SSLEngine\s+on|listen\s+443' "$site_file" 2>/dev/null; then
		echo "true"
		return 0
	fi
	echo "false"
}

prompt_reverse_proxy_domain() {
	local detected="$1"
	local __varname="$2"
	# IMPORTANT: do not name this local "domain" - printf -v would clobber the wrong scope.
	local entered=""

	if [ -n "$detected" ]; then
		echo -e "${BLUE}Detected domain:${NC} ${BOLD}${detected}${NC}"
		prompt "${BOLD}Domain to use${NC} ${BLUE}(press Enter for ${detected})${NC}: " entered
		if [ -z "$entered" ]; then
			entered="$detected"
		fi
	else
		while [ -z "$entered" ]; do
			prompt "${BOLD}Enter Panel domain name${NC} ${BLUE}(e.g., panel.example.com)${NC}: " entered
			if [ -z "$entered" ]; then
				echo -e "${RED}Domain cannot be empty.${NC}"
			fi
		done
	fi

	# Basic sanity: reject values that would produce empty/broken nginx server_name
	entered="$(printf '%s' "$entered" | tr -d '[:space:]')"
	if [ -z "$entered" ] || [ "$entered" = "your-domain.com" ]; then
		echo -e "${RED}Invalid domain.${NC}" >&2
		return 1
	fi
	printf -v "$__varname" '%s' "$entered"
}

reapply_nginx_reverse_proxy() {
	local site_file=""
	local detected_domain has_ssl domain confirm

	log_step "Reapplying Nginx reverse proxy configuration..."

	site_file="$(find_featherpanel_nginx_site || true)"
	if [ -z "$site_file" ]; then
		site_file="/etc/nginx/sites-available/featherpanel"
	fi

	detected_domain="$(detect_reverse_proxy_domain "$site_file")"
	if [ -z "$detected_domain" ]; then
		detected_domain="$(detect_reverse_proxy_domain /etc/nginx/sites-available/featherpanel)"
	fi
	if [ -z "$detected_domain" ]; then
		detected_domain="$(detect_reverse_proxy_domain /etc/nginx/sites-enabled/featherpanel.conf)"
	fi

	domain=""
	if ! prompt_reverse_proxy_domain "$detected_domain" domain; then
		return 1
	fi
	if [ -z "$domain" ]; then
		log_error "Domain is empty; refusing to write Nginx config."
		return 1
	fi
	has_ssl="$(detect_reverse_proxy_has_ssl "$domain" "$site_file")"

	echo ""
	echo -e "${BOLD}Domain:${NC} ${CYAN}${domain}${NC}"
	echo -e "${BOLD}SSL template:${NC} ${CYAN}${has_ssl}${NC}"
	echo -e "${YELLOW}This will overwrite the FeatherPanel Nginx site and reload Nginx.${NC}"
	confirm=""
	prompt "${BOLD}Continue?${NC} ${BLUE}(y/n)${NC}: " confirm
	if [[ ! "$confirm" =~ ^[yY]$ ]]; then
		echo -e "${GREEN}Cancelled.${NC}"
		return 0
	fi

	if [ -f "$site_file" ]; then
		cp "$site_file" "${site_file}.bak.reapply.$(date +%Y%m%d%H%M%S)"
		log_info "Backed up existing Nginx site to ${site_file}.bak.reapply.*"
	fi

	if setup_nginx_reverse_proxy "$domain" "$has_ssl"; then
		log_success "Nginx reverse proxy config reapplied for ${domain}"
		return 0
	fi
	log_error "Failed to reapply Nginx reverse proxy config"
	return 1
}

reapply_apache_reverse_proxy() {
	local site_file="/etc/apache2/sites-available/featherpanel.conf"
	local detected_domain has_ssl domain confirm

	log_step "Reapplying Apache reverse proxy configuration..."

	detected_domain="$(detect_reverse_proxy_domain "$site_file")"
	if [ -z "$detected_domain" ] && [ -f /etc/apache2/sites-enabled/featherpanel.conf ]; then
		detected_domain="$(detect_reverse_proxy_domain /etc/apache2/sites-enabled/featherpanel.conf)"
	fi

	domain=""
	if ! prompt_reverse_proxy_domain "$detected_domain" domain; then
		return 1
	fi
	if [ -z "$domain" ]; then
		log_error "Domain is empty; refusing to write Apache config."
		return 1
	fi
	has_ssl="$(detect_reverse_proxy_has_ssl "$domain" "$site_file")"

	echo ""
	echo -e "${BOLD}Domain:${NC} ${CYAN}${domain}${NC}"
	echo -e "${BOLD}SSL template:${NC} ${CYAN}${has_ssl}${NC}"
	echo -e "${YELLOW}This will overwrite the FeatherPanel Apache site and reload Apache.${NC}"
	confirm=""
	prompt "${BOLD}Continue?${NC} ${BLUE}(y/n)${NC}: " confirm
	if [[ ! "$confirm" =~ ^[yY]$ ]]; then
		echo -e "${GREEN}Cancelled.${NC}"
		return 0
	fi

	if [ -f "$site_file" ]; then
		cp "$site_file" "${site_file}.bak.reapply.$(date +%Y%m%d%H%M%S)"
		log_info "Backed up existing Apache site to ${site_file}.bak.reapply.*"
	fi

	if setup_apache_reverse_proxy "$domain" "$has_ssl"; then
		log_success "Apache reverse proxy config reapplied for ${domain}"
		return 0
	fi
	log_error "Failed to reapply Apache reverse proxy config"
	return 1
}

manage_panel_webserver() {
	local action=""
	while [[ ! "$action" =~ ^[1-3]$ ]]; do
		show_webserver_menu
		echo ""
		prompt "${BOLD}${CYAN}Select web server operation${NC} ${BLUE}(1/2/3)${NC}: " action
		if [[ ! "$action" =~ ^[1-3]$ ]]; then
			echo ""
			echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
			echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Nginx), ${BOLD}2${NC} (Apache), or ${BOLD}3${NC} (Proxy buffers)${NC}"
			echo ""
			sleep 2
		fi
	done

	case "$action" in
	1)
		reapply_nginx_reverse_proxy
		;;
	2)
		reapply_apache_reverse_proxy
		;;
	3)
		log_step "Patching Nginx proxy buffers..."
		local site_file
		site_file="$(find_featherpanel_nginx_site || true)"
		if [ -z "$site_file" ]; then
			log_error "No FeatherPanel Nginx site found to patch."
			return 1
		fi
		if ! ensure_nginx_proxy_buffers; then
			return 1
		fi
		if [ -f "$site_file" ] && grep -Eq '[[:space:]]proxy_buffer_size[[:space:]]+' "$site_file"; then
			log_success "Nginx proxy buffer settings are present in ${site_file}"
			return 0
		fi
		log_warn "Proxy buffers were not applied. Use option 1 to reapply the full Nginx config."
		return 1
		;;
	esac
}

show_release_type_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}Choose release type:${NC}"
	echo -e "  ${GREEN}[1]${NC} ${BOLD}Stable Release${NC} ${BLUE}(Recommended for production)${NC}"
	echo -e "     ${BLUE}→ Latest stable, tested release${NC}"
	echo -e "     ${BLUE}→ Best for production environments${NC}"
	echo ""
	echo -e "  ${YELLOW}[2]${NC} ${BOLD}Development Build${NC} ${BLUE}(Latest from develop branch)${NC}"
	echo -e "     ${YELLOW}⚠️  May be unstable - for testing only${NC}"
	echo -e "     ${BLUE}→ Latest development build from develop branch${NC}"
	echo -e "     ${BLUE}→ Includes newest features and fixes${NC}"
	echo ""
	echo -e "  ${CYAN}[3]${NC} ${BOLD}Development Build (Custom)${NC} ${BLUE}(Specific branch/commit)${NC}"
	echo -e "     ${YELLOW}⚠️  May be unstable - for testing only${NC}"
	echo -e "     ${BLUE}→ Choose specific branch and optional commit${NC}"
	echo -e "     ${BLUE}→ For advanced users and testing${NC}"
	echo ""
	draw_hr
}

show_wings_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Wings Operations" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Install Wings${NC}"
	echo -e "     ${GREEN}→ Recommended: MythicalSystems ${BOLD}APT repo${NC}${GREEN} (cleaner upgrades & easy migration)${NC}"
	echo -e "     ${BLUE}→ Direct GitHub binary still available if you prefer${NC}"
	echo -e "     ${BLUE}→ Installs Docker and required directories${NC}"
	echo -e "     ${BLUE}→ Launches ${BOLD}featherwings configure${NC} to finish setup (node, SSL, service)${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[2]${NC} ${BOLD}Uninstall Wings${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This will remove Wings and its configuration${NC}"
	echo -e "     ${BLUE}→ Stops and removes systemd service / APT package${NC}"
	echo -e "     ${BLUE}→ Removes Wings binary and data (optional)${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Update Wings${NC}"
	echo -e "     ${GREEN}→ APT (recommended): ${BOLD}apt upgrade${NC}${GREEN} - clean, supports stable ↔ nightly switches${NC}"
	echo -e "     ${BLUE}→ Direct installs: download latest binary and restart${NC}"
	echo ""
	echo -e "  ${CYAN}${BOLD}[4]${NC} ${BOLD}Backup Manager${NC}"
	echo -e "     ${BLUE}→ Create, list, restore, and manage Wings backups${NC}"
	echo -e "     ${BLUE}→ Archive volumes under /var/lib/featherpanel/wings_backup${NC}"
	echo -e "     ${BLUE}→ Export/Import for migrating Wings to another server${NC}"
	echo ""
	draw_hr
}

show_wings_backup_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Wings Backup Manager" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Create Backup${NC}"
	echo -e "     ${BLUE}→ Zip server volumes into ${BOLD}$WINGS_BACKUP_DIR${NC}"
	echo -e "     ${BLUE}→ Optional full mode also includes backups + config.yml${NC}"
	echo ""
	echo -e "  ${BLUE}${BOLD}[2]${NC} ${BOLD}List Backups${NC}"
	echo -e "     ${BLUE}→ View local Wings backup archives${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Restore Backup${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This replaces volumes (and optionally config)${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[4]${NC} ${BOLD}Delete Backup${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: Permanently deletes a backup file${NC}"
	echo ""
	echo -e "  ${CYAN}${BOLD}[5]${NC} ${BOLD}Export for Migration${NC}"
	echo -e "     ${BLUE}→ Full package to move Wings from VM A to VM B${NC}"
	echo ""
	echo -e "  ${GREEN}${BOLD}[6]${NC} ${BOLD}Import Migration${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: Replaces current Wings data${NC}"
	echo ""
	draw_hr
}

show_databases_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Database Operations" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Remote Databases Setup${NC}"
	echo -e "     ${BLUE}→ Configure MySQL/MariaDB to accept remote connections${NC}"
	echo -e "     ${BLUE}→ Optionally open firewall port 3306 for external access${NC}"
	echo -e "     ${BLUE}→ Create '${BOLD}featherworker${NC}' superuser for FeatherPanel database hosts${NC}"
	echo ""
	draw_hr
}

show_cli_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "CLI Operations" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Install CLI${NC}"
	echo -e "     ${BLUE}→ Install FeatherPanel CLI tool${NC}"
	echo -e "     ${BLUE}→ Downloads latest release from GitHub${NC}"
	echo -e "     ${BLUE}→ Makes 'feathercli' command available system-wide${NC}"
	echo -e "     ${CYAN}→ Used for Pterodactyl to FeatherPanel migration${NC}"
	echo -e "     ${CYAN}→ Server management interface via CLI using FeatherPanel API${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[2]${NC} ${BOLD}Uninstall CLI${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This will remove the CLI binary${NC}"
	echo -e "     ${BLUE}→ Removes feathercli command${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Update CLI${NC}"
	echo -e "     ${BLUE}→ Download latest CLI binary${NC}"
	echo -e "     ${BLUE}→ Updates to newest version${NC}"
	echo ""
	draw_hr
}

show_ssl_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "SSL Certificate Operations" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Install Certbot${NC}"
	echo -e "     ${BLUE}→ Install Let's Encrypt client (Certbot)${NC}"
	echo -e "     ${BLUE}→ Auto-detects and installs web server plugins${NC}"
	echo ""
	echo -e "  ${BLUE}${BOLD}[2]${NC} ${BOLD}Create Certificate (HTTP)${NC}"
	echo -e "     ${BLUE}→ Uses HTTP challenge method${NC}"
	echo -e "     ${BLUE}→ Requires port 80 to be available${NC}"
	echo -e "     ${BLUE}→ Works with Nginx, Apache, or standalone mode${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Create Certificate (DNS)${NC}"
	echo -e "     ${BLUE}→ Uses DNS challenge method${NC}"
	echo -e "     ${BLUE}→ Requires manual TXT record creation${NC}"
	echo -e "     ${BLUE}→ Works when port 80 is not available${NC}"
	echo ""
	echo -e "  ${CYAN}${BOLD}[4]${NC} ${BOLD}Setup Auto-Renewal${NC}"
	echo -e "     ${BLUE}→ Configures automatic certificate renewal${NC}"
	echo -e "     ${BLUE}→ Creates cron job for daily renewal checks${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[5]${NC} ${BOLD}Install acme.sh${NC}"
	echo -e "     ${YELLOW}⚠️  Advanced tool for power users${NC}"
	echo -e "     ${BLUE}→ Alternative SSL certificate management tool${NC}"
	echo ""
	draw_hr
}

show_cf_mode_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	echo -e "${BOLD}Cloudflare Tunnel mode:${NC}"
	echo -e "  ${GREEN}[1]${NC} ${BOLD}Full Automatic${NC} ${BLUE}(API Key; creates tunnel + DNS)${NC}"
	echo -e "  ${YELLOW}[2]${NC} ${BOLD}Semi-Automatic${NC} ${BLUE}(provide Tunnel Token)${NC}"
	draw_hr
}

show_access_method_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	local panel_port
	panel_port=$(get_panel_port)
	echo -e "${BOLD}Choose access method:${NC}"
	echo -e "  ${GREEN}[1]${NC} ${BOLD}Cloudflare Tunnel${NC} ${BLUE}(HTTPS via Cloudflare, no port forwarding)${NC}"
	echo -e "  ${BLUE}[2]${NC} ${BOLD}Nginx Reverse Proxy${NC} ${BLUE}(Traditional reverse proxy)${NC}"
	echo -e "  ${YELLOW}[3]${NC} ${BOLD}Apache2 Reverse Proxy${NC} ${BLUE}(Traditional reverse proxy)${NC}"
	echo -e "  ${CYAN}[4]${NC} ${BOLD}Direct Access${NC} ${BLUE}(Home hosting / no domain - use http://YOUR_IP:${panel_port})${NC}"
	echo -e "     ${BLUE}→ No domain or SSL needed; ideal for local network or testing${NC}"
	draw_hr
}

# Ensure system is ready: optional full apt upgrade (prompted), then essentials.
# Uses apt-get directly (we run as root); run early after OS check passes.
# Never force a full upgrade - ask first (Docker package updates can restart services / drop the host briefly).
ensure_system_ready() {
	if [ "$SKIP_SYSTEM_UPDATE" = true ]; then
		log_warn "System update skipped via --skip-system-update flag"
		log_warn "Please keep this host patched yourself ('apt update && apt upgrade -y') - new CVEs land every week."
		return 0
	fi

	# Avoid interactive apt prompts during install/upgrade (can hang when piped or in CI)
	export DEBIAN_FRONTEND=noninteractive
	export APT_LISTCHANGES_FRONTEND=none

	local run_full_upgrade="no"
	local env_upgrade
	env_upgrade="$(printf '%s' "${FP_SYSTEM_UPGRADE:-}" | tr '[:upper:]' '[:lower:]')"

	case "$env_upgrade" in
	yes | y | true | 1) run_full_upgrade="yes" ;;
	no | n | false | 0) run_full_upgrade="no" ;;
	*)
		# curl | bash leaves stdin on the pipe; prompt() reads from /dev/tty in that case.
		if [ -t 0 ] || { [ -t 1 ] && [ -r /dev/tty ]; }; then
			echo ""
			draw_hr
			echo -e "${BOLD}${RED}PLEASE UPDATE YOUR SYSTEM PACKAGES${NC}"
			draw_hr
			echo -e "${BOLD}New CVEs are being published for Linux, OpenSSL, glibc, sudo, Docker and friends almost every week.${NC}"
			echo -e "An outdated host is the easiest way in for an attacker, no matter how secure FeatherPanel itself is."
			echo -e "${GREEN}${BOLD}We strongly recommend updating now, before installing or updating anything.${NC}"
			echo ""
			echo -e "${YELLOW}Heads-up:${NC} if a Docker, kernel or systemd update is pending, the upgrade may restart"
			echo -e "Docker/containers or briefly interrupt the server. A reboot may be needed for kernel fixes."
			echo ""
			echo -e "${CYAN}Command that will run:${NC} ${BOLD}apt update && apt upgrade -y${NC}"
			echo ""
			upgrade_choice=""
			prompt "${BOLD}Update system packages now? (strongly recommended)${NC} ${BLUE}(Y/n)${NC}: " upgrade_choice
			if [[ "$upgrade_choice" =~ ^[nN] ]]; then
				echo ""
				echo -e "${RED}${BOLD}Are you sure?${NC} ${RED}Skipping updates leaves known, public vulnerabilities on this server.${NC}"
				upgrade_choice=""
				prompt "${BOLD}Pretty please - update now?${NC} ${BLUE}(Y/n)${NC}: " upgrade_choice
			fi
			if [[ "$upgrade_choice" =~ ^[nN] ]]; then
				run_full_upgrade="no"
			else
				run_full_upgrade="yes"
			fi
		else
			# No terminal at all (CI / automation): never force a full upgrade without consent.
			log_info "Non-interactive session - skipping full apt upgrade (set FP_SYSTEM_UPGRADE=yes to enable)."
			run_full_upgrade="no"
		fi
		;;
	esac

	if [ "$run_full_upgrade" = "yes" ]; then
		log_step "Running apt update && apt upgrade -y (optional system update)..."
		if ! apt-get update >>"$LOG_FILE" 2>&1; then
			log_error "Failed to update package lists. Check $LOG_FILE for details."
			return 1
		fi
		if ! apt-get upgrade -y -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" >>"$LOG_FILE" 2>&1; then
			log_warn "Full apt upgrade reported issues - check $LOG_FILE. Continuing with essentials..."
		else
			log_success "System packages updated (apt upgrade)."
		fi
	else
		log_warn "System packages were NOT upgraded. Please run 'apt update && apt upgrade -y' as soon as you can - new CVEs land every week."
		log_info "Refreshing package lists only..."
		if ! apt-get update -qq >>"$LOG_FILE" 2>&1; then
			log_error "Failed to update package lists. Check $LOG_FILE for details."
			return 1
		fi
	fi

	log_info "Ensuring essential packages (curl, ca-certificates, gnupg) are installed..."
	ESSENTIAL_PACKAGES="curl ca-certificates apt-transport-https gnupg"
	for pkg in $ESSENTIAL_PACKAGES; do
		if ! dpkg -s "$pkg" >/dev/null 2>&1; then
			if ! run_with_spinner "Installing $pkg..." "$pkg installed." apt-get install -y -qq -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" "$pkg"; then
				log_warn "Failed to install $pkg - continuing anyway"
			fi
		fi
	done

	log_success "Package lists ready and essential packages installed."

	if [ "$SYSTEM_CLEANUP" = true ]; then
		log_warn "Running opt-in system cleanup (apt purge + autoremove)..."
		apt-get purge -y >>"$LOG_FILE" 2>&1 || true
		apt-get autoremove -y >>"$LOG_FILE" 2>&1 || true
		log_info "System cleanup finished."
	fi
}

# Function to check if a package is installed and install it if not
install_packages() {
	packages_to_install=()
	for pkg in "$@"; do
		if dpkg -s "$pkg" >/dev/null 2>&1; then
			log_info "$pkg is already installed. Skipping..."
		else
			packages_to_install+=("$pkg")
		fi
	done

	if [ ${#packages_to_install[@]} -gt 0 ]; then
		printf 'Installing packages: %s\n' "${packages_to_install[*]}" | sed 's/^/ /'
		log_step "Installing dependencies: ${packages_to_install[*]}"
		apt-get -qq install -y "${packages_to_install[@]}" 2>&1 | tee -a "$LOG_FILE" >/dev/null || {
			log_error "Failed to install packages: ${packages_to_install[*]}"
			exit 1
		}
		log_success "Dependencies installed."
	fi
}


# Function to setup QEMU emulation for running amd64 containers on unsupported ARM systems
# Note: ARM64 (aarch64) is now natively supported, so QEMU is only needed for older ARM architectures
setup_qemu_emulation() {
	local arch
	arch=$(uname -m)

	# ARM64 is natively supported - no QEMU needed
	if [[ "$arch" == "aarch64" ]] || [[ "$arch" == "arm64" ]]; then
		log_info "ARM64 architecture detected: $arch"
		log_info "Native ARM64 Docker images are available - no emulation needed."
		return 0
	fi

	# Only setup QEMU for older unsupported ARM architectures (armv7, armv6)
	if [[ "$arch" != "armv7l" ]] && [[ "$arch" != "armv6l" ]]; then
		return 0
	fi

	log_warn "Unsupported ARM architecture detected: $arch"
	log_warn "FeatherPanel only provides native images for amd64 and arm64 (aarch64)."
	log_warn "QEMU emulation will be used, which may result in reduced performance."

	# Ensure Docker is installed before setting up QEMU
	if ! command -v docker >/dev/null 2>&1; then
		log_warn "Docker is not installed yet. QEMU setup will be skipped for now."
		log_warn "QEMU will be set up after Docker installation."
		return 0
	fi

	# Wait for Docker daemon to be ready (in case it was just installed)
	log_info "Waiting for Docker daemon to be ready..."
	local max_attempts=10
	local attempt=0
	while [ $attempt -lt $max_attempts ]; do
		if docker info >/dev/null 2>&1; then
			break
		fi
		attempt=$((attempt + 1))
		sleep 1
	done

	if ! docker info >/dev/null 2>&1; then
		log_warn "Docker daemon is not ready. QEMU setup will be skipped."
		log_warn "You may need to manually run: docker run --rm --privileged tonistiigi/binfmt --install all"
		return 1
	fi

	log_info "Setting up QEMU emulation for running amd64 containers on $arch..."

	# Check if QEMU interpreters are already registered
	if [ -f /proc/sys/fs/binfmt_misc/qemu-x86_64 ] && [ -f /proc/sys/fs/binfmt_misc/qemu-i386 ]; then
		log_info "QEMU binfmt interpreters are already registered"
		return 0
	fi

	# Use Docker's binfmt tool to properly set up QEMU emulation
	# This is the recommended method for Docker containers
	log_info "Installing QEMU binfmt interpreters using Docker's binfmt tool..."
	if docker run --rm --privileged tonistiigi/binfmt --install all 2>&1 | tee -a "$LOG_FILE" >/dev/null; then
		log_success "QEMU binfmt interpreters installed successfully"

		# Verify installation
		sleep 1
		if [ -f /proc/sys/fs/binfmt_misc/qemu-x86_64 ]; then
			log_info "Verified: QEMU x86_64 interpreter is registered"
		fi
		if [ -f /proc/sys/fs/binfmt_misc/qemu-i386 ]; then
			log_info "Verified: QEMU i386 interpreter is registered"
		fi
	else
		log_error "Failed to install QEMU binfmt interpreters"
		log_warn "You may need to manually run: docker run --rm --privileged tonistiigi/binfmt --install all"
		return 1
	fi

	log_success "QEMU emulation setup complete. Docker will use emulation to run amd64 containers on $arch."
	log_info "Note: Container startup may be slower due to emulation overhead."
}

# Function to stop all FeatherPanel containers (including old v1 containers that might not be in docker-compose.yml)
stop_all_featherpanel_containers() {
	# First, try docker compose down if docker-compose.yml exists (stops containers defined in compose file)
	if [ -f /var/www/featherpanel/docker-compose.yml ]; then
		cd /var/www/featherpanel || true
		docker compose down 2>&1 | tee -a "$LOG_FILE" >/dev/null || true
	fi

	# Then stop any remaining FeatherPanel containers by name (catches old v1 containers not in compose file)
	RUNNING_CONTAINERS=$(docker ps --format '{{.Names}}' 2>/dev/null | grep '^featherpanel_' || true)

	if [ -n "$RUNNING_CONTAINERS" ]; then
		while IFS= read -r container; do
			if [ -n "$container" ]; then
				log_info "Stopping container: $container"
				docker stop "$container" 2>&1 | tee -a "$LOG_FILE" >/dev/null || true
			fi
		done <<<"$RUNNING_CONTAINERS"
	fi
}

# Prompt helpers that work even when the script is piped (stdin not a TTY)
prompt() {
	local message="$1"
	local __varname="$2"
	local __input=""
	if [ -t 0 ]; then
		read -r -p "$message" __input || true
	elif [ -r /dev/tty ]; then
		# Read from the real terminal
		read -r -p "$message" __input </dev/tty || true
	fi
	printf -v "$__varname" '%s' "$__input"
}

prompt_secret() {
	local message="$1"
	local __varname="$2"
	local __input=""
	if [ -t 0 ]; then
		read -r -s -p "$message" __input || true
		echo
	elif [ -r /dev/tty ]; then
		# Read from the real terminal
		read -r -s -p "$message" __input </dev/tty || true
		echo
	fi
	printf -v "$__varname" '%s' "$__input"
}

remove_cloudflared_docker_container_if_present() {
	if ! command -v docker >/dev/null 2>&1; then
		return 0
	fi
	log_info "Removing legacy Cloudflare Tunnel Docker container(s) if present..."
	docker rm -f cloudflared >>"$LOG_FILE" 2>&1 || true
	CF_IDS=$(docker ps -aq --filter ancestor=cloudflare/cloudflared:latest 2>/dev/null || true)
	if [ -n "$CF_IDS" ]; then
		# shellcheck disable=SC2086
		docker rm -f $CF_IDS >>"$LOG_FILE" 2>&1 || true
	fi
}

# Install cloudflared from Cloudflare apt repo (Debian/Ubuntu; installer already targets these).
install_cloudflared_from_apt() {
	if command -v cloudflared >/dev/null 2>&1; then
		log_info "cloudflared is already installed ($(cloudflared --version 2>/dev/null | head -n1 || echo ok))."
		return 0
	fi

	log_step "Installing cloudflared package (Cloudflare apt repository)..."
	export DEBIAN_FRONTEND=noninteractive
	export APT_LISTCHANGES_FRONTEND=none

	local cf_list="/etc/apt/sources.list.d/cloudflared.list"
	if [ ! -f "$cf_list" ]; then
		if ! mkdir -p /usr/share/keyrings || ! chmod 0755 /usr/share/keyrings; then
			log_error "Could not create /usr/share/keyrings."
			return 1
		fi
		if ! curl -fsSL https://pkg.cloudflare.com/cloudflare-public-v2.gpg | tee /usr/share/keyrings/cloudflare-public-v2.gpg >/dev/null; then
			log_error "Failed to download Cloudflare apt signing key."
			return 1
		fi
		if ! echo 'deb [signed-by=/usr/share/keyrings/cloudflare-public-v2.gpg] https://pkg.cloudflare.com/cloudflared any main' | tee "$cf_list" >/dev/null; then
			log_error "Failed to add cloudflared apt repository."
			return 1
		fi
	fi

	if ! apt-get update -qq >>"$LOG_FILE" 2>&1; then
		log_error "apt-get update failed (cloudflared repository). Check $LOG_FILE."
		return 1
	fi
	if ! apt-get install -y -qq -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" cloudflared >>"$LOG_FILE" 2>&1; then
		log_error "Failed to install cloudflared package. Check $LOG_FILE."
		return 1
	fi

	log_success "cloudflared package installed."
}

stop_cloudflared_system_service() {
	if ! command -v cloudflared >/dev/null 2>&1; then
		return 0
	fi
	log_info "Stopping cloudflared system service (if configured)..."
	if cloudflared service uninstall >>"$LOG_FILE" 2>&1; then
		return 0
	fi
	systemctl disable --now cloudflared >>"$LOG_FILE" 2>&1 || true
}

uninstall_cloudflare_tunnel() {
	echo "Uninstalling Cloudflare Tunnel..."
	stop_cloudflared_system_service
	if [ -f /var/www/featherpanel/.env ]; then
		# shellcheck source=/dev/null
		. /var/www/featherpanel/.env

		if [ -n "$TUNNEL_ID" ] && [ -n "$ACCOUNT_ID" ] && [ -n "$ZONE_ID" ] && [ -n "$CF_HOSTNAME" ]; then
			echo "Deleting DNS record for $CF_HOSTNAME..."
			DNS_RECORD_ID=$(curl -s -X GET "https://api.cloudflare.com/client/v4/zones/$ZONE_ID/dns_records?type=CNAME&name=$CF_HOSTNAME" \
				-H "X-Auth-Email: $CF_EMAIL" \
				-H "X-Auth-Key: $CF_API_KEY" \
				-H "Content-Type: application/json" | jq -r '.result[0].id')

			if [ -n "$DNS_RECORD_ID" ] && [ "$DNS_RECORD_ID" != "null" ]; then
				curl -s -X DELETE "https://api.cloudflare.com/client/v4/zones/$ZONE_ID/dns_records/$DNS_RECORD_ID" \
					-H "X-Auth-Email: $CF_EMAIL" \
					-H "X-Auth-Key: $CF_API_KEY" \
					-H "Content-Type: application/json" >/dev/null
				echo "DNS record deleted."
			else
				echo "Could not find DNS record for $CF_HOSTNAME or already deleted."
			fi

			echo "Deleting Cloudflare Tunnel..."
			curl -s -X DELETE "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel/$TUNNEL_ID" \
				-H "X-Auth-Email: $CF_EMAIL" \
				-H "X-Auth-Key: $CF_API_KEY" \
				-H "Content-Type: application/json" >/dev/null
			echo "Cloudflare Tunnel deleted."
		else
			echo "Cloudflare Tunnel credentials not found or incomplete. Skipping tunnel deletion."
		fi
		# Do not remove .env; it stores user Cloudflare settings
	else
		echo "Cloudflare Tunnel credentials file not found. Skipping tunnel deletion."
	fi
}

setup_cloudflare_tunnel_full_auto() {
	echo "Starting full-automatic Cloudflare Tunnel setup..."
	install_packages jq

	ACCOUNTS_DATA=$(curl -s -X GET "https://api.cloudflare.com/client/v4/accounts" \
		-H "X-Auth-Email: $CF_EMAIL" \
		-H "X-Auth-Key: $CF_API_KEY" \
		-H "Content-Type: application/json")

	ACCOUNT_COUNT=$(echo "$ACCOUNTS_DATA" | jq -r '.result | length')

	if [ "$ACCOUNT_COUNT" == "0" ]; then
		echo "Error: No Cloudflare accounts found. Please check your email and API key."
		return 1
	elif [ "$ACCOUNT_COUNT" -gt "1" ]; then
		draw_hr
		echo -e "${BOLD}Multiple Cloudflare accounts found. Please choose one:${NC}"
		draw_hr

		# Display accounts with colored menu
		local index=1
		echo "$ACCOUNTS_DATA" | jq -r '.result[] | "\(.id)|\(.name)"' | while IFS='|' read -r id name; do
			echo -e "  ${GREEN}[$index]${NC} ${BOLD}$name${NC} ${BLUE}($id)${NC}"
			index=$((index + 1))
		done

		draw_hr
		prompt "${BOLD}Enter account number${NC} ${BLUE}(1-$ACCOUNT_COUNT)${NC}: " ACCOUNT_CHOICE

		# Validate choice
		if [[ ! "$ACCOUNT_CHOICE" =~ ^[0-9]+$ ]] || [ "$ACCOUNT_CHOICE" -lt 1 ] || [ "$ACCOUNT_CHOICE" -gt "$ACCOUNT_COUNT" ]; then
			echo -e "${RED}Invalid choice. Using first account.${NC}"
			ACCOUNT_ID=$(echo "$ACCOUNTS_DATA" | jq -r '.result[0].id')
		else
			ACCOUNT_ID=$(echo "$ACCOUNTS_DATA" | jq -r ".result[$((ACCOUNT_CHOICE - 1))].id")
		fi
	else
		ACCOUNT_ID=$(echo "$ACCOUNTS_DATA" | jq -r '.result[0].id')
		log_info "Using Cloudflare account: $(echo "$ACCOUNTS_DATA" | jq -r '.result[0].name')"
	fi

	if [ "$ACCOUNT_ID" == "null" ] || [ -z "$ACCOUNT_ID" ]; then
		echo "Error: Could not get Cloudflare Account ID. Please check your email and API key."
		return 1
	fi

	# Create unique tunnel name based on hostname to avoid conflicts
	# Use hostname as part of tunnel name, sanitize it (remove dots, special chars)
	TUNNEL_NAME_SANITIZED=$(echo "$CF_HOSTNAME" | sed 's/[^a-zA-Z0-9-]/-/g' | tr '[:upper:]' '[:lower:]')
	TUNNEL_NAME="FeatherPanel-${TUNNEL_NAME_SANITIZED}"

	# Check if tunnel with this name already exists
	TUNNEL_ID=$(curl -s -X GET "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel?name=$TUNNEL_NAME" \
		-H "X-Auth-Email: $CF_EMAIL" \
		-H "X-Auth-Key: $CF_API_KEY" \
		-H "Content-Type: application/json" | jq -r '.result[0].id')

	if [ "$TUNNEL_ID" == "null" ] || [ -z "$TUNNEL_ID" ]; then
		# Check if generic "FeatherPanel" tunnel exists (for backward compatibility)
		TUNNEL_ID=$(curl -s -X GET "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel?name=FeatherPanel" \
			-H "X-Auth-Email: $CF_EMAIL" \
			-H "X-Auth-Key: $CF_API_KEY" \
			-H "Content-Type: application/json" | jq -r '.result[0].id')

		if [ "$TUNNEL_ID" == "null" ] || [ -z "$TUNNEL_ID" ]; then
			# No existing tunnel found, create new one with unique name
			log_info "Creating Cloudflare Tunnel '$TUNNEL_NAME'..."
			TUNNEL_CREATE_DATA=$(curl -s -X POST "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel" \
				-H "X-Auth-Email: $CF_EMAIL" \
				-H "X-Auth-Key: $CF_API_KEY" \
				-H "Content-Type: application/json" \
				--data "$(jq -n --arg name "$TUNNEL_NAME" '{name:$name}')")
			TUNNEL_ID=$(echo "$TUNNEL_CREATE_DATA" | jq -r '.result.id')
			if [ "$TUNNEL_ID" == "null" ] || [ -z "$TUNNEL_ID" ]; then
				log_error "Could not create Cloudflare Tunnel."
				log_error "API Response: $TUNNEL_CREATE_DATA"
				return 1
			fi
			log_success "Created new Cloudflare Tunnel: $TUNNEL_NAME"
		else
			# Found generic tunnel, ask if user wants to reuse it or create new one
			log_warn "Found existing Cloudflare Tunnel named 'FeatherPanel'."
			draw_hr
			echo -e "${BOLD}${YELLOW}Tunnel Conflict${NC}"
			draw_hr
			echo -e "${BLUE}An existing tunnel named 'FeatherPanel' was found.${NC}"
			echo -e "${BLUE}Would you like to:${NC}"
			echo -e "  ${GREEN}[1]${NC} Reuse existing tunnel (recommended if this is the same server)"
			echo -e "  ${YELLOW}[2]${NC} Create new tunnel with unique name: $TUNNEL_NAME"
			draw_hr
			local tunnel_choice=""
			while [[ ! "$tunnel_choice" =~ ^[12]$ ]]; do
				prompt "${BOLD}Enter choice${NC} ${BLUE}(1/2)${NC}: " tunnel_choice
				if [[ ! "$tunnel_choice" =~ ^[12]$ ]]; then
					echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC} or ${YELLOW}2${NC}."
					sleep 1
				fi
			done

			if [ "$tunnel_choice" == "2" ]; then
				# Create new tunnel with unique name
				log_info "Creating new Cloudflare Tunnel '$TUNNEL_NAME'..."
				TUNNEL_CREATE_DATA=$(curl -s -X POST "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel" \
					-H "X-Auth-Email: $CF_EMAIL" \
					-H "X-Auth-Key: $CF_API_KEY" \
					-H "Content-Type: application/json" \
					--data "$(jq -n --arg name "$TUNNEL_NAME" '{name:$name}')")
				TUNNEL_ID=$(echo "$TUNNEL_CREATE_DATA" | jq -r '.result.id')
				if [ "$TUNNEL_ID" == "null" ] || [ -z "$TUNNEL_ID" ]; then
					log_error "Could not create Cloudflare Tunnel."
					log_error "API Response: $TUNNEL_CREATE_DATA"
					return 1
				fi
				log_success "Created new Cloudflare Tunnel: $TUNNEL_NAME"
			else
				log_info "Reusing existing tunnel 'FeatherPanel'."
				TUNNEL_NAME="FeatherPanel"
			fi
		fi
	else
		log_info "Found existing Cloudflare Tunnel: $TUNNEL_NAME (reusing)"
	fi

	log_info "Using Tunnel ID: $TUNNEL_ID"

	CF_TUNNEL_TOKEN=$(curl -s -X GET "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel/$TUNNEL_ID/token" \
		-H "X-Auth-Email: $CF_EMAIL" \
		-H "X-Auth-Key: $CF_API_KEY" \
		-H "Content-Type: application/json" | jq -r '.result')

	if [ "$CF_TUNNEL_TOKEN" == "null" ] || [ -z "$CF_TUNNEL_TOKEN" ]; then
		echo "Error: Could not get Cloudflare Tunnel token. This might be due to API limitations."
		echo "Please try the semi-automatic mode."
		return 1
	fi

	ZONE_NAME=$(echo "$CF_HOSTNAME" | awk -F. '{print $(NF-1)"."$NF}')
	ZONE_ID=$(curl -s -X GET "https://api.cloudflare.com/client/v4/zones?name=$ZONE_NAME" \
		-H "X-Auth-Email: $CF_EMAIL" \
		-H "X-Auth-Key: $CF_API_KEY" \
		-H "Content-Type: application/json" | jq -r '.result[0].id')

	if [ "$ZONE_ID" == "null" ] || [ -z "$ZONE_ID" ]; then
		echo "Error: Could not get Cloudflare Zone ID for domain '$ZONE_NAME'."
		return 1
	fi

	log_info "Configuring DNS and ingress rules..."

	# Check if DNS record already exists
	EXISTING_DNS_RECORD=$(curl -s -X GET "https://api.cloudflare.com/client/v4/zones/$ZONE_ID/dns_records?type=CNAME&name=$CF_HOSTNAME" \
		-H "X-Auth-Email: $CF_EMAIL" \
		-H "X-Auth-Key: $CF_API_KEY" \
		-H "Content-Type: application/json" | jq -r '.result[0].id')

	TUNNEL_DOMAIN="${TUNNEL_ID}.cfargotunnel.com"

	if [ "$EXISTING_DNS_RECORD" != "null" ] && [ -n "$EXISTING_DNS_RECORD" ]; then
		# Update existing DNS record
		log_info "Updating existing DNS record for $CF_HOSTNAME..."
		curl -s -X PUT "https://api.cloudflare.com/client/v4/zones/$ZONE_ID/dns_records/$EXISTING_DNS_RECORD" \
			-H "X-Auth-Email: $CF_EMAIL" \
			-H "X-Auth-Key: $CF_API_KEY" \
			-H "Content-Type: application/json" \
			--data "$(jq -n --arg host "$CF_HOSTNAME" --arg tunnel "$TUNNEL_DOMAIN" '{type:"CNAME",name:$host,content:$tunnel,proxied:true}')" >/dev/null
	else
		# Create new DNS record
		log_info "Creating DNS record for $CF_HOSTNAME..."
		curl -s -X POST "https://api.cloudflare.com/client/v4/zones/$ZONE_ID/dns_records" \
			-H "X-Auth-Email: $CF_EMAIL" \
			-H "X-Auth-Key: $CF_API_KEY" \
			-H "Content-Type: application/json" \
			--data "$(jq -n --arg host "$CF_HOSTNAME" --arg tunnel "$TUNNEL_DOMAIN" '{type:"CNAME",name:$host,content:$tunnel,proxied:true}')" >/dev/null
	fi

	# Get existing tunnel configuration to merge with new ingress rule
	EXISTING_CONFIG_RESPONSE=$(curl -s -X GET "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel/$TUNNEL_ID/configurations" \
		-H "X-Auth-Email: $CF_EMAIL" \
		-H "X-Auth-Key: $CF_API_KEY" \
		-H "Content-Type: application/json")

	EXISTING_INGRESS=$(echo "$EXISTING_CONFIG_RESPONSE" | jq '.result.config.ingress // []')

	# Check if config exists and has ingress rules
	if [ -n "$EXISTING_INGRESS" ] && [ "$EXISTING_INGRESS" != "null" ] && [ "$(echo "$EXISTING_INGRESS" | jq 'length')" -gt 0 ]; then
		# Merge existing ingress rules with new one
		log_info "Updating tunnel configuration (merging with existing rules)..."

		# Check if hostname already exists in ingress rules
		HOSTNAME_EXISTS=$(echo "$EXISTING_INGRESS" | jq -r --arg hostname "$CF_HOSTNAME" '.[] | select(.hostname == $hostname) | .hostname // empty' | head -n 1)
		local service_url
		service_url="http://localhost:$(get_panel_port)"

		if [ -n "$HOSTNAME_EXISTS" ] && [ "$HOSTNAME_EXISTS" != "null" ] && [ "$HOSTNAME_EXISTS" != "" ]; then
			# Update existing ingress rule for this hostname
			NEW_INGRESS=$(echo "$EXISTING_INGRESS" | jq --arg hostname "$CF_HOSTNAME" --arg service_url "$service_url" 'map(if .hostname == $hostname then {hostname: $hostname, service: $service_url} else . end)')
		else
			# Remove catch-all if it exists, add new rule, then re-add catch-all
			INGRESS_WITHOUT_CATCHALL=$(echo "$EXISTING_INGRESS" | jq 'map(select(.service != "http_status:404"))')
			NEW_INGRESS=$(echo "$INGRESS_WITHOUT_CATCHALL" | jq --arg hostname "$CF_HOSTNAME" --arg service_url "$service_url" '. + [{hostname: $hostname, service: $service_url}] + [{service: "http_status:404"}]')
		fi

		curl -s -X PUT "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel/$TUNNEL_ID/configurations" \
			-H "X-Auth-Email: $CF_EMAIL" \
			-H "X-Auth-Key: $CF_API_KEY" \
			-H "Content-Type: application/json" \
			--data "$(jq -n --argjson ingress "$NEW_INGRESS" '{config:{ingress:$ingress}}')" >/dev/null
	else
		# No existing config, create new one
		log_info "Creating tunnel configuration..."
		local service_url
		service_url="http://localhost:$(get_panel_port)"
		curl -s -X PUT "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/cfd_tunnel/$TUNNEL_ID/configurations" \
			-H "X-Auth-Email: $CF_EMAIL" \
			-H "X-Auth-Key: $CF_API_KEY" \
			-H "Content-Type: application/json" \
			--data "$(jq -n --arg hostname "$CF_HOSTNAME" --arg service_url "$service_url" '{config:{ingress:[{hostname:$hostname,service:$service_url},{service:"http_status:404"}]}}')" >/dev/null
	fi

	log_info "Full-automatic Cloudflare Tunnel setup complete."

	# Persist Cloudflare credentials to .env for future uninstall/updates
	ENV_FILE=/var/www/featherpanel/.env
	log_info "Writing Cloudflare settings to $ENV_FILE"
	{
		printf 'CF_EMAIL="%s"\n' "$CF_EMAIL"
		printf 'CF_API_KEY="%s"\n' "$CF_API_KEY"
		printf 'ACCOUNT_ID="%s"\n' "$ACCOUNT_ID"
		printf 'TUNNEL_ID="%s"\n' "$TUNNEL_ID"
		printf 'TUNNEL_NAME="%s"\n' "$TUNNEL_NAME"
		printf 'ZONE_ID="%s"\n' "$ZONE_ID"
		printf 'CF_HOSTNAME="%s"\n' "$CF_HOSTNAME"
		printf 'CF_TUNNEL_TOKEN="%s"\n' "$CF_TUNNEL_TOKEN"
	} | tee "$ENV_FILE" >/dev/null
	chmod 600 "$ENV_FILE"
	log_success "Cloudflare settings saved."
}

# True when the systemd unit already embeds this tunnel token (reinstall / same token).
cloudflared_service_has_token() {
	local token="$1"
	local unit="/etc/systemd/system/cloudflared.service"
	[ -n "$token" ] || return 1
	[ -f "$unit" ] || return 1
	grep -Fq -- "--token ${token}" "$unit" 2>/dev/null
}

# cloudflared refuses a second `service install` if any unit file remains.
# Uninstall first (and clean leftovers) so reinstalls / token swaps succeed.
ensure_cloudflared_service_ready_for_install() {
	local unit="/etc/systemd/system/cloudflared.service"
	if [ ! -f "$unit" ] && [ ! -f /etc/systemd/system/cloudflared-update.service ] && [ ! -f /etc/systemd/system/cloudflared-update.timer ]; then
		return 0
	fi

	log_info "Existing cloudflared systemd service detected; replacing it for the new tunnel token..."
	systemctl stop cloudflared cloudflared-update.service cloudflared-update.timer >>"$LOG_FILE" 2>&1 || true
	if command -v cloudflared >/dev/null 2>&1; then
		cloudflared service uninstall >>"$LOG_FILE" 2>&1 || true
	fi
	# Leftover units after a partial uninstall still block `service install`.
	rm -f /etc/systemd/system/cloudflared.service \
		/etc/systemd/system/cloudflared-update.service \
		/etc/systemd/system/cloudflared-update.timer
	rm -rf /etc/systemd/system/cloudflared.service.d
	systemctl daemon-reload >>"$LOG_FILE" 2>&1 || true
}

setup_cloudflare_tunnel_client() {
	if [ -z "$CF_TUNNEL_TOKEN" ]; then
		log_info "Skipping Cloudflare Tunnel setup as no token was provided or generated."
		return 0
	fi

	log_info "Setting up Cloudflare Tunnel (apt package + systemd, not Docker)..."
	remove_cloudflared_docker_container_if_present

	if ! install_cloudflared_from_apt; then
		log_error "Could not install cloudflared. See $LOG_FILE"
		return 1
	fi

	# Same token already registered: keep the running service (idempotent reinstall).
	if cloudflared_service_has_token "$CF_TUNNEL_TOKEN"; then
		log_info "cloudflared systemd service already uses this tunnel token; ensuring it is enabled and running."
		systemctl enable cloudflared >>"$LOG_FILE" 2>&1 || true
		systemctl restart cloudflared >>"$LOG_FILE" 2>&1 || true
		if systemctl is-active --quiet cloudflared; then
			log_success "Cloudflare Tunnel service is installed and running."
		else
			log_error "cloudflared service is present but not running. Check: systemctl status cloudflared"
			return 1
		fi
	else
		ensure_cloudflared_service_ready_for_install
		# Register token with systemd so the tunnel starts on boot (same as: cloudflared service install <token>).
		if ! run_with_spinner "Configuring cloudflared systemd service" "Cloudflare Tunnel service is installed and running." \
			cloudflared service install "$CF_TUNNEL_TOKEN"; then
			log_error "cloudflared service install failed. Check $LOG_FILE"
			log_info "You can run the tunnel manually with: cloudflared tunnel run --token '<your-token>'"
			return 1
		fi
	fi

	log_info "Cloudflare Tunnel uses the system cloudflared service (systemctl status cloudflared)."
	if [ "$CF_TUNNEL_MODE" == "2" ]; then
		local panel_port
		panel_port=$(get_panel_port)
		echo -e "\033[0;33mYou have chosen Semi-Automatic Cloudflare Tunnel setup.\033[0m"
		echo -e "\033[0;33mPlease manually create a DNS record for your hostname pointing to the tunnel in your Cloudflare dashboard.\033[0m"
		echo -e "\033[0;33mThe ingress rule should point to http://localhost:${panel_port}.\033[0m"
		echo -e "\033[0;33mMore information: https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/get-started/create-remote-tunnel-api/\033[0m"
	fi
}

# MythicalSystems APT repository (FeatherWings / FeatherQuilld / FeatherTail / FeatherCli packages)
mythicalsystems_apt_supported() {
	command -v apt-get >/dev/null 2>&1 && command -v dpkg >/dev/null 2>&1
}

mythicalsystems_apt_package_installed() {
	local pkg="$1"
	dpkg-query -W -f='${Status}' "$pkg" 2>/dev/null | grep -q "install ok installed"
}

setup_mythicalsystems_apt_repo() {
	if ! mythicalsystems_apt_supported; then
		log_error "APT repository installs require Debian/Ubuntu (apt-get + dpkg)."
		return 1
	fi

	local repo="https://apt.mythicalsystems.org/repository/MythicalSystems/"
	local keyring="/etc/apt/keyrings/mythicalsystems.gpg"
	local list="/etc/apt/sources.list.d/mythicalsystems.list"
	local target_format="\$(REPO_URI) \$(RELEASE) \$(COMPONENT) \$(IDENTIFIER) \$(ARCHITECTURE)"
	local arch targets source repo_configured=false
	if ! arch="$(dpkg --print-architecture 2>>"$LOG_FILE")" ||
		! targets="$(apt-get indextargets --no-release-info --format "$target_format" 2>>"$LOG_FILE")"; then
		log_error "Could not read the APT configuration. See $LOG_FILE."
		return 1
	fi
	source="deb [arch=${arch} signed-by=${keyring}] ${repo} stable main"
	if grep -Fxq -e "$repo stable main Packages $arch" -e "http${repo#https} stable main Packages $arch" <<<"$targets"; then
		repo_configured=true
	fi

	if [ "$repo_configured" = true ]; then
		log_info "Using the existing MythicalSystems APT repository."
	else
		log_step "Configuring MythicalSystems APT repository..."
	fi

	if [ ! -s "$keyring" ] && { [ "$repo_configured" = false ] || grep -Fxq "$source" "$list" 2>/dev/null; }; then
		if ! (
			set -o pipefail
			apt-get install -y ca-certificates curl gnupg &&
				install -d -m 0755 /etc/apt/keyrings || exit 1
			tmp_keyring="$(mktemp "${keyring}.XXXXXX")" || exit 1
			trap 'rm -f -- "$tmp_keyring"' EXIT
			curl -fsSL https://apt.mythicalsystems.org/repository/keys/public.gpg |
				gpg --batch --dearmor >"$tmp_keyring" &&
				chmod 0644 "$tmp_keyring" &&
				mv -fT -- "$tmp_keyring" "$keyring"
		) >>"$LOG_FILE" 2>&1; then
			log_error "Failed to import the MythicalSystems APT key. See $LOG_FILE."
			return 1
		fi
	fi

	if [ "$repo_configured" = false ] && ! (
		tmp_list="$(mktemp "${list}.XXXXXX")" || exit 1
		trap 'rm -f -- "$tmp_list"' EXIT
		printf '%s\n' "$source" >"$tmp_list" &&
			chmod 0644 "$tmp_list" &&
			mv -fT -- "$tmp_list" "$list"
	) >>"$LOG_FILE" 2>&1; then
		log_error "Failed to write the MythicalSystems APT source. See $LOG_FILE."
		return 1
	fi

	if ! apt-get update -qq >>"$LOG_FILE" 2>&1; then
		log_error "Failed to refresh APT. See $LOG_FILE."
		return 1
	fi

	log_success "MythicalSystems APT repository ready."
}

# Sets DAEMON_INSTALL_METHOD (apt|direct) and DAEMON_APT_CHANNEL (stable|nightly).
# Optional 4th arg "apt_only" forces APT (used by FeatherQuilld).
# Env overrides: FP_DAEMON_METHOD / FP_DAEMON_CHANNEL, or component-specific
# FP_WINGS_METHOD / FP_WINGS_CHANNEL / FP_QUILLD_CHANNEL.
prompt_daemon_install_method() {
	local component_label="$1"
	local env_method_var="$2"
	local env_channel_var="$3"
	local force_apt_only="${4:-}"
	local method="" channel=""
	local apt_ok=false

	if mythicalsystems_apt_supported; then
		apt_ok=true
	fi

	eval "method=\"\${${env_method_var}:-\${FP_DAEMON_METHOD:-}}\""
	eval "channel=\"\${${env_channel_var}:-\${FP_DAEMON_CHANNEL:-}}\""
	method="$(printf '%s' "$method" | tr '[:upper:]' '[:lower:]')"
	channel="$(printf '%s' "$channel" | tr '[:upper:]' '[:lower:]')"

	case "$method" in
	apt | repo | package) method="apt" ;;
	direct | binary | github | manual) method="direct" ;;
	*) method="" ;;
	esac

	if [ "$force_apt_only" = "apt_only" ]; then
		if [ "$method" = "direct" ]; then
			log_warn "${component_label} only supports APT installs - ignoring direct method override."
		fi
		method="apt"
		if [ "$apt_ok" != true ]; then
			log_error "${component_label} requires Debian/Ubuntu with apt-get (APT-only install)."
			return 1
		fi
	fi

	if [ "$method" = "apt" ] && [ "$apt_ok" != true ]; then
		if [ "$force_apt_only" = "apt_only" ]; then
			log_error "${component_label} requires APT, but apt-get is unavailable on this system."
			return 1
		fi
		log_warn "APT install requested but apt-get is unavailable; falling back to direct binary install."
		method="direct"
	fi

	if [ -z "$method" ]; then
		if [ ! -t 0 ] && [ ! -t 1 ]; then
			if [ "$apt_ok" = true ]; then
				method="apt"
			else
				method="direct"
			fi
		else
			echo ""
			echo -e "${BOLD}${CYAN}${component_label} install method${NC}"
			if [ "$apt_ok" = true ]; then
				echo -e "  ${GREEN}${BOLD}We strongly recommend APT${NC}${GREEN} - cleaner upgrades, package-managed systemd,${NC}"
				echo -e "  ${GREEN}and easy migration between stable/nightly (or from a direct install).${NC}"
				echo ""
				echo -e "  ${GREEN}[1]${NC} ${BOLD}APT repository${NC} ${GREEN}(recommended)${NC}"
				echo -e "  ${YELLOW}[2]${NC} ${BOLD}Direct binary${NC} ${CYAN}(GitHub download - manual updates)${NC}"
				method_choice=""
				prompt "${BOLD}Select method${NC} ${BLUE}(1 recommended / 2)${NC}: " method_choice
				case "$method_choice" in
				2) method="direct" ;;
				*) method="apt" ;;
				esac
			else
				log_info "APT is not available on this OS - using direct binary install."
				method="direct"
			fi
		fi
	fi

	if [ "$method" = "apt" ]; then
		case "$channel" in
		stable | release) channel="stable" ;;
		nightly | dev | development) channel="nightly" ;;
		*)
			if [ "${PREFER_DEV:-no}" = "yes" ]; then
				channel="nightly"
			elif [ ! -t 0 ] && [ ! -t 1 ]; then
				channel="stable"
			else
				echo ""
				echo -e "${BOLD}${CYAN}APT package channel${NC}"
				echo -e "  ${GREEN}[1]${NC} ${BOLD}Stable${NC} ${CYAN}(published releases)${NC}"
				echo -e "  ${GREEN}[2]${NC} ${BOLD}Nightly / Dev${NC} ${CYAN}(latest main builds)${NC}"
				channel_choice=""
				prompt "${BOLD}Select channel${NC} ${BLUE}(1/2)${NC}: " channel_choice
				case "$channel_choice" in
				2) channel="nightly" ;;
				*) channel="stable" ;;
				esac
			fi
			;;
		esac
	else
		channel="stable"
	fi

	DAEMON_INSTALL_METHOD="$method"
	DAEMON_APT_CHANNEL="$channel"
	if [ "$DAEMON_INSTALL_METHOD" = "apt" ]; then
		log_info "${component_label} install method: apt (${DAEMON_APT_CHANNEL})"
	else
		log_info "${component_label} install method: direct"
	fi
}

ensure_docker_for_daemon() {
	local label="${1:-daemon}"
	if command -v docker &>/dev/null; then
		log_info "Docker is already installed."
		return 0
	fi
	log_step "Installing Docker engine (required for ${label}, this may take a minute)..."
	curl -sSL https://get.docker.com/ | CHANNEL=stable bash >>"$LOG_FILE" 2>&1
	systemctl enable --now docker 2>&1 | tee -a "$LOG_FILE" >/dev/null
	usermod -aG docker "$USER" 2>&1 | tee -a "$LOG_FILE" >/dev/null || true
	log_success "Docker installed. You may need to re-login for group changes to take effect."
}

warn_docker_swap_kernel() {
	local KERNEL_VERSION KERNEL_MAJOR KERNEL_MINOR
	KERNEL_VERSION=$(uname -r | cut -d. -f1-2)
	KERNEL_MAJOR=$(echo "$KERNEL_VERSION" | cut -d. -f1)
	KERNEL_MINOR=$(echo "$KERNEL_VERSION" | cut -d. -f2)

	if [ "$KERNEL_MAJOR" -lt 6 ] || { [ "$KERNEL_MAJOR" -eq 6 ] && [ "$KERNEL_MINOR" -lt 1 ]; }; then
		log_warn "Kernel version $KERNEL_VERSION detected (older than 6.1)"
		log_info "For Docker swap support, you may need to enable swap in GRUB:"
		log_info "Add 'swapaccount=1' to GRUB_CMDLINE_LINUX_DEFAULT in /etc/default/grub"
		log_info "Then run: update-grub && reboot"
	else
		log_info "Kernel version $KERNEL_VERSION detected (6.1+) - swap enabled by default"
	fi
}

create_wings_directories() {
	log_info "Creating FeatherWings directory structure..."
	mkdir -p /etc/featherpanel
	mkdir -p /var/lib/featherpanel/volumes
	mkdir -p /var/lib/featherpanel/archives
	mkdir -p /var/lib/featherpanel/backups
	mkdir -p /var/lib/featherpanel/wings_backup
	mkdir -p /var/lib/featherpanel/wings_migrations
	mkdir -p /var/log/featherpanel
	mkdir -p /tmp/featherpanel
	mkdir -p /var/run/featherwings
}

wings_apt_package_name() {
	if mythicalsystems_apt_package_installed featherwings-dev; then
		echo "featherwings-dev"
	elif mythicalsystems_apt_package_installed featherwings; then
		echo "featherwings"
	else
		echo ""
	fi
}

install_wings_direct() {
	log_info "Downloading FeatherWings binary..."
	curl -L -o /usr/local/bin/featherwings "https://github.com/MythicalLTD/FeatherWings/releases/latest/download/wings_linux_$([[ "$(uname -m)" == "x86_64" ]] && echo "amd64" || echo "arm64")"
	chmod +x /usr/local/bin/featherwings

	cat <<EOF | tee /etc/systemd/system/featherwings.service >/dev/null
[Unit]
Description=FeatherWings Daemon
After=docker.service
Requires=docker.service
PartOf=docker.service

[Service]
User=root
WorkingDirectory=/etc/featherpanel
ExecStart=/usr/local/bin/featherwings
Restart=always
RestartSec=5
StartLimitInterval=180
StartLimitBurst=30
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
EOF

	systemctl daemon-reload
	systemctl enable featherwings
}

install_wings_apt() {
	local pkg="featherwings"
	if [ "${DAEMON_APT_CHANNEL:-stable}" = "nightly" ]; then
		pkg="featherwings-dev"
	fi

	if ! setup_mythicalsystems_apt_repo; then
		return 1
	fi

	# Prefer package unit over a leftover manual unit from a prior direct install
	systemctl stop featherwings >/dev/null 2>&1 || true
	systemctl stop wings >/dev/null 2>&1 || true
	rm -f /etc/systemd/system/featherwings.service /etc/systemd/system/wings.service
	systemctl daemon-reload >/dev/null 2>&1 || true

	log_info "Installing APT package: ${pkg}"
	if ! apt-get install -y "$pkg" >>"$LOG_FILE" 2>&1; then
		log_error "Failed to install ${pkg} from MythicalSystems APT repository."
		return 1
	fi

	systemctl enable featherwings >/dev/null 2>&1 || true
	log_success "Installed ${pkg} via APT."
}

# Wings installation functions
install_wings() {
	log_step "Installing FeatherWings daemon..."

	prompt_daemon_install_method "FeatherWings" "FP_WINGS_METHOD" "FP_WINGS_CHANNEL"
	ensure_docker_for_daemon "Wings"
	warn_docker_swap_kernel
	create_wings_directories

	if [ "$DAEMON_INSTALL_METHOD" = "apt" ]; then
		if ! install_wings_apt; then
			return 1
		fi
	else
		install_wings_direct
	fi

	log_success "FeatherWings daemon installed successfully."
}

run_featherwings_configure_wizard() {
	local panel_url="${1:-}"

	if ! command -v featherwings >/dev/null 2>&1; then
		log_error "FeatherWings binary not found at /usr/local/bin/featherwings"
		return 1
	fi

	if [ ! -t 0 ] || [ ! -t 1 ]; then
		log_info "FeatherWings is installed. Run the setup wizard on this server:"
		if [ -n "$panel_url" ]; then
			log_info "  featherwings configure --panel-url $(printf '%q' "$panel_url")"
		else
			log_info "  featherwings configure"
		fi
		return 0
	fi

	echo ""
	draw_hr
	echo -e "${BOLD}${CYAN}FeatherWings setup wizard${NC}"
	draw_hr
	echo -e "${BLUE}The wizard will connect this machine to FeatherPanel, create or join the node,${NC}"
	echo -e "${BLUE}handle SSL certificates when needed, and install the systemd service.${NC}"
	echo ""
	if [ -n "$panel_url" ]; then
		featherwings configure --panel-url "$panel_url"
	else
		featherwings configure
	fi
}

uninstall_wings() {
	log_step "Uninstalling FeatherWings daemon..."

	local apt_pkg
	apt_pkg="$(wings_apt_package_name)"

	systemctl stop featherwings >/dev/null 2>&1 || true
	systemctl disable featherwings >/dev/null 2>&1 || true

	if [ -n "$apt_pkg" ]; then
		log_info "Removing APT package: ${apt_pkg}"
		apt-get remove -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || true
		apt-get purge -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || true
	fi

	rm -f /etc/systemd/system/featherwings.service /etc/systemd/system/wings.service
	systemctl daemon-reload
	rm -f /usr/local/bin/featherwings /usr/local/bin/wings

	if [ -d /etc/featherpanel ]; then
		remove_config="n"
		prompt "Remove FeatherWings configuration directory (/etc/featherpanel)? (y/n): " remove_config
		if [[ "$remove_config" =~ ^[yY]$ ]]; then
			rm -rf /etc/featherpanel
		fi
	fi

	if [ -d /var/lib/featherpanel ]; then
		remove_data="n"
		prompt "Remove FeatherWings data directory (/var/lib/featherpanel)? (y/n): " remove_data
		if [[ "$remove_data" =~ ^[yY]$ ]]; then
			rm -rf /var/lib/featherpanel
		fi
	fi

	rm -rf /var/log/featherpanel

	log_success "FeatherWings daemon uninstalled successfully."
}

update_wings() {
	log_step "Updating FeatherWings daemon..."

	if ! wings_is_installed; then
		log_error "FeatherWings is not installed. Please install it first."
		return 1
	fi

	local apt_pkg
	apt_pkg="$(wings_apt_package_name)"

	if [ -n "$apt_pkg" ]; then
		log_info "Updating via APT package: ${apt_pkg}"
		if ! setup_mythicalsystems_apt_repo; then
			return 1
		fi
		if ! apt-get install --only-upgrade -y "$apt_pkg" >>"$LOG_FILE" 2>&1; then
			# Package may already be newest; also allow reinstall of current channel
			apt-get install -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || {
				log_error "Failed to upgrade ${apt_pkg}."
				return 1
			}
		fi
		systemctl restart featherwings >/dev/null 2>&1 || systemctl start featherwings >/dev/null 2>&1 || true
		log_success "FeatherWings daemon updated successfully (APT: ${apt_pkg})."
		return 0
	fi

	systemctl stop featherwings >/dev/null 2>&1 || true
	log_info "Downloading latest FeatherWings binary..."
	curl -L -o /usr/local/bin/featherwings "https://github.com/MythicalLTD/FeatherWings/releases/latest/download/wings_linux_$([[ "$(uname -m)" == "x86_64" ]] && echo "amd64" || echo "arm64")"
	chmod +x /usr/local/bin/featherwings
	systemctl start featherwings

	log_success "FeatherWings daemon updated successfully."
}

wings_is_installed() {
	[ -x /usr/local/bin/featherwings ] || command -v featherwings >/dev/null 2>&1 || [ -n "$(wings_apt_package_name)" ]
}

wings_resolve_volumes_dir() {
	local data_dir=""
	if [ -f "$WINGS_CONFIG_FILE" ]; then
		data_dir=$(grep -E '^\s*data:' "$WINGS_CONFIG_FILE" 2>/dev/null | head -1 | sed -E 's/.*data:[[:space:]]*"?([^"#]+)"?.*/\1/' | tr -d '[:space:]')
	fi
	if [ -n "$data_dir" ] && [ -d "$data_dir" ]; then
		echo "$data_dir"
	else
		echo "$WINGS_VOLUMES_DEFAULT"
	fi
}

wings_resolve_backups_dir() {
	local backup_dir=""
	if [ -f "$WINGS_CONFIG_FILE" ]; then
		backup_dir=$(grep -E '^\s*backup_directory:' "$WINGS_CONFIG_FILE" 2>/dev/null | head -1 | sed -E 's/.*backup_directory:[[:space:]]*"?([^"#]+)"?.*/\1/' | tr -d '[:space:]')
	fi
	if [ -n "$backup_dir" ]; then
		echo "$backup_dir"
	else
		echo "$WINGS_BACKUPS_DEFAULT"
	fi
}

wings_cli_supports_node_backup() {
	command -v featherwings >/dev/null 2>&1 && featherwings node-backup --help >/dev/null 2>&1
}

wings_stop_service() {
	if systemctl is-active --quiet featherwings 2>/dev/null || systemctl is-active --quiet wings 2>/dev/null; then
		log_info "Stopping FeatherWings service for consistent backup..."
		systemctl stop featherwings 2>/dev/null || systemctl stop wings 2>/dev/null || true
		return 0
	fi
	return 1
}

wings_start_service() {
	systemctl start featherwings 2>/dev/null || systemctl start wings 2>/dev/null || true
}

create_wings_backup() {
	log_step "Creating FeatherWings backup..."

	if ! wings_is_installed && [ ! -d "$(wings_resolve_volumes_dir)" ]; then
		log_error "FeatherWings does not appear to be installed and no volumes directory was found."
		return 1
	fi

	local mode="volumes"
	local mode_choice=""
	prompt "${BOLD}Backup mode${NC} ${BLUE}(1=volumes [default], 2=full, 3=user_backups_only)${NC}: " mode_choice
	case "$mode_choice" in
	2) mode="full" ;;
	3) mode="user_backups_only" ;;
	*) mode="volumes" ;;
	esac

	local stopped=0
	local stop_choice="y"
	prompt "${BOLD}Stop featherwings for consistency?${NC} ${BLUE}(Y/n)${NC}: " stop_choice
	if [[ ! "$stop_choice" =~ ^[nN]$ ]]; then
		if wings_stop_service; then
			stopped=1
		fi
	fi

	mkdir -p "$WINGS_BACKUP_DIR"

	if wings_cli_supports_node_backup; then
		log_info "Using featherwings node-backup CLI..."
		if featherwings node-backup create --mode "$mode"; then
			log_success "Wings backup created via CLI in $WINGS_BACKUP_DIR"
			[ "$stopped" -eq 1 ] && wings_start_service
			return 0
		fi
		log_warn "CLI backup failed; falling back to tar archive..."
	fi

	local volumes_dir backups_dir
	volumes_dir=$(wings_resolve_volumes_dir)
	backups_dir=$(wings_resolve_backups_dir)
	local ts name path temp
	ts=$(date +%Y%m%d_%H%M%S)
	name="featherwings_backup_${ts}.tar.gz"
	path="${WINGS_BACKUP_DIR}/${name}"
	temp=$(mktemp -d)
	# shellcheck disable=SC2064
	trap "rm -rf '$temp'" RETURN

	mkdir -p "$temp"
	{
		echo "FeatherWings Node Backup"
		echo "Mode: $mode"
		echo "Created: $(date -Iseconds)"
		echo "Hostname: $(hostname)"
		echo "Volumes: $volumes_dir"
		echo "Backups: $backups_dir"
		echo "Config: $WINGS_CONFIG_FILE"
	} >"$temp/backup_info.txt"

	case "$mode" in
	volumes)
		if [ ! -d "$volumes_dir" ]; then
			log_error "Volumes directory not found: $volumes_dir"
			[ "$stopped" -eq 1 ] && wings_start_service
			return 1
		fi
		mkdir -p "$temp/volumes"
		log_info "Archiving volumes from $volumes_dir ..."
		cp -a "$volumes_dir"/. "$temp/volumes/" 2>>"$LOG_FILE" || {
			log_error "Failed to copy volumes"
			[ "$stopped" -eq 1 ] && wings_start_service
			return 1
		}
		;;
	user_backups_only)
		mkdir -p "$temp/backups"
		if [ -d "$backups_dir" ]; then
			cp -a "$backups_dir"/. "$temp/backups/" 2>>"$LOG_FILE" || true
		fi
		;;
	full)
		mkdir -p "$temp/volumes" "$temp/backups" "$temp/config"
		if [ -d "$volumes_dir" ]; then
			cp -a "$volumes_dir"/. "$temp/volumes/" 2>>"$LOG_FILE" || true
		fi
		if [ -d "$backups_dir" ]; then
			cp -a "$backups_dir"/. "$temp/backups/" 2>>"$LOG_FILE" || true
		fi
		if [ -f "$WINGS_CONFIG_FILE" ]; then
			cp -a "$WINGS_CONFIG_FILE" "$temp/config/config.yml" 2>>"$LOG_FILE" || true
		fi
		;;
	esac

	log_info "Compressing backup to $path ..."
	if tar -czf "$path" -C "$temp" . 2>>"$LOG_FILE"; then
		chmod 600 "$path"
		local size
		size=$(du -h "$path" | cut -f1)
		log_success "Wings backup created: $name ($size)"
		echo -e "  ${BLUE}• Location:${NC} $path"
		[ "$stopped" -eq 1 ] && wings_start_service
		return 0
	fi

	log_error "Failed to create Wings backup archive"
	[ "$stopped" -eq 1 ] && wings_start_service
	return 1
}

list_wings_backups() {
	log_step "Listing FeatherWings backups..."
	mkdir -p "$WINGS_BACKUP_DIR"
	local files=()
	mapfile -t files < <(find "$WINGS_BACKUP_DIR" \( -name 'featherwings_backup_*.tar.gz' -o -name '*.tar.gz' \) -type f 2>/dev/null | sort -r)
	if [ ${#files[@]} -eq 0 ]; then
		log_warn "No Wings backups found in $WINGS_BACKUP_DIR"
		return 0
	fi
	local i=1
	for f in "${files[@]}"; do
		local size
		size=$(du -h "$f" | cut -f1)
		echo -e "  ${CYAN}${BOLD}[$i]${NC} $(basename "$f")  ${BLUE}$size${NC}  ${YELLOW}$(date -r "$f" '+%Y-%m-%d %H:%M:%S' 2>/dev/null || true)${NC}"
		i=$((i + 1))
	done
	if wings_cli_supports_node_backup; then
		echo ""
		log_info "CLI metadata listing:"
		featherwings node-backup list 2>/dev/null || true
	fi
}

restore_wings_backup() {
	log_step "Restoring FeatherWings backup..."
	mkdir -p "$WINGS_BACKUP_DIR"
	local files=()
	mapfile -t files < <(find "$WINGS_BACKUP_DIR" \( -name 'featherwings_backup_*.tar.gz' -o -name '*.tar.gz' \) -type f 2>/dev/null | sort -r)
	if [ ${#files[@]} -eq 0 ]; then
		log_error "No Wings backups found in $WINGS_BACKUP_DIR"
		return 1
	fi
	list_wings_backups
	local idx=""
	prompt "${BOLD}Select backup number to restore${NC}: " idx
	if ! [[ "$idx" =~ ^[0-9]+$ ]] || [ "$idx" -lt 1 ] || [ "$idx" -gt ${#files[@]} ]; then
		log_error "Invalid selection"
		return 1
	fi
	local archive="${files[$((idx - 1))]}"
	local confirm=""
	prompt "${BOLD}${RED}This will overwrite Wings data. Type 'yes' to continue${NC}: " confirm
	if [ "$confirm" != "yes" ]; then
		log_info "Restore cancelled."
		return 0
	fi

	wings_stop_service || true
	local volumes_dir backups_dir
	volumes_dir=$(wings_resolve_volumes_dir)
	backups_dir=$(wings_resolve_backups_dir)
	mkdir -p "$volumes_dir" "$backups_dir"

	if wings_cli_supports_node_backup; then
		if featherwings node-backup import --file "$archive"; then
			log_success "Restore completed via CLI"
			wings_start_service
			return 0
		fi
		log_warn "CLI import failed; trying tar extract..."
	fi

	local temp
	temp=$(mktemp -d)
	# shellcheck disable=SC2064
	trap "rm -rf '$temp'" RETURN
	tar -xzf "$archive" -C "$temp" 2>>"$LOG_FILE" || {
		log_error "Failed to extract archive"
		wings_start_service
		return 1
	}
	if [ -d "$temp/volumes" ]; then
		rm -rf "${volumes_dir:?}/"*
		cp -a "$temp/volumes"/. "$volumes_dir/" 2>>"$LOG_FILE" || true
	fi
	if [ -d "$temp/backups" ]; then
		mkdir -p "$backups_dir"
		cp -a "$temp/backups"/. "$backups_dir/" 2>>"$LOG_FILE" || true
	fi
	if [ -f "$temp/config/config.yml" ]; then
		mkdir -p "$(dirname "$WINGS_CONFIG_FILE")"
		cp -a "$temp/config/config.yml" "$WINGS_CONFIG_FILE"
	fi
	wings_start_service
	log_success "Wings backup restored from $(basename "$archive")"
	log_info "Verify the node FQDN/IP in FeatherPanel if this host changed."
}

delete_wings_backup() {
	log_step "Deleting FeatherWings backup..."
	mkdir -p "$WINGS_BACKUP_DIR"
	local files=()
	mapfile -t files < <(find "$WINGS_BACKUP_DIR" \( -name 'featherwings_backup_*.tar.gz' -o -name '*.tar.gz' \) -type f 2>/dev/null | sort -r)
	if [ ${#files[@]} -eq 0 ]; then
		log_error "No Wings backups found"
		return 1
	fi
	list_wings_backups
	local idx=""
	prompt "${BOLD}Select backup number to delete${NC}: " idx
	if ! [[ "$idx" =~ ^[0-9]+$ ]] || [ "$idx" -lt 1 ] || [ "$idx" -gt ${#files[@]} ]; then
		log_error "Invalid selection"
		return 1
	fi
	local archive="${files[$((idx - 1))]}"
	local confirm=""
	prompt "${BOLD}${RED}Delete $(basename "$archive")? Type 'yes'${NC}: " confirm
	if [ "$confirm" != "yes" ]; then
		log_info "Delete cancelled."
		return 0
	fi
	rm -f "$archive" "${archive%.tar.gz}.meta.json" 2>/dev/null || true
	# Also remove UUID-named meta next to CLI archives
	local base
	base=$(basename "$archive" .tar.gz)
	rm -f "${WINGS_BACKUP_DIR}/${base}.meta.json" 2>/dev/null || true
	log_success "Deleted $(basename "$archive")"
}

export_wings_migration() {
	log_step "Exporting FeatherWings migration package..."
	mkdir -p "$WINGS_MIGRATION_DIR" "$WINGS_BACKUP_DIR"

	local stopped=0
	if wings_stop_service; then
		stopped=1
	fi

	if wings_cli_supports_node_backup; then
		if featherwings node-backup export --out "$WINGS_MIGRATION_DIR"; then
			log_success "Migration package exported to $WINGS_MIGRATION_DIR"
			[ "$stopped" -eq 1 ] && wings_start_service
			return 0
		fi
		log_warn "CLI export failed; using tar fallback..."
	fi

	local volumes_dir backups_dir ts name path temp
	volumes_dir=$(wings_resolve_volumes_dir)
	backups_dir=$(wings_resolve_backups_dir)
	ts=$(date +%Y%m%d_%H%M%S)
	name="featherwings_migration_${ts}.tar.gz"
	path="${WINGS_MIGRATION_DIR}/${name}"
	temp=$(mktemp -d)
	# shellcheck disable=SC2064
	trap "rm -rf '$temp'" RETURN

	mkdir -p "$temp/volumes" "$temp/backups" "$temp/config"
	if [ -d "$volumes_dir" ]; then
		cp -a "$volumes_dir"/. "$temp/volumes/" 2>>"$LOG_FILE" || true
	fi
	if [ -d "$backups_dir" ]; then
		cp -a "$backups_dir"/. "$temp/backups/" 2>>"$LOG_FILE" || true
	fi
	if [ -f "$WINGS_CONFIG_FILE" ]; then
		cp -a "$WINGS_CONFIG_FILE" "$temp/config/config.yml" 2>>"$LOG_FILE" || true
	fi

	cat >"$temp/migration_info.txt" <<EOF
FeatherWings Migration Package
Migration Name: $name
Created: $(date -Iseconds)
Source Host: $(hostname)
EOF

	cat >"$temp/README_MIGRATION.txt" <<'EOF'
FeatherWings Node Migration
===========================

1. Copy this archive to the destination host (scp, rsync, or SFTP).
2. Install FeatherWings on the destination (installer: Wings > Install).
3. Place the archive under /var/lib/featherpanel/wings_migrations/
4. Run the installer: Wings > Backup Manager > Import Migration
   or: featherwings node-backup import --file /path/to/archive.tar.gz
5. Start featherwings and update the node FQDN/IP in FeatherPanel if it changed.
EOF

	if tar -czf "$path" -C "$temp" . 2>>"$LOG_FILE"; then
		chmod 600 "$path"
		local size
		size=$(du -h "$path" | cut -f1)
		log_success "Migration package created: $name ($size)"
		echo -e "  ${BLUE}• Location:${NC} $path"
		echo -e "  ${CYAN}scp${NC} ${YELLOW}user@$(hostname):$path${NC} ${CYAN}./${NC}"
		[ "$stopped" -eq 1 ] && wings_start_service
		return 0
	fi
	log_error "Failed to create migration package"
	[ "$stopped" -eq 1 ] && wings_start_service
	return 1
}

import_wings_migration() {
	log_step "Importing FeatherWings migration package..."
	mkdir -p "$WINGS_MIGRATION_DIR"
	local files=()
	mapfile -t files < <(find "$WINGS_MIGRATION_DIR" /root /home -maxdepth 2 -name 'featherwings_migration_*.tar.gz' -type f 2>/dev/null | sort -r)
	local custom=""
	if [ ${#files[@]} -eq 0 ]; then
		prompt "${BOLD}No packages found. Enter full path to migration archive${NC}: " custom
		if [ -z "$custom" ] || [ ! -f "$custom" ]; then
			log_error "Migration archive not found"
			return 1
		fi
		files=("$custom")
	else
		local i=1
		for f in "${files[@]}"; do
			echo -e "  ${CYAN}${BOLD}[$i]${NC} $f"
			i=$((i + 1))
		done
		local idx=""
		prompt "${BOLD}Select package number (or 0 to enter path)${NC}: " idx
		if [ "$idx" = "0" ]; then
			prompt "${BOLD}Full path${NC}: " custom
			files=("$custom")
		elif ! [[ "$idx" =~ ^[0-9]+$ ]] || [ "$idx" -lt 1 ] || [ "$idx" -gt ${#files[@]} ]; then
			log_error "Invalid selection"
			return 1
		else
			files=("${files[$((idx - 1))]}")
		fi
	fi

	local archive="${files[0]}"
	if [ ! -f "$archive" ]; then
		log_error "Archive not found: $archive"
		return 1
	fi

	local confirm=""
	prompt "${BOLD}${RED}This replaces Wings data on this host. Type 'yes'${NC}: " confirm
	if [ "$confirm" != "yes" ]; then
		log_info "Import cancelled."
		return 0
	fi

	if ! wings_is_installed; then
		log_warn "FeatherWings binary not found. Install Wings first for a complete migration."
	fi

	wings_stop_service || true
	if wings_cli_supports_node_backup; then
		if featherwings node-backup import --file "$archive"; then
			log_success "Migration imported via CLI"
			wings_start_service
			log_info "Update the node FQDN/IP in FeatherPanel if this host changed."
			return 0
		fi
	fi

	local volumes_dir backups_dir temp
	volumes_dir=$(wings_resolve_volumes_dir)
	backups_dir=$(wings_resolve_backups_dir)
	temp=$(mktemp -d)
	# shellcheck disable=SC2064
	trap "rm -rf '$temp'" RETURN
	tar -xzf "$archive" -C "$temp" 2>>"$LOG_FILE" || {
		log_error "Failed to extract migration archive"
		wings_start_service
		return 1
	}
	mkdir -p "$volumes_dir" "$backups_dir"
	if [ -d "$temp/volumes" ]; then
		rm -rf "${volumes_dir:?}/"*
		cp -a "$temp/volumes"/. "$volumes_dir/"
	fi
	if [ -d "$temp/backups" ]; then
		cp -a "$temp/backups"/. "$backups_dir/"
	fi
	if [ -f "$temp/config/config.yml" ]; then
		mkdir -p "$(dirname "$WINGS_CONFIG_FILE")"
		cp -a "$temp/config/config.yml" "$WINGS_CONFIG_FILE"
	fi
	wings_start_service
	log_success "Migration imported from $(basename "$archive")"
	log_info "Update the node FQDN/IP in FeatherPanel if this host changed."
}

show_featherquilld_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "FeatherQuilld Operations" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Install FeatherQuilld${NC}"
	echo -e "     ${GREEN}→ ${BOLD}APT only${NC}${GREEN} via MythicalSystems repo (stable or nightly)${NC}"
	echo -e "     ${BLUE}→ Web hosting daemon (Docker + reverse proxy)${NC}"
	echo -e "     ${BLUE}→ Launches ${BOLD}featherquilld configure${NC} / ${BOLD}quilld configure${NC} to finish setup${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[2]${NC} ${BOLD}Uninstall FeatherQuilld${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This will remove FeatherQuilld and its configuration${NC}"
	echo -e "     ${BLUE}→ Stops and removes the APT package and optional data${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Update FeatherQuilld${NC}"
	echo -e "     ${GREEN}→ ${BOLD}apt upgrade${NC}${GREEN} - clean updates, supports stable ↔ nightly switches${NC}"
	echo ""
	draw_hr
}

create_featherquilld_directories() {
	log_info "Creating FeatherQuilld directory structure..."
	mkdir -p /etc/featherquilld
	mkdir -p /var/lib/featherquilld/volumes
	mkdir -p /var/lib/featherquilld/websites
	mkdir -p /var/lib/featherquilld/archives
	mkdir -p /var/lib/featherquilld/backups
	mkdir -p /var/lib/featherquilld/proxy
	mkdir -p /var/log/featherquilld
}

featherquilld_apt_package_name() {
	if mythicalsystems_apt_package_installed featherquilld-dev; then
		echo "featherquilld-dev"
	elif mythicalsystems_apt_package_installed featherquilld; then
		echo "featherquilld"
	else
		echo ""
	fi
}

featherquilld_is_installed() {
	[ -x /usr/local/bin/featherquilld ] ||
		command -v featherquilld >/dev/null 2>&1 ||
		command -v quilld >/dev/null 2>&1 ||
		[ -n "$(featherquilld_apt_package_name)" ]
}

install_featherquilld_apt() {
	local pkg="featherquilld"
	if [ "${DAEMON_APT_CHANNEL:-stable}" = "nightly" ]; then
		pkg="featherquilld-dev"
	fi

	if ! setup_mythicalsystems_apt_repo; then
		return 1
	fi

	systemctl stop featherquilld >/dev/null 2>&1 || true
	rm -f /etc/systemd/system/featherquilld.service
	systemctl daemon-reload >/dev/null 2>&1 || true

	create_featherquilld_directories

	log_info "Installing APT package: ${pkg}"
	if ! apt-get install -y "$pkg" >>"$LOG_FILE" 2>&1; then
		log_error "Failed to install ${pkg} from MythicalSystems APT repository."
		return 1
	fi

	systemctl enable featherquilld >/dev/null 2>&1 || true
	log_success "Installed ${pkg} via APT (quilld is available as a short alias)."
}

install_featherquilld() {
	log_step "Installing FeatherQuilld web hosting daemon..."

	# FeatherQuilld is APT-only (no direct GitHub binary installs).
	if ! prompt_daemon_install_method "FeatherQuilld" "FP_QUILLD_METHOD" "FP_QUILLD_CHANNEL" "apt_only"; then
		return 1
	fi
	ensure_docker_for_daemon "FeatherQuilld"

	if ! install_featherquilld_apt; then
		return 1
	fi

	log_success "FeatherQuilld daemon installed successfully."
	log_info "If the install wizard did not run automatically:"
	log_info "  featherquilld configure   # or: quilld configure"
	log_info "  systemctl enable --now featherquilld"
}

run_featherquilld_configure_wizard() {
	local quilld_bin=""
	if command -v featherquilld >/dev/null 2>&1; then
		quilld_bin="featherquilld"
	elif command -v quilld >/dev/null 2>&1; then
		quilld_bin="quilld"
	else
		log_error "FeatherQuilld binary not found (featherquilld / quilld)."
		return 1
	fi

	if [ ! -t 0 ] || [ ! -t 1 ]; then
		log_info "FeatherQuilld is installed. Run the setup wizard on this server:"
		log_info "  ${quilld_bin} configure"
		return 0
	fi

	echo ""
	draw_hr
	echo -e "${BOLD}${CYAN}FeatherQuilld setup wizard${NC}"
	draw_hr
	echo -e "${BLUE}Modes: OAuth quick setup (recommended), paste join-data, or manual credentials.${NC}"
	echo ""
	run_configure=""
	prompt "${BOLD}Run ${quilld_bin} configure now?${NC} ${BLUE}(y/n)${NC}: " run_configure
	if [[ "$run_configure" =~ ^[yY]$ ]]; then
		"$quilld_bin" configure
		systemctl enable --now featherquilld >/dev/null 2>&1 || true
	else
		log_info "Skipped. Later run: ${quilld_bin} configure && systemctl enable --now featherquilld"
	fi
}

uninstall_featherquilld() {
	log_step "Uninstalling FeatherQuilld daemon..."

	local apt_pkg
	apt_pkg="$(featherquilld_apt_package_name)"

	systemctl stop featherquilld >/dev/null 2>&1 || true
	systemctl disable featherquilld >/dev/null 2>&1 || true

	if [ -n "$apt_pkg" ]; then
		log_info "Removing APT package: ${apt_pkg}"
		apt-get remove -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || true
		apt-get purge -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || true
	fi

	rm -f /etc/systemd/system/featherquilld.service
	systemctl daemon-reload
	rm -f /usr/local/bin/featherquilld /usr/local/bin/quilld
	rm -rf /usr/local/lib/featherquilld

	remove_config="n"
	prompt "Remove FeatherQuilld configuration (/etc/featherquilld)? (y/n): " remove_config
	if [[ "$remove_config" =~ ^[yY]$ ]]; then
		rm -rf /etc/featherquilld
	fi

	remove_data="n"
	prompt "Remove FeatherQuilld data (/var/lib/featherquilld)? (y/n): " remove_data
	if [[ "$remove_data" =~ ^[yY]$ ]]; then
		rm -rf /var/lib/featherquilld
	fi

	log_success "FeatherQuilld daemon uninstalled successfully."
}

update_featherquilld() {
	log_step "Updating FeatherQuilld daemon..."
	if ! featherquilld_is_installed; then
		log_error "FeatherQuilld is not installed. Please install it first."
		return 1
	fi

	if ! mythicalsystems_apt_supported; then
		log_error "FeatherQuilld updates are APT-only and require Debian/Ubuntu with apt-get."
		return 1
	fi

	local apt_pkg
	apt_pkg="$(featherquilld_apt_package_name)"

	# Legacy direct installs: migrate onto the APT package, then upgrade.
	if [ -z "$apt_pkg" ]; then
		log_warn "Direct binary install detected. FeatherQuilld is APT-only - migrating to the APT package..."
		DAEMON_APT_CHANNEL="stable"
		if [ "${PREFER_DEV:-no}" = "yes" ]; then
			DAEMON_APT_CHANNEL="nightly"
		fi
		if ! install_featherquilld_apt; then
			return 1
		fi
		systemctl restart featherquilld >/dev/null 2>&1 || systemctl start featherquilld >/dev/null 2>&1 || true
		log_success "FeatherQuilld migrated to APT and updated successfully."
		return 0
	fi

	log_info "Updating via APT package: ${apt_pkg}"
	if ! setup_mythicalsystems_apt_repo; then
		return 1
	fi
	if ! apt-get install --only-upgrade -y "$apt_pkg" >>"$LOG_FILE" 2>&1; then
		apt-get install -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || {
			log_error "Failed to upgrade ${apt_pkg}."
			return 1
		}
	fi
	systemctl restart featherquilld >/dev/null 2>&1 || systemctl start featherquilld >/dev/null 2>&1 || true
	log_success "FeatherQuilld daemon updated successfully (APT: ${apt_pkg})."
}

show_feathertail_menu() {
	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "FeatherTail (Proxmox Host Agent)" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}[1]${NC} ${BOLD}Install FeatherTail${NC}"
	echo -e "     ${GREEN}→ ${BOLD}APT only${NC}${GREEN} via MythicalSystems repo (stable or nightly)${NC}"
	echo -e "     ${BLUE}→ Requires Proxmox VE (${BOLD}pve-manager${NC}${BLUE}) - run on the Proxmox node${NC}"
	echo -e "     ${BLUE}→ DHCP + Proxmox API agent; installs noVNC helper assets on start${NC}"
	echo ""
	echo -e "  ${RED}${BOLD}[2]${NC} ${BOLD}Uninstall FeatherTail${NC}"
	echo -e "     ${YELLOW}⚠️  WARNING: This will remove FeatherTail and optionally its configuration${NC}"
	echo ""
	echo -e "  ${YELLOW}${BOLD}[3]${NC} ${BOLD}Update FeatherTail${NC}"
	echo -e "     ${GREEN}→ ${BOLD}apt upgrade${NC}${GREEN} - supports stable ↔ nightly switches${NC}"
	echo ""
	draw_hr
}

feathertail_apt_package_name() {
	if mythicalsystems_apt_package_installed feathertail-dev; then
		echo "feathertail-dev"
	elif mythicalsystems_apt_package_installed feathertail; then
		echo "feathertail"
	else
		echo ""
	fi
}

feathertail_is_installed() {
	[ -x /usr/local/bin/feathertail ] ||
		command -v feathertail >/dev/null 2>&1 ||
		[ -n "$(feathertail_apt_package_name)" ]
}

feathertail_require_proxmox_host() {
	if [ -d /etc/pve ] && { [ -x /usr/bin/pvesh ] || [ -x /bin/pvesh ] || command -v pveversion >/dev/null 2>&1; }; then
		return 0
	fi
	if mythicalsystems_apt_supported && dpkg-query -W -f='${Status}' pve-manager 2>/dev/null | grep -q "install ok installed"; then
		return 0
	fi
	log_error "FeatherTail must be installed on a Proxmox VE node (pve-manager / /etc/pve missing)."
	log_info "Run this installer on the Proxmox host itself, not inside a guest VM."
	return 1
}

# Write / merge panel-issued FeatherTail token (+ optional bind) into feathertail.toml.
configure_feathertail_from_panel_env() {
	local cfg="/etc/feathertail/feathertail.toml"
	local token="${FP_TAIL_TOKEN:-}"
	local bind="${FP_TAIL_BIND:-0.0.0.0:8686}"

	mkdir -p /etc/feathertail /var/lib/feathertail

	if [ -z "$token" ]; then
		return 0
	fi

	if [ ! -f "$cfg" ]; then
		cat >"$cfg" <<EOF
[daemon]
name = "feathertail-proxmox"
poll_interval_secs = 15
log_level = "info"

[proxmox]
pvesh_bin = "pvesh"
pct_bin = "pct"

[api]
bind = "${bind}"

[auth]
api_token = "${token}"

[dhcp]
enabled = false
bind = "0.0.0.0:67"
server_ip = "10.0.0.1"
lease_time_secs = 86400
database_path = "/var/lib/feathertail/dhcp.sqlite3"
firewall_mode = "off"
firewall_allow_macs = []
firewall_deny_macs = []
firewall_allow_vmids = []
firewall_deny_vmids = []
EOF
	else
		if grep -qE '^[[:space:]]*api_token[[:space:]]*=' "$cfg"; then
			sed -i "s|^[[:space:]]*api_token[[:space:]]*=.*|api_token = \"${token}\"|" "$cfg"
		else
			printf '\n[auth]\napi_token = "%s"\n' "$token" >>"$cfg"
		fi
		if [ -n "${FP_TAIL_BIND:-}" ]; then
			if grep -qE '^[[:space:]]*bind[[:space:]]*=' "$cfg"; then
				# First bind= is under [api] in the packaged template.
				sed -i "0,/^[[:space:]]*bind[[:space:]]*=.*/s|^[[:space:]]*bind[[:space:]]*=.*|bind = \"${bind}\"|" "$cfg"
			fi
		fi
	fi

	log_success "FeatherTail token configured from panel (FP_TAIL_TOKEN)."
}

install_feathertail_apt() {
	local pkg="feathertail"
	if [ "${DAEMON_APT_CHANNEL:-stable}" = "nightly" ]; then
		pkg="feathertail-dev"
	fi

	if ! setup_mythicalsystems_apt_repo; then
		return 1
	fi

	systemctl stop feathertail >/dev/null 2>&1 || true
	rm -f /etc/systemd/system/feathertail.service
	systemctl daemon-reload >/dev/null 2>&1 || true

	mkdir -p /etc/feathertail /var/lib/feathertail

	log_info "Installing APT package: ${pkg}"
	if ! apt-get install -y "$pkg" >>"$LOG_FILE" 2>&1; then
		log_error "Failed to install ${pkg} from MythicalSystems APT repository."
		log_info "FeatherTail Depends on pve-manager - confirm Proxmox apt repos are enabled on this host."
		return 1
	fi

	configure_feathertail_from_panel_env

	systemctl enable feathertail >/dev/null 2>&1 || true
	systemctl restart feathertail >/dev/null 2>&1 || systemctl start feathertail >/dev/null 2>&1 || true
	log_success "Installed ${pkg} via APT."
}

install_feathertail() {
	log_step "Installing FeatherTail Proxmox host agent..."

	local skip_confirm=false
	case "$(printf '%s' "${FP_TAIL_SKIP_CONFIRM:-}" | tr '[:upper:]' '[:lower:]')" in
	1 | yes | y | true) skip_confirm=true ;;
	esac
	if [ ! -t 0 ] || [ ! -t 1 ]; then
		skip_confirm=true
	fi

	if [ "$skip_confirm" != true ]; then
		if [ -t 1 ]; then clear; fi
		print_banner
		draw_hr
		echo -e "${BOLD}${CYAN}FeatherTail Installation${NC}"
		draw_hr
		echo ""
		echo -e "${YELLOW}This must be run on the Proxmox node you want to integrate with FeatherPanel.${NC}"
		echo -e "${BLUE}Install method: ${BOLD}APT only${NC}${BLUE} (package Depends on pve-manager).${NC}"
		echo ""
		confirm_node=""
		prompt "${BOLD}Are you on the Proxmox node right now?${NC} ${BLUE}(y/n)${NC}: " confirm_node
		if [[ ! "$confirm_node" =~ ^[yY]$ ]]; then
			log_warn "Installation cancelled. Please run this on your Proxmox node when ready."
			return 0
		fi
	else
		log_info "Skipping interactive Proxmox confirm (FP_TAIL_SKIP_CONFIRM / non-interactive)."
	fi

	if ! feathertail_require_proxmox_host; then
		return 1
	fi

	# FeatherTail is APT-only (no direct GitHub binary installs).
	if ! prompt_daemon_install_method "FeatherTail" "FP_TAIL_METHOD" "FP_TAIL_CHANNEL" "apt_only"; then
		return 1
	fi

	if ! install_feathertail_apt; then
		return 1
	fi

	log_success "FeatherTail installed successfully."
	if [ -n "${FP_TAIL_TOKEN:-}" ]; then
		log_info "Panel token applied to /etc/feathertail/feathertail.toml"
	else
		log_info "Edit /etc/feathertail/feathertail.toml (set api_token), then:"
	fi
	log_info "  systemctl status feathertail"
	log_info "  journalctl -u feathertail -f"
}

uninstall_feathertail() {
	log_step "Uninstalling FeatherTail..."

	local apt_pkg
	apt_pkg="$(feathertail_apt_package_name)"

	systemctl stop feathertail >/dev/null 2>&1 || true
	systemctl disable feathertail >/dev/null 2>&1 || true

	if [ -n "$apt_pkg" ]; then
		log_info "Removing APT package: ${apt_pkg}"
		apt-get remove -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || true
		apt-get purge -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || true
	fi

	rm -f /etc/systemd/system/feathertail.service
	systemctl daemon-reload
	rm -f /usr/local/bin/feathertail

	remove_config="n"
	prompt "Remove FeatherTail configuration (/etc/feathertail)? (y/n): " remove_config
	if [[ "$remove_config" =~ ^[yY]$ ]]; then
		rm -rf /etc/feathertail
	fi

	remove_data="n"
	prompt "Remove FeatherTail data (/var/lib/feathertail)? (y/n): " remove_data
	if [[ "$remove_data" =~ ^[yY]$ ]]; then
		rm -rf /var/lib/feathertail
	fi

	log_success "FeatherTail uninstalled successfully."
}

update_feathertail() {
	log_step "Updating FeatherTail..."
	if ! feathertail_is_installed; then
		log_error "FeatherTail is not installed. Please install it first."
		return 1
	fi

	if ! mythicalsystems_apt_supported; then
		log_error "FeatherTail updates are APT-only and require Debian/Ubuntu with apt-get."
		return 1
	fi

	if ! feathertail_require_proxmox_host; then
		return 1
	fi

	local apt_pkg
	apt_pkg="$(feathertail_apt_package_name)"

	if [ -z "$apt_pkg" ]; then
		log_warn "Legacy/direct binary install detected. Migrating to the APT package..."
		DAEMON_APT_CHANNEL="stable"
		if [ "${PREFER_DEV:-no}" = "yes" ]; then
			DAEMON_APT_CHANNEL="nightly"
		fi
		if ! install_feathertail_apt; then
			return 1
		fi
		log_success "FeatherTail migrated to APT and updated successfully."
		return 0
	fi

	log_info "Updating via APT package: ${apt_pkg}"
	if ! setup_mythicalsystems_apt_repo; then
		return 1
	fi
	if ! apt-get install --only-upgrade -y "$apt_pkg" >>"$LOG_FILE" 2>&1; then
		apt-get install -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || {
			log_error "Failed to upgrade ${apt_pkg}."
			return 1
		}
	fi
	systemctl restart feathertail >/dev/null 2>&1 || systemctl start feathertail >/dev/null 2>&1 || true
	log_success "FeatherTail updated successfully (APT: ${apt_pkg})."
}

# CLI installation functions
feathercli_apt_package_name() {
	if mythicalsystems_apt_package_installed feathercli-dev; then
		echo "feathercli-dev"
	elif mythicalsystems_apt_package_installed feathercli; then
		echo "feathercli"
	else
		echo ""
	fi
}

install_feathercli_apt() {
	local pkg="feathercli"
	if [ "${DAEMON_APT_CHANNEL:-stable}" = "nightly" ]; then
		pkg="feathercli-dev"
	fi

	if ! setup_mythicalsystems_apt_repo; then
		return 1
	fi

	log_info "Installing APT package: ${pkg}"
	if ! apt-get install -y "$pkg" >>"$LOG_FILE" 2>&1; then
		log_error "Failed to install ${pkg} from MythicalSystems APT repository."
		return 1
	fi

	log_success "Installed ${pkg} via APT."
}

install_feathercli_direct() {
	local release="latest/download" name="feathercli"
	if [ "${1:-stable}" = "nightly" ]; then
		release="download/featherpanel-nightly"
		name="feathercli-dev"
	fi
	log_step "Installing FeatherPanel CLI from GitHub release..."

	ARCH=$(uname -m)
	case "$ARCH" in
	x86_64)
		ARCH_NAME="x64"
		;;
	aarch64 | arm64)
		ARCH_NAME="arm64"
		;;
	armv7l | armv6l)
		ARCH_NAME="arm"
		;;
	*)
		log_error "Unsupported architecture: $ARCH"
		log_info "FeatherPanel CLI supports x64, arm64, and arm only."
		return 1
		;;
	esac

	log_info "Detected architecture: $ARCH ($ARCH_NAME)"

	local binary_name="feathercli-linux-${ARCH_NAME}"
	local url="https://github.com/mythicalltd/featherpanel/releases/${release}/${binary_name}"
	local target="/usr/local/bin/${name}"

	log_info "Downloading: ${binary_name} (${name})"
	if ! (
		tmp_binary="$(mktemp "${target}.XXXXXX")" || exit 1
		trap 'rm -f -- "$tmp_binary"' EXIT
		curl -fL -o "$tmp_binary" "$url" &&
			file -b "$tmp_binary" | grep -q '^ELF ' &&
			chmod 0755 "$tmp_binary" &&
			mv -fT -- "$tmp_binary" "$target"
	) >>"$LOG_FILE" 2>&1; then
		log_error "Failed to install the ${name} binary from GitHub. See $LOG_FILE."
		return 1
	fi
	log_success "Installed ${name} at ${target}."
}

install_feathercli() {
	log_step "Installing FeatherPanel CLI..."

	if ! prompt_daemon_install_method "FeatherCli" "FP_CLI_METHOD" "FP_CLI_CHANNEL"; then
		return 1
	fi

	if [ "${DAEMON_INSTALL_METHOD:-apt}" = "apt" ]; then
		if install_feathercli_apt; then
			:
		else
			log_warn "APT install failed; falling back to GitHub release binary."
			if ! install_feathercli_direct; then
				return 1
			fi
		fi
	else
		if ! install_feathercli_direct; then
			return 1
		fi
	fi

	if command -v feathercli >/dev/null 2>&1 || [ -x /usr/local/bin/feathercli ]; then
		CLI_VERSION=$(feathercli --version 2>/dev/null || feathercli version 2>/dev/null || echo "unknown")
		log_success "FeatherPanel CLI installed successfully."
		if [ "$CLI_VERSION" != "unknown" ]; then
			log_info "Installed version: $CLI_VERSION"
		fi
		log_info "You can now use 'feathercli' command from anywhere."
		log_info "Use cases:"
		log_info "  • Migrate from Pterodactyl/Pelican to FeatherPanel"
		log_info "  • Server management via CLI using FeatherPanel API"
	else
		log_warn "CLI binary installed but may not be in PATH."
		log_info "Try running: /usr/local/bin/feathercli"
	fi
}

uninstall_feathercli() {
	log_step "Uninstalling FeatherPanel CLI..."

	local apt_pkg
	apt_pkg="$(feathercli_apt_package_name)"
	if [ -n "$apt_pkg" ]; then
		apt-get remove -y "$apt_pkg" >>"$LOG_FILE" 2>&1 || true
	fi

	if [ ! -f /usr/local/bin/feathercli ] && [ -z "$apt_pkg" ]; then
		log_warn "FeatherPanel CLI does not appear to be installed."
		return 0
	fi

	rm -f /usr/local/bin/feathercli
	log_success "FeatherPanel CLI uninstalled successfully."
}

update_feathercli() {
	log_step "Updating FeatherPanel CLI..."

	local apt_pkg
	apt_pkg="$(feathercli_apt_package_name)"

	if [ -n "$apt_pkg" ]; then
		if ! setup_mythicalsystems_apt_repo; then
			return 1
		fi
		CURRENT_VERSION=$(feathercli --version 2>/dev/null || feathercli version 2>/dev/null || echo "unknown")
		if [ "$CURRENT_VERSION" != "unknown" ]; then
			log_info "Current version: $CURRENT_VERSION"
		fi
		if apt-get install --only-upgrade -y "$apt_pkg" >>"$LOG_FILE" 2>&1; then
			NEW_VERSION=$(feathercli --version 2>/dev/null || feathercli version 2>/dev/null || echo "unknown")
			if [ "$NEW_VERSION" != "unknown" ]; then
				log_info "Updated to version: $NEW_VERSION"
			fi
			log_success "FeatherPanel CLI updated successfully via APT."
			return 0
		fi
		log_warn "APT upgrade failed; falling back to reinstall."
	fi

	if [ ! -f /usr/local/bin/feathercli ] && [ -z "$apt_pkg" ]; then
		log_error "FeatherPanel CLI is not installed. Please install it first."
		return 1
	fi

	CURRENT_VERSION=$(feathercli --version 2>/dev/null || feathercli version 2>/dev/null || echo "unknown")
	if [ "$CURRENT_VERSION" != "unknown" ]; then
		log_info "Current version: $CURRENT_VERSION"
	fi

	if install_feathercli; then
		NEW_VERSION=$(feathercli --version 2>/dev/null || feathercli version 2>/dev/null || echo "unknown")
		if [ "$NEW_VERSION" != "unknown" ]; then
			log_info "Updated to version: $NEW_VERSION"
		fi
		log_success "FeatherPanel CLI updated successfully."
	else
		log_error "Failed to update FeatherPanel CLI."
		return 1
	fi
}

# SSL Certificate functions
# Ensure certbot (+ optional nginx/apache plugin) is present without reinstalling everything.
ensure_certbot_with_proxy_plugin() {
	local proxy_type="${1:-}"

	if ! command -v certbot >/dev/null 2>&1; then
		install_certbot "$proxy_type"
		return $?
	fi

	case "$proxy_type" in
	nginx)
		if ! dpkg -l 2>/dev/null | grep -q "^ii.*python3-certbot-nginx"; then
			log_info "Installing missing Certbot Nginx plugin..."
			install_packages python3-certbot-nginx || true
		fi
		;;
	apache)
		if ! dpkg -l 2>/dev/null | grep -q "^ii.*python3-certbot-apache"; then
			log_info "Installing missing Certbot Apache plugin..."
			install_packages python3-certbot-apache || true
		fi
		;;
	esac
	return 0
}

# Restart nginx after standalone certbot. Never abort the installer on a pre-existing bad site.
restart_nginx_after_standalone() {
	log_info "Restarting Nginx..."
	local test_out rc=0
	test_out="$(nginx -t 2>&1)" || rc=$?
	if [ -n "${LOG_FILE:-}" ]; then
		printf '%s\n' "$test_out" >>"$LOG_FILE" || true
	fi

	if [ "$rc" -ne 0 ]; then
		log_warn "Nginx config is invalid; temporarily disabling FeatherPanel site so Nginx can start."
		printf '%s\n' "$test_out" >&2
		local site
		for site in \
			/etc/nginx/sites-enabled/featherpanel \
			/etc/nginx/sites-enabled/featherpanel.conf \
			/etc/nginx/sites-enabled/FeatherPanel.conf
		do
			if [ -e "$site" ]; then
				mv "$site" "${site}.bak.invalid.$(date +%Y%m%d%H%M%S)" 2>/dev/null || true
				log_warn "Disabled broken site: ${site}"
			fi
		done
		test_out="$(nginx -t 2>&1)" || rc=$?
		if [ -n "${LOG_FILE:-}" ]; then
			printf '%s\n' "$test_out" >>"$LOG_FILE" || true
		fi
	fi

	if [ "$rc" -eq 0 ]; then
		systemctl start nginx >/dev/null 2>&1 || systemctl reload nginx >/dev/null 2>&1 || true
		return 0
	fi

	log_warn "Nginx still cannot start; continuing. Reverse proxy setup will rewrite the site config next."
	printf '%s\n' "$test_out" >&2
	# Must not trip ERR trap - bare failure here previously aborted the whole install.
	systemctl start nginx >/dev/null 2>&1 || true
	return 0
}

restart_apache_after_standalone() {
	log_info "Restarting Apache..."
	systemctl start apache2 >/dev/null 2>&1 || true
	return 0
}

install_certbot() {
	local webserver_type="${1:-}" # Optional parameter: "nginx", "apache", or empty for auto-detect
	log_step "Installing Certbot..."
	log_info "Certbot has many dependencies - installation may take 5-15 minutes. Please wait..."
	log_info "To monitor progress in another terminal: tail -f $LOG_FILE"

	# Update package list (muted)
	apt-get update -qq >>"$LOG_FILE" 2>&1

	# Install base certbot (with spinner - can take several minutes)
	if ! run_with_spinner "Installing Certbot and dependencies..." "Certbot installed." true install_packages certbot; then
		return 1
	fi

	# Detect which web server plugins to install
	plugins_to_install=()

	# If webserver type was provided, use it directly
	if [ -n "$webserver_type" ]; then
		case $webserver_type in
		nginx)
			log_info "Installing Nginx plugin (based on your selection)..."
			plugins_to_install+=("python3-certbot-nginx")
			;;
		apache)
			log_info "Installing Apache plugin (based on your selection)..."
			plugins_to_install+=("python3-certbot-apache")
			;;
		esac
	else
		# Auto-detect web server
		# Check for Nginx
		if systemctl is-active --quiet nginx 2>/dev/null || systemctl is-enabled --quiet nginx 2>/dev/null || dpkg -l | grep -q "^ii.*nginx"; then
			log_info "Nginx detected, installing Nginx plugin..."
			plugins_to_install+=("python3-certbot-nginx")
		fi

		# Check for Apache
		if systemctl is-active --quiet apache2 2>/dev/null || systemctl is-enabled --quiet apache2 2>/dev/null || dpkg -l | grep -q "^ii.*apache2"; then
			log_info "Apache detected, installing Apache plugin..."
			plugins_to_install+=("python3-certbot-apache")
		fi

		# If no web server detected, ask user what they want
		if [ ${#plugins_to_install[@]} -eq 0 ]; then
			log_info "No web server detected. You can install plugins for future use."
			log_info "Which web server plugin would you like to install? (optional)"
			log_info "  [1] Nginx plugin"
			log_info "  [2] Apache plugin"
			log_info "  [3] Both plugins (Not recommended)"
			log_info "  [4] Skip plugins (standalone only)"
			plugin_choice=""
			prompt "${BOLD}Enter choice${NC} ${BLUE}(1/2/3/4)${NC}: " plugin_choice

			case $plugin_choice in
			1)
				plugins_to_install+=("python3-certbot-nginx")
				log_info "Installing Nginx plugin..."
				;;
			2)
				plugins_to_install+=("python3-certbot-apache")
				log_info "Installing Apache plugin..."
				;;
			3)
				plugins_to_install+=("python3-certbot-nginx" "python3-certbot-apache")
				log_info "Installing both Nginx and Apache plugins..."
				;;
			4)
				log_info "Skipping web server plugins. You can use standalone mode."
				;;
			*)
				log_warn "Invalid choice. Skipping web server plugins."
				;;
			esac
		fi
	fi

	# Install selected plugins (with spinner - can take several minutes)
	if [ ${#plugins_to_install[@]} -gt 0 ]; then
		if ! run_with_spinner "Installing web server plugin(s)..." "Web server plugins installed." true install_packages "${plugins_to_install[@]}"; then
			return 1
		fi
		log_success "Certbot installed successfully with web server plugins."
	else
		log_success "Certbot installed successfully (standalone mode available)."
	fi

	log_info "Certbot is now available for SSL certificate management."
}

create_ssl_certificate_http() {
	log_step "Creating SSL Certificate (HTTP/Standalone method)..."

	if ! command -v certbot >/dev/null 2>&1; then
		log_error "Certbot is not installed. Please install it first."
		return 1
	fi

	# Get domain from user
	local domain=""
	while [ -z "$domain" ]; do
		prompt "${BOLD}Enter domain name${NC} ${BLUE}(e.g., panel.example.com)${NC}: " domain
	done

	# Get public IP addresses for DNS guidance
	log_info "Detecting your server's public IP addresses..."
	detect_public_ips

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	show_dns_setup_instructions "$domain"
	prompt "${BOLD}Press Enter when you have created the DNS records${NC} ${BLUE}(and waited for propagation)${NC}: " ready_to_continue

	log_info "This will be the main domain for your Panel (not a subdirectory like /panel)."

	# Check if web server is running
	local webserver=""
	if systemctl is-active --quiet nginx; then
		webserver="nginx"
	elif systemctl is-active --quiet apache2; then
		webserver="apache"
	else
		webserver="standalone"
	fi

	log_info "Detected web server: $webserver"

	# Create certificate based on detected web server
	case $webserver in
	nginx)
		# Check if Nginx plugin is available
		if dpkg -l | grep -q "^ii.*python3-certbot-nginx"; then
			log_info "Using Nginx plugin for certificate creation..."
			certbot certonly --nginx -d "$domain" --non-interactive --agree-tos --email admin@"$domain" || {
				log_error "Failed to create certificate with Nginx plugin"
				return 1
			}
		else
			log_warn "Nginx plugin not installed. Falling back to standalone method."
			log_info "Stopping Nginx temporarily to free port 80..."
			systemctl stop nginx || true
			certbot certonly --standalone -d "$domain" --non-interactive --agree-tos --email admin@"$domain" || {
				log_error "Failed to create certificate with standalone method"
				restart_nginx_after_standalone
				return 1
			}
			restart_nginx_after_standalone
		fi
		;;
	apache)
		# Check if Apache plugin is available
		if dpkg -l | grep -q "^ii.*python3-certbot-apache"; then
			log_info "Using Apache plugin for certificate creation..."
			certbot certonly --apache -d "$domain" --non-interactive --agree-tos --email admin@"$domain" || {
				log_error "Failed to create certificate with Apache plugin"
				return 1
			}
		else
			log_warn "Apache plugin not installed. Falling back to standalone method."
			log_info "Stopping Apache temporarily to free port 80..."
			systemctl stop apache2 || true
			certbot certonly --standalone -d "$domain" --non-interactive --agree-tos --email admin@"$domain" || {
				log_error "Failed to create certificate with standalone method"
				restart_apache_after_standalone
				return 1
			}
			restart_apache_after_standalone
		fi
		;;
	standalone)
		log_info "Using standalone method for certificate creation..."
		log_warn "Make sure port 80 is not in use by other services."
		certbot certonly --standalone -d "$domain" --non-interactive --agree-tos --email admin@"$domain" || {
			log_error "Failed to create certificate with standalone method"
			return 1
		}
		;;
	esac

	log_success "SSL certificate created successfully for $domain"
	log_info "Certificate location: /etc/letsencrypt/live/$domain/"

	# Check if reverse proxy is already configured for this domain
	local config_updated=false
	if [ -f /etc/nginx/sites-enabled/featherpanel ] && grep -q "$domain" /etc/nginx/sites-enabled/featherpanel 2>/dev/null; then
		log_info "Updating existing Nginx configuration to use SSL..."
		if render_reverse_proxy_template ".github/docker/ssl/nginx.conf" "$domain" /etc/nginx/sites-available/featherpanel &&
			nginx -t >>"$LOG_FILE" 2>&1; then
			systemctl reload nginx 2>&1 | tee -a "$LOG_FILE" >/dev/null
			log_success "Nginx SSL configuration updated and reloaded successfully"
			config_updated=true
		else
			log_error "Nginx configuration test failed. Check $LOG_FILE for details."
		fi
	elif [ -f /etc/apache2/sites-enabled/featherpanel.conf ] && grep -q "$domain" /etc/apache2/sites-enabled/featherpanel.conf 2>/dev/null; then
		log_info "Updating existing Apache configuration to use SSL..."
		if render_reverse_proxy_template ".github/docker/ssl/apache2.conf" "$domain" /etc/apache2/sites-available/featherpanel.conf &&
			apache2ctl configtest >>"$LOG_FILE" 2>&1; then
			systemctl reload apache2 2>&1 | tee -a "$LOG_FILE" >/dev/null
			log_success "Apache SSL configuration updated and reloaded successfully"
			config_updated=true
		else
			log_error "Apache configuration test failed. Check $LOG_FILE for details."
		fi
	fi

	# If no existing config was updated, check if we should set up reverse proxy automatically
	if [ "$config_updated" = false ]; then
		# Check if nginx or apache is installed/running
		local webserver_detected=""
		if command -v nginx >/dev/null 2>&1 || systemctl is-active --quiet nginx 2>/dev/null; then
			webserver_detected="nginx"
		elif command -v apache2 >/dev/null 2>&1 || systemctl is-active --quiet apache2 2>/dev/null; then
			webserver_detected="apache"
		fi

		if [ -n "$webserver_detected" ]; then
			if [ -t 1 ]; then clear; fi
			print_banner
			draw_hr
			echo -e "${BOLD}${YELLOW}Reverse Proxy Configuration${NC}"
			draw_hr
			echo -e "${BLUE}A web server ($webserver_detected) is detected but not configured for FeatherPanel.${NC}"
			echo -e "${BLUE}Would you like to automatically configure it with SSL for this domain?${NC}"
			setup_reverse_proxy="n"
			prompt "${BOLD}Configure $webserver_detected with SSL now?${NC} ${BLUE}(y/n, default: n)${NC}: " setup_reverse_proxy

			if [[ "$setup_reverse_proxy" =~ ^[yY]$ ]]; then
				if [ "$webserver_detected" = "nginx" ]; then
					if setup_nginx_reverse_proxy "$domain" "true"; then
						log_success "Nginx reverse proxy configured with SSL for $domain"
						config_updated=true
					fi
				elif [ "$webserver_detected" = "apache" ]; then
					if setup_apache_reverse_proxy "$domain" "true"; then
						log_success "Apache reverse proxy configured with SSL for $domain"
						config_updated=true
					fi
				fi
			fi
		fi

		if [ "$config_updated" = false ]; then
			local panel_port
			panel_port=$(get_panel_port)
			draw_hr
			log_warn "Reverse proxy not automatically configured."
			log_info "To configure your web server manually:"
			log_info "  - Certificate: /etc/letsencrypt/live/$domain/fullchain.pem"
			log_info "  - Private Key: /etc/letsencrypt/live/$domain/privkey.pem"
			log_info "  - Configure your web server to proxy to http://localhost:${panel_port}"
			draw_hr
		fi
	fi
}

create_ssl_certificate_dns() {
	log_step "Creating SSL Certificate (DNS challenge method)..."

	if ! command -v certbot >/dev/null 2>&1; then
		log_error "Certbot is not installed. Please install it first."
		return 1
	fi

	# Get domain from user
	local domain=""
	while [ -z "$domain" ]; do
		prompt "${BOLD}Enter domain name${NC} ${BLUE}(e.g., panel.example.com)${NC}: " domain
	done

	# Get public IP addresses for DNS guidance
	log_info "Detecting your server's public IP addresses..."
	detect_public_ips

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	show_dns_setup_instructions "$domain"
	prompt "${BOLD}Press Enter when you have created the DNS records${NC} ${BLUE}(and waited for propagation)${NC}: " ready_to_continue

	log_info "This will be the main domain for your Panel (not a subdirectory like /panel)."

	log_info "Using DNS challenge method for certificate creation..."
	log_warn "This method requires you to manually create TXT DNS records."
	log_info "Certbot will pause and wait for you to create the DNS record."

	log_info "Press Enter to continue when you're ready to start the DNS challenge..."
	read -r

	# Run certbot in interactive mode for DNS challenge
	certbot -d "$domain" --manual --preferred-challenges dns certonly --agree-tos --email admin@"$domain" || {
		log_error "Failed to create certificate with DNS challenge"
		return 1
	}

	log_success "SSL certificate created successfully for $domain"
	log_info "Certificate location: /etc/letsencrypt/live/$domain/"

	# Check if reverse proxy is already configured for this domain
	local config_updated=false
	if [ -f /etc/nginx/sites-enabled/featherpanel ] && grep -q "$domain" /etc/nginx/sites-enabled/featherpanel 2>/dev/null; then
		log_info "Updating existing Nginx configuration to use SSL..."
		if render_reverse_proxy_template ".github/docker/ssl/nginx.conf" "$domain" /etc/nginx/sites-available/featherpanel &&
			nginx -t >>"$LOG_FILE" 2>&1; then
			systemctl reload nginx 2>&1 | tee -a "$LOG_FILE" >/dev/null
			log_success "Nginx SSL configuration updated and reloaded successfully"
			config_updated=true
		else
			log_error "Nginx configuration test failed. Check $LOG_FILE for details."
		fi
	elif [ -f /etc/apache2/sites-enabled/featherpanel.conf ] && grep -q "$domain" /etc/apache2/sites-enabled/featherpanel.conf 2>/dev/null; then
		log_info "Updating existing Apache configuration to use SSL..."
		if render_reverse_proxy_template ".github/docker/ssl/apache2.conf" "$domain" /etc/apache2/sites-available/featherpanel.conf &&
			apache2ctl configtest >>"$LOG_FILE" 2>&1; then
			systemctl reload apache2 2>&1 | tee -a "$LOG_FILE" >/dev/null
			log_success "Apache SSL configuration updated and reloaded successfully"
			config_updated=true
		else
			log_error "Apache configuration test failed. Check $LOG_FILE for details."
		fi
	fi

	# If no existing config was updated, check if we should set up reverse proxy automatically
	if [ "$config_updated" = false ]; then
		# Check if nginx or apache is installed/running
		local webserver_detected=""
		if command -v nginx >/dev/null 2>&1 || systemctl is-active --quiet nginx 2>/dev/null; then
			webserver_detected="nginx"
		elif command -v apache2 >/dev/null 2>&1 || systemctl is-active --quiet apache2 2>/dev/null; then
			webserver_detected="apache"
		fi

		if [ -n "$webserver_detected" ]; then
			if [ -t 1 ]; then clear; fi
			print_banner
			draw_hr
			echo -e "${BOLD}${YELLOW}Reverse Proxy Configuration${NC}"
			draw_hr
			echo -e "${BLUE}A web server ($webserver_detected) is detected but not configured for FeatherPanel.${NC}"
			echo -e "${BLUE}Would you like to automatically configure it with SSL for this domain?${NC}"
			setup_reverse_proxy="n"
			prompt "${BOLD}Configure $webserver_detected with SSL now?${NC} ${BLUE}(y/n, default: n)${NC}: " setup_reverse_proxy

			if [[ "$setup_reverse_proxy" =~ ^[yY]$ ]]; then
				if [ "$webserver_detected" = "nginx" ]; then
					if setup_nginx_reverse_proxy "$domain" "true"; then
						log_success "Nginx reverse proxy configured with SSL for $domain"
						config_updated=true
					fi
				elif [ "$webserver_detected" = "apache" ]; then
					if setup_apache_reverse_proxy "$domain" "true"; then
						log_success "Apache reverse proxy configured with SSL for $domain"
						config_updated=true
					fi
				fi
			fi
		fi

		if [ "$config_updated" = false ]; then
			local panel_port
			panel_port=$(get_panel_port)
			draw_hr
			log_warn "Reverse proxy not automatically configured."
			log_info "To configure your web server manually:"
			log_info "  - Certificate: /etc/letsencrypt/live/$domain/fullchain.pem"
			log_info "  - Private Key: /etc/letsencrypt/live/$domain/privkey.pem"
			log_info "  - Configure your web server to proxy to http://localhost:${panel_port}"
			draw_hr
		fi
	fi
}

create_wings_ssl_certificate() {
	log_step "Creating SSL Certificate for Wings (DNS challenge method)..."

	if ! command -v certbot >/dev/null 2>&1; then
		log_info "Certbot is not installed. Installing Certbot (standalone mode) for Wings..."
		log_info "Certbot has many dependencies - installation may take 5-15 minutes. Please wait..."
		apt-get update -qq >>"$LOG_FILE" 2>&1
		if ! run_with_spinner "Installing Certbot and dependencies..." "Certbot installed." true install_packages certbot; then
			return 1
		fi
		log_success "Certbot installed successfully for Wings SSL certificates."
	fi

	# Get domain from user
	local domain=""
	while [ -z "$domain" ]; do
		prompt "${BOLD}Enter Wings domain name${NC} ${BLUE}(e.g., node.example.com)${NC}: " domain
	done

	# Get public IP addresses for DNS guidance
	log_info "Detecting your server's public IP addresses..."
	detect_public_ips

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	show_dns_setup_instructions "$domain"
	prompt "${BOLD}Press Enter when you have created the DNS records${NC} ${BLUE}(and waited for propagation)${NC}: " ready_to_continue

	log_info "Creating SSL certificate for Wings daemon..."
	log_info "Wings requires SSL certificates for secure communication with the panel."
	log_info "This will be the main domain for your Wings node (not a subdirectory)."

	draw_hr
	echo -e "${BOLD}Choose certificate challenge method:${NC}"
	echo -e "  ${GREEN}[1]${NC} ${BOLD}HTTP Challenge${NC} ${BLUE}(Standalone - requires port 80)${NC}"
	echo -e "  ${YELLOW}[2]${NC} ${BOLD}DNS Challenge${NC} ${BLUE}(Manual TXT record)${NC}"
	draw_hr
	challenge_method=""
	prompt "${BOLD}Enter choice${NC} ${BLUE}(1/2)${NC}: " challenge_method

	case $challenge_method in
	1)
		log_info "Using HTTP challenge (standalone mode)..."

		# Check if any web server is running on port 80 and stop it temporarily
		local stopped_service=""
		if systemctl is-active --quiet nginx; then
			log_info "Stopping Nginx temporarily to free port 80..."
			systemctl stop nginx
			stopped_service="nginx"
		elif systemctl is-active --quiet apache2; then
			log_info "Stopping Apache temporarily to free port 80..."
			systemctl stop apache2
			stopped_service="apache2"
		fi

		certbot certonly --standalone -d "$domain" --non-interactive --agree-tos --email admin@"$domain" || {
			log_error "Failed to create certificate with HTTP challenge"
			# Restart the web server if we stopped it
			if [ -n "$stopped_service" ]; then
				log_info "Restarting $stopped_service..."
				systemctl start "$stopped_service"
			fi
			return 1
		}

		# Restart the web server if we stopped it
		if [ -n "$stopped_service" ]; then
			log_info "Restarting $stopped_service..."
			systemctl start "$stopped_service"
		fi
		;;
	2)
		log_info "Using DNS challenge method..."
		log_warn "This method requires you to manually create TXT DNS records."
		log_info "Certbot will pause and wait for you to create the DNS record."
		log_info "Press Enter to continue when you're ready to start the DNS challenge..."
		read -r

		certbot -d "$domain" --manual --preferred-challenges dns certonly --agree-tos --email admin@"$domain" || {
			log_error "Failed to create certificate with DNS challenge"
			return 1
		}
		;;
	*)
		log_error "Invalid choice. Please select 1 or 2."
		return 1
		;;
	esac

	# Set proper permissions for FeatherWings (running as root)
	chown -R root:root /etc/letsencrypt/live/"$domain" 2>/dev/null || true
	chown -R root:root /etc/letsencrypt/archive/"$domain" 2>/dev/null || true

	log_success "SSL certificate created successfully for FeatherWings ($domain)"
	log_info "Certificate location: /etc/letsencrypt/live/$domain/"
	log_info "No Apache or Nginx setup is required for Wings certificate creation."
	log_info "You can now configure FeatherWings to use these certificates in /etc/featherpanel/config.yml"
	log_info "Certificate paths:"
	log_info "  - Certificate: /etc/letsencrypt/live/$domain/fullchain.pem"
	log_info "  - Private Key: /etc/letsencrypt/live/$domain/privkey.pem"
}

setup_ssl_auto_renewal() {
	log_step "Setting up SSL certificate auto-renewal..."

	if ! command -v certbot >/dev/null 2>&1; then
		log_error "Certbot is not installed. Please install it first."
		return 1
	fi

	# Get web server type for restart command
	local restart_command=""
	if systemctl is-active --quiet nginx; then
		restart_command="systemctl restart nginx"
	elif systemctl is-active --quiet apache2; then
		restart_command="systemctl restart apache2"
	elif systemctl is-active --quiet featherwings; then
		restart_command="systemctl restart featherwings"
	else
		restart_command="systemctl reload-or-restart nginx"
	fi

	log_info "Detected service for restart: $restart_command"

	# Add cron job for auto-renewal
	local cron_job="0 23 * * * certbot renew --quiet --deploy-hook \"$restart_command\""

	# Check if cron job already exists
	if crontab -l 2>/dev/null | grep -q "certbot renew"; then
		log_warn "SSL auto-renewal cron job already exists."
		echo "Current cron jobs:"
		crontab -l 2>/dev/null | grep "certbot renew"
		update_cron=""
		prompt "Do you want to update the existing cron job? (y/n): " update_cron
		if [[ "$update_cron" =~ ^[yY]$ ]]; then
			# Remove old certbot cron jobs
			crontab -l 2>/dev/null | grep -v "certbot renew" | crontab -
			# Add new one
			(
				crontab -l 2>/dev/null
				echo "$cron_job"
			) | crontab -
			log_success "SSL auto-renewal cron job updated."
		fi
	else
		# Add new cron job
		(
			crontab -l 2>/dev/null
			echo "$cron_job"
		) | crontab -
		log_success "SSL auto-renewal cron job added."
	fi

	log_info "Certificates will be checked for renewal daily at 23:00 (11 PM)"
	log_info "If renewed, the following command will be executed: $restart_command"
}

find_featherpanel_nginx_site() {
	local candidate
	for candidate in \
		/etc/nginx/sites-available/featherpanel \
		/etc/nginx/sites-available/featherpanel.conf \
		/etc/nginx/sites-available/FeatherPanel.conf \
		/etc/nginx/sites-enabled/featherpanel \
		/etc/nginx/sites-enabled/featherpanel.conf \
		/etc/nginx/sites-enabled/FeatherPanel.conf
	do
		# Resolve symlinks so we patch the real file nginx loads.
		if [ -e "$candidate" ]; then
			readlink -f "$candidate" 2>/dev/null || printf '%s\n' "$candidate"
			return 0
		fi
	done
	return 1
}

# Next.js emits large Link preload headers; nginx defaults (4k/8k) cause 502s.
# Returns 0 when buffers are present, skipped, or newly patched.
# Returns 1 only when a patch was applied and nginx -t rejected it.
ensure_nginx_proxy_buffers() {
	local site_file=""
	site_file="$(find_featherpanel_nginx_site || true)"

	if [ -z "$site_file" ] || [ ! -f "$site_file" ]; then
		log_info "No FeatherPanel Nginx site found; skipping proxy buffer patch."
		return 0
	fi

	log_info "Using Nginx site: ${site_file}"

	if grep -Eq '[[:space:]]proxy_buffer_size[[:space:]]+' "$site_file"; then
		log_success "Nginx proxy_buffer_size already present in ${site_file}"
		return 0
	fi

	if ! grep -Eq 'proxy_pass[[:space:]]+http://(127\.0\.0\.1|localhost)(:[0-9]+)?/?' "$site_file" &&
		! grep -Eq 'proxy_buffering[[:space:]]+off' "$site_file"; then
		log_warn "Nginx site ${site_file} has no panel reverse-proxy location to patch."
		log_info "Use option 1 to reapply the Docker Nginx reverse proxy template."
		return 0
	fi

	local tmp nginx_test_out nginx_test_rc=0
	tmp="$(mktemp)"
	# Insert once before the first panel proxy_pass / proxy_buffering off.
	# Match 127.0.0.1 and localhost on any port (4831, custom panel port, 3000, etc.).
	awk '
		BEGIN { done = 0 }
		!done && $0 ~ /proxy_pass[[:space:]]+http:\/\/(127\.0\.0\.1|localhost)(:[0-9]+)?\/?/ {
			match($0, /^[[:space:]]*/)
			indent = substr($0, RSTART, RLENGTH)
			if (indent == "") indent = "        "
			print indent "# Next.js Link preload headers exceed default upstream header buffer"
			print indent "proxy_buffer_size 128k;"
			print indent "proxy_buffers 4 256k;"
			print indent "proxy_busy_buffers_size 256k;"
			done = 1
		}
		!done && $0 ~ /proxy_buffering[[:space:]]+off;/ {
			match($0, /^[[:space:]]*/)
			indent = substr($0, RSTART, RLENGTH)
			if (indent == "") indent = "        "
			print indent "# Next.js Link preload headers exceed default upstream header buffer"
			print indent "proxy_buffer_size 128k;"
			print indent "proxy_buffers 4 256k;"
			print indent "proxy_busy_buffers_size 256k;"
			done = 1
		}
		{ print }
	' "$site_file" >"$tmp"

	if ! grep -Eq '[[:space:]]proxy_buffer_size[[:space:]]+' "$tmp"; then
		rm -f "$tmp"
		log_warn "Could not locate an insertion point in ${site_file}."
		return 0
	fi

	cp "$site_file" "${site_file}.bak.pre-proxy-buffers"
	# Write in-place so symlinks keep pointing at the real site file.
	cat "$tmp" >"$site_file"
	rm -f "$tmp"

	# Avoid `nginx -t | tee` under pipefail - tee/log failures must not undo a good patch.
	nginx_test_out="$(nginx -t 2>&1)" || nginx_test_rc=$?
	if [ -n "${LOG_FILE:-}" ]; then
		printf '%s\n' "$nginx_test_out" >>"$LOG_FILE" || true
	fi

	if [ "$nginx_test_rc" -eq 0 ]; then
		systemctl reload nginx >/dev/null 2>&1 || true
		log_success "Nginx proxy buffers updated for large Next.js response headers"
		return 0
	fi

	log_warn "Nginx proxy buffer patch failed validation; restoring previous config"
	printf '%s\n' "$nginx_test_out" >&2
	mv "${site_file}.bak.pre-proxy-buffers" "$site_file"
	return 1
}

# Render a reverse-proxy template, preferring the local panel checkout over GitHub.
render_reverse_proxy_template() {
	local relative_path="$1"
	local domain="$2"
	local dest="$3"
	local local_file="/var/www/featherpanel/${relative_path}"
	local remote_url="https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/refs/heads/main/${relative_path}"
	local tmp

	if [ -z "$domain" ]; then
		log_error "Cannot render reverse proxy template: domain is empty."
		return 1
	fi

	tmp="$(mktemp)"
	if [ -f "$local_file" ]; then
		log_info "Using local template: ${local_file}"
		cp "$local_file" "$tmp"
	else
		log_info "Downloading template: ${remote_url}"
		if ! curl -fsSL "$remote_url" -o "$tmp"; then
			rm -f "$tmp"
			log_error "Failed to download reverse proxy template."
			return 1
		fi
	fi

	# Escape sed replacement specials in domain (& and \)
	local domain_escaped
	domain_escaped="$(printf '%s' "$domain" | sed -e 's/[&\\]/\\&/g')"
	sed "s/your-domain.com/${domain_escaped}/g" "$tmp" >"$dest"
	rm -f "$tmp"

	# Drop IPv6 listen lines when the host has no IPv6 stack (nginx -t would fail).
	if [ ! -f /proc/net/if_inet6 ]; then
		sed -i '/listen[[:space:]]*\[::\]/d' "$dest"
		log_info "IPv6 not available on this host; removed [::] listen directives."
	fi

	if grep -Eq 'server_name[[:space:]]*;|/etc/letsencrypt/live//' "$dest"; then
		log_error "Rendered reverse proxy config still has an empty domain; aborting."
		return 1
	fi
	return 0
}

setup_nginx_reverse_proxy() {
	local domain="$1"
	local has_ssl="$2"
	local nginx_test_out nginx_test_rc=0

	domain="$(printf '%s' "$domain" | tr -d '[:space:]')"
	if [ -z "$domain" ]; then
		log_error "Nginx reverse proxy setup requires a non-empty domain."
		return 1
	fi

	install_packages nginx
	systemctl enable nginx 2>&1 | tee -a "$LOG_FILE" >/dev/null || true
	systemctl start nginx 2>&1 | tee -a "$LOG_FILE" >/dev/null || true

	# Create config directory if it doesn't exist
	mkdir -p /etc/nginx/sites-available
	mkdir -p /etc/nginx/sites-enabled

	# Download/customize nginx config
	if [ "$has_ssl" = "true" ]; then
		log_info "Installing SSL-enabled Nginx configuration for ${domain}..."
		if ! render_reverse_proxy_template ".github/docker/ssl/nginx.conf" "$domain" /etc/nginx/sites-available/featherpanel; then
			return 1
		fi
	else
		log_info "Installing HTTP-only Nginx configuration for ${domain}..."
		if ! render_reverse_proxy_template ".github/docker/plaintext/nginx.conf" "$domain" /etc/nginx/sites-available/featherpanel; then
			return 1
		fi
	fi

	# Enable the site
	ln -sf /etc/nginx/sites-available/featherpanel /etc/nginx/sites-enabled/featherpanel
	# Remove legacy filename if present so only one FeatherPanel site is active
	if [ -f /etc/nginx/sites-enabled/featherpanel.conf ] && [ ! -L /etc/nginx/sites-enabled/featherpanel.conf ]; then
		log_warn "Found legacy /etc/nginx/sites-enabled/featherpanel.conf - disabling it to avoid duplicate servers."
		mv /etc/nginx/sites-enabled/featherpanel.conf "/etc/nginx/sites-enabled/featherpanel.conf.bak.$(date +%Y%m%d%H%M%S)"
	elif [ -L /etc/nginx/sites-enabled/featherpanel.conf ]; then
		rm -f /etc/nginx/sites-enabled/featherpanel.conf
	fi

	# Older upstream templates may omit this; ensure it's present after install
	ensure_nginx_proxy_buffers

	nginx_test_out="$(nginx -t 2>&1)" || nginx_test_rc=$?
	if [ -n "${LOG_FILE:-}" ]; then
		printf '%s\n' "$nginx_test_out" >>"$LOG_FILE" || true
	fi
	if [ "$nginx_test_rc" -eq 0 ]; then
		log_success "Nginx configuration is valid"
		# Prefer reload; if nginx was stopped (e.g. standalone certbot), start it.
		if systemctl is-active --quiet nginx; then
			if ! run_with_spinner "Reloading Nginx" "Nginx reloaded." systemctl reload nginx; then
				return 1
			fi
		else
			if ! run_with_spinner "Starting Nginx" "Nginx started." systemctl start nginx; then
				return 1
			fi
		fi
	else
		log_error "Nginx configuration test failed"
		printf '%s\n' "$nginx_test_out" >&2
		return 1
	fi
}

setup_apache_reverse_proxy() {
	local domain="$1"
	local has_ssl="$2"

	domain="$(printf '%s' "$domain" | tr -d '[:space:]')"
	if [ -z "$domain" ]; then
		log_error "Apache reverse proxy setup requires a non-empty domain."
		return 1
	fi

	install_packages apache2
	systemctl enable apache2 2>&1 | tee -a "$LOG_FILE" >/dev/null || true
	systemctl start apache2 2>&1 | tee -a "$LOG_FILE" >/dev/null || true

	# Enable required Apache modules
	log_info "Enabling required Apache modules..."
	a2enmod ssl proxy proxy_http proxy_wstunnel rewrite 2>&1 | tee -a "$LOG_FILE" >/dev/null || true

	# Create config directory if it doesn't exist
	mkdir -p /etc/apache2/sites-available

	# Download/customize apache config
	if [ "$has_ssl" = "true" ]; then
		log_info "Installing SSL-enabled Apache configuration for ${domain}..."
		if ! render_reverse_proxy_template ".github/docker/ssl/apache2.conf" "$domain" /etc/apache2/sites-available/featherpanel.conf; then
			return 1
		fi
	else
		log_info "Installing HTTP-only Apache configuration for ${domain}..."
		if ! render_reverse_proxy_template ".github/docker/plaintext/apache2.conf" "$domain" /etc/apache2/sites-available/featherpanel.conf; then
			return 1
		fi
	fi

	# Enable the site
	a2ensite featherpanel 2>&1 | tee -a "$LOG_FILE" >/dev/null || true

	# Test apache configuration
	if apache2ctl configtest 2>&1 | tee -a "$LOG_FILE" >/dev/null; then
		log_success "Apache configuration is valid"
		if ! run_with_spinner "Reloading Apache" "Apache reloaded." systemctl reload apache2; then
			return 1
		fi
	else
		log_error "Apache configuration test failed"
		return 1
	fi
}

install_acme_sh() {
	log_step "Installing acme.sh (Advanced SSL certificate tool)..."

	# Install acme.sh
	curl https://get.acme.sh | sh -s email=admin@example.com || {
		log_error "Failed to install acme.sh"
		return 1
	}

	# Source acme.sh for current session
	# shellcheck disable=SC1090
	source ~/.bashrc

	log_success "acme.sh installed successfully."
	log_info "acme.sh is now available for advanced SSL certificate management."
	log_info "For Cloudflare DNS challenge, use: acme.sh --issue --dns dns_cf -d yourdomain.com"
	log_info "For more information, visit: https://github.com/acmesh-official/acme.sh"
}

install_featherpanel_command() {
	log_step "Installing global 'featherpanel' command..."

	# Create the featherpanel command script
	cat <<'EOF' | tee /usr/local/bin/featherpanel >/dev/null
#!/bin/bash
# FeatherPanel CLI wrapper
# Executes commands for Docker or Source installs

# Handle special "run-script" command
if [ "$1" = "run-script" ]; then
    echo "Running featherpanel installer script..."
    curl -sSL https://get.featherpanel.com/stable.sh | bash
    exit $?
fi

MODE_FILE="/var/www/featherpanel/.install_mode"
PANEL_ROOT="/var/www/featherpanel"
SOURCE_ENTRYPOINT="${PANEL_ROOT}/app"
CONTAINER_NAME="featherpanel_backend"

detect_mode() {
    if [ -f "$MODE_FILE" ]; then
        local mode
        mode=$(tr -d '[:space:]' <"$MODE_FILE" | tr '[:upper:]' '[:lower:]')
        if [ "$mode" = "docker" ] || [ "$mode" = "source" ]; then
            echo "$mode"
            return 0
        fi
    fi

    if docker ps --format '{{.Names}}' 2>/dev/null | grep -q "^${CONTAINER_NAME}$"; then
        echo "docker"
        return 0
    fi

    if [ -x "$SOURCE_ENTRYPOINT" ]; then
        echo "source"
        return 0
    fi

    echo "unknown"
}

MODE="$(detect_mode)"

if [ "$MODE" = "source" ]; then
    if [ ! -x "$SOURCE_ENTRYPOINT" ]; then
        echo "Error: Source entrypoint not found or not executable at ${SOURCE_ENTRYPOINT}." >&2
        exit 1
    fi
    php "$SOURCE_ENTRYPOINT" "$@"
    exit $?
fi

# Check if container exists and is running
if [ "$MODE" != "docker" ] || ! docker ps --format '{{.Names}}' | grep -q "^${CONTAINER_NAME}$"; then
    echo "Error: FeatherPanel backend container '${CONTAINER_NAME}' is not running." >&2
    echo "Please ensure FeatherPanel is installed and running (docker or source mode)." >&2
    exit 1
fi

# Use -it if stdin is a TTY, otherwise use -i only
if [ -t 0 ]; then
    docker exec -it "${CONTAINER_NAME}" php cli "$@"
else
    docker exec -i "${CONTAINER_NAME}" php cli "$@"
fi
EOF

	# Make it executable
	chmod +x /usr/local/bin/featherpanel

	log_success "Global 'featherpanel' command installed successfully."
	log_info "You can now use 'featherpanel <command>' to run CLI commands."
	log_info "Example: featherpanel help"
}

# Detect whether FeatherPanel appears to be installed on this system
is_featherpanel_installed() {
	# Core installation directory indicators
	if [ -d /var/www/featherpanel ]; then
		if [ -f /var/www/featherpanel/docker-compose.yml ] || [ -f /var/www/featherpanel/.installed ]; then
			return 0
		fi
	fi

	# Docker containers/volumes (covers cases where .installed was removed)
	if command -v docker >/dev/null 2>&1; then
		if docker ps -a --format '{{.Names}}' 2>/dev/null | grep -q '^featherpanel_'; then
			return 0
		fi
		if docker volume ls --format '{{.Name}}' 2>/dev/null | grep -q '^featherpanel_'; then
			return 0
		fi
	fi

	return 1
}

# Remote MySQL/MariaDB host helper (for nodes / Remote Databases)
setup_remote_mysql_host() {
	print_banner
	draw_hr
	print_centered "Remote Databases - MySQL/MariaDB Helper" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${BLUE}This helper will:${NC}"
	echo -e "  ${CYAN}•${NC} Allow MySQL/MariaDB to listen on all interfaces (0.0.0.0)"
	echo -e "  ${CYAN}•${NC} Optionally open port 3306 in your firewall"
	echo -e "  ${CYAN}•${NC} Create a '${BOLD}featherworker${NC}' superuser for FeatherPanel to manage databases"
	echo ""
	echo -e "  ${YELLOW}Note:${NC} This is required if your nodes connect from other servers."
	echo ""
	draw_hr

	local proceed=""
	prompt "${BOLD}Continue with Remote Database setup now?${NC} ${BLUE}(y/n)${NC}: " proceed
	if [[ ! "$proceed" =~ ^[yY]$ ]]; then
		echo -e "${GREEN}Skipping Remote Database helper.${NC}"
		return 0
	fi

	# Detect MySQL/MariaDB service and config file
	local db_service=""
	local db_conf=""

	if systemctl list-unit-files 2>/dev/null | grep -q "^mariadb\.service"; then
		db_service="mariadb"
	elif systemctl list-unit-files 2>/dev/null | grep -q "^mysql\.service"; then
		db_service="mysql"
	fi

	if [ -z "$db_service" ]; then
		echo ""
		draw_hr
		echo -e "${YELLOW}${BOLD}MySQL/MariaDB Not Detected${NC}"
		draw_hr
		echo -e "${BLUE}MariaDB is required to configure a Remote Database host on this server.${NC}"
		echo -e "${BLUE}The installer can install MariaDB server for you now (Debian/Ubuntu).${NC}"
		echo ""
		install_mariadb_now=""
		prompt "${BOLD}Install MariaDB server now?${NC} ${BLUE}(y/n)${NC}: " install_mariadb_now
		if [[ ! "$install_mariadb_now" =~ ^[yY]$ ]]; then
			log_warn "Remote Database setup cancelled - no database server installed."
			return 1
		fi

		log_step "Installing MariaDB server (this may take a minute)..."
		if ! install_packages mariadb-server; then
			log_error "Failed to install MariaDB server. Configure it manually and re-run this helper."
			return 1
		fi

		db_service="mariadb"
	fi

	# Common config paths
	for path in \
		"/etc/mysql/mariadb.conf.d/50-server.cnf" \
		"/etc/mysql/mysql.conf.d/mysqld.cnf" \
		"/etc/mysql/my.cnf"; do
		if [ -f "$path" ]; then
			db_conf="$path"
			break
		fi
	done

	if [ -z "$db_conf" ]; then
		log_warn "Could not find MySQL/MariaDB config file automatically."
		prompt "${BOLD}Enter full path to your MySQL/MariaDB config file${NC} ${BLUE}(mysqld.cnf or 50-server.cnf)${NC}: " db_conf
		if [ -z "$db_conf" ] || [ ! -f "$db_conf" ]; then
			log_error "Config file not found: $db_conf"
			return 1
		fi
	fi

	log_info "Using database service: $db_service"
	log_info "Using config file: $db_conf"

	# Backup config
	if [ ! -f "${db_conf}.featherpanel.bak" ]; then
		cp "$db_conf" "${db_conf}.featherpanel.bak" 2>>"$LOG_FILE" || true
	fi

	log_step "Enabling remote access (bind-address = 0.0.0.0)..."

	# Ensure bind-address is 0.0.0.0 under [mysqld]
	if grep -q "bind-address" "$db_conf" 2>/dev/null; then
		sed -i 's/^[[:space:]]*bind-address.*/bind-address = 0.0.0.0/' "$db_conf"
	else
		# Append under [mysqld] section if present, otherwise at end
		if grep -q "^\[mysqld\]" "$db_conf" 2>/dev/null; then
			sed -i '/^\[mysqld\]/a bind-address = 0.0.0.0' "$db_conf"
		else
			echo -e "\n[mysqld]\nbind-address = 0.0.0.0" | tee -a "$db_conf" >/dev/null
		fi
	fi

	if systemctl restart "$db_service" 2>>"$LOG_FILE"; then
		log_success "Database service restarted with bind-address = 0.0.0.0"
	else
		log_error "Failed to restart $db_service. Check your config and logs."
		return 1
	fi

	# Open firewall port if requested
	local open_fw=""
	prompt "${BOLD}Open MySQL port 3306 in your firewall for remote access?${NC} ${BLUE}(y/n)${NC}: " open_fw
	if [[ "$open_fw" =~ ^[yY]$ ]]; then
		if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
			log_info "Allowing 3306/tcp via ufw..."
			ufw allow 3306/tcp >>"$LOG_FILE" 2>&1 || log_warn "Failed to update ufw rules for 3306"
		elif command -v firewall-cmd >/dev/null 2>&1; then
			log_info "Allowing 3306/tcp via firewalld..."
			firewall-cmd --add-service=mysql --permanent >>"$LOG_FILE" 2>&1 ||
				firewall-cmd --add-port=3306/tcp --permanent >>"$LOG_FILE" 2>&1 || true
			firewall-cmd --reload >>"$LOG_FILE" 2>&1 || true
		else
			log_warn "No supported firewall tool detected (ufw/firewalld)."
			log_info "If you use iptables or another firewall, open port 3306/tcp manually."
		fi
	else
		log_info "Leaving firewall rules unchanged. Ensure port 3306 is reachable from your nodes."
	fi

	# Prepare MySQL client command as root
	log_step "Creating 'featherworker' MySQL user for Remote Databases..."
	local MYSQL_CMD=""

	if mysql -e "SELECT 1" >/dev/null 2>&1; then
		MYSQL_CMD="mysql"
	else
		local MYSQL_ROOT_PASSWORD=""
		prompt_secret "${BOLD}Enter MySQL/MariaDB root password${NC}: " MYSQL_ROOT_PASSWORD
		MYSQL_CMD="mysql -u root -p${MYSQL_ROOT_PASSWORD}"
	fi

	# Generate strong random password (letters + digits only to avoid quoting issues)
	local FEATHERWORKER_PASS
	FEATHERWORKER_PASS=$(tr -dc 'A-Za-z0-9' </dev/urandom 2>/dev/null | head -c 32)

	# Create user and grant full privileges
	if ! $MYSQL_CMD <<EOF 2>>"$LOG_FILE"; then
CREATE USER IF NOT EXISTS 'featherworker'@'%' IDENTIFIED BY '${FEATHERWORKER_PASS}';
GRANT ALL PRIVILEGES ON *.* TO 'featherworker'@'%' WITH GRANT OPTION;
FLUSH PRIVILEGES;
EOF
		log_error "Failed to create or grant privileges to 'featherworker' user."
		log_info "Check MySQL/MariaDB logs and credentials, then try again."
		return 1
	fi

	log_success "Remote Database host configured successfully."
	echo ""
	draw_hr
	print_centered "Remote Database Credentials" "$CYAN"
	draw_hr
	echo ""
	# Try to detect a useful public IP to show instead of a placeholder
	local DB_HOST_DISPLAY="YOUR_DATABASE_SERVER_IP"
	detect_public_ips || true
	if [ -n "${PUBLIC_IPV4:-}" ]; then
		DB_HOST_DISPLAY="$PUBLIC_IPV4"
	fi
	echo -e "  ${BLUE}Host (for Panel Database Host):${NC} ${CYAN}${DB_HOST_DISPLAY}${NC}"
	echo -e "  ${BLUE}Port:${NC} ${CYAN}3306${NC}"
	echo -e "  ${BLUE}Username:${NC} ${CYAN}featherworker${NC}"
	echo -e "  ${BLUE}Password:${NC} ${CYAN}${FEATHERWORKER_PASS}${NC}"
	echo ""
	echo -e "  ${YELLOW}Important:${NC} Add this host in the Panel under ${BOLD}Admin → Database Hosts${NC}"
	echo -e "  ${YELLOW}Warning:${NC} This user has global privileges. Keep the password secret."
	echo ""
	draw_hr
}

# Backup management functions
create_backup() {
	log_step "Creating FeatherPanel backup..."

	if ! is_featherpanel_installed; then
		log_error "FeatherPanel is not installed. Nothing to backup."
		return 1
	fi

	# Check if containers are running
	if ! docker ps --format '{{.Names}}' 2>/dev/null | grep -q "featherpanel_backend\|featherpanel_mysql"; then
		log_error "FeatherPanel containers are not running. Cannot create backup."
		return 1
	fi

	# Create backup directory
	mkdir -p "$BACKUP_DIR"

	# Generate backup filename with timestamp
	BACKUP_TIMESTAMP=$(date +%Y%m%d_%H%M%S)
	BACKUP_NAME="featherpanel_backup_${BACKUP_TIMESTAMP}.tar.gz"
	BACKUP_PATH="${BACKUP_DIR}/${BACKUP_NAME}"

	log_info "Backup will be saved to: $BACKUP_PATH"

	# Create temporary directory for backup contents
	TEMP_BACKUP_DIR=$(mktemp -d)
	trap 'rm -rf "$TEMP_BACKUP_DIR"' EXIT

	log_info "Backing up Docker volumes (volume-only backup method)..."
	# Backup volumes only - this is the safest and most reliable method
	VOLUMES_DIR="${TEMP_BACKUP_DIR}/volumes"
	mkdir -p "$VOLUMES_DIR"

	# Get actual volume names from running containers (most reliable method)
	VOLUMES_FOUND=0
	declare -a ACTUAL_VOLUMES=()

	# Get volumes directly from running containers
	for container in featherpanel_mysql featherpanel_backend featherpanel_redis; do
		if docker ps --format '{{.Names}}' 2>/dev/null | grep -q "^${container}$"; then
			# Get volume names from container mounts
			while IFS= read -r volume_name; do
				if [ -n "$volume_name" ] && [[ ! " ${ACTUAL_VOLUMES[*]} " =~ ${volume_name} ]]; then
					ACTUAL_VOLUMES+=("$volume_name")
				fi
			done < <(docker inspect "$container" --format '{{range .Mounts}}{{if eq .Type "volume"}}{{.Name}}{{println}}{{end}}{{end}}' 2>/dev/null | grep -v "^$" || true)
		fi
	done

	# If no volumes found from containers, try docker volume ls with filter
	if [ ${#ACTUAL_VOLUMES[@]} -eq 0 ]; then
		log_info "Getting volumes from docker volume list..."
		while IFS= read -r volume_name; do
			if [ -n "$volume_name" ] && [[ "$volume_name" =~ ^featherpanel_ ]]; then
				if [[ ! " ${ACTUAL_VOLUMES[*]} " =~ ${volume_name} ]]; then
					ACTUAL_VOLUMES+=("$volume_name")
				fi
			fi
		done < <(docker volume ls --format "{{.Name}}" 2>/dev/null | grep "^featherpanel_" || true)
	fi

	# Fallback: Try known volume names if still nothing found
	if [ ${#ACTUAL_VOLUMES[@]} -eq 0 ]; then
		log_warn "Could not detect volumes from containers, trying known volume names..."
		ACTUAL_VOLUMES=("featherpanel_mariadb_data" "featherpanel_redis_data" "featherpanel_featherpanel_attachments" "featherpanel_featherpanel_config" "featherpanel_featherpanel_snapshots" "featherpanel_featherpanel_data")
	fi

	# Backup each volume that actually exists
	for volume in "${ACTUAL_VOLUMES[@]}"; do
		if docker volume inspect "$volume" >/dev/null 2>&1; then
			log_info "Backing up volume: $volume"
			if docker run --rm -v "$volume":/source -v "$VOLUMES_DIR":/backup alpine tar czf "/backup/${volume}.tar.gz" -C /source . 2>>"$LOG_FILE"; then
				log_success "Volume $volume backed up"
				VOLUMES_FOUND=$((VOLUMES_FOUND + 1))
			else
				log_warn "Failed to backup volume $volume"
			fi
		fi
	done

	# Check if we got the critical mariadb_data volume
	MARIADB_BACKED_UP=false
	for volume in "${ACTUAL_VOLUMES[@]}"; do
		if [[ "$volume" =~ mariadb_data ]] && docker volume inspect "$volume" >/dev/null 2>&1; then
			if [ -f "${VOLUMES_DIR}/${volume}.tar.gz" ]; then
				MARIADB_BACKED_UP=true
				break
			fi
		fi
	done

	if [ $VOLUMES_FOUND -eq 0 ]; then
		log_error "No volumes found to backup. Is FeatherPanel installed and running?"
		return 1
	fi

	if [ "$MARIADB_BACKED_UP" = false ]; then
		log_error "mariadb_data volume not found or could not be backed up. This is required for database backup."
		return 1
	fi

	log_success "Backed up $VOLUMES_FOUND volume(s) including database (mariadb_data)"

	log_info "Backing up configuration files..."
	# Backup configuration files
	CONFIG_DIR="${TEMP_BACKUP_DIR}/config"
	mkdir -p "$CONFIG_DIR"

	# Copy important config files
	if [ -f /var/www/featherpanel/docker-compose.yml ]; then
		cp /var/www/featherpanel/docker-compose.yml "$CONFIG_DIR/" 2>>"$LOG_FILE"
	fi
	if [ -f /var/www/featherpanel/.env ]; then
		cp /var/www/featherpanel/.env "$CONFIG_DIR/" 2>>"$LOG_FILE"
	fi

	# Create backup info file
	cat >"${TEMP_BACKUP_DIR}/backup_info.txt" <<EOF
FeatherPanel Backup
Created: $(date)
Backup Name: $BACKUP_NAME
Version: $(grep -oP 'image: ghcr.io/mythicalltd/featherpanel-backend:\K[^\s]+' /var/www/featherpanel/docker-compose.yml 2>/dev/null || echo "unknown")
Backup Method: Volume-only backup (safest and most reliable)
Volumes Backed Up: $VOLUMES_FOUND
Database: Backed up via mariadb_data volume (raw files)
EOF

	log_info "Compressing backup..."
	# Create compressed archive
	if tar -czf "$BACKUP_PATH" -C "$TEMP_BACKUP_DIR" . 2>>"$LOG_FILE"; then
		chmod 600 "$BACKUP_PATH"
		BACKUP_SIZE=$(du -h "$BACKUP_PATH" | cut -f1)
		log_success "Backup created successfully: $BACKUP_NAME ($BACKUP_SIZE)"
		log_info "Backup location: $BACKUP_PATH"
		return 0
	else
		log_error "Failed to create backup archive"
		return 1
	fi
}

ask_backup_before_update() {
	# Check if FeatherPanel is installed and containers are running
	if ! is_featherpanel_installed; then
		return 0 # Not installed, no backup needed
	fi

	if ! docker ps --format '{{.Names}}' 2>/dev/null | grep -q "featherpanel_backend\|featherpanel_mysql"; then
		return 0 # Containers not running, no backup needed
	fi

	# Ask user if they want to backup
	echo ""
	draw_hr
	echo -e "${BOLD}${CYAN}Update Safety${NC}"
	draw_hr
	echo -e "${BLUE}You're about to update FeatherPanel to a new version.${NC}"
	echo -e "${RED}${BOLD}Important:${NC} ${YELLOW}Plugins, themes, custom modifications, and 3rd-party modifications may be removed during update.${NC}"
	echo -e "${YELLOW}If you modified FeatherPanel code, create a backup before continuing.${NC}"
	echo -e "${YELLOW}If you have custom addons, export them before the update.${NC}"
	echo ""
	echo -e "${YELLOW}Would you like to create a backup first?${NC}"
	echo -e "${BLUE}This is recommended for safety before any update.${NC}"
	echo ""
	backup_confirm=""
	prompt "${BOLD}Create a backup before updating?${NC} ${BLUE}(y/n)${NC}: " backup_confirm

	if [[ "$backup_confirm" =~ ^[yY]$ ]]; then
		if create_backup; then
			log_success "Backup created successfully before update"
		else
			log_error "Backup creation failed"
			echo ""
			proceed_without_backup=""
			prompt "${BOLD}${YELLOW}Continue with update anyway?${NC} ${BLUE}(y/n)${NC}: " proceed_without_backup
			if [[ ! "$proceed_without_backup" =~ ^[yY]$ ]]; then
				log_info "Update cancelled by user"
				exit 0
			fi
		fi
	else
		log_info "Skipping backup and proceeding with update"
	fi
	draw_hr
	echo ""
}

list_backups() {
	log_step "Listing FeatherPanel backups..."

	if [ ! -d "$BACKUP_DIR" ]; then
		log_warn "Backup directory does not exist. No backups found."
		return 0
	fi

	mapfile -t BACKUP_FILES < <(find "$BACKUP_DIR" -name "featherpanel_backup_*.tar.gz" -type f 2>/dev/null | sort -r)

	if [ ${#BACKUP_FILES[@]} -eq 0 ]; then
		log_warn "No backups found in $BACKUP_DIR"
		return 0
	fi

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Available Backups" "$CYAN"
	draw_hr
	echo ""

	local index=1
	for backup_file in "${BACKUP_FILES[@]}"; do
		BACKUP_NAME=$(basename "$backup_file")
		BACKUP_SIZE=$(du -h "$backup_file" | cut -f1)
		BACKUP_DATE=$(stat -c %y "$backup_file" 2>/dev/null | cut -d' ' -f1,2 | cut -d'.' -f1 || echo "Unknown")

		# Extract timestamp from filename
		BACKUP_TIMESTAMP=$(echo "$BACKUP_NAME" | sed -n 's/featherpanel_backup_\(.*\)\.tar\.gz/\1/p')

		echo -e "  ${GREEN}[$index]${NC} ${BOLD}$BACKUP_NAME${NC}"
		echo -e "     ${BLUE}• Size:${NC} $BACKUP_SIZE"
		echo -e "     ${BLUE}• Date:${NC} $BACKUP_DATE"
		echo -e "     ${BLUE}• Path:${NC} $backup_file"
		echo ""
		index=$((index + 1))
	done

	draw_hr
	log_info "Total backups: ${#BACKUP_FILES[@]}"
}

restore_backup() {
	log_step "Restoring FeatherPanel from backup..."

	if ! is_featherpanel_installed; then
		log_error "FeatherPanel is not installed. Please install first before restoring."
		return 1
	fi

	# List backups and let user choose
	if [ ! -d "$BACKUP_DIR" ]; then
		log_error "Backup directory does not exist. No backups found."
		return 1
	fi

	mapfile -t BACKUP_FILES < <(find "$BACKUP_DIR" -name "featherpanel_backup_*.tar.gz" -type f 2>/dev/null | sort -r)

	if [ ${#BACKUP_FILES[@]} -eq 0 ]; then
		log_error "No backups found in $BACKUP_DIR"
		return 1
	fi

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Select Backup to Restore" "$CYAN"
	draw_hr
	echo ""

	local index=1
	declare -A BACKUP_MAP
	for backup_file in "${BACKUP_FILES[@]}"; do
		BACKUP_NAME=$(basename "$backup_file")
		BACKUP_SIZE=$(du -h "$backup_file" | cut -f1)
		BACKUP_DATE=$(stat -c %y "$backup_file" 2>/dev/null | cut -d' ' -f1,2 | cut -d'.' -f1 || echo "Unknown")

		echo -e "  ${GREEN}[$index]${NC} ${BOLD}$BACKUP_NAME${NC}"
		echo -e "     ${BLUE}• Size:${NC} $BACKUP_SIZE"
		echo -e "     ${BLUE}• Date:${NC} $BACKUP_DATE"
		echo ""
		BACKUP_MAP[$index]="$backup_file"
		index=$((index + 1))
	done

	draw_hr
	echo ""
	echo -e "${RED}${BOLD}⚠️  WARNING: Restoring will replace all current Panel data!${NC}"
	echo -e "${YELLOW}This operation will:${NC}"
	echo -e "  ${RED}•${NC} Stop all FeatherPanel containers"
	echo -e "  ${RED}•${NC} Replace database with backup data"
	echo -e "  ${RED}•${NC} Replace all volumes with backup data"
	echo -e "  ${RED}•${NC} Restart containers with restored data"
	echo ""
	draw_hr

	backup_choice=""
	while [[ ! "$backup_choice" =~ ^[0-9]+$ ]] || [ "$backup_choice" -lt 1 ] || [ "$backup_choice" -gt ${#BACKUP_FILES[@]} ]; do
		prompt "${BOLD}Select backup to restore${NC} ${BLUE}(1-${#BACKUP_FILES[@]})${NC}: " backup_choice
		if [[ ! "$backup_choice" =~ ^[0-9]+$ ]] || [ "$backup_choice" -lt 1 ] || [ "$backup_choice" -gt ${#BACKUP_FILES[@]} ]; then
			echo -e "${RED}Invalid input.${NC} Please enter a number between ${YELLOW}1${NC} and ${YELLOW}${#BACKUP_FILES[@]}${NC}."
			sleep 1
		fi
	done

	SELECTED_BACKUP="${BACKUP_MAP[$backup_choice]}"
	BACKUP_NAME=$(basename "$SELECTED_BACKUP")

	echo ""
	draw_hr
	confirm_restore=""
	prompt "${BOLD}${RED}Are you absolutely sure you want to restore from $BACKUP_NAME?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_restore
	if [ "$confirm_restore" != "yes" ]; then
		echo -e "${GREEN}Restore cancelled.${NC}"
		return 0
	fi

	log_info "Stopping FeatherPanel containers..."
	if ! run_with_spinner "Stopping containers" "Containers stopped." \
		bash -c "cd /var/www/featherpanel && docker compose down"; then
		log_error "Failed to stop containers"
		return 1
	fi

	# Create temporary directory for extraction
	TEMP_RESTORE_DIR=$(mktemp -d)
	trap 'rm -rf "$TEMP_RESTORE_DIR"' EXIT

	log_info "Extracting backup..."
	if ! tar -xzf "$SELECTED_BACKUP" -C "$TEMP_RESTORE_DIR" 2>>"$LOG_FILE"; then
		log_error "Failed to extract backup"
		return 1
	fi

	log_info "Restoring database from volumes (volume-only restore method)..."
	# Check if we have mariadb_data volume backup
	HAS_MARIADB_VOLUME=false
	MARIADB_VOLUME_FILE=""

	# Look for mariadb_data volume in backup (could be prefixed or standard name)
	if [ -d "${TEMP_RESTORE_DIR}/volumes" ]; then
		for volume_file in "${TEMP_RESTORE_DIR}/volumes"/*mariadb_data*.tar.gz; do
			if [ -f "$volume_file" ]; then
				HAS_MARIADB_VOLUME=true
				MARIADB_VOLUME_FILE="$volume_file"
				break
			fi
		done
	fi

	if [ "$HAS_MARIADB_VOLUME" = false ]; then
		log_error "No mariadb_data volume backup found. Cannot restore database."
		return 1
	fi

	log_info "Database will be restored from mariadb_data volume (raw files)"
	log_info "Note: Ensure MariaDB version matches between backup and restore for best compatibility"

	log_info "Restoring volumes..."
	# Restore volumes - mariadb_data must be restored first (before starting MySQL)
	if [ -d "${TEMP_RESTORE_DIR}/volumes" ]; then
		# Restore mariadb_data first (critical for database)
		if [ "$HAS_MARIADB_VOLUME" = true ] && [ -n "$MARIADB_VOLUME_FILE" ]; then
			VOLUME_NAME=$(basename "$MARIADB_VOLUME_FILE" .tar.gz)
			log_info "Restoring volume: $VOLUME_NAME (database will be restored from this)"

			# Remove existing volume if it exists
			docker volume rm "$VOLUME_NAME" >/dev/null 2>&1 || true

			# Create new volume and restore data
			if docker volume create "$VOLUME_NAME" >/dev/null 2>&1; then
				if docker run --rm -v "$VOLUME_NAME":/target -v "$(dirname "$MARIADB_VOLUME_FILE")":/backup alpine sh -c "cd /target && tar xzf /backup/$(basename "$MARIADB_VOLUME_FILE")" 2>>"$LOG_FILE"; then
					log_success "Volume $VOLUME_NAME restored (database restored from raw files)"
				else
					log_error "Failed to restore $VOLUME_NAME volume"
					return 1
				fi
			else
				log_error "Failed to create volume $VOLUME_NAME"
				return 1
			fi
		fi

		# Restore other volumes
		for volume_file in "${TEMP_RESTORE_DIR}/volumes"/*.tar.gz; do
			if [ -f "$volume_file" ]; then
				VOLUME_NAME=$(basename "$volume_file" .tar.gz)

				# Skip mariadb_data if we already restored it above
				if [[ "$VOLUME_NAME" =~ mariadb_data ]] && [ "$HAS_MARIADB_VOLUME" = true ]; then
					continue
				fi

				log_info "Restoring volume: $VOLUME_NAME"

				# Remove existing volume if it exists
				docker volume rm "$VOLUME_NAME" >/dev/null 2>&1 || true

				# Create new volume and restore data
				if docker volume create "$VOLUME_NAME" >/dev/null 2>&1; then
					if docker run --rm -v "$VOLUME_NAME":/target -v "$(dirname "$volume_file")":/backup alpine sh -c "cd /target && tar xzf /backup/$(basename "$volume_file")" 2>>"$LOG_FILE"; then
						log_success "Volume $VOLUME_NAME restored"
					else
						log_warn "Failed to restore volume $VOLUME_NAME"
					fi
				else
					log_warn "Failed to create volume $VOLUME_NAME"
				fi
			fi
		done
	else
		log_error "Volumes backup not found in archive"
		return 1
	fi

	log_info "Restoring configuration files..."
	# Restore config files (optional - ask user)
	if [ -d "${TEMP_RESTORE_DIR}/config" ]; then
		restore_config=""
		prompt "${BOLD}Restore configuration files (docker-compose.yml, .env)?${NC} ${BLUE}(y/n)${NC}: " restore_config
		if [[ "$restore_config" =~ ^[yY]$ ]]; then
			if [ -f "${TEMP_RESTORE_DIR}/config/docker-compose.yml" ]; then
				cp "${TEMP_RESTORE_DIR}/config/docker-compose.yml" /var/www/featherpanel/docker-compose.yml
				log_info "docker-compose.yml restored"
			fi
			if [ -f "${TEMP_RESTORE_DIR}/config/.env" ]; then
				cp "${TEMP_RESTORE_DIR}/config/.env" /var/www/featherpanel/.env
				chmod 600 /var/www/featherpanel/.env
				log_info ".env restored"
			fi
		fi
	fi

	log_info "Starting FeatherPanel containers..."
	if ! run_with_spinner "Starting containers" "Containers started." \
		bash -c "cd /var/www/featherpanel && docker compose up -d"; then
		log_error "Failed to start containers"
		return 1
	fi

	log_success "Backup restored successfully from $BACKUP_NAME"
	log_warn "Please verify that the Panel is working correctly after restoration."
	return 0
}

delete_backup() {
	log_step "Deleting FeatherPanel backup..."

	if [ ! -d "$BACKUP_DIR" ]; then
		log_error "Backup directory does not exist. No backups found."
		return 1
	fi

	mapfile -t BACKUP_FILES < <(find "$BACKUP_DIR" -name "featherpanel_backup_*.tar.gz" -type f 2>/dev/null | sort -r)

	if [ ${#BACKUP_FILES[@]} -eq 0 ]; then
		log_error "No backups found in $BACKUP_DIR"
		return 1
	fi

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Select Backup to Delete" "$CYAN"
	draw_hr
	echo ""

	local index=1
	declare -A BACKUP_MAP
	for backup_file in "${BACKUP_FILES[@]}"; do
		BACKUP_NAME=$(basename "$backup_file")
		BACKUP_SIZE=$(du -h "$backup_file" | cut -f1)
		BACKUP_DATE=$(stat -c %y "$backup_file" 2>/dev/null | cut -d' ' -f1,2 | cut -d'.' -f1 || echo "Unknown")

		echo -e "  ${GREEN}[$index]${NC} ${BOLD}$BACKUP_NAME${NC}"
		echo -e "     ${BLUE}• Size:${NC} $BACKUP_SIZE"
		echo -e "     ${BLUE}• Date:${NC} $BACKUP_DATE"
		echo ""
		BACKUP_MAP[$index]="$backup_file"
		index=$((index + 1))
	done

	draw_hr
	echo ""
	echo -e "${RED}${BOLD}⚠️  WARNING: This will permanently delete the backup file!${NC}"
	draw_hr

	backup_choice=""
	while [[ ! "$backup_choice" =~ ^[0-9]+$ ]] || [ "$backup_choice" -lt 1 ] || [ "$backup_choice" -gt ${#BACKUP_FILES[@]} ]; do
		prompt "${BOLD}Select backup to delete${NC} ${BLUE}(1-${#BACKUP_FILES[@]})${NC}: " backup_choice
		if [[ ! "$backup_choice" =~ ^[0-9]+$ ]] || [ "$backup_choice" -lt 1 ] || [ "$backup_choice" -gt ${#BACKUP_FILES[@]} ]; then
			echo -e "${RED}Invalid input.${NC} Please enter a number between ${YELLOW}1${NC} and ${YELLOW}${#BACKUP_FILES[@]}${NC}."
			sleep 1
		fi
	done

	SELECTED_BACKUP="${BACKUP_MAP[$backup_choice]}"
	BACKUP_NAME=$(basename "$SELECTED_BACKUP")

	echo ""
	draw_hr
	confirm_delete=""
	prompt "${BOLD}${RED}Are you sure you want to delete $BACKUP_NAME?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_delete
	if [ "$confirm_delete" != "yes" ]; then
		echo -e "${GREEN}Deletion cancelled.${NC}"
		return 0
	fi

	if rm -f "$SELECTED_BACKUP" 2>>"$LOG_FILE"; then
		log_success "Backup deleted: $BACKUP_NAME"
		return 0
	else
		log_error "Failed to delete backup"
		return 1
	fi
}

export_migration() {
	log_step "Creating migration package for FeatherPanel..."

	if ! is_featherpanel_installed; then
		log_error "FeatherPanel is not installed. Nothing to export."
		return 1
	fi

	# Check if containers are running
	if ! docker ps --format '{{.Names}}' 2>/dev/null | grep -q "featherpanel_backend\|featherpanel_mysql"; then
		log_error "FeatherPanel containers are not running. Cannot create migration package."
		return 1
	fi

	# Create migration directory
	MIGRATION_DIR="/var/www/featherpanel/migrations"
	mkdir -p "$MIGRATION_DIR"

	# Generate migration filename with timestamp
	MIGRATION_TIMESTAMP=$(date +%Y%m%d_%H%M%S)
	MIGRATION_NAME="featherpanel_migration_${MIGRATION_TIMESTAMP}.tar.gz"
	MIGRATION_PATH="${MIGRATION_DIR}/${MIGRATION_NAME}"

	log_info "Migration package will be saved to: $MIGRATION_PATH"

	# Create temporary directory for migration contents
	TEMP_MIGRATION_DIR=$(mktemp -d)
	trap 'rm -rf "$TEMP_MIGRATION_DIR"' EXIT

	log_info "Exporting Docker volumes (volume-only method)..."
	# Export volumes only - this is the safest and most reliable method
	VOLUMES_DIR="${TEMP_MIGRATION_DIR}/volumes"
	mkdir -p "$VOLUMES_DIR"

	# Get actual volume names from running containers (same logic as create_backup)
	VOLUMES_FOUND=0
	declare -a ACTUAL_VOLUMES=()

	# Get volumes directly from running containers
	for container in featherpanel_mysql featherpanel_backend featherpanel_redis; do
		if docker ps --format '{{.Names}}' 2>/dev/null | grep -q "^${container}$"; then
			# Get volume names from container mounts
			while IFS= read -r volume_name; do
				if [ -n "$volume_name" ] && [[ ! " ${ACTUAL_VOLUMES[*]} " =~ ${volume_name} ]]; then
					ACTUAL_VOLUMES+=("$volume_name")
				fi
			done < <(docker inspect "$container" --format '{{range .Mounts}}{{if eq .Type "volume"}}{{.Name}}{{println}}{{end}}{{end}}' 2>/dev/null | grep -v "^$" || true)
		fi
	done

	# If no volumes found from containers, try docker volume ls with filter
	if [ ${#ACTUAL_VOLUMES[@]} -eq 0 ]; then
		log_info "Getting volumes from docker volume list..."
		while IFS= read -r volume_name; do
			if [ -n "$volume_name" ] && [[ "$volume_name" =~ ^featherpanel_ ]]; then
				if [[ ! " ${ACTUAL_VOLUMES[*]} " =~ ${volume_name} ]]; then
					ACTUAL_VOLUMES+=("$volume_name")
				fi
			fi
		done < <(docker volume ls --format "{{.Name}}" 2>/dev/null | grep "^featherpanel_" || true)
	fi

	# Fallback: Try known volume names if still nothing found
	if [ ${#ACTUAL_VOLUMES[@]} -eq 0 ]; then
		log_warn "Could not detect volumes from containers, trying known volume names..."
		ACTUAL_VOLUMES=("featherpanel_mariadb_data" "featherpanel_redis_data" "featherpanel_featherpanel_attachments" "featherpanel_featherpanel_config" "featherpanel_featherpanel_snapshots")
	fi

	# Export each volume that actually exists
	for volume in "${ACTUAL_VOLUMES[@]}"; do
		if docker volume inspect "$volume" >/dev/null 2>&1; then
			log_info "Exporting volume: $volume"
			if docker run --rm -v "$volume":/source -v "$VOLUMES_DIR":/backup alpine tar czf "/backup/${volume}.tar.gz" -C /source . 2>>"$LOG_FILE"; then
				log_success "Volume $volume exported"
				VOLUMES_FOUND=$((VOLUMES_FOUND + 1))
			else
				log_warn "Failed to export volume $volume"
			fi
		fi
	done

	# Check if we got the critical mariadb_data volume
	MARIADB_EXPORTED=false
	for volume in "${ACTUAL_VOLUMES[@]}"; do
		if [[ "$volume" =~ mariadb_data ]] && docker volume inspect "$volume" >/dev/null 2>&1; then
			if [ -f "${VOLUMES_DIR}/${volume}.tar.gz" ]; then
				MARIADB_EXPORTED=true
				break
			fi
		fi
	done

	if [ $VOLUMES_FOUND -eq 0 ]; then
		log_error "No volumes found to export. Is FeatherPanel installed and running?"
		return 1
	fi

	if [ "$MARIADB_EXPORTED" = false ]; then
		log_error "mariadb_data volume not found or could not be exported. This is required for database migration."
		return 1
	fi

	log_success "Exported $VOLUMES_FOUND volume(s) including database (mariadb_data)"

	log_info "Exporting configuration files..."
	# Export configuration files
	CONFIG_DIR="${TEMP_MIGRATION_DIR}/config"
	mkdir -p "$CONFIG_DIR"

	# Copy important config files
	if [ -f /var/www/featherpanel/docker-compose.yml ]; then
		cp /var/www/featherpanel/docker-compose.yml "$CONFIG_DIR/" 2>>"$LOG_FILE"
	fi
	if [ -f /var/www/featherpanel/.env ]; then
		cp /var/www/featherpanel/.env "$CONFIG_DIR/" 2>>"$LOG_FILE"
	fi

	# Create migration info file
	cat >"${TEMP_MIGRATION_DIR}/migration_info.txt" <<EOF
FeatherPanel Migration Package
Created: $(date)
Migration Name: $MIGRATION_NAME
Source Server: $(hostname)
Source IP: $(curl -s ifconfig.me 2>/dev/null || echo "Unknown")
Version: $(grep -oP 'image: ghcr.io/mythicalltd/featherpanel-backend:\K[^\s]+' /var/www/featherpanel/docker-compose.yml 2>/dev/null || echo "unknown")
Backup Method: Volume-only backup (safest and most reliable)

IMPORTANT: This is a migration package for moving FeatherPanel to another server.
To import this package on the destination server:
1. Transfer this file to the destination server
2. Launch the FeatherPanel installer and navigate to: Panel > Backup Manager > Import Migration
3. Follow the import wizard to complete the migration

This package contains:
- All Docker volumes (mariadb_data, attachments, config, snapshots, redis_data, etc.)
- Configuration files (docker-compose.yml, .env)
- Database is included in mariadb_data volume (raw files - safest method)
EOF

	# Create README with transfer instructions
	cat >"${TEMP_MIGRATION_DIR}/README_MIGRATION.txt" <<'EOF'
========================================
FeatherPanel Migration Package
========================================

This package contains a complete export of your FeatherPanel installation
that can be imported on another server.

TRANSFER METHODS:

Method 1: SCP (Recommended)
----------------------------
On the DESTINATION server, run:
  scp user@source-server:/var/www/featherpanel/migrations/featherpanel_migration_*.tar.gz ./

Method 2: Manual Download
-------------------------
1. Download this file from the source server using:
   - SFTP client (FileZilla, WinSCP, etc.)
   - HTTP server (if configured)
   - Cloud storage (upload from source, download on destination)

2. Transfer to destination server at:
   /var/www/featherpanel/migrations/

Method 3: rsync
---------------
On the DESTINATION server, run:
  rsync -avz user@source-server:/var/www/featherpanel/migrations/featherpanel_migration_*.tar.gz ./

IMPORT INSTRUCTIONS:
--------------------
1. Ensure FeatherPanel is installed on the destination server
2. Launch the FeatherPanel installer
3. Navigate to: Panel > Backup Manager > Import Migration
4. Follow the import wizard to complete the migration

NOTE: The destination server must have FeatherPanel installed before
importing this migration package.
EOF

	log_info "Compressing migration package..."
	# Create compressed archive
	if tar -czf "$MIGRATION_PATH" -C "$TEMP_MIGRATION_DIR" . 2>>"$LOG_FILE"; then
		chmod 600 "$MIGRATION_PATH"
		MIGRATION_SIZE=$(du -h "$MIGRATION_PATH" | cut -f1)
		log_success "Migration package created: $MIGRATION_NAME ($MIGRATION_SIZE)"

		# Display transfer instructions
		if [ -t 1 ]; then clear; fi
		print_banner
		draw_hr
		print_centered "Migration Package Created" "$GREEN"
		draw_hr
		echo ""
		echo -e "  ${GREEN}${BOLD}✓${NC} Migration package: ${CYAN}$MIGRATION_NAME${NC}"
		echo -e "  ${BLUE}• Size:${NC} $MIGRATION_SIZE"
		echo -e "  ${BLUE}• Location:${NC} $MIGRATION_PATH"
		echo ""
		draw_hr
		print_centered "Transfer Instructions" "$CYAN"
		draw_hr
		echo ""
		echo -e "${BOLD}To transfer this package to another server:${NC}"
		echo ""
		echo -e "${GREEN}Method 1: SCP (from destination server)${NC}"
		echo -e "  ${CYAN}scp${NC} ${YELLOW}user@$(hostname):$MIGRATION_PATH${NC} ${CYAN}./${NC}"
		echo ""
		echo -e "${GREEN}Method 2: rsync (from destination server)${NC}"
		echo -e "  ${CYAN}rsync -avz${NC} ${YELLOW}user@$(hostname):$MIGRATION_PATH${NC} ${CYAN}./${NC}"
		echo ""
		echo -e "${GREEN}Method 3: Manual Download${NC}"
		echo -e "  ${BLUE}1.${NC} Download the file from: ${CYAN}$MIGRATION_PATH${NC}"
		echo -e "  ${BLUE}2.${NC} Upload to destination server"
		echo -e "  ${BLUE}3.${NC} Place in: ${CYAN}/var/www/featherpanel/migrations/${NC}"
		echo ""
		draw_hr
		print_centered "Import Instructions" "$YELLOW"
		draw_hr
		echo ""
		echo -e "${BOLD}On the destination server:${NC}"
		echo -e "  ${BLUE}1.${NC} Ensure FeatherPanel is installed"
		echo -e "  ${BLUE}2.${NC} Launch the FeatherPanel installer"
		echo -e "  ${BLUE}3.${NC} Navigate to: ${CYAN}Panel > Backup Manager > Import Migration${NC}"
		echo -e "  ${BLUE}4.${NC} Follow the import wizard"
		echo ""
		echo -e "${YELLOW}${BOLD}Note:${NC} The destination server must have FeatherPanel installed before importing."
		echo ""
		draw_hr

		return 0
	else
		log_error "Failed to create migration package"
		return 1
	fi
}

import_migration() {
	log_step "Importing FeatherPanel migration package..."

	# Check if already installed (optional - can import during fresh install)
	MIGRATION_DIR="/var/www/featherpanel/migrations"
	mkdir -p "$MIGRATION_DIR"

	# Look for migration packages
	mapfile -t MIGRATION_FILES < <(find "$MIGRATION_DIR" -name "featherpanel_migration_*.tar.gz" -type f 2>/dev/null | sort -r)

	# Also check current directory and common locations
	mapfile -t ADDITIONAL_FILES < <(find /root /home -maxdepth 2 -name "featherpanel_migration_*.tar.gz" -type f 2>/dev/null | head -5)
	MIGRATION_FILES+=("${ADDITIONAL_FILES[@]}")

	if [ ${#MIGRATION_FILES[@]} -eq 0 ]; then
		log_warn "No migration packages found in $MIGRATION_DIR"
		echo ""
		draw_hr
		echo -e "${YELLOW}${BOLD}Migration Package Not Found${NC}"
		draw_hr
		echo ""
		echo -e "${BLUE}Please provide the migration package:${NC}"
		echo ""
		echo -e "${GREEN}Option 1:${NC} Place the migration file in: ${CYAN}$MIGRATION_DIR${NC}"
		echo -e "${GREEN}Option 2:${NC} Provide the full path to the migration file"
		echo ""
		draw_hr
		migration_path=""
		while [ -z "$migration_path" ]; do
			prompt "${BOLD}Enter path to migration package${NC} ${BLUE}(or press Enter to cancel)${NC}: " migration_path
			if [ -z "$migration_path" ]; then
				echo -e "${GREEN}Import cancelled.${NC}"
				return 0
			fi
			if [ ! -f "$migration_path" ]; then
				echo -e "${RED}File not found: $migration_path${NC}"
				migration_path=""
			fi
		done
		SELECTED_MIGRATION="$migration_path"
	else
		if [ -t 1 ]; then clear; fi
		print_banner
		draw_hr
		print_centered "Select Migration Package" "$CYAN"
		draw_hr
		echo ""

		local index=1
		declare -A MIGRATION_MAP
		for migration_file in "${MIGRATION_FILES[@]}"; do
			MIGRATION_NAME=$(basename "$migration_file")
			MIGRATION_SIZE=$(du -h "$migration_file" | cut -f1)
			MIGRATION_DATE=$(stat -c %y "$migration_file" 2>/dev/null | cut -d' ' -f1,2 | cut -d'.' -f1 || echo "Unknown")

			echo -e "  ${GREEN}[$index]${NC} ${BOLD}$MIGRATION_NAME${NC}"
			echo -e "     ${BLUE}• Size:${NC} $MIGRATION_SIZE"
			echo -e "     ${BLUE}• Date:${NC} $MIGRATION_DATE"
			echo -e "     ${BLUE}• Path:${NC} $migration_file"
			echo ""
			MIGRATION_MAP[$index]="$migration_file"
			index=$((index + 1))
		done

		echo -e "  ${CYAN}[$index]${NC} ${BOLD}Specify custom path${NC}"
		echo ""
		draw_hr
		echo ""
		echo -e "${RED}${BOLD}⚠️  WARNING: Importing will replace all current Panel data!${NC}"
		echo -e "${YELLOW}This operation will:${NC}"
		if [ -f /var/www/featherpanel/.installed ]; then
			echo -e "  ${RED}•${NC} Stop all FeatherPanel containers"
			echo -e "  ${RED}•${NC} Replace database with migration data"
			echo -e "  ${RED}•${NC} Replace all volumes with migration data"
			echo -e "  ${RED}•${NC} Restart containers with imported data"
		else
			echo -e "  ${RED}•${NC} Install FeatherPanel with imported data"
			echo -e "  ${RED}•${NC} Restore database and volumes from migration"
		fi
		echo ""
		draw_hr

		migration_choice=""
		while [[ ! "$migration_choice" =~ ^[0-9]+$ ]] || [ "$migration_choice" -lt 1 ] || [ "$migration_choice" -gt $index ]; do
			prompt "${BOLD}Select migration package${NC} ${BLUE}(1-$index)${NC}: " migration_choice
			if [[ ! "$migration_choice" =~ ^[0-9]+$ ]] || [ "$migration_choice" -lt 1 ] || [ "$migration_choice" -gt $index ]; then
				echo -e "${RED}Invalid input.${NC} Please enter a number between ${YELLOW}1${NC} and ${YELLOW}$index${NC}."
				sleep 1
			fi
		done

		if [ "$migration_choice" -eq $index ]; then
			migration_path=""
			while [ -z "$migration_path" ]; do
				prompt "${BOLD}Enter full path to migration package${NC}: " migration_path
				if [ -z "$migration_path" ]; then
					echo -e "${RED}Path cannot be empty.${NC}"
				elif [ ! -f "$migration_path" ]; then
					echo -e "${RED}File not found: $migration_path${NC}"
					migration_path=""
				fi
			done
			SELECTED_MIGRATION="$migration_path"
		else
			SELECTED_MIGRATION="${MIGRATION_MAP[$migration_choice]}"
		fi
	fi

	MIGRATION_NAME=$(basename "$SELECTED_MIGRATION")

	echo ""
	draw_hr
	confirm_import=""
	prompt "${BOLD}${RED}Are you absolutely sure you want to import from $MIGRATION_NAME?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_import
	if [ "$confirm_import" != "yes" ]; then
		echo -e "${GREEN}Import cancelled.${NC}"
		return 0
	fi

	# Check if Panel is installed
	if [ -f /var/www/featherpanel/.installed ]; then
		log_info "Stopping FeatherPanel containers..."
		if ! run_with_spinner "Stopping containers" "Containers stopped." \
			bash -c "cd /var/www/featherpanel && docker compose down"; then
			log_error "Failed to stop containers"
			return 1
		fi
	else
		log_info "FeatherPanel not installed. Will install with imported data."
		# Ensure directories exist
		mkdir -p /var/www/featherpanel
		mkdir -p "$BACKUP_DIR"
	fi

	# Create temporary directory for extraction
	TEMP_IMPORT_DIR=$(mktemp -d)
	trap 'rm -rf "$TEMP_IMPORT_DIR"' EXIT

	log_info "Extracting migration package..."
	if ! tar -xzf "$SELECTED_MIGRATION" -C "$TEMP_IMPORT_DIR" 2>>"$LOG_FILE"; then
		log_error "Failed to extract migration package"
		return 1
	fi

	# Check if this is a fresh install or update
	if [ ! -f /var/www/featherpanel/.installed ]; then
		log_info "Fresh installation detected. Setting up FeatherPanel first..."

		# Install Docker if not present
		if ! command -v docker &>/dev/null; then
			log_step "Installing Docker engine (required for import)..."
			curl -sSL https://get.docker.com/ | CHANNEL=stable bash >>"$LOG_FILE" 2>&1
			systemctl enable --now docker 2>&1 | tee -a "$LOG_FILE" >/dev/null
			usermod -aG docker "$USER" 2>&1 | tee -a "$LOG_FILE" >/dev/null || true
			log_success "Docker installed"
		fi

		# Download docker-compose.yml if not present
		if [ ! -f /var/www/featherpanel/docker-compose.yml ]; then
			if [ -f "${TEMP_IMPORT_DIR}/config/docker-compose.yml" ]; then
				cp "${TEMP_IMPORT_DIR}/config/docker-compose.yml" /var/www/featherpanel/docker-compose.yml
				log_info "Using docker-compose.yml from migration package"
			else
				log_info "Downloading docker-compose.yml..."
				COMPOSE_URL=$(get_compose_file_url)
				if ! run_with_spinner "Downloading docker-compose.yml" "docker-compose.yml downloaded." \
					curl -fsSL -o /var/www/featherpanel/docker-compose.yml "$COMPOSE_URL"; then
					log_error "Failed to download docker-compose.yml"
					return 1
				fi
			fi
		fi

		# Copy .env if present in migration
		if [ -f "${TEMP_IMPORT_DIR}/config/.env" ]; then
			cp "${TEMP_IMPORT_DIR}/config/.env" /var/www/featherpanel/.env
			chmod 600 /var/www/featherpanel/.env
			log_info "Restored .env from migration package"
		fi
	fi

	log_info "Restoring database..."
	# Restore database
	if [ -f "${TEMP_IMPORT_DIR}/database.sql" ]; then
		# Start MySQL container
		if ! run_with_spinner "Starting MySQL for import" "MySQL started." \
			bash -c "cd /var/www/featherpanel && docker compose up -d mysql"; then
			log_error "Failed to start MySQL container"
			return 1
		fi

		# Wait for MySQL to be ready
		log_info "Waiting for MySQL to be ready..."
		max_attempts=30
		attempt=0
		while [ $attempt -lt $max_attempts ]; do
			if docker exec featherpanel_mysql mysql -u root -pfeatherpanel_root -e "SELECT 1" >/dev/null 2>&1; then
				break
			fi
			attempt=$((attempt + 1))
			sleep 1
		done

		if [ $attempt -eq $max_attempts ]; then
			log_error "MySQL did not become ready in time"
			return 1
		fi

		# Drop and recreate database
		log_info "Preparing database for import..."
		docker exec -i featherpanel_mysql mysql -u root -pfeatherpanel_root <<EOF 2>>"$LOG_FILE" || true
DROP DATABASE IF EXISTS featherpanel;
CREATE DATABASE featherpanel;
EOF

		# Restore database
		if docker exec -i featherpanel_mysql mysql -u root -pfeatherpanel_root featherpanel <"${TEMP_IMPORT_DIR}/database.sql" 2>>"$LOG_FILE"; then
			log_success "Database imported"
		else
			log_error "Failed to import database"
			return 1
		fi
	else
		log_warn "Database backup not found in migration package"
	fi

	log_info "Restoring volumes..."
	# Restore volumes
	if [ -d "${TEMP_IMPORT_DIR}/volumes" ]; then
		for volume_file in "${TEMP_IMPORT_DIR}/volumes"/*.tar.gz; do
			if [ -f "$volume_file" ]; then
				VOLUME_NAME=$(basename "$volume_file" .tar.gz)
				log_info "Restoring volume: $VOLUME_NAME"

				# Remove existing volume if it exists
				docker volume rm "$VOLUME_NAME" >/dev/null 2>&1 || true

				# Create new volume and restore data
				if docker volume create "$VOLUME_NAME" >/dev/null 2>&1; then
					if docker run --rm -v "$VOLUME_NAME":/target -v "$(dirname "$volume_file")":/backup alpine sh -c "cd /target && tar xzf /backup/$(basename "$volume_file")" 2>>"$LOG_FILE"; then
						log_success "Volume $VOLUME_NAME restored"
					else
						log_warn "Failed to restore volume $VOLUME_NAME"
					fi
				else
					log_warn "Failed to create volume $VOLUME_NAME"
				fi
			fi
		done
	else
		log_warn "Volumes backup not found in migration package"
	fi

	log_info "Starting FeatherPanel containers..."
	if ! run_with_spinner "Starting containers" "Containers started." \
		bash -c "cd /var/www/featherpanel && docker compose up -d"; then
		log_error "Failed to start containers"
		return 1
	fi

	# Mark as installed
	touch /var/www/featherpanel/.installed

	# Install global featherpanel command
	install_featherpanel_command

	log_success "Migration import completed successfully from $MIGRATION_NAME"
	log_warn "Please verify that the Panel is working correctly after import."
	log_info "You may need to update DNS records and SSL certificates for the new server."

	if [ -t 1 ]; then clear; fi
	print_banner
	draw_hr
	print_centered "Migration Import Complete" "$GREEN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}${BOLD}✓${NC} Migration package imported: ${CYAN}$MIGRATION_NAME${NC}"
	echo ""
	draw_hr
	print_centered "Next Steps" "$CYAN"
	draw_hr
	echo ""
	echo -e "  ${GREEN}1.${NC} ${BLUE}Wait 2-3 minutes${NC} for containers to fully start"
	echo -e "  ${GREEN}2.${NC} ${BLUE}Update DNS records${NC} to point to this server (if domain changed)"
	echo -e "  ${GREEN}3.${NC} ${BLUE}Update SSL certificates${NC} if using a different domain"
	echo -e "  ${GREEN}4.${NC} ${BLUE}Verify Panel access${NC} and test functionality"
	echo -e "  ${GREEN}5.${NC} ${BLUE}Update Wings nodes${NC} if Panel URL changed"
	echo ""
	draw_hr

	return 0
}

# Function to modify docker-compose.yml to use dev image tags
get_registry_base() {
	case "${IMAGE_REGISTRY:-ghcr}" in
	ghcr)
		echo "ghcr.io"
		;;
	docker)
		echo "docker.io"
		;;
	quay)
		echo "quay.io"
		;;
	custom)
		echo "${CUSTOM_REGISTRY_URL:-ghcr.io}"
		;;
	*)
		echo "ghcr.io"
		;;
	esac
}

# Returns 0 if ghcr.io/<repo>:<tag> is pullable anonymously.
ghcr_tag_exists() {
	local repo="$1"
	local tag="$2"
	local token code
	local accept="application/vnd.oci.image.index.v1+json,application/vnd.docker.distribution.manifest.list.v2+json,application/vnd.docker.distribution.manifest.v2+json,application/vnd.oci.image.manifest.v1+json"

	token=$(curl -fsSL "https://ghcr.io/token?service=ghcr.io&scope=repository:${repo}:pull" 2>/dev/null | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')
	if [ -z "$token" ]; then
		return 1
	fi

	code=$(curl -s -o /dev/null -w "%{http_code}" \
		-H "Authorization: Bearer ${token}" \
		-H "Accept: ${accept}" \
		"https://ghcr.io/v2/${repo}/manifests/${tag}" 2>/dev/null || echo "000")

	[ "$code" = "200" ]
}

# Prefer the requested tag; if missing on GHCR, fall back to floating :dev (then :latest).
resolve_published_image_tag() {
	local image_name="$1"
	local preferred_tag="$2"
	local repo="mythicalltd/${image_name}"

	# Stable / floating tags - trust as-is
	case "$preferred_tag" in
	latest | dev | main) echo "$preferred_tag"; return ;;
	esac

	# Only probe GHCR; other registries keep the preferred tag
	if [ "$(get_registry_base)" != "ghcr.io" ]; then
		echo "$preferred_tag"
		return
	fi

	if ghcr_tag_exists "$repo" "$preferred_tag"; then
		echo "$preferred_tag"
		return
	fi

	if ghcr_tag_exists "$repo" "dev"; then
		log_warn "Image ghcr.io/${repo}:${preferred_tag} not found; falling back to :dev"
		echo "dev"
		return
	fi

	if ghcr_tag_exists "$repo" "latest"; then
		log_warn "Image ghcr.io/${repo}:${preferred_tag} not found; falling back to :latest"
		echo "latest"
		return
	fi

	log_warn "Could not verify ghcr.io/${repo}:${preferred_tag}; using requested tag anyway"
	echo "$preferred_tag"
}

modify_compose_for_dev() {
	local compose_file="$1"
	local backend_tag="$2"
	local frontend_tag="$3"
	local registry_base
	local resolved_backend resolved_frontend resolved_frontendv2 resolved_mcp resolved_runner
	registry_base=$(get_registry_base)

	resolved_backend=$(resolve_published_image_tag "featherpanel-backend" "$backend_tag")
	resolved_frontend=$(resolve_published_image_tag "featherpanel-frontend" "$frontend_tag")
	resolved_frontendv2=$(resolve_published_image_tag "featherpanel-frontendv2" "$frontend_tag")
	resolved_mcp=$(resolve_published_image_tag "featherpanel-mcp" "$frontend_tag")
	resolved_runner=$(resolve_published_image_tag "featherpanel-async-runner" "$frontend_tag")

	log_info "Modifying docker-compose.yml to use dev images..."
	log_info "Backend tag: $resolved_backend (requested: $backend_tag)"
	log_info "Frontend tag: $resolved_frontendv2 (requested: $frontend_tag)"
	log_info "MCP tag: $resolved_mcp (requested: $frontend_tag)"
	log_info "Async-runner tag: $resolved_runner (requested: $frontend_tag)"
	log_info "Registry: $registry_base"

	# Backup original file
	if [ -f "$compose_file" ]; then
		cp "$compose_file" "${compose_file}.backup"
	fi

	# Use sed to replace image tags
	# Replace backend image
	sed -i "s|image: .*mythicalltd/featherpanel-backend:latest|image: ${registry_base}/mythicalltd/featherpanel-backend:${resolved_backend}|g" "$compose_file"
	sed -i "s|image: .*mythicalltd/featherpanel-backend:.*|image: ${registry_base}/mythicalltd/featherpanel-backend:${resolved_backend}|g" "$compose_file"

	# Replace legacy frontend image (pre-frontendv2 compose files)
	sed -i "s|image: .*mythicalltd/featherpanel-frontend:latest|image: ${registry_base}/mythicalltd/featherpanel-frontend:${resolved_frontend}|g" "$compose_file"
	sed -i "s|image: .*mythicalltd/featherpanel-frontend:.*|image: ${registry_base}/mythicalltd/featherpanel-frontend:${resolved_frontend}|g" "$compose_file"

	# Replace frontendv2 image (current 1.4+ compose)
	sed -i "s|image: .*mythicalltd/featherpanel-frontendv2:latest|image: ${registry_base}/mythicalltd/featherpanel-frontendv2:${resolved_frontendv2}|g" "$compose_file"
	sed -i "s|image: .*mythicalltd/featherpanel-frontendv2:.*|image: ${registry_base}/mythicalltd/featherpanel-frontendv2:${resolved_frontendv2}|g" "$compose_file"

	# Replace MCP image
	sed -i "s|image: .*mythicalltd/featherpanel-mcp:latest|image: ${registry_base}/mythicalltd/featherpanel-mcp:${resolved_mcp}|g" "$compose_file"
	sed -i "s|image: .*mythicalltd/featherpanel-mcp:.*|image: ${registry_base}/mythicalltd/featherpanel-mcp:${resolved_mcp}|g" "$compose_file"

	# Replace async-runner image
	sed -i "s|image: .*mythicalltd/featherpanel-async-runner:latest|image: ${registry_base}/mythicalltd/featherpanel-async-runner:${resolved_runner}|g" "$compose_file"
	sed -i "s|image: .*mythicalltd/featherpanel-async-runner:.*|image: ${registry_base}/mythicalltd/featherpanel-async-runner:${resolved_runner}|g" "$compose_file"

	log_success "docker-compose.yml modified for dev images"
}

# Function to determine dev image tag based on options
get_dev_image_tag() {
	local tag="dev"
	local branch="${DEV_BRANCH:-develop}"

	# Sanitize branch name (replace / with -)
	local sanitized_branch
	sanitized_branch=$(echo "$branch" | sed 's/\//-/g')
	tag="dev-${sanitized_branch}"

	if [ -n "$DEV_SHA" ]; then
		# Use short SHA (first 7 characters)
		local short_sha
		short_sha=$(echo "$DEV_SHA" | cut -c1-7)
		tag="dev-${sanitized_branch}-${short_sha}"
	fi

	echo "$tag"
}

# Function to get docker-compose file URL based on dev mode
get_compose_file_url() {
	local branch="main"
	local compose_file="docker-compose.yml"

	# If dev mode is enabled, use docker-compose.v2.dev.yml
	if [ "$USE_DEV" = true ]; then
		compose_file="docker-compose.v2.dev.yml"
		# Dev images are published from develop by default
		branch="${DEV_BRANCH:-develop}"
	fi

	echo "https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/refs/heads/${branch}/${compose_file}"
}

# Docker-only flow
uninstall_docker() {
	if [ ! -f /var/www/featherpanel/.installed ]; then
		log_warn "FeatherPanel does not appear to be installed. Nothing to uninstall."
		support_hint
		return 0
	fi
	echo "Uninstalling FeatherPanel (Docker)..."
	uninstall_cloudflare_tunnel
	# Legacy: older installs used cloudflared in Docker; remove any leftover containers
	if command -v docker >/dev/null 2>&1; then
		log_step "Removing legacy Cloudflare Tunnel Docker container(s) if present..."
		remove_cloudflared_docker_container_if_present
	fi
	if [ -f /var/www/featherpanel/docker-compose.yml ]; then
		log_step "Stopping and removing Docker containers..."
		(cd /var/www/featherpanel && docker compose down -v) >>"$LOG_FILE" 2>&1 || true
	fi
	# Remove secrets and sensitive files
	if [ -f /var/www/featherpanel/.env ]; then
		echo "Removing .env file containing secrets..."
		rm -f /var/www/featherpanel/.env
	fi

	# Remove global featherpanel command
	if [ -f /usr/local/bin/featherpanel ]; then
		log_info "Removing global 'featherpanel' command..."
		rm -f /usr/local/bin/featherpanel
	fi

	rm -rf /var/www/featherpanel
	echo "Docker-based uninstallation complete."
}

ensure_env_cloudflare() {
	ENV_FILE=/var/www/featherpanel/.env
	if [ -f "$ENV_FILE" ]; then
		log_info ".env already exists at /var/www/featherpanel/.env. Skipping creation."
		return 0
	fi
	log_info "Creating /var/www/featherpanel/.env for Cloudflare settings..."
	cat <<EOF | tee "$ENV_FILE" >/dev/null
# Cloudflare settings used by the installer/uninstaller
CF_EMAIL=""
CF_API_KEY=""
CF_HOSTNAME=""
CF_TUNNEL_TOKEN=""
# These will be filled automatically if you choose Full Automatic mode:
ACCOUNT_ID=""
TUNNEL_ID=""
TUNNEL_NAME=""
ZONE_ID=""
EOF
	chmod 600 "$ENV_FILE"
	log_info ".env created for Cloudflare."
}

# Function to check EOL dates and warn users
check_eol_status() {
	local os="$1"
	local version="$2"
	local current_date
	current_date=$(date +%s)
	local eol_date=""
	local eol_extended_date=""
	local status="supported"

	# Skip EOL check if OS or version is unknown
	if [ -z "$os" ] || [ "$os" = "unknown" ] || [ -z "$version" ] || [ "$version" = "unknown" ]; then
		EOL_STATUS="supported"
		EOL_EXTENDED_DATE=""
		return 0
	fi

	# Define EOL dates (Unix timestamps)
	# Use GNU date format (works on Debian/Ubuntu)
	case "$os" in
	debian)
		case "$version" in
		11)
			eol_date=$(date -d "2024-08-14" +%s 2>/dev/null || echo "")
			eol_extended_date=$(date -d "2026-08-31" +%s 2>/dev/null || echo "")
			;;
		12)
			eol_date=$(date -d "2026-06-10" +%s 2>/dev/null || echo "")
			eol_extended_date=$(date -d "2028-06-30" +%s 2>/dev/null || echo "")
			;;
		13)
			eol_date=$(date -d "2028-08-09" +%s 2>/dev/null || echo "")
			eol_extended_date=$(date -d "2030-06-30" +%s 2>/dev/null || echo "")
			;;
		esac
		;;
	ubuntu | ubuntu-server)
		# Dates from https://ubuntu.com/project/docs/release-team/list-of-releases/
		# eol_date = End of Standard Support; eol_extended_date = Ubuntu Pro / ESM
		case "$version" in
		20.04)
			eol_date=$(date -d "2025-05-01" +%s 2>/dev/null || echo "")
			eol_extended_date=$(date -d "2030-04-01" +%s 2>/dev/null || echo "")
			;;
		22.04)
			eol_date=$(date -d "2027-06-01" +%s 2>/dev/null || echo "")
			eol_extended_date=$(date -d "2032-05-01" +%s 2>/dev/null || echo "")
			;;
		24.04)
			eol_date=$(date -d "2029-06-01" +%s 2>/dev/null || echo "")
			eol_extended_date=$(date -d "2034-05-01" +%s 2>/dev/null || echo "")
			;;
		25.04)
			eol_date=$(date -d "2026-01-15" +%s 2>/dev/null || echo "")
			eol_extended_date=""
			;;
		25.10)
			eol_date=$(date -d "2026-07-01" +%s 2>/dev/null || echo "")
			eol_extended_date=""
			;;
		26.04)
			eol_date=$(date -d "2031-05-01" +%s 2>/dev/null || echo "")
			eol_extended_date=$(date -d "2036-05-01" +%s 2>/dev/null || echo "")
			;;
		esac
		;;
	esac

	# Check EOL status (only if dates were successfully parsed)
	if [ -n "$eol_date" ] && [ "$eol_date" != "" ] && [ "$eol_date" -gt 0 ] 2>/dev/null; then
		if [ "$current_date" -ge "$eol_date" ] 2>/dev/null; then
			# Past standard EOL
			if [ -n "$eol_extended_date" ] && [ "$eol_extended_date" != "" ] && [ "$eol_extended_date" -gt 0 ] 2>/dev/null; then
				if [ "$current_date" -lt "$eol_extended_date" ] 2>/dev/null; then
					status="extended"
				else
					status="eol"
				fi
			else
				status="eol"
			fi
		else
			# Calculate days until EOL
			days_until_eol=$(((eol_date - current_date) / 86400)) 2>/dev/null || days_until_eol=999999
			if [ "$days_until_eol" -lt 90 ] && [ "$days_until_eol" -gt 0 ]; then
				status="warning"
			fi
		fi
	fi

	# Return status via global variables (bash limitation)
	EOL_STATUS="$status"
	EOL_EXTENDED_DATE="$eol_extended_date"
}

# Initialize and load configuration
# This should be done after all functions are defined but before main execution
init_config
load_config
# CLI arguments must take precedence over persisted config values.
if [ "$CLI_SKIP_OS_CHECK_SET" = true ]; then
	SKIP_OS_CHECK=true
fi
sync_panel_port_env

if [ "$REFRESH_DOCKER_UPDATER_ONLY" = true ]; then
	mkdir -p /var/www/featherpanel
	ensure_docker_updater_env
	setup_host_docker_updater
	log_success "Host Docker updater scripts refreshed."
	exit 0
fi

if [ "$INSTALL_PANEL_COMMAND_ONLY" = true ]; then
	install_featherpanel_command
	exit 0
fi

install_feathercli_icu() {
	local package
	mythicalsystems_apt_supported || return 1
	package="$(LC_ALL=C apt-cache depends libicu-dev 2>>"$LOG_FILE" |
		sed -nE 's/^[[:space:]]*Depends: (libicu[0-9]+)$/\1/p')"
	if [[ ! "$package" =~ ^libicu[0-9]+$ ]] || mythicalsystems_apt_package_installed "$package"; then
		return 1
	fi

	log_info "FeatherCLI could not find ICU; installing ${package} from the configured APT sources."
	apt-get install -y "$package" >>"$LOG_FILE" 2>&1
}

feathercli_installer_bin() {
	local bin="$1" help attempt
	[ -x "$bin" ] || return 1
	for attempt in 1 2; do
		if help="$( (ulimit -c 0; "$bin" install --help) 2>&1)"; then
			# Older builds can return zero while displaying root help for an unknown command.
			if grep -Eq '^[[:space:]]+[^[:space:]]+ install([[:space:]]|$)' <<<"$help"; then
				FEATHERCLI_BIN="$bin"
				return 0
			fi
			log_warn "${bin##*/} did not provide installer help."
			return 1
		fi

		printf '[WARN] %s install --help failed:\n%s\n' "$bin" "$help" >>"$LOG_FILE"
		if [ "$attempt" = 1 ] && [[ "$help" == *"Couldn't find a valid ICU package"* ]] &&
			install_feathercli_icu; then
			continue
		fi
		log_warn "${bin##*/} could not start:"
		sed -n '1,4p' <<<"$help" >&2
		return 1
	done
}

install_feathercli_for_channel() {
	local channel="$1" method="$2" pkg="feathercli" bin installed=false
	[ "$channel" != "nightly" ] || pkg="feathercli-dev"
	bin="$(command -v "$pkg" 2>/dev/null || printf '%s\n' "/usr/local/bin/${pkg}")"
	if [ "$method" = "apt" ] && mythicalsystems_apt_package_installed "$pkg"; then
		installed=true
	fi
	if [ "$installed" = false ] && feathercli_installer_bin "$bin"; then
		return 0
	fi
	if [ "$method" = "apt" ]; then
		if DAEMON_APT_CHANNEL="$channel" install_feathercli_apt || [ "$installed" = true ]; then
			feathercli_installer_bin "/usr/local/bin/${pkg}"
			return
		fi
		log_warn "APT could not install ${pkg}; trying the same channel on GitHub."
	fi
	install_feathercli_direct "$channel" && feathercli_installer_bin "/usr/local/bin/${pkg}"
}

ensure_feathercli_installer() {
	local channel="${FP_CLI_CHANNEL:-}" method="${FP_CLI_METHOD:-apt}"
	case "${channel,,}" in
	nightly | dev | development) channel="nightly" ;;
	stable | release) channel="stable" ;;
	*)
		channel="stable"
		if [ "$USE_DEV" = true ] || [ "${PREFER_DEV:-no}" = yes ]; then
			channel="nightly"
		fi
		;;
	esac
	case "${method,,}" in
	direct | binary | github | manual) method="direct" ;;
	*) method="apt" ;;
	esac
	mythicalsystems_apt_supported || method="direct"

	if [ "$method" = "apt" ]; then
		install_packages curl ca-certificates file
	fi
	if install_feathercli_for_channel "$channel" "$method"; then
		return 0
	fi
	if [ "$channel" = "stable" ] && [ -z "${FP_CLI_CHANNEL:-}" ]; then
		log_warn "The stable FeatherCLI installer is unavailable; trying nightly (feathercli-dev)."
		install_feathercli_for_channel nightly "$method"
		return
	fi
	return 1
}

if [ "$USE_CLI_INSTALLER" = true ]; then
	# Consume the rest of the Bash script so curl can finish before we exit or exec FeatherCLI.
	if [ -z "${BASH_SOURCE[0]:-}" ] && [ -p /dev/stdin ]; then
		cat >/dev/null
	fi
	log_warn "The FeatherCLI installer is experimental. This bash installer stays the supported path."
	if ensure_feathercli_installer; then
		log_info "Starting: ${FEATHERCLI_BIN##*/} install ${CLI_SUBCOMMAND[*]} ${CLI_FORWARD_ARGS[*]}"
		# curl | bash leaves stdin on the pipe; give the interactive UI the real terminal.
		if [ ! -t 0 ] && { : </dev/tty; } 2>/dev/null; then
			exec "$FEATHERCLI_BIN" install "${CLI_SUBCOMMAND[@]}" "${CLI_FORWARD_ARGS[@]}" </dev/tty
		fi
		exec "$FEATHERCLI_BIN" install "${CLI_SUBCOMMAND[@]}" "${CLI_FORWARD_ARGS[@]}"
	fi
	log_error "Could not start the FeatherCLI installer. See $LOG_FILE for details. The Bash installer was not started."
	exit 1
fi

if [ -f /etc/os-release ]; then
	# shellcheck source=/dev/null
	. /etc/os-release
	OS="${ID:-unknown}"
	OS_VERSION="${VERSION_ID:-unknown}"

	# Check if OS and version are supported
	SUPPORTED=false
	if [ "$OS" = "debian" ]; then
		if [ "$OS_VERSION" = "11" ] || [ "$OS_VERSION" = "12" ] || [ "$OS_VERSION" = "13" ]; then
			SUPPORTED=true
		fi
	elif [ "$OS" = "ubuntu" ] || [ "$OS" = "ubuntu-server" ]; then
		# Support Ubuntu 22.04/24.04/26.04 LTS, plus recent interim releases
		if [ "$OS_VERSION" = "22.04" ] || [ "$OS_VERSION" = "24.04" ] || [ "$OS_VERSION" = "26.04" ] || [ "$OS_VERSION" = "25.04" ] || [ "$OS_VERSION" = "25.10" ] || [ "$OS_VERSION" = "20.04" ]; then
			SUPPORTED=true
		fi
	fi

	# Handle unsupported OS or missing/invalid OS information
	if [ "$SUPPORTED" = false ] || [ "$OS" = "unknown" ] || [ "$OS_VERSION" = "unknown" ]; then
		if [ "$SKIP_OS_CHECK" = true ]; then
			log_warn "OS check skipped via --skip-os-check flag"
			echo ""
			draw_hr
			echo -e "${YELLOW}${BOLD}⚠️  Warning: OS Check Skipped${NC}"
			draw_hr
			if [ "$OS" != "unknown" ] && [ "$OS_VERSION" != "unknown" ]; then
				echo -e "${YELLOW}You are using an unsupported OS: $OS $OS_VERSION${NC}"
			else
				echo -e "${YELLOW}Could not determine OS information from /etc/os-release${NC}"
				echo -e "${YELLOW}OS: ${OS:-not set}, Version: ${OS_VERSION:-not set}${NC}"
			fi
			echo -e "${YELLOW}This installer officially supports:${NC}"
			echo -e "  ${GREEN}•${NC} Debian 11, 12, or 13"
			echo -e "  ${GREEN}•${NC} Ubuntu 22.04 LTS, 24.04 LTS, 26.04 LTS, or 25.04"
			echo ""
			echo -e "${BLUE}Continuing with installation at your own risk...${NC}"
			echo ""
			draw_hr
			sleep 3
			# Still check EOL status even if skipping OS check (if we have valid OS info)
			if [ "$OS" != "unknown" ] && [ "$OS_VERSION" != "unknown" ]; then
				check_eol_status "$OS" "$OS_VERSION" || true
			fi
		else
			log_error "Unsupported OS or version: $OS $OS_VERSION"
			echo -e "${RED}${BOLD}This installer only supports:${NC}"
			echo -e "  ${GREEN}•${NC} Debian 11, 12, or 13"
			echo -e "  ${GREEN}•${NC} Ubuntu 22.04 LTS, 24.04 LTS, 26.04 LTS, or 25.04"
			echo -e ""
			if [ "$OS" != "unknown" ] && [ "$OS_VERSION" != "unknown" ]; then
				echo -e "${YELLOW}Your system: $OS $OS_VERSION${NC}"
			else
				echo -e "${YELLOW}Could not determine OS information from /etc/os-release${NC}"
				echo -e "${YELLOW}OS: ${OS:-not set}, Version: ${OS_VERSION:-not set}${NC}"
			fi
			echo ""
			echo -e "${BLUE}To bypass this check, use: ${BOLD}--skip-os-check${NC}"
			support_hint
			exit 1
		fi
	else
		# Check EOL status for supported OS
		check_eol_status "$OS" "$OS_VERSION"
	fi

	# Display EOL warnings if needed
	if [ "$EOL_STATUS" = "eol" ]; then
		echo ""
		draw_hr
		echo -e "${RED}${BOLD}⚠️  CRITICAL WARNING: End of Life Operating System${NC}"
		draw_hr
		echo -e "${YELLOW}Your system ($OS $OS_VERSION) has reached End of Life (EOL).${NC}"
		echo -e "${YELLOW}This means:${NC}"
		echo -e "  ${RED}•${NC} No security updates or patches are available"
		echo -e "  ${RED}•${NC} Your system is vulnerable to security issues"
		echo -e "  ${RED}•${NC} FeatherPanel may not work correctly"
		echo ""
		echo -e "${BOLD}${RED}We strongly recommend upgrading to a supported OS version.${NC}"
		echo ""
		draw_hr
		eol_continue=""
		prompt "${BOLD}${RED}Do you want to continue anyway?${NC} ${BLUE}(NOT RECOMMENDED - type 'yes' to continue)${NC}: " eol_continue
		if [ "$eol_continue" != "yes" ]; then
			echo -e "${GREEN}Installation cancelled. Please upgrade your OS first.${NC}"
			exit 0
		fi
		log_warn "User chose to continue with EOL OS: $OS $OS_VERSION"
	elif [ "$EOL_STATUS" = "extended" ]; then
		echo ""
		draw_hr
		echo -e "${YELLOW}${BOLD}⚠️  Warning: Extended Support Period${NC}"
		draw_hr
		echo -e "${YELLOW}Your system ($OS $OS_VERSION) is past standard support but still in extended support.${NC}"
		echo -e "${BLUE}Extended support provides security updates but limited feature updates.${NC}"
		echo -e "${BLUE}Consider upgrading to a newer version when possible.${NC}"
		echo ""
		draw_hr
		sleep 2
	elif [ "$EOL_STATUS" = "warning" ]; then
		echo ""
		draw_hr
		echo -e "${YELLOW}${BOLD}⚠️  Notice: Approaching End of Life${NC}"
		draw_hr
		if [ -n "$EOL_EXTENDED_DATE" ]; then
			echo -e "${YELLOW}Your system ($OS $OS_VERSION) will reach End of Life soon.${NC}"
			echo -e "${BLUE}Standard support ends soon, but extended support is available.${NC}"
		else
			echo -e "${YELLOW}Your system ($OS $OS_VERSION) will reach End of Life soon.${NC}"
			echo -e "${BLUE}Consider upgrading to a newer version.${NC}"
		fi
		echo ""
		draw_hr
		sleep 2
	fi

	log_success "Supported OS detected: $OS $OS_VERSION"

	# Update system and ensure essential packages (sudo, curl, etc.) are installed
	ensure_system_ready || {
		log_warn "System preparation had issues. Installation may fail. Continuing..."
	}

	# Check if Docker is already installed
	check_existing_docker() {
		local docker_installed=false
		local docker_daemon_running=false
		local docker_compose_works=false
		local docker_version=""
		local compose_version=""

		# Check if docker command exists
		if command -v docker >/dev/null 2>&1; then
			docker_installed=true
			docker_version=$(docker --version 2>/dev/null || echo "unknown")

			# Check if Docker daemon is running
			if docker info >/dev/null 2>&1; then
				docker_daemon_running=true
			fi
		fi

		# Check if docker compose works (requires daemon to be running)
		if [ "$docker_installed" = true ] && [ "$docker_daemon_running" = true ]; then
			# Try docker compose (v2 plugin)
			if docker compose version >/dev/null 2>&1; then
				docker_compose_works=true
				compose_version=$(docker compose version 2>/dev/null | head -n1 || echo "unknown")
			# Fallback: try docker-compose (v1 standalone)
			elif command -v docker-compose >/dev/null 2>&1 && docker-compose version >/dev/null 2>&1; then
				docker_compose_works=true
				compose_version=$(docker-compose version 2>/dev/null | head -n1 || echo "unknown")
			fi
		elif [ "$docker_installed" = true ] && [ "$docker_daemon_running" != true ]; then
			# Docker is installed but daemon is not running - we can't test compose
			docker_compose_works=false
		fi

		if [ "$docker_installed" = true ]; then
			if [ -t 1 ]; then clear; fi
			print_banner
			draw_hr
			echo -e "${YELLOW}${BOLD}⚠️  Existing Docker Installation Detected${NC}"
			draw_hr
			echo ""
			echo -e "${YELLOW}${BOLD}Looks like Docker was already installed on this system.${NC}"
			echo ""
			if [ -n "$docker_version" ] && [ "$docker_version" != "unknown" ]; then
				echo -e "${BLUE}Docker Version:${NC} ${CYAN}$docker_version${NC}"
			else
				echo -e "${BLUE}Docker:${NC} ${CYAN}Installed${NC}"
			fi

			if [ "$docker_daemon_running" = true ]; then
				echo -e "${BLUE}Docker Daemon:${NC} ${GREEN}Running${NC}"
			else
				echo -e "${BLUE}Docker Daemon:${NC} ${RED}Not running${NC}"
				echo -e "${YELLOW}  The Docker daemon must be running for FeatherPanel to work.${NC}"
			fi

			if [ "$docker_daemon_running" = true ]; then
				if [ "$docker_compose_works" = true ]; then
					echo -e "${BLUE}Docker Compose:${NC} ${GREEN}Working${NC}"
					if [ -n "$compose_version" ] && [ "$compose_version" != "unknown" ]; then
						echo -e "${BLUE}  Version:${NC} ${CYAN}$compose_version${NC}"
					fi
				else
					echo -e "${BLUE}Docker Compose:${NC} ${RED}Not working or outdated${NC}"
					echo -e "${YELLOW}  Docker Compose may need to be updated or installed.${NC}"
					echo -e "${YELLOW}  This may cause installation or update failures.${NC}"
				fi
			else
				echo -e "${BLUE}Docker Compose:${NC} ${YELLOW}Cannot test (daemon not running)${NC}"
			fi

			echo ""
			draw_hr
			echo -e "${RED}${BOLD}Important Notice:${NC}"
			echo ""
			echo -e "${YELLOW}${BOLD}FeatherPanel and MythicalSystems are NOT obligated to provide${NC}"
			echo -e "${YELLOW}${BOLD}support for installations on systems with existing Docker installations.${NC}"
			echo ""
			echo -e "${BLUE}${BOLD}We strongly recommend installing FeatherPanel on a clean VM${NC}"
			echo -e "${BLUE}${BOLD}without any pre-existing Docker setup.${NC}"
			echo ""
			if [ "$docker_compose_works" != true ]; then
				echo -e "${YELLOW}Additionally, Docker Compose appears to be missing or not working properly,${NC}"
				echo -e "${YELLOW}which may cause installation or update issues.${NC}"
				echo ""
			fi
			echo -e "${CYAN}This check is enforced to prevent support ticket spam and ensure${NC}"
			echo -e "${CYAN}reliable installations on clean environments.${NC}"
			echo ""
			draw_hr
			echo ""
			continue_install=""
			prompt "${BOLD}${RED}Do you want to continue anyway?${NC} ${BLUE}(NOT RECOMMENDED - type 'yes' to continue)${NC}: " continue_install
			if [ "$continue_install" != "yes" ]; then
				echo -e "${GREEN}Installation cancelled.${NC}"
				echo -e "${BLUE}Please set up a clean VM and run the installer again.${NC}"
				exit 0
			fi
			log_warn "User chose to continue with existing Docker installation"
			if [ "$docker_compose_works" != true ]; then
				log_warn "Docker Compose is not working - installation may fail"
			fi
		fi
	}

	# Check virtualization compatibility for Docker
	check_virtualization_compatibility() {
		# Only check if virtualization check is not skipped
		if [ "$SKIP_VIRT_CHECK" = true ]; then
			log_warn "Virtualization check skipped via --skip-virt-check flag"
			return 0
		fi

		local virt_type=""
		local system_manufacturer=""
		local incompatible_virt=false
		local virt_warning=""

		# First, try systemd-detect-virt (most reliable method)
		if command -v systemd-detect-virt >/dev/null 2>&1; then
			virt_type=$(systemd-detect-virt 2>/dev/null || echo "none")

			# Check for incompatible virtualization types
			case "$virt_type" in
			openvz | ovz | openvz7)
				incompatible_virt=true
				virt_warning="OpenVZ/OVZ"
				;;
			lxc | lxc-libvirt)
				incompatible_virt=true
				virt_warning="LXC"
				;;
			vz)
				# Could be Virtuozzo or OpenVZ
				incompatible_virt=true
				virt_warning="Virtuozzo/OpenVZ"
				;;
			none)
				# No virtualization detected (bare metal or dedicated server)
				log_info "No virtualization detected - running on bare metal or dedicated hardware"
				;;
			*)
				# Other types like kvm, vmware, xen, etc. are compatible
				log_info "Virtualization type detected: $virt_type (compatible with Docker)"
				;;
			esac
		else
			# Fallback: Try dmidecode if systemd-detect-virt is not available
			log_warn "systemd-detect-virt not available, using fallback detection method..."

			# Try alternative detection methods
			# Check for OpenVZ indicators
			if [ -d /proc/vz ] && [ ! -d /proc/bc ]; then
				incompatible_virt=true
				virt_warning="OpenVZ"
				virt_type="openvz"
			# Check for LXC indicators
			elif [ -f /.dockerenv ] || [ -n "${container:-}" ]; then
				# This could be Docker itself or LXC, so we need to be careful
				# Only flag if we're in an LXC container (not Docker)
				if [ "${container:-}" = "lxc" ]; then
					incompatible_virt=true
					virt_warning="LXC"
					virt_type="lxc"
				fi
			fi

			# Try dmidecode for additional info (if available and running as root)
			if command -v dmidecode >/dev/null 2>&1; then
				system_manufacturer=$(dmidecode -s system-manufacturer 2>/dev/null | head -n1 || echo "")

				if [ -n "$system_manufacturer" ]; then
					log_info "System manufacturer: $system_manufacturer"
				fi
			fi

			# If we still couldn't detect anything reliably, log it
			if [ "$incompatible_virt" != true ]; then
				log_info "Could not reliably detect virtualization type - assuming compatible"
			fi
		fi

		# If incompatible virtualization detected, show warning
		if [ "$incompatible_virt" = true ]; then
			if [ -t 1 ]; then clear; fi
			print_banner
			draw_hr
			echo -e "${RED}${BOLD}⚠️  Incompatible Virtualization Detected${NC}"
			draw_hr
			echo ""
			echo -e "${YELLOW}${BOLD}Your system appears to be running on ${virt_warning} virtualization.${NC}"
			echo ""
			echo -e "${RED}${BOLD}WARNING:${NC} ${YELLOW}FeatherPanel/Wings require Docker, which typically does NOT work${NC}"
			echo -e "${YELLOW}on systems using ${virt_warning} virtualization.${NC}"
			echo ""
			echo -e "${BLUE}System Requirements:${NC}"
			echo -e "  ${CYAN}•${NC} Docker containers require proper containerization support"
			echo -e "  ${CYAN}•${NC} ${virt_warning} uses container-based virtualization that conflicts with Docker"
			echo -e "  ${CYAN}•${NC} Most providers using ${virt_warning} have not enabled nested virtualization"
			echo ""
			echo -e "${BLUE}Compatible Virtualization Types:${NC}"
			echo -e "  ${GREEN}✓${NC} KVM (guaranteed to work)"
			echo -e "  ${GREEN}✓${NC} VMware"
			echo -e "  ${GREEN}✓${NC} Xen"
			echo -e "  ${GREEN}✓${NC} Hyper-V"
			echo -e "  ${GREEN}✓${NC} Bare metal / Dedicated servers"
			echo ""
			echo -e "${BLUE}Incompatible Virtualization Types:${NC}"
			echo -e "  ${RED}✗${NC} OpenVZ / OVZ"
			echo -e "  ${RED}✗${NC} Virtuozzo"
			echo -e "  ${RED}✗${NC} LXC (unless specifically configured for nested virtualization)"
			echo ""
			echo -e "${YELLOW}Detection Details:${NC}"
			if [ -n "$virt_type" ]; then
				echo -e "  ${BLUE}Virtualization Type:${NC} ${CYAN}$virt_type${NC}"
			fi
			if [ -n "$system_manufacturer" ]; then
				echo -e "  ${BLUE}System Manufacturer:${NC} ${CYAN}$system_manufacturer${NC}"
			fi
			echo ""
			draw_hr
			echo -e "${CYAN}${BOLD}What to do:${NC}"
			echo ""
			echo -e "${BLUE}1.${NC} Contact your VPS provider's support team"
			echo -e "   ${YELLOW}Ask if they support Docker or nested virtualization${NC}"
			echo -e "   ${YELLOW}Some providers have made necessary changes for Docker support${NC}"
			echo ""
			echo -e "${BLUE}2.${NC} Consider migrating to a KVM-based VPS"
			echo -e "   ${YELLOW}KVM is guaranteed to work with Docker${NC}"
			echo ""
			echo -e "${BLUE}3.${NC} If you're certain your provider supports Docker on ${virt_warning},"
			echo -e "   ${YELLOW}you can bypass this check with: ${BOLD}--skip-virt-check${NC}"
			echo ""
			draw_hr
			echo ""
			echo -e "${RED}${BOLD}FeatherPanel and MythicalSystems are NOT obligated to provide${NC}"
			echo -e "${RED}${BOLD}support for installations on incompatible virtualization platforms.${NC}"
			echo ""
			draw_hr
			echo ""
			continue_anyway=""
			prompt "${BOLD}${RED}Do you want to continue anyway?${NC} ${BLUE}(NOT RECOMMENDED - type 'yes' to continue)${NC}: " continue_anyway
			if [ "$continue_anyway" != "yes" ]; then
				echo -e "${GREEN}Installation cancelled.${NC}"
				echo -e "${BLUE}Please use a compatible virtualization platform or contact your provider.${NC}"
				exit 0
			fi
			log_warn "User chose to continue with incompatible virtualization: $virt_warning"
			log_warn "Installation may fail - Docker may not work on this platform"
			# Allow the installer to continue even if the Docker stack cannot start,
			# so we can still configure things like reverse proxies and SSL.
			ALLOW_BROKEN_STACK=true
		fi
	}

	# Handle configuration menu if requested via --config flag
	if [ "$SHOW_CONFIG_MENU" = true ]; then
		COMPONENT_TYPE="8"
	fi

	# Environment overrides for non-interactive mode (must run before menus).
	# Do not clear COMPONENT_TYPE on empty FP_COMPONENT - --config may have set it.
	case "${FP_COMPONENT:-}" in
	panel) COMPONENT_TYPE="1" ;;
	wings) COMPONENT_TYPE="2" ;;
	cli) COMPONENT_TYPE="3" ;;
	ssl) COMPONENT_TYPE="4" ;;
	db | databases) COMPONENT_TYPE="5" ;;
	proxmox | feathertail | tail) COMPONENT_TYPE="6" ;;
	featherquilld) COMPONENT_TYPE="7" ;;
	config | configuration) COMPONENT_TYPE="8" ;;
	*) ;;
	esac

	case "${FP_ACTION:-}" in
	install) INST_TYPE="1" ;;
	uninstall) INST_TYPE="2" ;;
	update) INST_TYPE="3" ;;
	db_remote)
		COMPONENT_TYPE="5"
		INST_TYPE="1"
		;;
	*) ;;
	esac

	while [[ ! "$COMPONENT_TYPE" =~ ^[1-8]$ ]]; do
		show_main_menu
		prompt "${BOLD}Enter component${NC} ${BLUE}(1/2/3/4/5/6/7/8)${NC}: " COMPONENT_TYPE
		if [[ ! "$COMPONENT_TYPE" =~ ^[1-8]$ ]]; then
			echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC}, ${YELLOW}2${NC}, ${YELLOW}3${NC}, ${YELLOW}4${NC}, ${YELLOW}5${NC}, ${YELLOW}6${NC}, ${YELLOW}7${NC}, or ${YELLOW}8${NC}."
			sleep 1
		fi
	done

	# Show appropriate menu based on component selection
	if [ "$COMPONENT_TYPE" = "1" ]; then
		# Panel operations
		prompt_panel_install_mode "Operation Selection"
		if [ "$PANEL_INSTALL_MODE" = "source" ]; then
			while [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; do
				show_panel_menu
				echo ""
				prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1/2/3)${NC}: " INST_TYPE
				if [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; then
					echo ""
					echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
					echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Install), ${BOLD}2${NC} (Uninstall), or ${BOLD}3${NC} (Update)${NC}"
					echo ""
					sleep 2
				fi
			done
		else
			while [[ ! "$INST_TYPE" =~ ^[1-7]$ ]]; do
				show_panel_menu
				echo ""
				prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1/2/3/4/5/6/7)${NC}: " INST_TYPE
				if [[ ! "$INST_TYPE" =~ ^[1-7]$ ]]; then
					echo ""
					echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
					echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Install), ${BOLD}2${NC} (Uninstall), ${BOLD}3${NC} (Update), ${BOLD}4${NC} (Backup), ${BOLD}5${NC} (Info), ${BOLD}6${NC} (Firewall), or ${BOLD}7${NC} (Web Server)${NC}"
					echo ""
					sleep 2
				fi
			done
		fi

		# Add confirmation for destructive operations
		if [ "$INST_TYPE" = "2" ]; then
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}⚠️  WARNING: Uninstall Operation${NC}"
			draw_hr
			echo -e "${YELLOW}This will permanently delete:${NC}"
			echo -e "  ${RED}•${NC} All FeatherPanel Docker containers"
			echo -e "  ${RED}•${NC} All Panel data and configuration"
			echo -e "  ${RED}•${NC} Installation files"
			echo ""
			draw_hr
			confirm_uninstall=""
			prompt "${BOLD}${RED}Are you absolutely sure you want to uninstall?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_uninstall
			if [ "$confirm_uninstall" != "yes" ]; then
				echo -e "${GREEN}Uninstallation cancelled.${NC}"
				exit 0
			fi
		fi
	elif [ "$COMPONENT_TYPE" = "2" ]; then
		# Wings operations
		while [[ ! "$INST_TYPE" =~ ^[1-4]$ ]]; do
			show_wings_menu
			echo ""
			prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1/2/3/4)${NC}: " INST_TYPE
			if [[ ! "$INST_TYPE" =~ ^[1-4]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Install), ${BOLD}2${NC} (Uninstall), ${BOLD}3${NC} (Update), or ${BOLD}4${NC} (Backup Manager)${NC}"
				echo ""
				sleep 2
			fi
		done

		# Add confirmation for destructive operations
		if [ "$INST_TYPE" = "2" ]; then
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}⚠️  WARNING: Uninstall Operation${NC}"
			draw_hr
			echo -e "${YELLOW}This will permanently delete:${NC}"
			echo -e "  ${RED}•${NC} FeatherWings systemd service"
			echo -e "  ${RED}•${NC} Wings binary"
			echo -e "  ${RED}•${NC} Configuration and data (optional)"
			echo ""
			draw_hr
			confirm_uninstall=""
			prompt "${BOLD}${RED}Are you absolutely sure you want to uninstall?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_uninstall
			if [ "$confirm_uninstall" != "yes" ]; then
				echo -e "${GREEN}Uninstallation cancelled.${NC}"
				exit 0
			fi
		fi
	elif [ "$COMPONENT_TYPE" = "3" ]; then
		# CLI operations
		while [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; do
			show_cli_menu
			echo ""
			prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1/2/3)${NC}: " INST_TYPE
			if [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Install), ${BOLD}2${NC} (Uninstall), or ${BOLD}3${NC} (Update)${NC}"
				echo ""
				sleep 2
			fi
		done

		# Add confirmation for destructive operations
		if [ "$INST_TYPE" = "2" ]; then
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}⚠️  WARNING: Uninstall Operation${NC}"
			draw_hr
			echo -e "${YELLOW}This will permanently delete:${NC}"
			echo -e "  ${RED}•${NC} FeatherPanel CLI binary"
			echo -e "  ${RED}•${NC} feathercli command"
			echo ""
			draw_hr
			confirm_uninstall=""
			prompt "${BOLD}${RED}Are you absolutely sure you want to uninstall?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_uninstall
			if [ "$confirm_uninstall" != "yes" ]; then
				echo -e "${GREEN}Uninstallation cancelled.${NC}"
				exit 0
			fi
		fi
	elif [ "$COMPONENT_TYPE" = "4" ]; then
		# SSL operations
		while [[ ! "$INST_TYPE" =~ ^[1-5]$ ]]; do
			show_ssl_menu
			echo ""
			prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1/2/3/4/5)${NC}: " INST_TYPE
			if [[ ! "$INST_TYPE" =~ ^[1-5]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Install Certbot), ${BOLD}2${NC} (HTTP Cert), ${BOLD}3${NC} (DNS Cert), ${BOLD}4${NC} (Auto-Renewal), or ${BOLD}5${NC} (acme.sh)${NC}"
				echo ""
				sleep 2
			fi
		done
	elif [ "$COMPONENT_TYPE" = "5" ]; then
		# Database operations
		while [[ ! "$INST_TYPE" =~ ^[1]$ ]]; do
			show_databases_menu
			echo ""
			prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1)${NC}: " INST_TYPE
			if [[ ! "$INST_TYPE" =~ ^[1]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Remote Databases Setup)${NC}"
				echo ""
				sleep 2
			fi
		done
	elif [ "$COMPONENT_TYPE" = "6" ]; then
		while [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; do
			show_feathertail_menu
			echo ""
			prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1/2/3)${NC}: " INST_TYPE
			if [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Install), ${BOLD}2${NC} (Uninstall), or ${BOLD}3${NC} (Update)${NC}"
				echo ""
				sleep 2
			fi
		done

		if [ "$INST_TYPE" = "2" ]; then
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}⚠️  WARNING: Uninstall Operation${NC}"
			draw_hr
			echo -e "${YELLOW}This will permanently delete:${NC}"
			echo -e "  ${RED}•${NC} FeatherTail systemd service"
			echo -e "  ${RED}•${NC} FeatherTail binary / APT package"
			echo -e "  ${RED}•${NC} Configuration and data (optional)"
			echo ""
			draw_hr
			confirm_uninstall=""
			prompt "${BOLD}${RED}Are you absolutely sure you want to uninstall?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_uninstall
			if [ "$confirm_uninstall" != "yes" ]; then
				echo -e "${GREEN}Uninstallation cancelled.${NC}"
				exit 0
			fi
		fi
	elif [ "$COMPONENT_TYPE" = "7" ]; then
		while [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; do
			show_featherquilld_menu
			echo ""
			prompt "${BOLD}${CYAN}Select operation${NC} ${BLUE}(1/2/3)${NC}: " INST_TYPE
			if [[ ! "$INST_TYPE" =~ ^[1-3]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Install), ${BOLD}2${NC} (Uninstall), or ${BOLD}3${NC} (Update)${NC}"
				echo ""
				sleep 2
			fi
		done

		if [ "$INST_TYPE" = "2" ]; then
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}⚠️  WARNING: Uninstall Operation${NC}"
			draw_hr
			echo -e "${YELLOW}This will permanently delete:${NC}"
			echo -e "  ${RED}•${NC} FeatherQuilld systemd service"
			echo -e "  ${RED}•${NC} FeatherQuilld binary"
			echo -e "  ${RED}•${NC} Configuration and data (optional)"
			echo ""
			draw_hr
			confirm_uninstall=""
			prompt "${BOLD}${RED}Are you absolutely sure you want to uninstall?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_uninstall
			if [ "$confirm_uninstall" != "yes" ]; then
				echo -e "${GREEN}Uninstallation cancelled.${NC}"
				exit 0
			fi
		fi
	elif [ "$COMPONENT_TYPE" = "8" ]; then
		# Configuration Management
		manage_configuration
		SCRIPT_PATH="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
		exec bash "$SCRIPT_PATH" "$@"
	fi

	# Environment overrides for dev mode
	if [ -n "${FP_DEV:-}" ] && [ "${FP_DEV}" = "true" ]; then
		USE_DEV=true
	fi
	if [ -n "${FP_DEV_BRANCH:-}" ]; then
		USE_DEV=true
		DEV_BRANCH="${FP_DEV_BRANCH}"
	fi
	if [ -n "${FP_DEV_SHA:-}" ]; then
		USE_DEV=true
		DEV_SHA="${FP_DEV_SHA}"
	fi

	reinstall="n"
	CF_TUNNEL_SETUP=""
	CF_TUNNEL_TOKEN=""
	CF_TUNNEL_MODE=""
	CF_API_KEY=""
	CF_EMAIL=""
	CF_HOSTNAME=""
	confirm="n"
	has_ssl="false"
	panel_domain=""
	PANEL_SSL_CHOICE=""
	ALLOW_BROKEN_STACK=false

	# Handle operations based on component and action
	if [ "$COMPONENT_TYPE" = "1" ] && [ "$INST_TYPE" = "1" ]; then
		# Panel Install
		if [ "${PANEL_INSTALL_MODE:-$(get_panel_install_mode)}" = "source" ]; then
			show_source_mode_support_warning
			set_panel_install_mode "source" || true
			select_source_release_mode
			if ! run_source_prereqs_from_github; then
				log_error "Source prerequisites failed."
				upload_logs_on_fail || true
				support_hint
				exit 1
			fi
			if ! run_source_subscript_from_github "panel"; then
				log_error "Source install failed."
				upload_logs_on_fail || true
				support_hint
				exit 1
			fi
			set_panel_install_mode "source" || true
			install_featherpanel_command
			log_success "FeatherPanel source installation completed successfully."
			log_info "Installation log saved at: $LOG_FILE"
			support_hint
			exit 0
		fi
		set_panel_install_mode "$PANEL_INSTALL_MODE" || true

		# Check if FeatherPanel is already installed (unless skip flag is set)
		if [ "$SKIP_INSTALL_CHECK" = false ]; then
			INSTALLED=false

			# Check for .installed file
			if [ -f /var/www/featherpanel/.installed ]; then
				INSTALLED=true
			fi

			# Check for docker-compose.yml
			if [ -f /var/www/featherpanel/docker-compose.yml ]; then
				INSTALLED=true
			fi

			# Check if containers are running
			if command -v docker >/dev/null 2>&1; then
				if docker ps --format '{{.Names}}' 2>/dev/null | grep -q "featherpanel_backend\|featherpanel_frontend\|featherpanel_mysql\|featherpanel_redis"; then
					INSTALLED=true
				fi
			fi

			if [ "$INSTALLED" = true ]; then
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${YELLOW}${BOLD}⚠️  FeatherPanel Already Installed${NC}"
				draw_hr
				echo ""
				echo -e "${BLUE}FeatherPanel appears to be already installed on this system.${NC}"
				echo ""
				echo -e "${BLUE}Detected installation indicators:${NC}"
				[ -f /var/www/featherpanel/.installed ] && echo -e "  ${GREEN}✓${NC} Installation marker file exists"
				[ -f /var/www/featherpanel/docker-compose.yml ] && echo -e "  ${GREEN}✓${NC} docker-compose.yml found"
				if command -v docker >/dev/null 2>&1 && docker ps --format '{{.Names}}' 2>/dev/null | grep -q "featherpanel"; then
					echo -e "  ${GREEN}✓${NC} FeatherPanel containers are running"
				fi
				echo ""
				echo -e "${YELLOW}What would you like to do?${NC}"
				echo -e "  ${GREEN}[1]${NC} Update existing installation (recommended)"
				echo -e "  ${YELLOW}[2]${NC} Reinstall (will stop and remove existing containers)"
				echo -e "  ${RED}[3]${NC} Exit and keep current installation"
				echo ""
				draw_hr
				reinstall_choice=""
				while [[ ! "$reinstall_choice" =~ ^[123]$ ]]; do
					prompt "${BOLD}Enter choice${NC} ${BLUE}(1/2/3)${NC}: " reinstall_choice
					if [[ ! "$reinstall_choice" =~ ^[123]$ ]]; then
						echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC}, ${YELLOW}2${NC}, or ${YELLOW}3${NC}."
						sleep 1
					fi
				done

				case $reinstall_choice in
				1)
					echo ""
					echo -e "${GREEN}To update FeatherPanel, please run the installer again and select:${NC}"
					echo -e "  ${CYAN}•${NC} Component: ${BOLD}Panel${NC} (option 1)"
					echo -e "  ${CYAN}•${NC} Operation: ${BOLD}Update Panel${NC} (option 2)"
					echo ""
					echo -e "${BLUE}Or use: ${BOLD}FP_COMPONENT=panel FP_ACTION=update $0${NC}"
					echo ""
					exit 0
					;;
				2)
					echo ""
					log_warn "Reinstalling will stop and remove existing containers."
					confirm_reinstall=""
					prompt "${BOLD}${RED}Are you sure you want to reinstall?${NC} ${BLUE}(type 'yes' to confirm)${NC}: " confirm_reinstall
					if [ "$confirm_reinstall" != "yes" ]; then
						echo -e "${GREEN}Reinstallation cancelled.${NC}"
						exit 0
					fi
					log_info "Proceeding with reinstallation..."
					# Stop and remove existing containers before reinstalling
					if [ -f /var/www/featherpanel/docker-compose.yml ] && command -v docker >/dev/null 2>&1; then
						log_info "Stopping existing FeatherPanel containers..."
						cd /var/www/featherpanel || true
						docker compose down -v >/dev/null 2>&1 || true
					fi
					# Remove .installed marker to allow fresh installation
					rm -f /var/www/featherpanel/.installed
					# Continue with installation (will overwrite)
					;;
				3)
					echo -e "${GREEN}Exiting. Current installation will remain unchanged.${NC}"
					exit 0
					;;
				esac
			fi
		else
			log_warn "Installation check skipped via --skip-install-check flag"
		fi

		# Release type selection (only if not already set via CLI/env)
		if [ "$USE_DEV" != "true" ] && [ -z "${FP_DEV:-}" ]; then
			RELEASE_TYPE=""
			while [[ ! "$RELEASE_TYPE" =~ ^[1-3]$ ]]; do
				show_release_type_menu
				prompt "${BOLD}Enter release type${NC} ${BLUE}(1/2/3)${NC}: " RELEASE_TYPE
				if [[ ! "$RELEASE_TYPE" =~ ^[1-3]$ ]]; then
					echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC}, ${YELLOW}2${NC}, or ${YELLOW}3${NC}."
					sleep 1
				fi
			done

			case $RELEASE_TYPE in
			1)
				USE_DEV=false
				log_info "Stable release selected"
				;;
			2)
				USE_DEV=true
				DEV_BRANCH="develop"
				log_info "Development build from develop branch selected"
				;;
			3)
				USE_DEV=true
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${BOLD}${CYAN}Custom Development Build${NC}"
				draw_hr
				echo ""
				echo -e "${BLUE}Enter the branch name (default: develop)${NC}"
				prompt "${BOLD}Branch name${NC} ${BLUE}(e.g., develop, main)${NC}: " DEV_BRANCH
				if [ -z "$DEV_BRANCH" ]; then
					DEV_BRANCH="develop"
				fi

				echo ""
				echo -e "${BLUE}Enter a specific commit SHA (optional)${NC}"
				echo -e "${BLUE}Leave empty to use the latest commit from the branch${NC}"
				prompt "${BOLD}Commit SHA${NC} ${BLUE}(7+ characters, optional)${NC}: " DEV_SHA
				if [ -n "$DEV_SHA" ] && [ ${#DEV_SHA} -lt 7 ]; then
					log_warn "Commit SHA should be at least 7 characters. Using latest from branch instead."
					DEV_SHA=""
				fi
				log_info "Custom dev build selected: branch=$DEV_BRANCH, sha=${DEV_SHA:-latest}"
				;;
			esac
		fi

		# Unified access method selection
		ACCESS_METHOD=""
		# Env override for access method
		if [ -n "${FP_ACCESS_METHOD:-}" ]; then
			ACCESS_METHOD="$FP_ACCESS_METHOD"
		fi

		while [[ ! "$ACCESS_METHOD" =~ ^[1-4]$ ]]; do
			show_access_method_menu
			prompt "${BOLD}Enter access method${NC} ${BLUE}(1/2/3/4)${NC}: " ACCESS_METHOD
			if [[ ! "$ACCESS_METHOD" =~ ^[1-4]$ ]]; then
				echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC}, ${YELLOW}2${NC}, ${YELLOW}3${NC} or ${YELLOW}4${NC}."
				sleep 1
			fi
		done

		case $ACCESS_METHOD in
		1)
			# Cloudflare Tunnel
			CF_TUNNEL_SETUP="y"
			REVERSE_PROXY_TYPE="none"

			# Env override
			if [ -n "${FP_CF_MODE:-}" ]; then CF_TUNNEL_MODE="$FP_CF_MODE"; fi
			while [[ ! "$CF_TUNNEL_MODE" =~ ^[12]$ ]]; do
				show_cf_mode_menu
				prompt "${BOLD}Enter mode${NC} ${BLUE}(1/2)${NC}: " CF_TUNNEL_MODE
				if [[ ! "$CF_TUNNEL_MODE" =~ ^[12]$ ]]; then
					echo -e "${RED}Invalid input.${NC} Enter ${YELLOW}1${NC} or ${YELLOW}2${NC}."
					sleep 1
				fi
			done

			if [ "$CF_TUNNEL_MODE" == "1" ]; then
				# Show Cloudflare Zero Trust requirements
				print_info_box "Cloudflare Zero Trust Requirements" \
					"⚠️  IMPORTANT: Before proceeding, ensure you have:" \
					"" \
					"  ${GREEN}✓${NC} Set up Cloudflare Zero Trust in your Cloudflare dashboard" \
					"  ${GREEN}✓${NC} Added a valid billing address to your Cloudflare account" \
					"  ${GREEN}✓${NC} Verified your Cloudflare account email" \
					"" \
					"${YELLOW}Note:${NC} Cloudflare Tunnels require Zero Trust to be enabled" \
					"${YELLOW}Note:${NC} A valid billing address is required for tunnel creation"

				cf_ready=""
				prompt "${BOLD}${CYAN}Have you set up Cloudflare Zero Trust and added a billing address?${NC} ${BLUE}(y/n)${NC}: " cf_ready
				if [[ ! "$cf_ready" =~ ^[yY]$ ]]; then
					echo -e "${YELLOW}Please set up Cloudflare Zero Trust and add a billing address first.${NC}"
					echo -e "${BLUE}Visit: https://one.dash.cloudflare.com/${NC}"
					echo -e "${BLUE}Then run this installer again.${NC}"
					exit 0
				fi

				echo ""
				log_info "Entering Full Automatic setup for Cloudflare Tunnel."
				[ -n "${FP_EMAIL:-}" ] && CF_EMAIL="$FP_EMAIL"
				[ -n "${FP_API_KEY:-}" ] && CF_API_KEY="$FP_API_KEY"
				[ -n "${FP_HOSTNAME:-}" ] && CF_HOSTNAME="$FP_HOSTNAME"
				while [ -z "$CF_EMAIL" ]; do
					prompt "${BOLD}Cloudflare Email${NC}: " CF_EMAIL
				done
				while [ -z "$CF_API_KEY" ]; do
					prompt_secret "${BOLD}Cloudflare Global API Key${NC}: " CF_API_KEY
				done
				while [ -z "$CF_HOSTNAME" ]; do
					prompt "${BOLD}Hostname${NC} ${BLUE}(e.g., panel.example.com)${NC}: " CF_HOSTNAME
				done
			else
				echo -e "${YELLOW}Semi-Automatic mode selected.${NC}"
				[ -n "${FP_TUNNEL_TOKEN:-}" ] && CF_TUNNEL_TOKEN="$FP_TUNNEL_TOKEN"
				while [ -z "$CF_TUNNEL_TOKEN" ]; do
					prompt_secret "${BOLD}Cloudflare Tunnel Token${NC}: " CF_TUNNEL_TOKEN
				done
			fi
			;;
		2)
			# Nginx Reverse Proxy
			CF_TUNNEL_SETUP="n"
			REVERSE_PROXY_TYPE="nginx"
			log_info "Nginx reverse proxy selected."

			# Get domain immediately
			if [ -t 1 ]; then clear; fi
			print_banner
			draw_hr
			echo -e "${BOLD}${CYAN}Domain Configuration${NC}"
			draw_hr
			while [ -z "$panel_domain" ]; do
				prompt "${BOLD}Enter Panel domain name${NC} ${BLUE}(e.g., panel.example.com or subdomain.example.com)${NC}: " panel_domain
				if [ -z "$panel_domain" ]; then
					echo -e "${RED}Domain name cannot be empty.${NC}"
				fi
			done
			log_info "Domain set to: $panel_domain"
			echo ""
			echo -e "${YELLOW}${BOLD}Using SSL (HTTPS) is strongly recommended, especially for production installs.${NC}"
			echo -e "${BLUE}An SSL certificate can be created automatically using Let's Encrypt.${NC}"
			prompt "${BOLD}Do you want to use SSL (HTTPS) for this domain?${NC} ${BLUE}(recommended) (y/n)${NC}: " PANEL_SSL_CHOICE
			;;
		3)
			# Apache2 Reverse Proxy
			CF_TUNNEL_SETUP="n"
			REVERSE_PROXY_TYPE="apache"
			log_info "Apache2 reverse proxy selected."

			# Get domain immediately
			if [ -t 1 ]; then clear; fi
			print_banner
			draw_hr
			echo -e "${BOLD}${CYAN}Domain Configuration${NC}"
			draw_hr
			while [ -z "$panel_domain" ]; do
				prompt "${BOLD}Enter Panel domain name${NC} ${BLUE}(e.g., panel.example.com or subdomain.example.com)${NC}: " panel_domain
				if [ -z "$panel_domain" ]; then
					echo -e "${RED}Domain name cannot be empty.${NC}"
				fi
			done
			log_info "Domain set to: $panel_domain"
			echo ""
			echo -e "${YELLOW}${BOLD}Using SSL (HTTPS) is strongly recommended, especially for production installs.${NC}"
			echo -e "${BLUE}An SSL certificate can be created automatically using Let's Encrypt.${NC}"
			prompt "${BOLD}Do you want to use SSL (HTTPS) for this domain?${NC} ${BLUE}(recommended) (y/n)${NC}: " PANEL_SSL_CHOICE
			;;
		4)
			# Direct Access (home hosting / no domain)
			CF_TUNNEL_SETUP="n"
			REVERSE_PROXY_TYPE="none"
			panel_port=$(get_panel_port)
			log_info "Direct access selected - no domain or SSL needed."
			log_info "Access the Panel at http://YOUR_IP:${panel_port} (open port ${panel_port} in your firewall if needed)."
			;;
		esac

		# Check virtualization compatibility before installing Docker
		check_virtualization_compatibility

		install_packages curl unzip jq socat
		if command -v docker &>/dev/null; then
			log_info "Docker is already installed."
		else
			log_step "Installing Docker engine (this may take a minute)..."
			curl -sSL https://get.docker.com/ | CHANNEL=stable bash >>"$LOG_FILE" 2>&1
			systemctl enable --now docker 2>&1 | tee -a "$LOG_FILE" >/dev/null
			usermod -aG docker "$USER" 2>&1 | tee -a "$LOG_FILE" >/dev/null || true
			log_success "Docker installed. You may need to re-login for group changes to take effect."
		fi

		# Check ARM architecture and handle accordingly
		ARCH=$(uname -m)
		if [[ "$ARCH" == "aarch64" ]] || [[ "$ARCH" == "arm64" ]]; then
			log_info "ARM64 architecture detected: $ARCH"
			log_success "Native ARM64 Docker images are available - no emulation needed."
		elif [[ "$ARCH" == "armv7l" ]] || [[ "$ARCH" == "armv6l" ]]; then
			if [ "$FORCE_ARM" = true ]; then
				log_warn "Unsupported ARM architecture detected: $ARCH (--force-arm flag set)"
			else
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${YELLOW}${BOLD}⚠️  Unsupported ARM Architecture Detected${NC}"
				draw_hr
				echo ""
				echo -e "${YELLOW}${BOLD}IMPORTANT NOTICE:${NC}"
				echo -e "${BLUE}FeatherPanel provides native images for ${BOLD}amd64${NC} and ${BOLD}arm64 (aarch64)${NC} only.${NC}"
				echo -e "${BLUE}Your system architecture (${BOLD}$ARCH${NC}) is not natively supported.${NC}"
				echo ""
				echo -e "${BLUE}To allow FeatherPanel to run on your ARM system, the installer will:${NC}"
				echo -e "  ${CYAN}•${NC} Install QEMU virtualization and emulation packages"
				echo -e "  ${CYAN}•${NC} Configure Docker to use emulation for amd64 containers"
				echo -e "  ${CYAN}•${NC} Run FeatherPanel containers through emulation"
				echo ""
				echo -e "${YELLOW}${BOLD}Performance Notice:${NC}"
				echo -e "${YELLOW}Running FeatherPanel through emulation will result in:${NC}"
				echo -e "  ${YELLOW}•${NC} Slower container startup times"
				echo -e "  ${YELLOW}•${NC} Higher CPU and memory usage"
				echo -e "  ${YELLOW}•${NC} Reduced overall performance compared to native systems"
				echo ""
				echo -e "${GREEN}${BOLD}Recommendation:${NC}"
				echo -e "${GREEN}For better performance, please use an AMD64/x86_64 or ARM64 (aarch64) CPU.${NC}"
				echo ""
				draw_hr
				echo ""
				log_info "Unsupported ARM architecture detected: $ARCH"
				log_info "Proceeding with QEMU emulation setup..."
			fi
			setup_qemu_emulation
		fi

		mkdir -p /var/www/featherpanel
		mkdir -p "$BACKUP_DIR"
		cd /var/www/featherpanel || exit 1

		# Only create Cloudflare .env if Cloudflare Tunnel is selected
		if [[ "$CF_TUNNEL_SETUP" =~ ^[yY]$ ]]; then
			ensure_env_cloudflare
		fi
		ensure_docker_updater_env
		setup_host_docker_updater

		if [ ! -f /var/www/featherpanel/docker-compose.yml ]; then
			COMPOSE_URL=$(get_compose_file_url)
			if ! run_with_spinner "Downloading docker-compose.yml for FeatherPanel" "docker-compose.yml downloaded." \
				curl -fsSL -o /var/www/featherpanel/docker-compose.yml "$COMPOSE_URL"; then
				exit 1
			fi
		fi

		apply_panel_port_to_compose "/var/www/featherpanel/docker-compose.yml"

		# Modify docker-compose.yml for dev images if dev mode is enabled
		# (Only show confirmation if not already confirmed via GUI)
		if [ "$USE_DEV" = true ]; then
			DEV_TAG=$(get_dev_image_tag)
			log_info "Using dev release mode with tag: $DEV_TAG"

			# Only show confirmation if this wasn't selected via GUI menu
			# (We can detect this by checking if RELEASE_TYPE was set)
			if [ -z "${RELEASE_TYPE:-}" ]; then
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${YELLOW}${BOLD}⚠️  Development Release Mode${NC}"
				draw_hr
				echo ""
				echo -e "${YELLOW}You are installing a ${BOLD}development release${NC} of FeatherPanel.${NC}"
				echo ""
				echo -e "${BLUE}Dev Release Information:${NC}"
				if [ -n "$DEV_BRANCH" ]; then
					echo -e "  ${CYAN}•${NC} Branch: ${BOLD}$DEV_BRANCH${NC}"
				else
					echo -e "  ${CYAN}•${NC} Branch: ${BOLD}develop${NC} (default)"
				fi
				if [ -n "$DEV_SHA" ]; then
					echo -e "  ${CYAN}•${NC} Commit: ${BOLD}$DEV_SHA${NC}"
				fi
				echo -e "  ${CYAN}•${NC} Image Tag: ${BOLD}$DEV_TAG${NC}"
				echo ""
				echo -e "${YELLOW}${BOLD}Warning:${NC} Development releases may be unstable and are not recommended for production use.${NC}"
				echo ""
				draw_hr
				dev_confirm=""
				prompt "${BOLD}Continue with dev release installation?${NC} ${BLUE}(y/n)${NC}: " dev_confirm
				if [[ ! "$dev_confirm" =~ ^[yY]$ ]]; then
					echo -e "${GREEN}Installation cancelled.${NC}"
					exit 0
				fi
			fi

			modify_compose_for_dev "/var/www/featherpanel/docker-compose.yml" "$DEV_TAG" "$DEV_TAG"
		fi

		print_banner

		# Check ARM architecture (native ARM64 is supported, no emulation needed)
		ARCH=$(uname -m)
		if [[ "$ARCH" == "aarch64" ]] || [[ "$ARCH" == "arm64" ]]; then
			log_info "ARM64 architecture detected: $ARCH - native images available"
		elif [[ "$ARCH" == "armv7l" ]] || [[ "$ARCH" == "armv6l" ]]; then
			if [ "$FORCE_ARM" = true ]; then
				log_warn "Unsupported ARM architecture detected: $ARCH (--force-arm flag set)"
			else
				log_info "Unsupported ARM architecture detected: $ARCH - QEMU emulation will be used"
			fi
		fi

		# Stop all existing FeatherPanel containers (including old v1 containers) before starting
		stop_all_featherpanel_containers

		if ! run_with_spinner "Starting FeatherPanel stack" "FeatherPanel stack started." docker compose up -d; then
			log_error "Failed to start FeatherPanel stack"
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}Container Start Failure${NC}"
			draw_hr

			# Check Docker logs for common errors
			log_info "Checking Docker container logs..."
			if command -v docker >/dev/null 2>&1; then
				CONTAINER_LOGS=$(compose_logs 50 2>&1 || echo "")

				if echo "$CONTAINER_LOGS" | grep -qi "exec format error"; then
					echo -e "${RED}${BOLD}Detected: Exec Format Error${NC}"
					echo -e "${YELLOW}This typically means QEMU emulation is not properly configured.${NC}"
					ARCH=$(uname -m)
					echo -e "${YELLOW}Your system architecture: ${BOLD}$ARCH${NC}"
					echo ""
					echo -e "${BLUE}Solution:${NC} Ensure QEMU and binfmt-support are installed and properly configured."
					echo -e "${BLUE}Try:${NC} apt-get install -y qemu qemu-user-static binfmt-support"
				elif echo "$CONTAINER_LOGS" | grep -qi "no space left"; then
					echo -e "${RED}${BOLD}Detected: No Space Left on Device${NC}"
					echo -e "${YELLOW}Your system is out of disk space.${NC}"
					echo -e "${BLUE}Solution:${NC} Free up disk space and try again."
				elif echo "$CONTAINER_LOGS" | grep -qi "permission denied"; then
					echo -e "${RED}${BOLD}Detected: Permission Denied${NC}"
					echo -e "${YELLOW}Docker permission issue detected.${NC}"
					echo -e "${BLUE}Solution:${NC} Ensure Docker is properly configured and you have permissions."
				else
					echo -e "${YELLOW}Container logs (last 20 lines):${NC}"
					echo "$CONTAINER_LOGS" | tail -20
				fi
			fi

			echo ""
			draw_hr
			echo -e "${BLUE}For more details, check:${NC}"
			echo -e "  ${CYAN}•${NC} Docker logs: ${BOLD}docker compose -f /var/www/featherpanel/docker-compose.yml logs${NC}"
			echo -e "  ${CYAN}•${NC} Container status: ${BOLD}docker compose -f /var/www/featherpanel/docker-compose.yml ps${NC}"
			echo -e "  ${CYAN}•${NC} Installation log: ${BOLD}$LOG_FILE${NC}"
			draw_hr

			if [ "$ALLOW_BROKEN_STACK" = "true" ] && [ -n "$REVERSE_PROXY_TYPE" ] && [ "$REVERSE_PROXY_TYPE" != "none" ]; then
				log_warn "Continuing despite container start failure (incompatible virtualization)."
				log_warn "Reverse proxy and SSL setup will continue, but the Panel containers are not running."
			else
				upload_logs_on_fail
				exit 1
			fi
		fi

		# Verify containers are actually running
		sleep 2
		if ! compose_ps | grep -q "Up"; then
			log_error "Containers started but are not running"
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}Container Status Check Failed${NC}"
			draw_hr
			log_info "Container status:"
			compose_ps
			echo ""
			log_info "Recent container logs:"
			compose_logs 30
			echo ""
			draw_hr

			if [ "$ALLOW_BROKEN_STACK" = "true" ] && [ -n "$REVERSE_PROXY_TYPE" ] && [ "$REVERSE_PROXY_TYPE" != "none" ]; then
				log_warn "Continuing despite unhealthy containers (incompatible virtualization)."
				log_warn "Reverse proxy and SSL setup will continue, but the Panel containers may not be running."
			else
				upload_logs_on_fail
				exit 1
			fi
		fi

		if [[ "$CF_TUNNEL_SETUP" =~ ^[yY]$ ]]; then
			if [ "$CF_TUNNEL_MODE" == "1" ]; then
				if ! setup_cloudflare_tunnel_full_auto; then
					CF_TUNNEL_TOKEN=""
				fi
			fi
			setup_cloudflare_tunnel_client
		fi

		# Setup reverse proxy if selected and not using Cloudflare Tunnel
		if [ -n "$REVERSE_PROXY_TYPE" ] && [ "$REVERSE_PROXY_TYPE" != "none" ]; then
			log_step "Setting up reverse proxy..."

			# Domain should already be set from earlier prompt, but check just in case
			if [ -z "$panel_domain" ]; then
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${BOLD}${CYAN}Domain Configuration${NC}"
				draw_hr
				while [ -z "$panel_domain" ]; do
					prompt "${BOLD}Enter Panel domain name${NC} ${BLUE}(e.g., panel.example.com or subdomain.example.com)${NC}: " panel_domain
					if [ -z "$panel_domain" ]; then
						echo -e "${RED}Domain name cannot be empty.${NC}"
					fi
				done
			fi

			log_info "Using domain: $panel_domain"
			log_info "This will be the main domain for your FeatherPanel (not a subdirectory like /panel)."

			# Ask if user wants to set up SSL certificate
			setup_ssl_during_install="${PANEL_SSL_CHOICE:-}"
			if [ -z "$setup_ssl_during_install" ]; then
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${BOLD}${YELLOW}SSL Certificate Setup${NC}"
				draw_hr
				echo -e "${BLUE}Would you like to create an SSL certificate for $panel_domain now?${NC}"
				echo -e "${BLUE}This will set up HTTPS access automatically and is strongly recommended.${NC}"
				prompt "${BOLD}Create SSL certificate?${NC} ${BLUE}(y/n)${NC}: " setup_ssl_during_install
			fi

			ssl_created=false
			has_ssl="false"

			if [[ "$setup_ssl_during_install" =~ ^[yY]$ ]]; then
				# Install certbot and ensure the matching plugin exists (even if certbot was already present)
				ensure_certbot_with_proxy_plugin "$REVERSE_PROXY_TYPE"

				# Get public IP addresses for DNS guidance
				log_info "Detecting your server's public IP addresses..."
				detect_public_ips

				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				show_dns_setup_instructions "$panel_domain"
				prompt "${BOLD}Press Enter when you have created the DNS records${NC} ${BLUE}(and waited for propagation)${NC}: " ready_to_continue

				# Try to create SSL certificate using HTTP/Standalone method
				log_step "Creating SSL certificate for $panel_domain..."

				# Check if web server is running (we'll stop it temporarily if needed)
				webserver=""
				if systemctl is-active --quiet nginx; then
					webserver="nginx"
				elif systemctl is-active --quiet apache2; then
					webserver="apache"
				else
					webserver="standalone"
				fi

				# Create certificate
				case $webserver in
				nginx)
					if dpkg -l | grep -q "^ii.*python3-certbot-nginx"; then
						log_info "Using Nginx plugin for certificate creation..."
						if certbot certonly --nginx -d "$panel_domain" --non-interactive --agree-tos --email admin@"$panel_domain" >>"$LOG_FILE" 2>&1; then
							ssl_created=true
							has_ssl="true"
						fi
					else
						log_warn "Nginx plugin not installed. Using standalone method..."
						log_info "Stopping Nginx temporarily to free port 80..."
						systemctl stop nginx || true
						if certbot certonly --standalone -d "$panel_domain" --non-interactive --agree-tos --email admin@"$panel_domain" >>"$LOG_FILE" 2>&1; then
							ssl_created=true
							has_ssl="true"
						fi
						restart_nginx_after_standalone
					fi
					;;
				apache)
					if dpkg -l | grep -q "^ii.*python3-certbot-apache"; then
						log_info "Using Apache plugin for certificate creation..."
						if certbot certonly --apache -d "$panel_domain" --non-interactive --agree-tos --email admin@"$panel_domain" >>"$LOG_FILE" 2>&1; then
							ssl_created=true
							has_ssl="true"
						fi
					else
						log_warn "Apache plugin not installed. Using standalone method..."
						log_info "Stopping Apache temporarily to free port 80..."
						systemctl stop apache2 || true
						if certbot certonly --standalone -d "$panel_domain" --non-interactive --agree-tos --email admin@"$panel_domain" >>"$LOG_FILE" 2>&1; then
							ssl_created=true
							has_ssl="true"
						fi
						restart_apache_after_standalone
					fi
					;;
				standalone)
					log_info "Using standalone method for certificate creation..."
					if certbot certonly --standalone -d "$panel_domain" --non-interactive --agree-tos --email admin@"$panel_domain" >>"$LOG_FILE" 2>&1; then
						ssl_created=true
						has_ssl="true"
					fi
					;;
				esac

				if [ "$ssl_created" = true ]; then
					log_success "SSL certificate created successfully for $panel_domain"
				else
					log_warn "SSL certificate creation failed. Continuing with HTTP-only setup."
					log_info "You can create an SSL certificate later using the SSL Certificate menu."
					has_ssl="false"
				fi
			fi

			# Set up reverse proxy with or without SSL
			if [ "$REVERSE_PROXY_TYPE" = "nginx" ]; then
				if setup_nginx_reverse_proxy "$panel_domain" "$has_ssl"; then
					if [ "$has_ssl" = "true" ]; then
						log_success "Nginx reverse proxy configured with SSL for $panel_domain"
					else
						log_success "Nginx reverse proxy configured for $panel_domain"
					fi
				fi
			elif [ "$REVERSE_PROXY_TYPE" = "apache" ]; then
				if setup_apache_reverse_proxy "$panel_domain" "$has_ssl"; then
					if [ "$has_ssl" = "true" ]; then
						log_success "Apache reverse proxy configured with SSL for $panel_domain"
					else
						log_success "Apache reverse proxy configured for $panel_domain"
					fi
				fi
			fi

			# Ensure Panel is running
			if ! docker compose -f /var/www/featherpanel/docker-compose.yml ps | grep -q "Up"; then
				log_info "Ensuring FeatherPanel containers are running..."

				# Check architecture - ARM64 is natively supported
				ARCH=$(uname -m)
				if [[ "$ARCH" == "aarch64" ]] || [[ "$ARCH" == "arm64" ]]; then
					log_info "ARM64 architecture detected: $ARCH - native images available"
					# Try to start with native images
					if ! run_with_spinner "Starting FeatherPanel stack" "FeatherPanel stack started." \
						bash -c "cd /var/www/featherpanel && docker compose up -d"; then
						log_warn "Failed to start FeatherPanel. Reverse proxy configured but Panel is not running."
					fi
				elif [[ "$ARCH" == "armv7l" ]] || [[ "$ARCH" == "armv6l" ]]; then
					if [ "$FORCE_ARM" = true ]; then
						log_warn "Unsupported ARM architecture detected: $ARCH (--force-arm flag set)"
					else
						log_info "Unsupported ARM architecture detected: $ARCH - QEMU emulation will be used"
					fi
					# Try to start anyway (QEMU should be configured)
					if ! run_with_spinner "Starting FeatherPanel stack" "FeatherPanel stack started." \
						bash -c "cd /var/www/featherpanel && docker compose up -d"; then
						log_warn "Failed to start FeatherPanel. Reverse proxy configured but Panel is not running."
						log_info "Ensure QEMU emulation is properly configured."
					fi
				else
					if ! run_with_spinner "Starting FeatherPanel stack" "FeatherPanel stack started." \
						bash -c "cd /var/www/featherpanel && docker compose up -d"; then
						log_error "Failed to start FeatherPanel stack"
						echo ""
						draw_hr
						echo -e "${RED}${BOLD}Container Start Failure${NC}"
						draw_hr

						# Check Docker logs for common errors
						log_info "Checking Docker container logs..."
						CONTAINER_LOGS=$(compose_logs 50 2>&1 || echo "")

						if echo "$CONTAINER_LOGS" | grep -qi "exec format error"; then
							echo -e "${RED}${BOLD}Detected: Exec Format Error${NC}"
							echo -e "${YELLOW}This typically means QEMU emulation is not properly configured.${NC}"
							echo -e "${YELLOW}Your system architecture: ${BOLD}$ARCH${NC}"
							echo -e "${BLUE}Solution:${NC} Ensure QEMU and binfmt-support are installed."
						elif echo "$CONTAINER_LOGS" | grep -qi "no space left"; then
							echo -e "${RED}${BOLD}Detected: No Space Left on Device${NC}"
							echo -e "${YELLOW}Your system is out of disk space.${NC}"
						else
							echo -e "${YELLOW}Container logs (last 20 lines):${NC}"
							echo "$CONTAINER_LOGS" | tail -20
						fi

						echo ""
						draw_hr
						log_warn "Failed to start FeatherPanel. Reverse proxy is configured but Panel is not running."
						log_info "Check logs: docker compose -f /var/www/featherpanel/docker-compose.yml logs"
					else
						# Verify containers are actually running
						sleep 2
						if ! compose_ps | grep -q "Up"; then
							log_error "Containers started but are not running"
							log_info "Container status:"
							compose_ps
							log_warn "Panel containers failed to start. Check Docker logs for details."
						fi
					fi
				fi
			else
				log_info "FeatherPanel containers are already running."
			fi

			draw_hr
			if [ "$has_ssl" = "true" ]; then
				log_info "Reverse proxy configured with SSL. You can access FeatherPanel at https://$panel_domain"
			else
				log_info "Reverse proxy configured. You can access FeatherPanel at http://$panel_domain"
				log_info "To add SSL later, use the SSL Certificate options in the main menu."
			fi
			draw_hr
		fi

		touch /var/www/featherpanel/.installed

		# Install global featherpanel command
		install_featherpanel_command

		# Optional: guide user through Remote Database (MySQL/MariaDB) host setup
		if command -v mysql >/dev/null 2>&1 || command -v mariadb >/dev/null 2>&1 ||
			systemctl list-unit-files 2>/dev/null | grep -qE '^(mysql|mariadb)\.service'; then
			echo ""
			draw_hr
			print_centered "Remote Databases (Optional)" "$CYAN"
			draw_hr
			echo ""
			echo -e "  ${BLUE}FeatherPanel can manage databases on a separate MySQL/MariaDB host for your nodes.${NC}"
			echo -e "  ${BLUE}The Remote Databases helper can:${NC}"
			echo -e "    ${CYAN}•${NC} Enable external access on MySQL/MariaDB (0.0.0.0)"
			echo -e "    ${CYAN}•${NC} Open port 3306 in your firewall (if supported)"
			echo -e "    ${CYAN}•${NC} Create a '${BOLD}featherworker${NC}' superuser for automatic database creation"
			echo ""
			setup_remote_db=""
			prompt "${BOLD}Run Remote Databases setup now for this server?${NC} ${BLUE}(y/n)${NC}: " setup_remote_db
			if [[ "$setup_remote_db" =~ ^[yY]$ ]]; then
				setup_remote_mysql_host || log_warn "Remote Database helper encountered an error. You can run it again later."
			else
				log_info "Skipping Remote Database helper. You can configure it manually or add later."
			fi
		fi

		# Get public IP for access information
		PUBLIC_IP=$(curl -s ifconfig.me 2>/dev/null || curl -s ipinfo.io/ip 2>/dev/null || echo "Unable to detect")

		if [ -t 1 ]; then clear; fi
		print_banner
		draw_hr
		print_centered "🎉 Installation Complete!" "$GREEN"
		draw_hr
		echo ""

		log_success "Panel installation completed successfully!"
		if [ "$USE_DEV" = true ]; then
			log_warn "DEVELOPMENT RELEASE: This is a dev build and may be unstable."
		fi
		log_warn "IMPORTANT: The Panel may take up to 5 minutes to fully initialize."
		log_info "Please wait at least 5 minutes before trying to access the Panel."

		echo ""
		draw_hr
		print_centered "Panel Access Information" "$CYAN"
		draw_hr
		echo ""

		if [ "$USE_DEV" = true ]; then
			DEV_TAG=$(get_dev_image_tag)
			echo -e "  ${YELLOW}${BOLD}⚠️  Development Release${NC}"
			echo -e "     ${BLUE}• Using dev images with tag: ${CYAN}$DEV_TAG${NC}"
			if [ -n "$DEV_BRANCH" ]; then
				echo -e "     ${BLUE}• Branch: ${CYAN}$DEV_BRANCH${NC}"
			fi
			if [ -n "$DEV_SHA" ]; then
				echo -e "     ${BLUE}• Commit: ${CYAN}$DEV_SHA${NC}"
			fi
			echo ""
		fi

		if [[ "$CF_TUNNEL_SETUP" =~ ^[yY]$ ]]; then
			echo -e "  ${GREEN}${BOLD}✓${NC} ${BOLD}Cloudflare Tunnel:${NC} ${CYAN}https://$CF_HOSTNAME${NC}"
			echo -e "     ${BLUE}• Secure HTTPS access via Cloudflare${NC}"
			echo -e "     ${BLUE}• No port forwarding required${NC}"
		elif [ -n "$REVERSE_PROXY_TYPE" ] && [ "$REVERSE_PROXY_TYPE" != "none" ]; then
			if [ "${has_ssl:-false}" = "true" ]; then
				echo -e "  ${GREEN}${BOLD}✓${NC} ${BOLD}Reverse Proxy with SSL:${NC} ${CYAN}https://$panel_domain${NC}"
				echo -e "     ${BLUE}• Secure HTTPS access enabled${NC}"
				echo -e "     ${BLUE}• SSL certificate configured automatically${NC}"
			else
				echo -e "  ${GREEN}${BOLD}✓${NC} ${BOLD}Reverse Proxy:${NC} ${CYAN}http://$panel_domain${NC}"
				echo -e "     ${BLUE}• Add SSL certificate later via SSL menu${NC}"
			fi
			echo -e "     ${BLUE}• Configure DNS to point to your server${NC}"
		else
			panel_port=$(get_panel_port)
			echo -e "  ${GREEN}${BOLD}✓${NC} ${BOLD}Direct Access (home hosting / no domain):${NC}"
			echo -e "     ${BLUE}• No domain or SSL required${NC}"
			echo -e "     ${BLUE}• Local: ${CYAN}http://localhost:${panel_port}${NC}"
			if [ "$PUBLIC_IP" != "Unable to detect" ]; then
				echo -e "     ${BLUE}• On your network: ${CYAN}http://$PUBLIC_IP:${panel_port}${NC}"
				echo -e "     ${YELLOW}• Open port ${panel_port} in your router/firewall if accessing from other devices${NC}"
			else
				echo -e "     ${BLUE}• On your network: ${CYAN}http://YOUR_SERVER_IP:${panel_port}${NC}"
				echo -e "     ${YELLOW}• Replace with your machine's IP; open port ${panel_port} if needed${NC}"
			fi
		fi

		echo ""
		draw_hr
		print_centered "👤 Administrator Account" "$YELLOW"
		draw_hr
		echo ""
		echo -e "  ${BOLD}${CYAN}IMPORTANT:${NC} ${YELLOW}The first user to register will automatically become the administrator.${NC}"
		echo -e "  ${BLUE}Make sure you are the first person to create an account!${NC}"
		echo ""
		draw_hr
		print_centered "📋 Next Steps" "$CYAN"
		draw_hr
		echo ""
		echo -e "  ${GREEN}1.${NC} ${BLUE}Wait 5 minutes${NC} for the Panel to fully initialize"
		echo -e "  ${GREEN}2.${NC} ${BLUE}Open the Panel URL${NC} in your web browser"
		echo -e "  ${GREEN}3.${NC} ${BLUE}Register the first account${NC} (this will be the administrator)"
		echo -e "  ${GREEN}4.${NC} ${BLUE}Complete the initial setup${NC} in the Panel interface"
		if [[ ! "$CF_TUNNEL_SETUP" =~ ^[yY]$ ]] && { [ -z "$REVERSE_PROXY_TYPE" ] || [ "$REVERSE_PROXY_TYPE" = "none" ]; }; then
			echo -e "  ${GREEN}5.${NC} ${BLUE}Optional: add SSL later${NC} via main menu → SSL Certificates (not required for home hosting)"
		fi
		echo ""
		draw_hr

		log_info "Installation log saved at: $LOG_FILE"
	elif [ "$COMPONENT_TYPE" = "1" ] && [ "$INST_TYPE" = "2" ]; then
		# Panel Uninstall
		if [ "${PANEL_INSTALL_MODE:-$(get_panel_install_mode)}" = "source" ]; then
			prompt "Are you sure you want to uninstall the source-based installation? (y/n): " confirm
			if [ "$confirm" = "y" ]; then
				remove_source_data="n"
				prompt "Delete source files at /var/www/featherpanel too? (y/n): " remove_source_data
				if [[ "$remove_source_data" =~ ^[yY]$ ]]; then
					export REMOVE_DATA=true
				else
					export REMOVE_DATA=false
				fi
				if ! run_source_subscript_from_github "remove"; then
					log_error "Source uninstall failed."
					upload_logs_on_fail || true
					support_hint
					exit 1
				fi
			else
				echo "Uninstallation cancelled."
				exit 0
			fi
			exit 0
		fi
		if ! is_featherpanel_installed; then
			echo "FeatherPanel does not appear to be installed. Nothing to uninstall."
			exit 0
		fi
		prompt "Are you sure you want to uninstall the Docker-based installation? (y/n): " confirm
		if [ "$confirm" = "y" ]; then
			uninstall_docker
		else
			echo "Uninstallation cancelled."
			exit 0
		fi
	elif [ "$COMPONENT_TYPE" = "1" ] && [ "$INST_TYPE" = "3" ]; then
		# Panel Update
		if [ "${PANEL_INSTALL_MODE:-$(get_panel_install_mode)}" = "source" ]; then
			select_source_release_mode
			if ! run_source_subscript_from_github "update"; then
				log_error "Source update failed."
				upload_logs_on_fail || true
				support_hint
				exit 1
			fi
			set_panel_install_mode "source" || true
			install_featherpanel_command
			log_success "FeatherPanel source update completed successfully."
			log_info "Installation log saved at: $LOG_FILE"
			exit 0
		fi

		if ! is_featherpanel_installed; then
			echo "FeatherPanel does not appear to be installed. Nothing to update."
			exit 0
		fi

		# Current updater is Docker-based; keep legacy installs auto-marked as docker.
		set_panel_install_mode "docker" || true

		# Check current installation type BEFORE doing anything
		CURRENT_IS_DEV=false
		if [ -f /var/www/featherpanel/docker-compose.yml ]; then
			if grep -q "featherpanel-backend:dev" /var/www/featherpanel/docker-compose.yml 2>/dev/null; then
				CURRENT_IS_DEV=true
			fi
		fi

		# Release type selection for updates (only if not already set via CLI/env)
		if [ "$USE_DEV" != "true" ] && [ -z "${FP_DEV:-}" ]; then
			if [ "$CURRENT_IS_DEV" = true ]; then
				# Currently on dev, ask if they want to stay on dev or switch to release
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${BOLD}${YELLOW}Current Installation Type${NC}"
				draw_hr
				echo ""
				echo -e "${BLUE}Your current installation is using ${BOLD}development builds${NC}.${NC}"
				echo ""
				echo -e "${BOLD}What would you like to do?${NC}"
				echo -e "  ${GREEN}[1]${NC} ${BOLD}Stay on Development Builds${NC} ${BLUE}(Update to latest dev)${NC}"
				echo -e "  ${YELLOW}[2]${NC} ${BOLD}Switch to Stable Release${NC} ${BLUE}(Recommended for production)${NC}"
				draw_hr
				update_choice=""
				while [[ ! "$update_choice" =~ ^[12]$ ]]; do
					prompt "${BOLD}Enter choice${NC} ${BLUE}(1/2)${NC}: " update_choice
					if [[ ! "$update_choice" =~ ^[12]$ ]]; then
						echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC} or ${YELLOW}2${NC}."
						sleep 1
					fi
				done

				if [ "$update_choice" = "1" ]; then
					USE_DEV=true
					# Try to detect current branch from compose file
					if grep -q "featherpanel-backend:dev-develop" /var/www/featherpanel/docker-compose.yml 2>/dev/null; then
						DEV_BRANCH="develop"
					elif grep -q "featherpanel-backend:dev-" /var/www/featherpanel/docker-compose.yml 2>/dev/null; then
						# Extract branch from tag
						EXTRACTED_BRANCH=$(grep "featherpanel-backend:dev-" /var/www/featherpanel/docker-compose.yml | sed -n 's/.*featherpanel-backend:dev-\([^-]*\).*/\1/p' | head -1)
						if [ -n "$EXTRACTED_BRANCH" ]; then
							DEV_BRANCH="$EXTRACTED_BRANCH"
						else
							DEV_BRANCH="develop"
						fi
					else
						DEV_BRANCH="develop"
					fi
					log_info "Staying on development builds (branch: $DEV_BRANCH)"
				else
					USE_DEV=false
					log_info "Switching to stable release"
				fi
			else
				# Currently on release, ask if they want to switch to dev
				if [ -t 1 ]; then clear; fi
				print_banner
				draw_hr
				echo -e "${BOLD}${CYAN}Update Type${NC}"
				draw_hr
				echo ""
				echo -e "${BLUE}Your current installation is using ${BOLD}stable release${NC}.${NC}"
				echo ""

				# Show configuration preference if set
				if [ "$PREFER_DEV" = "yes" ]; then
					echo -e "${YELLOW}(Preference configured: Development builds)${NC}"
					echo ""
				fi

				echo -e "${BOLD}What would you like to do?${NC}"
				echo -e "  ${GREEN}[1]${NC} ${BOLD}Update to Latest Stable Release${NC} ${BLUE}(Recommended)${NC}"
				echo -e "  ${YELLOW}[2]${NC} ${BOLD}Switch to Development Build${NC} ${BLUE}(Latest from develop branch)${NC}"
				echo -e "  ${CYAN}[3]${NC} ${BOLD}Switch to Custom Development Build${NC} ${BLUE}(Specific branch/commit)${NC}"
				draw_hr

				# Auto-select based on configuration preference if available
				update_choice=""
				if [ "$PREFER_DEV" = "yes" ] && [ -z "$DEV_BRANCH" ]; then
					update_choice="2"
					DEV_BRANCH="develop"
					log_info "Auto-selecting development build based on configuration preference"
				elif [ "$PREFER_DEV" = "yes" ] && [ -n "$DEV_BRANCH" ]; then
					update_choice="3"
					log_info "Auto-selecting custom development build based on configuration preference"
				else
					while [[ ! "$update_choice" =~ ^[1-3]$ ]]; do
						prompt "${BOLD}Enter choice${NC} ${BLUE}(1/2/3)${NC}: " update_choice
						if [[ ! "$update_choice" =~ ^[1-3]$ ]]; then
							echo -e "${RED}Invalid input.${NC} Please enter ${YELLOW}1${NC}, ${YELLOW}2${NC}, or ${YELLOW}3${NC}."
							sleep 1
						fi
					done
				fi

				case $update_choice in
				1)
					USE_DEV=false
					log_info "Updating to latest stable release"
					;;
				2)
					USE_DEV=true
					DEV_BRANCH="develop"
					log_info "Switching to development build from develop branch"
					;;
				3)
					USE_DEV=true
					if [ -t 1 ]; then clear; fi
					print_banner
					draw_hr
					echo -e "${BOLD}${CYAN}Custom Development Build${NC}"
					draw_hr
					echo ""
					echo -e "${BLUE}Enter the branch name (default: develop)${NC}"
					prompt "${BOLD}Branch name${NC} ${BLUE}(e.g., develop, main)${NC}: " DEV_BRANCH
					if [ -z "$DEV_BRANCH" ]; then
						DEV_BRANCH="develop"
					fi

					echo ""
					echo -e "${BLUE}Enter a specific commit SHA (optional)${NC}"
					echo -e "${BLUE}Leave empty to use the latest commit from the branch${NC}"
					prompt "${BOLD}Commit SHA${NC} ${BLUE}(7+ characters, optional)${NC}: " DEV_SHA
					if [ -n "$DEV_SHA" ] && [ ${#DEV_SHA} -lt 7 ]; then
						log_warn "Commit SHA should be at least 7 characters. Using latest from branch instead."
						DEV_SHA=""
					fi
					log_info "Switching to custom dev build: branch=$DEV_BRANCH, sha=${DEV_SHA:-latest}"
					;;
				esac
			fi
		fi

		print_banner
		log_step "Updating FeatherPanel components..."
		COMPOSE_URL=$(get_compose_file_url)
		if [ ! -f /var/www/featherpanel/docker-compose.yml ]; then
			if ! run_with_spinner "Downloading docker-compose.yml for FeatherPanel" "docker-compose.yml downloaded." \
				curl -fsSL -o /var/www/featherpanel/docker-compose.yml "$COMPOSE_URL"; then
				upload_logs_on_fail
				exit 1
			fi
		else
			if ! run_with_spinner "Refreshing docker-compose.yml from upstream" "docker-compose.yml refreshed." \
				curl -fsSL -o /var/www/featherpanel/docker-compose.yml "$COMPOSE_URL"; then
				log_warn "Could not refresh compose file; keeping existing copy."
			fi
		fi

		# Modify docker-compose.yml for dev images if dev mode is enabled
		if [ "$USE_DEV" = true ]; then
			DEV_TAG=$(get_dev_image_tag)
			log_info "Using dev release mode with tag: $DEV_TAG"
			modify_compose_for_dev "/var/www/featherpanel/docker-compose.yml" "$DEV_TAG" "$DEV_TAG"
		elif [ -f /var/www/featherpanel/docker-compose.yml ] && grep -q "featherpanel-backend:dev" /var/www/featherpanel/docker-compose.yml 2>/dev/null; then
			# Switching from dev to release - restore to latest
			log_info "Switching to release images (latest)"
			modify_compose_for_dev "/var/www/featherpanel/docker-compose.yml" "latest" "latest"
		fi

		apply_panel_port_to_compose "/var/www/featherpanel/docker-compose.yml"
		ensure_docker_updater_env
		setup_host_docker_updater

		# Ask user if they want to create a backup before updating
		ask_backup_before_update

		# Stop all existing FeatherPanel containers first (including old v1 containers)
		if ! run_with_spinner "Stopping all FeatherPanel containers" "All containers stopped." stop_all_featherpanel_containers; then
			log_warn "Some containers may not have stopped cleanly, continuing..."
		fi

		if ! run_with_spinner "Pulling FeatherPanel Docker images" "Docker images updated." bash -c "cd /var/www/featherpanel && docker compose pull"; then
			upload_logs_on_fail
			exit 1
		fi

		# Check ARM architecture - ARM64 is natively supported
		ARCH=$(uname -m)
		if [[ "$ARCH" == "aarch64" ]] || [[ "$ARCH" == "arm64" ]]; then
			log_info "ARM64 architecture detected: $ARCH"
			log_success "Native ARM64 Docker images are available - no emulation needed."
		elif [[ "$ARCH" == "armv7l" ]] || [[ "$ARCH" == "armv6l" ]]; then
			if [ "$FORCE_ARM" = true ]; then
				log_warn "Unsupported ARM architecture detected: $ARCH (--force-arm flag set)"
			else
				log_info "Unsupported ARM architecture detected: $ARCH - using QEMU emulation"
				log_warn "Note: FeatherPanel runs through emulation on unsupported ARM. Consider using AMD64/x86_64 or ARM64 for better performance."
			fi
			setup_qemu_emulation
		fi

		if ! run_with_spinner "Starting FeatherPanel stack" "FeatherPanel stack started." bash -c "cd /var/www/featherpanel && docker compose up -d"; then
			log_error "Failed to start FeatherPanel stack"
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}Container Start Failure${NC}"
			draw_hr

			# Check Docker logs for common errors
			log_info "Checking Docker container logs..."
			CONTAINER_LOGS=$(compose_logs 50 2>&1 || echo "")

			if echo "$CONTAINER_LOGS" | grep -qi "exec format error"; then
				echo -e "${RED}${BOLD}Detected: Exec Format Error${NC}"
				echo -e "${YELLOW}This typically means QEMU emulation is not properly configured.${NC}"
				ARCH=$(uname -m)
				echo -e "${YELLOW}Your system architecture: ${BOLD}$ARCH${NC}"
				echo ""
				echo -e "${BLUE}Solution:${NC} Ensure QEMU and binfmt-support are installed and properly configured."
				echo -e "${BLUE}Try:${NC} apt-get install -y qemu qemu-user-static binfmt-support"
			elif echo "$CONTAINER_LOGS" | grep -qi "no space left"; then
				echo -e "${RED}${BOLD}Detected: No Space Left on Device${NC}"
				echo -e "${YELLOW}Your system is out of disk space.${NC}"
				echo -e "${BLUE}Solution:${NC} Free up disk space and try again."
			elif echo "$CONTAINER_LOGS" | grep -qi "permission denied"; then
				echo -e "${RED}${BOLD}Detected: Permission Denied${NC}"
				echo -e "${YELLOW}Docker permission issue detected.${NC}"
				echo -e "${BLUE}Solution:${NC} Ensure Docker is properly configured and you have permissions."
			else
				echo -e "${YELLOW}Container logs (last 20 lines):${NC}"
				echo "$CONTAINER_LOGS" | tail -20
			fi

			echo ""
			draw_hr
			echo -e "${BLUE}For more details, check:${NC}"
			echo -e "  ${CYAN}•${NC} Docker logs: ${BOLD}docker compose -f /var/www/featherpanel/docker-compose.yml logs${NC}"
			echo -e "  ${CYAN}•${NC} Container status: ${BOLD}docker compose -f /var/www/featherpanel/docker-compose.yml ps${NC}"
			echo -e "  ${CYAN}•${NC} Installation log: ${BOLD}$LOG_FILE${NC}"
			draw_hr
			upload_logs_on_fail
			exit 1
		fi

		# Verify containers are actually running
		sleep 2
		if ! compose_ps | grep -q "Up"; then
			log_error "Containers started but are not running"
			echo ""
			draw_hr
			echo -e "${RED}${BOLD}Container Status Check Failed${NC}"
			draw_hr
			log_info "Container status:"
			compose_ps
			echo ""
			log_info "Recent container logs:"
			compose_logs 30
			echo ""
			draw_hr
			upload_logs_on_fail
			exit 1
		fi

		# Always ensure global featherpanel command is installed/updated
		install_featherpanel_command

		# Patch host nginx if present (Next.js Link headers exceed default upstream buffers)
		ensure_nginx_proxy_buffers

		# Ensure install marker exists after successful updates.
		# This prevents feature gates from failing when the marker was accidentally removed.
		touch /var/www/featherpanel/.installed
		log_success "FeatherPanel updated successfully."
		exit 0
	elif [ "$COMPONENT_TYPE" = "1" ] && [ "$INST_TYPE" = "4" ]; then
		# Panel Backup Manager
		if ! require_docker_panel_mode "Backup Manager"; then
			exit 1
		fi

		if ! is_featherpanel_installed; then
			log_error "FeatherPanel is not installed. Nothing to backup."
			exit 1
		fi

		BACKUP_ACTION=""
		while [[ ! "$BACKUP_ACTION" =~ ^[1-6]$ ]]; do
			show_backup_menu
			echo ""
			prompt "${BOLD}${CYAN}Select backup operation${NC} ${BLUE}(1/2/3/4/5/6)${NC}: " BACKUP_ACTION
			if [[ ! "$BACKUP_ACTION" =~ ^[1-6]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Create), ${BOLD}2${NC} (List), ${BOLD}3${NC} (Restore), ${BOLD}4${NC} (Delete), ${BOLD}5${NC} (Export), or ${BOLD}6${NC} (Import)${NC}"
				echo ""
				sleep 2
			fi
		done

		case $BACKUP_ACTION in
		1)
			# Create Backup
			if create_backup; then
				log_success "Backup operation completed. See log at $LOG_FILE"
			else
				log_error "Backup operation failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		2)
			# List Backups
			list_backups
			log_info "Backup listing completed. See log at $LOG_FILE"
			;;
		3)
			# Restore Backup
			if restore_backup; then
				log_success "Backup restore completed. See log at $LOG_FILE"
			else
				log_error "Backup restore failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		4)
			# Delete Backup
			if delete_backup; then
				log_success "Backup deletion completed. See log at $LOG_FILE"
			else
				log_error "Backup deletion failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		5)
			# Export for Migration
			if export_migration; then
				log_success "Migration export completed. See log at $LOG_FILE"
			else
				log_error "Migration export failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		6)
			# Import Migration
			if import_migration; then
				log_success "Migration import completed. See log at $LOG_FILE"
			else
				log_error "Migration import failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		esac
	elif [ "$COMPONENT_TYPE" = "1" ] && [ "$INST_TYPE" = "5" ]; then
		# Panel Info
		if ! require_docker_panel_mode "Panel Info"; then
			exit 1
		fi
		show_panel_info
		log_success "Panel info displayed."
	elif [ "$COMPONENT_TYPE" = "1" ] && [ "$INST_TYPE" = "6" ]; then
		# Panel Firewall Manager
		if ! require_docker_panel_mode "Firewall Manager"; then
			exit 1
		fi
		if manage_panel_firewall; then
			log_success "Panel firewall manager completed."
		else
			log_error "Panel firewall manager failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "1" ] && [ "$INST_TYPE" = "7" ]; then
		# Panel Web Server Manager
		if ! require_docker_panel_mode "Web Server Manager"; then
			exit 1
		fi
		if manage_panel_webserver; then
			log_success "Web Server manager completed."
		else
			log_error "Web Server manager failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "2" ] && [ "$INST_TYPE" = "1" ]; then
		# Wings Install
		if wings_is_installed; then
			reinstall=""
			prompt "FeatherWings appears to be already installed. Do you want to reinstall? (y/n): " reinstall
			if [[ ! "$reinstall" =~ ^[yY]$ ]]; then
				echo "Exiting installation."
				exit 0
			fi
		fi

		check_virtualization_compatibility

		install_packages curl jq
		if ! install_wings; then
			log_error "Wings installation failed. See log at $LOG_FILE"
			exit 1
		fi
		log_success "Wings installation finished. See log at $LOG_FILE"

		if [ "${FP_WINGS_SKIP_CONFIGURE:-}" = "true" ]; then
			log_info "FeatherWings binary is ready. Run ${BOLD}featherwings configure${NC} on this server to finish setup."
		else
			run_featherwings_configure_wizard "${FP_PANEL_URL:-}"
		fi
	elif [ "$COMPONENT_TYPE" = "2" ] && [ "$INST_TYPE" = "2" ]; then
		# Wings Uninstall
		if ! wings_is_installed; then
			echo "FeatherWings does not appear to be installed. Nothing to uninstall."
			exit 0
		fi
		prompt "Are you sure you want to uninstall FeatherWings? (y/n): " confirm
		if [ "$confirm" = "y" ]; then
			uninstall_wings
		else
			echo "Uninstallation cancelled."
			exit 0
		fi
	elif [ "$COMPONENT_TYPE" = "2" ] && [ "$INST_TYPE" = "3" ]; then
		# Wings Update
		if ! wings_is_installed; then
			echo "FeatherWings does not appear to be installed. Nothing to update."
			exit 0
		fi
		print_banner
		if update_wings; then
			log_success "Wings updated successfully."
		else
			log_error "Wings update failed. See log at $LOG_FILE"
			exit 1
		fi
		exit 0
	elif [ "$COMPONENT_TYPE" = "2" ] && [ "$INST_TYPE" = "4" ]; then
		# Wings Backup Manager
		WINGS_BACKUP_ACTION=""
		while [[ ! "$WINGS_BACKUP_ACTION" =~ ^[1-6]$ ]]; do
			show_wings_backup_menu
			echo ""
			prompt "${BOLD}${CYAN}Select Wings backup operation${NC} ${BLUE}(1/2/3/4/5/6)${NC}: " WINGS_BACKUP_ACTION
			if [[ ! "$WINGS_BACKUP_ACTION" =~ ^[1-6]$ ]]; then
				echo ""
				echo -e "${RED}${BOLD}✗ Invalid input!${NC}"
				echo -e "${YELLOW}Please enter ${BOLD}1${NC} (Create), ${BOLD}2${NC} (List), ${BOLD}3${NC} (Restore), ${BOLD}4${NC} (Delete), ${BOLD}5${NC} (Export), or ${BOLD}6${NC} (Import)${NC}"
				echo ""
				sleep 2
			fi
		done

		case $WINGS_BACKUP_ACTION in
		1)
			if create_wings_backup; then
				log_success "Wings backup operation completed. See log at $LOG_FILE"
			else
				log_error "Wings backup operation failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		2)
			list_wings_backups
			log_info "Wings backup listing completed. See log at $LOG_FILE"
			;;
		3)
			if restore_wings_backup; then
				log_success "Wings backup restore completed. See log at $LOG_FILE"
			else
				log_error "Wings backup restore failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		4)
			if delete_wings_backup; then
				log_success "Wings backup deletion completed. See log at $LOG_FILE"
			else
				log_error "Wings backup deletion failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		5)
			if export_wings_migration; then
				log_success "Wings migration export completed. See log at $LOG_FILE"
			else
				log_error "Wings migration export failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		6)
			if import_wings_migration; then
				log_success "Wings migration import completed. See log at $LOG_FILE"
			else
				log_error "Wings migration import failed. See log at $LOG_FILE"
				exit 1
			fi
			;;
		esac
	elif [ "$COMPONENT_TYPE" = "3" ] && [ "$INST_TYPE" = "1" ]; then
		# CLI Install
		if [ -f /usr/local/bin/feathercli ]; then
			log_warn "FeatherPanel CLI appears to be already installed."
			reinstall_cli=""
			prompt "${BOLD}Do you want to reinstall?${NC} ${BLUE}(y/n)${NC}: " reinstall_cli
			if [[ ! "$reinstall_cli" =~ ^[yY]$ ]]; then
				echo "Installation cancelled."
				exit 0
			fi
		fi

		install_packages curl jq
		if install_feathercli; then
			log_success "CLI installation finished. See log at $LOG_FILE"
		else
			log_error "CLI installation failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "3" ] && [ "$INST_TYPE" = "2" ]; then
		# CLI Uninstall
		if [ ! -f /usr/local/bin/feathercli ]; then
			echo "FeatherPanel CLI does not appear to be installed. Nothing to uninstall."
			exit 0
		fi
		uninstall_feathercli
		log_success "CLI uninstallation finished. See log at $LOG_FILE"
	elif [ "$COMPONENT_TYPE" = "3" ] && [ "$INST_TYPE" = "3" ]; then
		# CLI Update
		if [ ! -f /usr/local/bin/feathercli ]; then
			echo "FeatherPanel CLI does not appear to be installed. Nothing to update."
			exit 0
		fi
		print_banner
		if update_feathercli; then
			log_success "CLI updated successfully. See log at $LOG_FILE"
		else
			log_error "CLI update failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "4" ] && [ "$INST_TYPE" = "1" ]; then
		# SSL - Install Certbot
		install_certbot
		log_success "SSL certificate tools installation finished. See log at $LOG_FILE"
	elif [ "$COMPONENT_TYPE" = "4" ] && [ "$INST_TYPE" = "2" ]; then
		# SSL - Create Certificate (HTTP/Standalone)
		if create_ssl_certificate_http; then
			log_success "SSL certificate creation finished. See log at $LOG_FILE"
		else
			log_error "SSL certificate creation failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "4" ] && [ "$INST_TYPE" = "3" ]; then
		# SSL - Create Certificate (DNS)
		if create_ssl_certificate_dns; then
			log_success "SSL certificate creation finished. See log at $LOG_FILE"
		else
			log_error "SSL certificate creation failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "4" ] && [ "$INST_TYPE" = "4" ]; then
		# SSL - Setup Auto-Renewal
		if setup_ssl_auto_renewal; then
			log_success "SSL auto-renewal setup finished. See log at $LOG_FILE"
		else
			log_error "SSL auto-renewal setup failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "4" ] && [ "$INST_TYPE" = "5" ]; then
		# SSL - Install acme.sh
		install_acme_sh
		log_success "acme.sh installation finished. See log at $LOG_FILE"
	elif [ "$COMPONENT_TYPE" = "5" ] && [ "$INST_TYPE" = "1" ]; then
		# Databases - Remote MySQL/MariaDB setup
		if setup_remote_mysql_host; then
			log_success "Remote Database host setup completed. See log at $LOG_FILE"
		else
			log_error "Remote Database host setup failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "6" ] && [ "$INST_TYPE" = "1" ]; then
		if feathertail_is_installed; then
			reinstall=""
			prompt "FeatherTail appears to be already installed. Reinstall? (y/n): " reinstall
			if [[ ! "$reinstall" =~ ^[yY]$ ]]; then
				echo "Exiting installation."
				exit 0
			fi
		fi
		if install_feathertail; then
			log_success "FeatherTail install finished. See log at $LOG_FILE"
		else
			log_error "FeatherTail install failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "6" ] && [ "$INST_TYPE" = "2" ]; then
		if ! feathertail_is_installed; then
			echo "FeatherTail does not appear to be installed. Nothing to uninstall."
			exit 0
		fi
		if uninstall_feathertail; then
			log_success "FeatherTail uninstall finished. See log at $LOG_FILE"
		else
			log_error "FeatherTail uninstall failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "6" ] && [ "$INST_TYPE" = "3" ]; then
		if ! feathertail_is_installed; then
			echo "FeatherTail does not appear to be installed. Nothing to update."
			exit 0
		fi
		if update_feathertail; then
			log_success "FeatherTail update finished. See log at $LOG_FILE"
		else
			log_error "FeatherTail update failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "7" ] && [ "$INST_TYPE" = "1" ]; then
		if featherquilld_is_installed; then
			reinstall=""
			prompt "FeatherQuilld appears to be already installed. Reinstall? (y/n): " reinstall
			if [[ ! "$reinstall" =~ ^[yY]$ ]]; then
				echo "Exiting installation."
				exit 0
			fi
		fi
		if install_featherquilld; then
			log_success "FeatherQuilld install finished. See log at $LOG_FILE"
			if [ "${FP_QUILLD_SKIP_CONFIGURE:-}" != "true" ]; then
				run_featherquilld_configure_wizard
			fi
		else
			log_error "FeatherQuilld install failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "7" ] && [ "$INST_TYPE" = "2" ]; then
		if ! featherquilld_is_installed; then
			echo "FeatherQuilld does not appear to be installed. Nothing to uninstall."
			exit 0
		fi
		if uninstall_featherquilld; then
			log_success "FeatherQuilld uninstall finished. See log at $LOG_FILE"
		else
			log_error "FeatherQuilld uninstall failed. See log at $LOG_FILE"
			exit 1
		fi
	elif [ "$COMPONENT_TYPE" = "7" ] && [ "$INST_TYPE" = "3" ]; then
		if ! featherquilld_is_installed; then
			echo "FeatherQuilld does not appear to be installed. Nothing to update."
			exit 0
		fi
		if update_featherquilld; then
			log_success "FeatherQuilld update finished. See log at $LOG_FILE"
		else
			log_error "FeatherQuilld update failed. See log at $LOG_FILE"
			exit 1
		fi
	else
		log_error "Invalid component or operation selected."
		exit 1
	fi
else
	# /etc/os-release not found
	if [ "$SKIP_OS_CHECK" = true ]; then
		log_warn "OS check skipped via --skip-os-check flag"
		echo ""
		draw_hr
		echo -e "${YELLOW}${BOLD}⚠️  Warning: OS Check Skipped${NC}"
		draw_hr
		echo -e "${YELLOW}Cannot determine OS - /etc/os-release not found${NC}"
		echo -e "${YELLOW}This installer officially supports:${NC}"
		echo -e "  ${GREEN}•${NC} Debian 11, 12, or 13"
		echo -e "  ${GREEN}•${NC} Ubuntu 22.04 LTS, 24.04 LTS, 26.04 LTS, or 25.04"
		echo ""
		echo -e "${BLUE}Continuing with installation at your own risk...${NC}"
		echo ""
		draw_hr
		sleep 3
		# Set default values for OS variables to prevent errors later
		OS="unknown"
		OS_VERSION="unknown"
	else
		log_error "Cannot determine OS - /etc/os-release not found"
		echo -e "${RED}${BOLD}This installer only supports:${NC}"
		echo -e "  ${GREEN}•${NC} Debian 11, 12, or 13"
		echo -e "  ${GREEN}•${NC} Ubuntu 22.04 LTS, 24.04 LTS, 26.04 LTS, or 25.04"
		echo ""
		echo -e "${BLUE}To bypass this check, use: ${BOLD}--skip-os-check${NC}"
		support_hint
		exit 1
	fi
fi
