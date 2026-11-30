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

import { mkdirSync, unlinkSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { test, expect, ok } from './support/fixtures';

function screenshotPath(name: string): string {
    const preferred = '/workspace/fp-plugin-isolation-shots';
    const fallback = path.join(process.cwd(), 'test-results', 'fp-plugin-isolation-shots');
    try {
        mkdirSync(preferred, { recursive: true });
        const probe = path.join(preferred, `.write-test-${process.pid}`);
        writeFileSync(probe, '');
        unlinkSync(probe);
        return path.join(preferred, name);
    } catch {
        mkdirSync(fallback, { recursive: true });
        return path.join(fallback, name);
    }
}

const presets = [
    {
        id: 'server_stats',
        name: 'Server stats widget',
        description: 'CPU, memory, disk and player counts on the server console, with a usage chart.',
        group: 'Gallery',
        featured: true,
        icon: 'activity',
    },
    {
        id: 'ticket_form',
        name: 'Ticket form',
        description: 'A signed-in ticket form, an admin inbox, a database table and a mail template.',
        group: 'Gallery',
        featured: true,
        icon: 'mail',
    },
    {
        id: 'webhook_notifier',
        name: 'Webhook notifier',
        description: 'POST panel events to a webhook URL, with a secret setting and a test button.',
        group: 'Gallery',
        featured: true,
        icon: 'bell',
    },
    {
        id: 'player_list',
        name: 'Player list',
        description: 'A live player table on the server page, plus a files context-menu hook.',
        group: 'Gallery',
        featured: true,
        icon: 'users',
    },
    {
        id: 'blank',
        name: 'Blank plugin',
        description: 'Metadata only. Start from an empty canvas.',
        group: 'Starter',
        featured: false,
        icon: 'puzzle',
    },
];

const serverStatsSpec = {
    meta: {
        identifier: 'serverstats',
        name: 'Server Stats',
        version: '1.0.0',
        description: 'CPU, memory, disk and player counts for the current server.',
        authors: ['Plugin Builder'],
        website: '',
        icon: 'https://github.com/featherpanel-com.png',
        min_panel_version: '1.5.6',
        max_panel_version: '',
        flags: ['hasEvents'],
        dependencies: [{ type: 'php', value: '8.3' }],
    },
    settings: [],
    permissions: [],
    subuser_permissions: [{ name: 'stats.view', display_name: 'View server stats', description: 'See the server stats widget.' }],
    pages: [],
    widgets: [
        {
            id: 'stats_card',
            title: 'Server stats',
            page: 'server-console',
            location: 'after-header',
            size: 'full',
            card: true,
            min_height: 280,
            priority: 40,
            blocks: [
                { id: 'title', type: 'heading', props: { text: 'Server stats', level: 3 }, children: [] },
                {
                    id: 'kpis',
                    type: 'grid',
                    props: { columns: 4 },
                    children: [
                        [{ id: 'cpu', type: 'stat', props: { label: 'CPU', value: '24%', route: 'stats', field: 'cpu' }, children: [] }],
                        [{ id: 'memory', type: 'stat', props: { label: 'Memory', value: '61%', route: 'stats', field: 'memory' }, children: [] }],
                        [{ id: 'disk', type: 'stat', props: { label: 'Disk', value: '44%', route: 'stats', field: 'disk' }, children: [] }],
                        [{ id: 'players', type: 'stat', props: { label: 'Players', value: '12', route: 'stats', field: 'players' }, children: [] }],
                    ],
                },
                {
                    id: 'chart',
                    type: 'chart',
                    props: { chart: 'line', title: 'CPU over time', route: 'stats', field: 'history', label_key: 'label', value_key: 'value' },
                    children: [],
                },
            ],
        },
    ],
    routes: [
        {
            id: 'stats',
            area: 'server',
            method: 'GET',
            path: 'stats',
            permission: '',
            subuser_permission: 'stats.view',
            handler: 'json',
            config: { json: '{}' },
        },
    ],
    events: [],
    crons: [],
    graphs: [],
    tables: [],
    hooks: [
        {
            id: 'console_slot',
            kind: 'slot',
            target: 'toolbar.server-console',
            label: 'Server stats',
            graph_id: '',
            route_id: 'stats',
            widget_id: 'stats_card',
        },
    ],
    mail_templates: [],
    assets: { css: '.serverstats-compact .fp-stat { padding: 0.75rem; }', js: '' },
};

const catalog = {
    version: 1,
    components: [],
    page_areas: [{ id: 'admin', name: 'Admin' }],
    widget_pages: [],
    widget_locations: [{ id: 'toolbar.server-console', name: 'Server console toolbar' }],
    widget_sizes: ['full'],
    setting_types: ['text', 'secret', 'url'],
    column_types: ['varchar', 'text'],
    route_areas: ['admin', 'server'],
    route_methods: ['GET', 'POST'],
    route_handlers: [{ id: 'json', name: 'Return JSON' }],
    flags: [{ id: 'hasEvents', name: 'Has events' }],
    dependency_types: ['php'],
    events: [],
    cron_intervals: [],
    icons: ['activity'],
    hook_kinds: ['slot', 'action'],
    hook_targets: [{ id: 'toolbar.server-console', name: 'Server console toolbar', kind: 'slot' }],
    presets,
};

test('the template gallery loads a plugin that runs in the preview', async ({ page, api, signIn }) => {
    test.setTimeout(90_000);
    await signIn();
    api.get(
        '/api/system/settings',
        ok({
            settings: { app_developer_mode: 'true', app_name: 'FeatherPanel', app_url: 'https://panel.example.com' },
            core: { version: '1.5.6' },
        }),
    );
    api.get('/api/system/plugin-widgets', ok({ widgets: {} }));
    api.get('/api/admin/plugin-builder/catalog', ok(catalog));
    api.get('/api/admin/plugin-builder/presets/:preset', (request: { url: () => string }) => {
        const preset = request.url().split('/').pop() || '';
        if (preset === 'server_stats') {
            return ok({ id: 'server_stats', name: 'Server stats widget', description: '', spec: serverStatsSpec });
        }
        return ok({ id: preset, name: preset, description: '', spec: serverStatsSpec });
    });
    await page.addInitScript(() => localStorage.setItem('theme', 'light'));
    await page.goto('/admin/dev/plugins/builder');
    await expect(page.getByTestId('plugin-builder-page')).toBeVisible();
    await page.getByTestId('plugin-builder-preset').click();
    await expect(page.getByTestId('plugin-builder-template-gallery')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-template-server_stats')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-template-ticket_form')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-template-webhook_notifier')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-template-player_list')).toBeVisible();
    await page.screenshot({ path: screenshotPath('template-gallery.png'), fullPage: true });

    await page.getByTestId('plugin-builder-template-server_stats').click();
    await expect(page.getByTestId('plugin-builder-template-gallery')).toBeHidden();
    await expect(page.getByText('Template loaded')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-native-preview')).toContainText('Server stats');
    await page.getByTestId('plugin-builder-tab-preview').click({ noWaitAfter: true });
    await expect(page.getByTestId('plugin-builder-rendered-page')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-surface')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-rendered-page')).toContainText('Server stats');
    await expect(page.getByTestId('plugin-builder-preview-theme')).toHaveAttribute('data-fp-theme', 'light');
    await expect(page.getByText('The requested resource was not found.')).toHaveCount(0);
    await page.screenshot({ path: screenshotPath('template-plugin-running.png'), fullPage: true });

    await page.addInitScript(() => localStorage.setItem('theme', 'dark'));
    await page.reload();
    await expect(page.getByTestId('plugin-builder-page')).toBeVisible();
    await page.getByTestId('plugin-builder-preset').click();
    await expect(page.getByTestId('plugin-builder-template-gallery')).toBeVisible();
    await page.screenshot({ path: screenshotPath('template-gallery-dark.png'), fullPage: true });
    await page.getByTestId('plugin-builder-template-server_stats').click();
    await expect(page.getByText('Template loaded')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-native-preview')).toContainText('Server stats');
    await page.getByTestId('plugin-builder-tab-preview').click({ noWaitAfter: true });
    await expect(page.getByTestId('plugin-builder-rendered-page')).toContainText('Server stats');
    await expect(page.getByTestId('plugin-builder-preview-theme')).toHaveAttribute('data-fp-theme', 'dark');
    await expect(page.getByText('The requested resource was not found.')).toHaveCount(0);
    await page.screenshot({ path: screenshotPath('template-plugin-running-dark.png'), fullPage: true });
});
