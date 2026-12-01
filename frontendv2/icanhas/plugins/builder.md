# Plugin Builder

The visual plugin builder lives at **Admin → Dev → Plugins → Plugin Builder** (`/admin/dev/plugins/builder`). It is available only when developer mode is on.

## What it generates

A plugin you install or export from the builder includes:

- `builder.json` so it can be reopened and edited later
- `conf.yml`, the entry class, routes, optional models, migrations, cron classes
- Frontend pages and widgets (`Frontend/Components`, `sidebar.json`, `widgets.json`, `public.json`)
- Optional theme / UI pack, middleware, CLI commands, Power SDK guards, and a React/Vite app

Installing writes into `backend/storage/addons/{identifier}` through the same addon install path used by the marketplace. If that identifier already belongs to a plugin that was not created in the builder, the install is refused unless you confirm overwrite.

Export downloads a password-protected `.fpa` package.

## Surfaces and blocks

You can add pages in the admin, client, server, VDS, WebSpace and public areas, and widgets on the real page slugs and locations the panel already exposes. Blocks include section, grid, heading, text, stat, badges, table, keyvalue, alert, divider, spacer, code, embed, button, form, toggle and select.

The live preview renders the same HTML the plugin will ship, with desktop/mobile and light/dark views.

Architecture → **Frontend** can switch `frontend.mode` to `react`, which also emits `Frontend/App` (Vite + React). Install runs `npm install` / `npm run build` when `npm` is available; otherwise sources are left for a manual build (`build_required`).

**Rich marketplace UIs require React mode.** HTML keeps simpler tables/forms; React compiles `filter_bar`, `data_table`, and `detail_panel` into real components with pagination and a version picker.

## Interactive tables (HTML)

`table` blocks can:

- Load rows from a plugin route (DB list, Modrinth search, Wings `file_list`, …)
- Show an **inline search** that refetches `GET route?param=…` (for example `query` or `project_id`)
- Define **row actions** — buttons that POST a body mapped from the row (`version_id=id`, `file_name=name`) then refresh the table

`form` blocks can set **Refresh table after submit** so search/filter forms pass their fields as query params to a table without a separate results page.

The **Minecraft plugin installer** and **Modrinth browser** gallery templates use search → versions table → Install-by-id, plus Delete on installed jars.

## Rich React blocks

With `frontend.mode = react`:

| Block | Role |
|-------|------|
| `tabs` | Browse / Installed (or any multi-pane layout) |
| `filter_bar` | Text/select/number fields → query params on a target `data_table` |
| `data_table` | Route-bound rows, optional `icon_key`, pagination from `meta.pagination`, row click → `detail_panel`, row actions |
| `detail_panel` | Loads a versions route (`map` e.g. `project_id=id`), version `<select>`, Install POST |

List/search routes should return:

```json
{ "data": [ { "id", "name", "icon_url", "…" } ], "meta": { "pagination": { "total", "per_page", "current_page", "total_pages" } } }
```

The **Minecraft Plugin Manager** gallery preset is the acceptance example: Browse/Installed, Modrinth filters + pagination, version picker, DB-tracked installs, update check, and provider adapter stubs (CurseForge key setting + Hangar/Polymart/SpigotMC hooks).

## Architecture

The Architecture tab covers metadata, `conf.yml` settings, permissions, routes, event hooks, cron jobs, database tables, assets, **theme / UI pack**, **middleware**, **CLI commands**, and **Power SDK guards**.

## Cron and CLI logic graphs

Crons and fuse CLI commands can both run a logic graph (same engine as routes/events):

| Surface | Start node | How to wire |
|---------|------------|-------------|
| Cron | `cron_tick` | Architecture → Cron → action **Logic graph** (or **Create cron logic**) |
| CLI (`php fuse {id}`) | `cli_start` | Architecture → CLI commands → action **Logic graph** (or **Create CLI logic**) |

Terminal output nodes (fuse only):

| Node | Role |
|------|------|
| `cli_message` | Colored line via `App\Cli\App::send` (`&a` codes; optional color field) |
| `cli_table` | Aligned table from a list of rows; `columns` is a comma-separated list of keys |

`console` / “Server console (Wings)” still talks to the **game server**, not the panel terminal. Cron graphs should use `log`, `mail`, `http_request`, DB nodes, etc. (no fuse TTY).

The **CLI + cron toolkit** gallery preset lists a DB table from fuse and logs on a cron tick.

## Logic nodes (Wings & more)

Logic graphs can talk to Wings on the current server (admin-authored plugins; blocked on public pages):

| Node | What it does |
|------|----------------|
| `file_list` / `file_read` / `file_write` / `file_delete` | List, read, write, delete |
| `file_pull` | Download an `http(s)` URL into a server folder |
| `file_mkdir` / `file_rename` / `file_copy` | Directory and path ops |
| `file_compress` / `file_decompress` / `file_search` | Archives and search |
| `server_power` | `start` / `stop` / `restart` / `kill` |
| `backup_*` / `schedule_*` / `server_db_*` | Backups, schedules, database records |
| `firewall_*` / `proxy_*` | Wings firewall and proxy helpers |
| `db_list` / `db_get` / `db_insert` / `db_update` / `db_delete` / `db_query` | Plugin tables |
| `http_request` | HTTP with optional headers + `auth_setting` secret |
| `modrinth_search` / `modrinth_versions` / `modrinth_install` | Modrinth → `file_pull` |
| `custom_php` | Linted PHP snippet (`$input`, `$server`, `$plugin`, `$ctx`) |
| `cli_start` / `cli_message` / `cli_table` | Fuse CLI entry + terminal output |
| `console` / `mail` / `emit_event` / `call_graph` | Wings console / panel actions |

Paths reject `..` traversal. The **Minecraft plugin installer** gallery template wires list → URL/Modrinth install → delete, with optional restart.

## Limits

Editing columns on an already installed table does not re-run `001_schema.sql`. Add a new migration by hand if you need to change an existing schema.

`server_db_create` is intentionally not a full host-provisioning flow in the graph runtime; use a custom PHP route or the panel Databases page for full DB provisioning.
