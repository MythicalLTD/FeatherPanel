# Plugin Builder

The visual plugin builder lives at **Admin → Dev → Plugins → Plugin Builder** (`/admin/dev/plugins/builder`). It is available only when developer mode is on.

## What it generates

A plugin you install or export from the builder includes:

- `builder.json` so it can be reopened and edited later
- `conf.yml`, the entry class, routes, optional models, migrations, cron classes
- Frontend pages and widgets (`Frontend/Components`, `sidebar.json`, `widgets.json`, `public.json`)

Installing writes into `backend/storage/addons/{identifier}` through the same addon install path used by the marketplace. If that identifier already belongs to a plugin that was not created in the builder, the install is refused unless you confirm overwrite.

Export downloads a password-protected `.fpa` package.

## Surfaces and blocks

You can add pages in the admin, client, server, VDS, WebSpace and public areas, and widgets on the real page slugs and locations the panel already exposes. Blocks include section, grid, heading, text, stat, badges, table, keyvalue, alert, divider, spacer, code, embed, button, form, toggle and select.

The live preview renders the same HTML the plugin will ship, with desktop/mobile and light/dark views.

## Architecture

The Architecture tab covers metadata, `conf.yml` settings, permissions, routes, event hooks, cron jobs and database tables. Generate to browse the file tree before you install.

## Limits

Editing columns on an already installed table does not re-run `001_schema.sql`. Add a new migration by hand if you need to change an existing schema.
