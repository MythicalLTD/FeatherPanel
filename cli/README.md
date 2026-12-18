# FeatherCli

Official CLI for FeatherPanel. Lives in this monorepo under `cli/` (formerly [MythicalLTD/FeatherPanel-CLI](https://github.com/MythicalLTD/FeatherPanel-CLI)).

## Install

| Channel | Command | Builds |
| --- | --- | --- |
| Stable | `feathercli` | [FeatherPanel releases](https://github.com/mythicalltd/featherpanel/releases/latest) |
| Development | `feathercli-dev` | [FeatherPanel Nightly](https://github.com/mythicalltd/featherpanel/releases/tag/featherpanel-nightly) |

### macOS or Linux

```bash
curl -fsSLo install-feathercli.sh https://raw.githubusercontent.com/mythicalltd/featherpanel/develop/cli/scripts/install-feathercli.sh
bash install-feathercli.sh stable
bash install-feathercli.sh dev
```

Open a new terminal to use the commands. The installer puts them in `~/.local/bin` and adds that directory to your shell's PATH.

### Windows PowerShell

```powershell
Invoke-WebRequest -UseBasicParsing https://raw.githubusercontent.com/mythicalltd/featherpanel/develop/cli/scripts/Install-FeatherCLI.ps1 -OutFile Install-FeatherCLI.ps1
Unblock-File .\Install-FeatherCLI.ps1
.\Install-FeatherCLI.ps1 -Channel stable
.\Install-FeatherCLI.ps1 -Channel dev
```

The installer puts both commands in your user PATH. No administrator access is required.

### Debian or Ubuntu with the MythicalSystems APT repository

```bash
sudo apt install feathercli feathercli-dev
```

New packages can coexist. If you have an older package that declares a conflict, upgrade it before installing the other channel.

### Updating

Copies installed with the scripts above update themselves:

```bash
feathercli update            # newest stable release
feathercli-dev update        # newest FeatherPanel Nightly build
feathercli update --check    # only report whether an update exists
```

`--channel stable|dev` switches channel, and `--force` reinstalls the current build. The download is checked against the SHA-256 in the release's `feathercli-version.json` before it replaces the binary. APT installs are updated with `apt` instead, and `update` prints the command.

Once a day FeatherCLI also checks for a newer build in the background and prints a one-line notice after the command finishes. Set `FEATHERCLI_NO_UPDATE_CHECK=1` to turn that off. It is skipped automatically in CI.

**Build from source:**

```bash
dotnet publish FeatherCli.csproj -c Release -r linux-x64 --self-contained true /p:PublishSingleFile=true
```

## Install FeatherPanel on a server (experimental)

`feathercli install` is a C# port of `installer/install.bash`. It is experimental: the bash installer
is still the supported path, and `x` in the control center (or `--classic`) opens it at any time.

Run without a subcommand, it opens a full-screen control center with live status and actions for the
panel, Wings, FeatherQuilld/FeatherTail, web server and Cloudflare Tunnel, certificates, backups and
migrations, the remote database host, settings, a health check and the install log. Keys: `↑↓` or
`1`–`0` to pick a section, `Tab`/`Enter` for its actions (or press an action's letter), `Esc` to go
back, `R` to refresh, `?` for help, `q` to quit. It needs a terminal of at least 70×21.

```bash
sudo feathercli install            # control center (also: feathercli installer | i | tui)
sudo feathercli install --classic  # plain menus instead of the full-screen UI
sudo feathercli install doctor     # check whether this server is ready
sudo feathercli install panel      # Docker panel + Nginx/Apache/Cloudflare Tunnel + Let's Encrypt
sudo feathercli install setup      # first-run setup: admin account, panel name, address, features
sudo feathercli install dbhost     # database host in Docker: MariaDB, MySQL, PostgreSQL, MongoDB, ClickHouse, Redis
sudo feathercli install update     # backup, pull, recreate; rolls back if the new version won't start
sudo feathercli install wings      # FeatherWings (APT or direct binary); --only skips the wizard
sudo feathercli install quilld     # FeatherQuilld; --only skips the wizard
sudo feathercli install tail       # FeatherTail (on a Proxmox VE node)
sudo feathercli install certs      # list, issue, renew, check and delete certificates
sudo feathercli install backup     # panel backup + retention (what the backup timer runs)
sudo feathercli install support    # upload install.log for support, secrets removed
```

Short names work for every subcommand: `panel`/`fp`, `wings`/`wing`/`node`, `certs`/`cert`/`ssl`, `doctor`/`check`,
`setup`/`oobe`/`wizard`, `dbhost`/`db`/`database`, `update`/`upgrade`, `quilld`/`quill`, `backup`/`backups`.
For example `sudo feathercli i db` or `sudo feathercli installer ssl`. Tab completion knows them.

From the bash installer, which installs FeatherCLI from the APT repository (or the GitHub binary without APT) and then starts `feathercli install`:

```bash
curl -sSL https://get.featherpanel.com/installer.sh | sudo FEATHERPANEL_EXPERIMENTAL_INSTALLER=true bash
# same thing with a flag:
curl -sSL https://get.featherpanel.com/installer.sh | sudo bash -s -- --cli-installer
```

Put the variable on the `bash` side of the pipe (or `export` it first); `VAR=1 curl … | bash` only sets it for curl.
Flags such as `--skip-os-check`, `--dev-branch` and `--wings-install-only` are passed through. If the stable FeatherCLI package predates `feathercli install`, the nightly package is used. If FeatherCLI cannot be installed, the bash installer carries on as usual.
installs FeatherCLI and starts `feathercli install`.

### Daemons, terms and mouse

- `feathercli install quilld | proxy | nest | tail` install FeatherQuilld, FeatherProxy (WireGuard network between Wings nodes), FeatherNest (an isolated database container per server) and FeatherTail from the MythicalSystems apt repository. `--only` skips the setup step. Unattended: `FP_PROXY_CONFIG=/path/config.yml`, `FP_NEST_PUBLIC_HOST=db.example.com`, `FP_<NAME>_CHANNEL=stable|nightly`.
- Before the first install the installer asks you to accept the [Terms of Service](https://www.mythicalsystems.org/terms), [Privacy Policy](https://www.mythicalsystems.org/privacy), [EULA](https://www.mythicalsystems.org/eula) and the [FeatherPanel license (AGPL-3.0)](https://github.com/MythicalLTD/FeatherPanel/blob/main/LICENSE), once per server. Pick **Read them here** to read all four inside the terminal: they are fetched live (the legal pages as Markdown through Inertia's JSON partial reload, the license from GitHub), with ↑↓/PgUp/PgDn/Home/End or the mouse wheel to scroll, ←→ or `1`–`4` to switch documents and `q` to go back. The decision is remembered in `~/.config/feathercli/terms-accepted` as well as `.featherpanel.conf` (uninstall keeps both), so you are not asked again. Settings → `t` opens the same reader any time. Without a terminal set `FP_ACCEPT_TERMS=yes` (answers file: `accept_terms: yes`).
- The control center and the prompts take mouse clicks: sections, list rows, actions and buttons; the wheel scrolls and rows light up on hover. Hold Shift to select text, or set `FEATHERCLI_NO_MOUSE=1`.

### Control center keys

`feathercli install` with no arguments opens the control center. Each section shows its actions as a menu under the content, with a help pane that explains the highlighted one. The bottom bar works like a BIOS:

| Key | Does |
| --- | --- |
| `?` or `F1` | help for the section you are in: what it is for and what every action does (press an action's letter to run it); `tab` switches to the list of all keys |
| `F2`, `/`, `:` or `Ctrl+K` | search every section and action (fuzzy), `⏎` runs the result |
| `F3` | activity: what ran from the dashboard, the result and how long it took |
| `F4` | alerts: expiring or expired certificates, a newer FeatherPanel release, old or missing backups, a nearly full disk, stopped services. Alerts marked ⚡ have a fix: `⏎` runs it (renew the certificates, update, back up, start Wings or the containers); `g` or `→` opens the section; `d` hides them for this session |
| `F5` or `R` | refresh |
| `F9` | next colour theme: feather, aurora, sunset, rose, phosphor, mono. Saved as `TUI_THEME` in `.featherpanel.conf`; `FEATHERCLI_THEME=<name>` overrides it for one run |
| `F10` or `q` | quit |

The overview shows live CPU, RAM and network charts and a getting-started checklist (panel, admin account, domain, HTTPS, Wings, scheduled backups, off-site copies); `g` runs the next step. Once the panel runs, a panel card shows its users, servers (and how many run), nodes, databases, the size of its database, and CPU and memory per container. `FEATHERCLI_NO_ANIMATION=1` stops the colour drift.

The **Services** section lists every panel container and FeatherPanel systemd unit with live CPU and memory: start, stop, restart, follow logs, and start-at-boot for units. The **Databases** section runs database hosts for game servers in Docker (MariaDB, MySQL, PostgreSQL, MongoDB, ClickHouse, Redis), one container and volume each, listening on a private address, every interface or localhost. When the panel runs on the same machine it can join the panel's Docker network. `v` shows the login to paste under Admin → Database Hosts. MariaDB from apt (no Docker) is still there.

### First-run setup

After `install panel` finishes, the installer offers a short setup in the terminal. It covers the panel's name, address, time zone and support link, then the first account (it becomes the root admin; the password gets a strength meter). Next you pick which parts of the panel are on (game servers, web hosting, virtual servers, tickets, knowledge base, status page), whether anyone can sign up, and usage stats. It then applies everything through the panel's API and closes the panel's web setup wizard. Run it again any time with `feathercli install setup` or from Panel → First-run setup; on a panel that already has accounts it signs in as an admin instead. A captcha or required email verification sends you to the browser instead.
- On LXC (and OpenVZ) the installer explains what Docker needs (Proxmox: nesting + keyctl) and asks with Continue anyway / Cancel instead of refusing.

### macOS and Windows (Docker Desktop)

`feathercli install` also runs the panel on a Mac or a Windows PC, for local use and testing. It uses the same Docker Compose stack as a server, in `~/FeatherPanel` (`%USERPROFILE%\FeatherPanel` on Windows; set `FEATHERPANEL_HOME` to move it). No root or admin rights needed.

- Installs Docker Desktop when it is missing (`brew install --cask docker` on macOS, `winget` on Windows), starts it and waits for the engine.
- Menu: install, open in browser, start, stop, restart, update (with backup and rollback), backups and restore, logs, uninstall, health check.
- Commands: `feathercli install panel | update | backup | doctor`.
- Backups use the server format, so a migration package moves between a Mac/PC and a Linux server in both directions.
- Not available: Wings, Quilld, Tail, web server, certificates, timers and the in-panel update button (no host updater). Update from the CLI instead.

### Updates

`install update` keeps the release channel the panel runs (`--stable`, `--dev`, `--dev-branch`, `--dev-sha` to
change it), backs up first when `BACKUP_BEFORE_UPDATE=yes` (`--backup` / `--no-backup` to override), refreshes
`docker-compose.yml`, pulls and recreates the stack. If the new containers don't come up, the previous images are
started again and pinned in `docker-compose.rollback.yml` until the next successful update.

Before a stable update it shows what the update brings: the running version (from the panel's public settings),
the newest release and a summary of every release in between, with the full changelog one key away in the terminal
reader. The changelog comes from [mythicalsystems.org/changelogs](https://www.mythicalsystems.org/changelogs)
(GitHub releases as a fallback). Panel → `n` "What's new" opens it any time, and the Overview flags a newer release
(red when it carries security fixes).

### Certificates

Expired certificates, and ones expiring within 14 days, raise an alert. Overview → `r`, Certificates → `e` or `⏎` on
the alert renews all of them in one go: it first shows where each domain points (here, elsewhere, behind a proxy or no
DNS record, the usual reason a renewal fails), renews them one by one so one dead domain doesn't stop the rest, and
then offers to delete the ones that still fail.

Settings → Automatic updates / Scheduled backups in the control center install systemd timers
(`featherpanel-auto-update.timer`, `featherpanel-auto-backup.timer`). Scheduled backups keep the newest
`BACKUP_KEEP` panel backups (default 7); migration packages are never deleted.

### In-panel updates (host updater)

The panel's Admin → Updates page talks to `featherpanel-docker-updater.service`, which now runs
`feathercli install updater serve` instead of install.bash's socat handler:

- listens only on Docker's host-gateway address (`host.docker.internal` inside the panel), not on public interfaces;
- accepts connections only from the networks the `featherpanel_*` containers are attached to, plus the token;
- runs each update as its own systemd unit, so it survives the panel and the updater restarting;
- lets admins pick stable or a development branch / commit, and shows live progress.

`sudo feathercli install updater setup` installs or repairs it. install.bash uses it automatically when FeatherCLI
is installed, and otherwise falls back to the socat updater (now bound to the Docker gateway only).

| Endpoint | |
|---|---|
| `POST /update` | `{"channel":"dev","branch":"develop","sha":"abc1234","backup":true}` → job (202); channel is `stable` or `dev` |
| `GET /status` | channel, branch, images, auto-update schedule, running job |
| `GET /job?since=N` | latest job with log lines after N |
| `GET /branches` | branches of MythicalLTD/FeatherPanel |

All need the `X-Featherpanel-Update-Token` header (`DOCKER_UPDATER_TOKEN` in `.env`).

### Unattended installs

Answer every question up front with `--answers answers.json` (or `KEY=VALUE` lines):

```json
{ "access": "nginx", "domain": "panel.example.com", "ssl": true, "email": "admin@example.com", "system_upgrade": true }
```

Keys are install.bash's `FP_*` variables or the short names `access` (`nginx`, `apache`, `direct`, `cloudflare`),
`domain`, `ssl`, `email`, `system_upgrade`, `cloudflare_mode`, `cloudflare_api_key`, `cloudflare_hostname`,
`tunnel_token`, `wings_method`, `wings_channel`, `wings_skip_configure`, `quilld_channel`, `tail_channel`,
`tail_token`, `tail_bind`, `panel_url`. Variables already set in the environment win.

For the first-run setup add `admin_username`, `admin_email`, `admin_password`, `admin_first_name`,
`admin_last_name` (3+ characters each), and optionally `panel_name`, `panel_url`, `panel_timezone`,
`panel_support_url`, `panel_features` (comma list: `game`, `web`, `vds`, `tickets`, `kb`, `status`) and
`registration` (`yes`/`no`). With `admin_password` set, the setup runs without questions right after the install.

When a step fails, the installer offers to upload the newest part of `install.log` to
pastes.mythicalsystems.org (unattended runs upload unless `FP_NO_LOG_UPLOAD=1`). Tunnel tokens, API keys and
passwords are removed from the log, both when it is written and before upload. Set `FEATHERCLI_NO_ANIMATION=1`
or pass `--no-animation` to turn the banner animation off.

## Migrate from Pterodactyl / Pelican

### Interactive

```bash
feathercli config setup
feathercli migrate --pterodactyl-dir /var/www/pterodactyl
```

### Headless / CI

```bash
feathercli config set api_url http://127.0.0.1:8080
feathercli config set api_key "$FEATHERPANEL_API_KEY"
# or: export FEATHERCLI_API_URL=... FEATHERCLI_API_KEY=...

feathercli migrate \
  --sql-dump ./panel.sql \
  --env-file ./panel.env \
  --staging-db-host 127.0.0.1 \
  --staging-db-user root \
  --staging-db-password '' \
  --confirm-blueprint \
  --confirm-migrate
```

| Flag / env | Purpose |
|------------|---------|
| `--sql-dump` | Pterodactyl/Pelican `.sql` dump |
| `--env-file` | Panel `.env` (needs `APP_KEY`) |
| `--app-key` | `APP_KEY` only |
| `--staging-db-*` | MySQL used to load the dump |
| `--pterodactyl-dir` | Local install path |
| `--confirm-blueprint` / `--confirm-migrate` | Skip interactive confirmations |
| `FEATHERCLI_API_URL` / `FEATHERCLI_API_KEY` | Override config file for CI |

## Supported builds

- Linux: x64, ARM64, ARMv7 (armhf)
- macOS: Intel, Apple silicon
- Windows: x64, ARM64, x86

Development builds are published when `cli/` changes on `develop`. Stable builds are published with FeatherPanel version tags.

## Development

```bash
make test    # xunit tests in tests/FeatherCli.Tests (parsers, fuzzy search, panel API client, database hosts)
```

## License

MIT — see [LICENSE](LICENSE).
