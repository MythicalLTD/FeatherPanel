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

## License

MIT — see [LICENSE](LICENSE).
