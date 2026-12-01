# FeatherPanel
# ==========================================

FRONTENDV2_DIR = frontendv2
BACKEND_DIR = backend
RUNNER_DIR = runner
MCP_DIR = mcp
CLI_DIR = cli
INSTALLER_SCRIPT = installer/install.bash

# Only these entrypoints define APP_DEBUG - do not scan the whole tree
APP_DEBUG_FILES = $(BACKEND_DIR)/public/index.php $(BACKEND_DIR)/storage/cron/runner.php

PNPM = pnpm
PHP = php
COMPOSER = COMPOSER_ALLOW_SUPERUSER=1 composer
SED = sed
CARGO = cargo
NODE = node
DOTNET = dotnet
SHELLCHECK = shellcheck
PYTHON = python3

# Host RID for local FeatherCli publish (CI builds linux-x64 + linux-arm64)
CLI_RID ?= $(shell uname -m | sed 's/x86_64/linux-x64/;s/aarch64/linux-arm64/;s/armv7l/linux-arm/')
CLI_OUT = $(CLI_DIR)/dist/$(CLI_RID)

# Optional skips for heavy / env-specific steps (CI still owns these on push)
#   SKIP_E2E=1          skip Playwright
#   SKIP_FEATHERCLI=1   skip FeatherCli publish
#   SKIP_SHELLCHECK=1   skip shellcheck (bash -n still runs)

# Colors and formatting
RED = \033[0;31m
GREEN = \033[0;32m
YELLOW = \033[1;33m
BLUE = \033[0;34m
PURPLE = \033[0;35m
CYAN = \033[0;36m
WHITE = \033[1;37m
BOLD = \033[1m
NC = \033[0m

CHECK = ✓
WARN = ⚠
INFO = ℹ
ROCKET = 🚀
CLEAN = 🧹
PACKAGE = 📦
BUILD = 🔨
SERVER = 🌐
PROD = 🛡️
DEV = 🔍

SHELL := /bin/bash

.PHONY: help frontend backend mcp mcp-dev mcp-build mcp-typecheck mcp-inventory \
	runner runner-test feathercli release install clean test test-frontend-e2e \
	lint lint-backend lint-frontend lint-phpstan lint-shell \
	set-prod set-dev permissions readme-stats ncu-frontend deps-update clean-license

# Default target
help:
	@echo -e "${BOLD}${BLUE}FeatherPanel Build System${NC}"
	@echo -e "${CYAN}================================${NC}\n"
	@echo -e "${BOLD}Build:${NC}"
	@echo -e "  ${GREEN}make frontend${NC}       ${ROCKET} Production frontend (+ docs)"
	@echo -e "  ${GREEN}make backend${NC}        ${BUILD} Composer install (optimized)"
	@echo -e "  ${GREEN}make mcp${NC}            ${BUILD} Build MCP server"
	@echo -e "  ${GREEN}make runner${NC}         ${BUILD} Release-build async runner"
	@echo -e "  ${GREEN}make feathercli${NC}     ${BUILD} Publish FeatherCli for this host"
	@echo -e "  ${GREEN}make release${NC}        ${PACKAGE} Full local CI parity + release prep"
	@echo -e ""
	@echo -e "${BOLD}Quality (also run by make release):${NC}"
	@echo -e "  ${GREEN}make lint${NC}           ${CHECK} Backend + frontend lint"
	@echo -e "  ${GREEN}make lint-phpstan${NC}   ${CHECK} PHPStan (backend.yml)"
	@echo -e "  ${GREEN}make lint-shell${NC}     ${CHECK} Installer shellcheck + bash -n"
	@echo -e "  ${GREEN}make test${NC}           ${CHECK} Backend PHPUnit"
	@echo -e "  ${GREEN}make runner-test${NC}    ${CHECK} Runner cargo test --locked"
	@echo -e "  ${GREEN}make mcp-typecheck${NC}  ${CHECK} MCP tsc --noEmit"
	@echo -e "  ${GREEN}make mcp-inventory${NC}  ${CHECK} MCP registered-tool inventory"
	@echo -e "  ${GREEN}make test-frontend-e2e${NC} ${CHECK} Playwright (SKIP_E2E=1 to skip)"
	@echo -e ""
	@echo -e "${BOLD}Dev / ops:${NC}"
	@echo -e "  ${GREEN}make install${NC}        ${INFO} Install dependencies"
	@echo -e "  ${GREEN}make mcp-dev${NC}        ${SERVER} MCP HTTP server (tsx watch)"
	@echo -e "  ${GREEN}make set-prod${NC}       ${PROD} APP_DEBUG=false on entrypoints"
	@echo -e "  ${GREEN}make set-dev${NC}        ${DEV} APP_DEBUG=true on entrypoints"
	@echo -e "  ${GREEN}make clean${NC}          ${CLEAN} Remove build artifacts"
	@echo -e "  ${GREEN}make deps-update${NC}    ${WARN} Bump frontend + backend + mcp deps"
	@echo -e "  ${GREEN}make permissions${NC}    ${INFO} Export permissions"
	@echo -e "  ${GREEN}make readme-stats${NC}   ${INFO} Update README code stats"
	@echo -e ""
	@echo -e "${BOLD}Release skips:${NC} SKIP_E2E=1 SKIP_FEATHERCLI=1 SKIP_SHELLCHECK=1"
	@echo -e "${YELLOW}CI-only (not local): Docker publish, Pages deploy, CodeQL, dep review, migrate smoke${NC}\n"

# ------------------------------------------
# Core build targets
# ------------------------------------------

frontend:
	@echo -e "\n${BOLD}${BLUE}Frontend Build${NC} ${ROCKET}"
	@echo -e "${CYAN}=================${NC}"
	@cd $(FRONTENDV2_DIR) && $(PNPM) build:with-docs
	@echo -e "${GREEN}${CHECK} Frontend build complete${NC}\n"

backend:
	@echo -e "\n${BOLD}${BLUE}Backend Build${NC} ${BUILD}"
	@echo -e "${CYAN}=================${NC}"
	@cd $(BACKEND_DIR) && $(COMPOSER) install --optimize-autoloader
	@echo -e "${GREEN}${CHECK} Backend build complete${NC}\n"

mcp-typecheck:
	@echo -e "\n${BOLD}${BLUE}MCP Typecheck${NC} ${CHECK}"
	@echo -e "${CYAN}=================${NC}"
	@if [ ! -d $(MCP_DIR)/node_modules ]; then cd $(MCP_DIR) && $(PNPM) install; fi
	@cd $(MCP_DIR) && $(PNPM) run typecheck
	@echo -e "${GREEN}${CHECK} MCP typecheck complete${NC}\n"

mcp-inventory:
	@echo -e "\n${BOLD}${BLUE}MCP Tool Inventory${NC} ${CHECK}"
	@echo -e "${CYAN}=================${NC}"
	@cd $(MCP_DIR) && $(PYTHON) ../.github/scripts/mcp-inventory.py
	@echo -e "${GREEN}${CHECK} MCP inventory complete${NC}\n"

mcp mcp-build: mcp-typecheck
	@echo -e "\n${BOLD}${BLUE}MCP Build${NC} ${BUILD}"
	@echo -e "${CYAN}=================${NC}"
	@if [ ! -d $(MCP_DIR)/node_modules ]; then cd $(MCP_DIR) && $(PNPM) install; fi
	@cd $(MCP_DIR) && $(PNPM) run build
	@test -f $(MCP_DIR)/dist/index.js
	@test -f $(MCP_DIR)/dist/stdio.js
	@test -f $(MCP_DIR)/dist/server.js
	@test -f $(MCP_DIR)/dist/paths.js
	@test -f $(MCP_DIR)/dist/errors.js
	@echo -e "${GREEN}${CHECK} MCP build complete${NC}\n"

runner:
	@echo -e "\n${BOLD}${BLUE}Runner Build${NC} ${BUILD}"
	@echo -e "${CYAN}=================${NC}"
	@cd $(RUNNER_DIR) && $(CARGO) build --release --locked --bin async-runner
	@echo -e "${GREEN}${CHECK} Runner built${NC}\n"

runner-test:
	@echo -e "\n${BOLD}${BLUE}Runner Tests${NC} ${CHECK}"
	@echo -e "${CYAN}=================${NC}"
	@cd $(RUNNER_DIR) && $(CARGO) test --locked
	@echo -e "${GREEN}${CHECK} Runner tests complete${NC}\n"

feathercli:
	@echo -e "\n${BOLD}${BLUE}FeatherCli Build${NC} ${BUILD}"
	@echo -e "${CYAN}=================${NC}"
	@if [ "$${SKIP_FEATHERCLI:-}" = "1" ]; then \
		echo -e "${YELLOW}${WARN} SKIP_FEATHERCLI=1 — skipping FeatherCli publish${NC}\n"; \
	else \
		$(DOTNET) publish $(CLI_DIR)/FeatherCli.csproj \
			-c Release \
			-r $(CLI_RID) \
			--self-contained true \
			/p:PublishSingleFile=true \
			/p:PublishTrimmed=false \
			-o $(CLI_OUT); \
		chmod +x $(CLI_OUT)/FeatherCli; \
		$(CLI_OUT)/FeatherCli --help >/dev/null; \
		$(CLI_OUT)/FeatherCli migrate --help >/dev/null; \
		echo -e "${GREEN}${CHECK} FeatherCli published to $(CLI_OUT)${NC}\n"; \
	fi

# Local MCP HTTP server (Streamable HTTP on :3001)
# Env: FEATHERPANEL_URL (default http://127.0.0.1:4831), optional FEATHERPANEL_API_KEY for stdio only
mcp-dev:
	@echo -e "\n${BOLD}${BLUE}MCP Dev Server${NC} ${SERVER}"
	@echo -e "${CYAN}=================${NC}"
	@echo -e "${GREEN}${INFO} Starting MCP on http://0.0.0.0:$${MCP_PORT:-3001}/mcp${NC}"
	@echo -e "${YELLOW}${INFO} Set FEATHERPANEL_URL to your panel (default http://127.0.0.1:4831)${NC}"
	@cd $(MCP_DIR) && FEATHERPANEL_URL=$${FEATHERPANEL_URL:-http://127.0.0.1:4831} MCP_HOST=$${MCP_HOST:-0.0.0.0} MCP_PORT=$${MCP_PORT:-3001} $(PNPM) run dev

# ------------------------------------------
# Release - local parity with PR CI checks + release prep
# ------------------------------------------
# Mirrors: backend.yml, frontend.yml, mcp.yml, runner.yml, shell-lint.yml,
#          feathercli.yml (build only), readme-stats.yml
# Still CI-only: docker-*-release/dev, docs-pages deploy, codeql, dependency-review,
#                feathercli migrate smoke, mcp docker smoke
# Frontend ncu -u stays in release (needed). Full bumps: `make deps-update`.

release:
	@echo -e "\n${BOLD}${BLUE}Release Build${NC} ${ROCKET}"
	@echo -e "${CYAN}=================${NC}"
	@echo -e "${YELLOW}${WARN} Local CI parity + release prep (fail-fast)${NC}\n"
	@$(MAKE) --no-print-directory permissions
	@$(MAKE) --no-print-directory set-prod
	@$(MAKE) --no-print-directory ncu-frontend
	@$(MAKE) --no-print-directory install
	@$(MAKE) --no-print-directory lint-shell
	@$(MAKE) --no-print-directory lint-backend
	@$(MAKE) --no-print-directory lint-phpstan
	@$(MAKE) --no-print-directory lint-frontend
	@$(MAKE) --no-print-directory test
	@$(MAKE) --no-print-directory mcp-inventory
	@$(MAKE) --no-print-directory frontend
	@$(MAKE) --no-print-directory test-frontend-e2e
	@$(MAKE) --no-print-directory mcp
	@$(MAKE) --no-print-directory runner
	@$(MAKE) --no-print-directory runner-test
	@$(MAKE) --no-print-directory feathercli
	@$(MAKE) --no-print-directory readme-stats
	@echo -e "${GREEN}${ROCKET} Release build successful!${NC}\n"
	@echo -e "${CYAN}${INFO} Not run locally: Docker publish, Pages deploy, CodeQL, dep review, migrate smoke${NC}\n"

permissions:
	@echo -e "${PURPLE}${INFO} Exporting permissions...${NC}"
	@$(PHP) app exportPermissions
	@echo -e "${GREEN}${CHECK} Permissions exported${NC}\n"

readme-stats:
	@echo -e "${PURPLE}${INFO} Updating README code stats...${NC}"
	@$(NODE) .github/tools/count.js --update-readme
	@echo -e "${GREEN}${CHECK} README updated${NC}\n"

# ------------------------------------------
# Quality
# ------------------------------------------

lint: lint-backend lint-frontend lint-phpstan lint-shell

lint-backend:
	@echo -e "${PURPLE}${INFO} Backend lint...${NC}"
	@cd $(BACKEND_DIR) && $(COMPOSER) run lint:fix && $(COMPOSER) run lint
	@echo -e "${GREEN}${CHECK} Backend lint complete${NC}\n"

lint-phpstan:
	@echo -e "${PURPLE}${INFO} PHPStan...${NC}"
	@cd $(BACKEND_DIR) && $(COMPOSER) run phpstan
	@echo -e "${GREEN}${CHECK} PHPStan complete${NC}\n"

lint-frontend:
	@echo -e "${PURPLE}${INFO} Frontend lint...${NC}"
	@cd $(FRONTENDV2_DIR) && $(PNPM) lint
	@echo -e "${GREEN}${CHECK} Frontend lint complete${NC}\n"

lint-shell:
	@echo -e "${PURPLE}${INFO} Installer shell lint...${NC}"
	@bash -n $(INSTALLER_SCRIPT)
	@if [ "$${SKIP_SHELLCHECK:-}" = "1" ]; then \
		echo -e "${YELLOW}${WARN} SKIP_SHELLCHECK=1 — bash -n only${NC}"; \
	elif command -v $(SHELLCHECK) >/dev/null 2>&1; then \
		$(SHELLCHECK) $(INSTALLER_SCRIPT); \
	else \
		echo -e "${YELLOW}${WARN} shellcheck not installed — ran bash -n only${NC}"; \
	fi
	@echo -e "${GREEN}${CHECK} Installer lint complete${NC}\n"

test:
	@echo -e "\n${BOLD}${BLUE}Running Tests${NC} ${CHECK}"
	@echo -e "${CYAN}=============${NC}"
	@cd $(BACKEND_DIR) && $(COMPOSER) run tests
	@echo -e "${GREEN}${CHECK} Backend tests complete${NC}\n"

test-frontend-e2e:
	@echo -e "\n${BOLD}${BLUE}Frontend E2E${NC} ${CHECK}"
	@echo -e "${CYAN}=============${NC}"
	@if [ "$${SKIP_E2E:-}" = "1" ]; then \
		echo -e "${YELLOW}${WARN} SKIP_E2E=1 — skipping Playwright${NC}\n"; \
	else \
		cd $(FRONTENDV2_DIR) && $(PNPM) exec playwright install --with-deps chromium; \
		cd $(FRONTENDV2_DIR) && $(PNPM) build:next; \
		cd $(FRONTENDV2_DIR) && $(PNPM) test:e2e; \
		echo -e "${GREEN}${CHECK} Frontend E2E complete${NC}\n"; \
	fi

# ------------------------------------------
# Dependencies
# ------------------------------------------

ncu-frontend:
	@echo -e "${PURPLE}${INFO} Bumping frontend deps (ncu -u)...${NC}"
	@cd $(FRONTENDV2_DIR) && npx --yes npm-check-updates -u
	@cd $(FRONTENDV2_DIR) && $(PNPM) install
	@echo -e "${GREEN}${CHECK} Frontend deps updated${NC}\n"

install:
	@echo -e "\n${BOLD}${BLUE}Installing Dependencies${NC} ${PACKAGE}"
	@echo -e "${CYAN}=======================${NC}"
	@cd $(FRONTENDV2_DIR) && $(PNPM) install
	@cd $(BACKEND_DIR) && $(COMPOSER) install --optimize-autoloader
	@cd $(MCP_DIR) && $(PNPM) install
	@echo -e "${GREEN}${CHECK} Dependencies installed${NC}\n"

# Broader bump (frontend ncu + composer update + mcp) - optional
deps-update:
	@echo -e "\n${BOLD}${BLUE}Updating Dependencies${NC} ${WARN}"
	@echo -e "${CYAN}=======================${NC}"
	@$(MAKE) --no-print-directory ncu-frontend
	@echo -e "${YELLOW}${WARN} Running composer update...${NC}"
	@cd $(BACKEND_DIR) && $(COMPOSER) update
	@cd $(MCP_DIR) && $(PNPM) update
	@echo -e "${GREEN}${CHECK} Dependencies updated - review lockfile diffs before committing${NC}\n"

# ------------------------------------------
# Mode / cleanup
# ------------------------------------------

set-prod:
	@echo -e "\n${BOLD}${BLUE}Setting Production Mode${NC} ${PROD}"
	@echo -e "${CYAN}=======================${NC}"
	@$(SED) -i "s/define('APP_DEBUG', true);/define('APP_DEBUG', false);/g" $(APP_DEBUG_FILES)
	@echo -e "${GREEN}${CHECK} APP_DEBUG=false on entrypoints${NC}\n"

set-dev:
	@echo -e "\n${BOLD}${BLUE}Setting Development Mode${NC} ${DEV}"
	@echo -e "${CYAN}=======================${NC}"
	@$(SED) -i "s/define('APP_DEBUG', false);/define('APP_DEBUG', true);/g" $(APP_DEBUG_FILES)
	@echo -e "${GREEN}${CHECK} APP_DEBUG=true on entrypoints${NC}\n"

clean:
	@echo -e "\n${BOLD}${BLUE}Cleaning Artifacts${NC} ${CLEAN}"
	@echo -e "${CYAN}=======================${NC}"
	@rm -rf $(FRONTENDV2_DIR)/dist $(FRONTENDV2_DIR)/.next $(FRONTENDV2_DIR)/node_modules
	@rm -rf $(MCP_DIR)/dist $(MCP_DIR)/node_modules
	@rm -rf $(RUNNER_DIR)/target/release $(RUNNER_DIR)/target/debug
	@rm -rf $(CLI_DIR)/dist
	@echo -e "${GREEN}${CHECK} Clean complete${NC}\n"

clean-license:
	@echo -e "\n${BOLD}${BLUE}Cleaning License${NC} ${CLEAN}"
	@echo -e "${CYAN}=======================${NC}"
	@rm -rf $(BACKEND_DIR)/storage/caches/licenses/*.json
	@echo -e "${GREEN}${CHECK} License cleaned${NC}\n"
