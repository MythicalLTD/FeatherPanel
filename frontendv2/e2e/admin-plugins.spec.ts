/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

import { existsSync, mkdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { test, expect, ok } from './support/fixtures';

function screenshotPath(name: string): string {
    const preferred = '/workspace/fp-plugins-shots';
    if (existsSync(preferred)) {
        return path.join(preferred, name);
    }
    const fallback = path.join(process.cwd(), 'test-results', 'fp-plugins-shots');
    mkdirSync(fallback, { recursive: true });
    return path.join(fallback, name);
}

const pluginInfo = (overrides: Record<string, unknown> = {}) => ({
    name: 'Demo Players',
    identifier: 'demoplayers',
    description: 'E2E plugin',
    version: '2.0.0',
    target: 'v1.5.6',
    author: ['E2E'],
    flags: [],
    dependencies: [],
    requiredConfigs: [],
    loaded: true,
    unmetDependencies: [],
    missingConfigs: [],
    configured: true,
    enabled: true,
    pendingMigrations: ['002_next.sql'],
    pendingMigrationCount: 1,
    permissions: [],
    subuserPermissions: [],
    cleanupTables: ['fp_demoplayers_commands'],
    ...overrides,
});

const listPayload = (plugin: ReturnType<typeof pluginInfo>) =>
    ok({
        plugins: {
            [plugin.identifier]: {
                plugin,
                configSchema: [],
            },
        },
    });

function mockPluginPageApis(
    api: {
        get: (path: string | RegExp, respond: unknown) => unknown;
        post: (path: string | RegExp, respond: unknown) => unknown;
    },
    getPlugin: () => ReturnType<typeof pluginInfo>,
) {
    api.get('/api/system/plugin-widgets', ok({ widgets: {} }));
    api.get('/api/admin/spells', ok({ spells: [] }));
    api.get('/api/admin/cloud/data/store', ok({ items: [], products: [], data: [] }));
    api.get('/api/admin/plugins/previously-installed', ok({ plugins: [] }));
    api.get('/api/admin/plugins', () => listPayload(getPlugin()));
    api.get('/api/admin/plugins/:identifier/config', () =>
        ok({
            config: { plugin: getPlugin() },
            plugin: { plugin: getPlugin() },
            settings: {},
            configSchema: [],
            allowedOnlyOnSpells: [],
        }),
    );
    api.get(
        '/api/admin/plugins/:identifier/visibility',
        ok({ visibility: { sidebar: [], widgets: [], publicPages: [], uiPacks: [] } }),
    );
    api.get('/api/admin/plugins/:identifier/diagnostics', () =>
        ok({
            identifier: getPlugin().identifier,
            enabled: getPlugin().enabled,
            pendingMigrations: getPlugin().pendingMigrations,
            pendingMigrationCount: getPlugin().pendingMigrationCount,
            lastError: null,
            recentErrors: [],
            logTail: [],
            phpVersion: '8.5.0',
            generatedAt: '2026-11-29T20:00:00Z',
        }),
    );
}

test('admin can disable a plugin, run pending migrations, and opt in to clean uninstall', async ({
    page,
    api,
    signIn,
}) => {
    await signIn();
    const state = pluginInfo();
    mockPluginPageApis(api, () => state);

    api.post('/api/admin/plugins/:identifier/enabled', (request) => {
        const body = request.postDataJSON() as { enabled?: boolean };
        state.enabled = body.enabled !== false;
        state.loaded = state.enabled;
        return ok(
            { identifier: state.identifier, enabled: state.enabled },
            state.enabled ? 'Plugin enabled' : 'Plugin disabled',
        );
    });
    api.post('/api/admin/plugins/:identifier/migrations/run', () => {
        state.pendingMigrations = [];
        state.pendingMigrationCount = 0;
        return ok({
            identifier: state.identifier,
            pendingMigrations: [],
            result: { executed: 1, skipped: 0, failed: 0, lines: ['Executed: 002_next.sql'] },
        });
    });
    api.post('/api/admin/plugins/:identifier/uninstall', () =>
        ok({ cleanup: { settings: 1, migrations: 1, tables: [], errors: [] } }),
    );

    await page.goto('/admin/plugins');
    await expect(page.getByText('Demo Players').first()).toBeVisible();
    await expect(page.getByTestId('plugin-pending-migrations-demoplayers').first()).toContainText('pending migrations');
    await page.screenshot({ path: screenshotPath('admin-plugins-list.png'), fullPage: true });

    const enableSwitch = page.getByTestId('plugin-enabled-demoplayers').first();
    await expect(enableSwitch).toBeVisible();
    await enableSwitch.click();
    await expect.poll(() => state.enabled).toBe(false);
    await expect(page.getByText('Disabled').first()).toBeVisible();
    await page.screenshot({ path: screenshotPath('admin-plugins-disabled.png'), fullPage: true });

    await page.getByTestId('plugin-run-migrations-demoplayers').first().click();
    await expect.poll(() => state.pendingMigrationCount).toBe(0);
    await expect(page.getByTestId('plugin-pending-migrations-demoplayers')).toHaveCount(0);

    await page.getByRole('button', { name: 'More actions' }).first().click();
    await page.getByRole('menuitem', { name: 'Delete' }).click();
    await expect(page.getByTestId('plugin-cleanup-uninstall')).toBeVisible();
    await page.getByTestId('plugin-cleanup-uninstall').click();
    await page.getByTestId('plugin-uninstall-confirm').click();
    const uninstallCalls = api.callsTo('POST', '/api/admin/plugins/demoplayers/uninstall');
    await expect
        .poll(() => uninstallCalls.length + api.callsTo('POST', /\/api\/admin\/plugins\/.+\/uninstall/).length)
        .toBeGreaterThan(0);
});

test('plugin iframe SDK reports host context and resize', async ({ page, api, signIn }) => {
    await signIn();
    const state = pluginInfo({ pendingMigrations: [], pendingMigrationCount: 0 });
    mockPluginPageApis(api, () => state);
    const sdkPath = path.join(process.cwd(), '..', 'backend/app/Plugins/Sdk/featherpanel-plugin.js');
    const sdk = readFileSync(sdkPath, 'utf8');

    await page.route('**/components/_sdk/featherpanel-plugin.js', async (route) => {
        await route.fulfill({ status: 200, contentType: 'application/javascript; charset=utf-8', body: sdk });
    });
    await page.route('**/e2e-plugin-widget.html*', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html>
<html>
  <body style="margin:0;background:transparent">
    <div id="box" style="height:520px;padding:16px;font-family:sans-serif">SDK widget</div>
    <script src="/components/_sdk/featherpanel-plugin.js"></script>
    <script>
      window.FeatherPanelPlugin && window.FeatherPanelPlugin.ready();
    </script>
  </body>
</html>`,
        });
    });

    await page.goto('/admin/plugins');
    await page.evaluate(() => {
        (window as unknown as { __fpMessages: unknown[] }).__fpMessages = [];
        window.addEventListener('message', (event) => {
            (window as unknown as { __fpMessages: unknown[] }).__fpMessages.push(event.data);
        });
        const iframe = document.createElement('iframe');
        iframe.setAttribute('data-widget-id', 'e2e-sdk');
        iframe.style.width = '100%';
        iframe.style.height = '80px';
        iframe.src = '/e2e-plugin-widget.html?serverUuid=6f1c2b0e&username=e2e-admin&userId=1&__theme=dark&area=server';
        document.body.appendChild(iframe);
    });

    await expect
        .poll(async () =>
            page.evaluate(
                () =>
                    (window as unknown as { __fpMessages: Array<{ type?: string; height?: number }> }).__fpMessages ||
                    [],
            ),
        )
        .toEqual(expect.arrayContaining([expect.objectContaining({ type: 'featherpanel-resize' })]));

    const resize = await page.evaluate(() =>
        ((window as unknown as { __fpMessages: Array<{ type?: string; height?: number }> }).__fpMessages || []).find(
            (message) => message.type === 'featherpanel-resize',
        ),
    );
    expect(Number(resize?.height)).toBeGreaterThanOrEqual(520);

    const iframeContext = await page.locator('iframe[data-widget-id="e2e-sdk"]').evaluate((el) => {
        const win = (el as HTMLIFrameElement).contentWindow as Window & {
            FeatherPanelPlugin?: { context: () => Record<string, string> };
        };
        return win.FeatherPanelPlugin?.context() ?? {};
    });
    expect(iframeContext.serverUuid).toBe('6f1c2b0e');
    expect(iframeContext.username).toBe('e2e-admin');
    expect(['light', 'dark']).toContain(iframeContext.theme);
});

test('admin can inspect plugin health and copy diagnostics', async ({ page, api, signIn }) => {
    await signIn();
    const state = pluginInfo({ pendingMigrations: [], pendingMigrationCount: 0 });
    mockPluginPageApis(api, () => state);
    api.get(
        '/api/admin/plugins/:identifier/diagnostics',
        ok({
            identifier: state.identifier,
            enabled: true,
            pendingMigrations: [],
            pendingMigrationCount: 0,
            lastError: {
                at: '2026-11-29T19:40:00Z',
                source: 'event',
                event: 'onMailSent',
                message: 'Listener failed on mail sent',
            },
            recentErrors: [],
            logTail: ['2026-11-29T19:40:00Z [event:onMailSent] Listener failed on mail sent'],
            phpVersion: '8.5.0',
            generatedAt: '2026-11-29T20:00:00Z',
        }),
    );

    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.goto('/admin/plugins/demoplayers');
    await page.getByRole('tab', { name: 'Health' }).click();
    await expect(page.getByTestId('plugin-health-panel')).toBeVisible();
    await expect(page.getByTestId('plugin-last-error')).toContainText('Listener failed on mail sent');
    await page.screenshot({ path: screenshotPath('admin-plugins-health.png'), fullPage: true });
    await page.getByTestId('plugin-copy-diagnostics').click();
    await expect(page.getByText('Diagnostics copied to the clipboard.')).toBeVisible();
});

test('admin can edit select and secret plugin settings', async ({ page, api, signIn }) => {
    await signIn();
    const state = pluginInfo({ pendingMigrations: [], pendingMigrationCount: 0 });
    mockPluginPageApis(api, () => state);
    api.get('/api/admin/plugins/:identifier/config', () =>
        ok({
            config: { plugin: state },
            plugin: { plugin: state },
            settings: { log_level: 'info', api_token: '********' },
            configSchema: [
                {
                    name: 'log_level',
                    display_name: 'Log level',
                    type: 'select',
                    options: [
                        { value: 'info', label: 'Info' },
                        { value: 'debug', label: 'Debug' },
                    ],
                },
                {
                    name: 'api_token',
                    display_name: 'API token',
                    type: 'secret',
                },
                {
                    name: 'query_token',
                    display_name: 'Query token',
                    type: 'secret',
                    scope: 'server',
                },
            ],
            allowedOnlyOnSpells: [],
        }),
    );
    api.post('/api/admin/plugins/:identifier/settings/set', ok({ saved: true }));

    await page.goto('/admin/plugins/demoplayers');
    await page.getByRole('tab', { name: 'Settings' }).click();
    await expect(page.getByText('Some settings are configured on each server instead of here.')).toBeVisible();
    const select = page.getByTestId('plugin-setting-select-log_level');
    await expect(select).toBeVisible();
    await expect(page.getByTestId('plugin-setting-secret-api_token')).toHaveAttribute('type', 'password');
    await expect(page.getByTestId('plugin-setting-secret-query_token')).toHaveCount(0);
    await select.selectOption('debug');
    await page.screenshot({ path: screenshotPath('admin-plugins-settings.png'), fullPage: true });
});
