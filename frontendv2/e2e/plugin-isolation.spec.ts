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

import { existsSync, mkdirSync } from 'node:fs';
import path from 'node:path';
import { test, expect, ok, fail } from './support/fixtures';

function screenshotPath(name: string): string {
    const preferred = '/workspace/fp-plugin-isolation-shots';
    if (existsSync(preferred)) {
        return path.join(preferred, name);
    }
    const fallback = path.join(process.cwd(), 'test-results', 'fp-plugin-isolation-shots');
    mkdirSync(fallback, { recursive: true });
    return path.join(fallback, name);
}

const brokenPlugin = {
    name: 'Broken Demo',
    identifier: 'brokendemo',
    description: 'A plugin that failed to load',
    version: '1.0.0',
    target: 'v1.5.6',
    author: ['E2E'],
    flags: ['hasEvents'],
    dependencies: [],
    requiredConfigs: [],
    loaded: false,
    unmetDependencies: [],
    missingConfigs: [],
    configured: true,
    enabled: false,
    autoDisabled: true,
    autoDisabledReason: 'Stopped automatically after a lint failure: syntax error',
    failureCount: 1,
    quarantined: true,
    lastError: {
        at: '2026-11-30T18:00:00Z',
        source: 'lint',
        event: '',
        message: 'syntax error in BrokenDemo.php',
        trace: '#0 PluginProcessor.php(1): include()',
    },
    pendingMigrations: [],
    pendingMigrationCount: 0,
    permissions: [],
    subuserPermissions: [],
    cleanupTables: [],
};

function mockBase(api: { get: (path: string | RegExp, respond: unknown) => unknown; post: (path: string | RegExp, respond: unknown) => unknown }) {
    api.get('/api/admin/spells', ok({ spells: [] }));
    api.get('/api/admin/cloud/data/store', ok({ items: [], products: [], data: [] }));
    api.get('/api/admin/plugins/previously-installed', ok({ plugins: [] }));
}

test('a failed plugin widget manifest still renders the admin plugins page', async ({ page, api, signIn }) => {
    await signIn();
    mockBase(api);
    api.get('/api/system/plugin-widgets', fail(500, 'PLUGIN_WIDGETS_FAILED', 'Widget manifest failed'));
    api.get('/api/admin/plugins', ok({ plugins: {}, safeMode: false }));

    await page.goto('/admin/plugins');
    await expect(page.getByRole('heading', { name: /plugins/i }).first()).toBeVisible();
    await expect(page.getByText('No Plugins Installed').first()).toBeVisible();
    await page.screenshot({ path: screenshotPath('broken-widget-page-still-works.png'), fullPage: true });
});

test('admin plugins list and health tab show a quarantined plugin and its reason', async ({ page, api, signIn }) => {
    await signIn();
    mockBase(api);
    api.get(
        '/api/system/plugin-widgets',
        ok({
            widgets: {
                'admin-plugins': {
                    'top-of-page': [
                        {
                            id: 'broken-widget',
                            plugin: 'brokendemo',
                            pluginName: 'Broken Demo',
                            component: '/components/brokendemo/missing.html',
                            enabled: true,
                            hidden: false,
                            priority: 1,
                            page: 'admin-plugins',
                            location: 'top-of-page',
                            title: 'Broken widget',
                        },
                    ],
                },
            },
        }),
    );
    api.get(
        '/api/admin/plugins',
        ok({
            plugins: {
                brokendemo: { plugin: brokenPlugin, configSchema: [] },
            },
            safeMode: false,
        }),
    );
    api.get(
        '/api/admin/plugins/:identifier/config',
        ok({
            config: { plugin: brokenPlugin },
            plugin: { plugin: brokenPlugin },
            settings: {},
            configSchema: [],
            allowedOnlyOnSpells: [],
        }),
    );
    api.get(
        '/api/admin/plugins/:identifier/visibility',
        ok({ visibility: { sidebar: [], widgets: [], publicPages: [], uiPacks: [] } }),
    );
    api.get(
        '/api/admin/plugins/:identifier/diagnostics',
        ok({
            identifier: 'brokendemo',
            enabled: false,
            pendingMigrations: [],
            pendingMigrationCount: 0,
            lastError: brokenPlugin.lastError,
            recentErrors: [brokenPlugin.lastError],
            logTail: ['2026-11-30T18:00:00Z [lint] syntax error in BrokenDemo.php'],
            failureCount: 1,
            autoDisabled: true,
            autoDisabledReason: brokenPlugin.autoDisabledReason,
            autoDisabledAt: '2026-11-30T18:00:00Z',
            quarantined: true,
            safeMode: false,
            phpVersion: '8.5.0',
            generatedAt: '2026-11-30T18:00:00Z',
        }),
    );
    api.post(
        '/api/admin/plugins/:identifier/retry',
        ok({
            identifier: 'brokendemo',
            enabled: true,
            diagnostics: { autoDisabled: false, lastError: brokenPlugin.lastError },
        }),
    );

    await page.goto('/admin/plugins');
    await expect(page.getByText('Broken Demo').first()).toBeVisible();
    await expect(page.getByTestId('plugin-auto-disabled-brokendemo').first()).toBeVisible();
    await page.screenshot({ path: screenshotPath('admin-plugins-quarantined.png'), fullPage: true });

    await page.goto('/admin/plugins/brokendemo');
    await expect(page).toHaveURL(/\/admin\/plugins\/brokendemo/);
    await page.getByRole('tab', { name: 'Health' }).click();
    await expect(page.getByTestId('plugin-health-panel')).toBeVisible();
    await expect(page.getByTestId('plugin-auto-disabled-reason')).toContainText('stopped automatically');
    await expect(page.getByTestId('plugin-last-error')).toContainText('syntax error');
    await expect(page.getByTestId('plugin-retry')).toBeVisible();
    await page.screenshot({ path: screenshotPath('admin-plugin-health-reason.png'), fullPage: true });
});
