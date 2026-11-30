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
import { test, expect, ok } from './support/fixtures';

function screenshotPath(name: string): string {
    const preferred = '/workspace/fp-plugin-isolation-shots';
    try {
        mkdirSync(preferred, { recursive: true });
    } catch {
        // CI runners cannot write to /workspace; fall back to the test-results folder.
    }
    if (existsSync(preferred)) {
        return path.join(preferred, name);
    }
    const fallback = path.join(process.cwd(), 'test-results', 'fp-plugin-isolation-shots');
    mkdirSync(fallback, { recursive: true });
    return path.join(fallback, name);
}

function luminance(rgb: string): number {
    const match = rgb.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/);
    if (!match) return -1;
    const [r, g, b] = match.slice(1).map(Number);
    return (r + g + b) / 3;
}

const catalog = {
    version: 1,
    components: [
        { id: 'heading', name: 'Heading', group: 'Display', description: 'A page or card title.', has_children: false },
        { id: 'stat', name: 'Stat / KPI card', group: 'Display', description: 'A large number.', has_children: false },
        { id: 'button', name: 'Button', group: 'Interactive', description: 'Run a graph or show a toast.', has_children: false },
    ],
    page_areas: [{ id: 'admin', name: 'Admin' }],
    widget_pages: [],
    widget_locations: [],
    widget_sizes: ['full'],
    setting_types: ['text'],
    column_types: ['varchar'],
    route_areas: ['admin'],
    route_methods: ['GET', 'POST'],
    route_handlers: [
        { id: 'json', name: 'Return JSON' },
        { id: 'graph', name: 'Logic graph' },
    ],
    graph_nodes: [
        {
            id: 'route_request',
            name: 'Route request',
            group: 'events',
            description: 'Starts when this route is called.',
            exec_in: false,
            exec_out: ['exec'],
            data_in: [],
            data_out: ['query'],
            fields: [],
        },
        {
            id: 'branch',
            name: 'Branch',
            group: 'flow',
            description: 'If / else based on a condition.',
            exec_in: true,
            exec_out: ['true', 'false'],
            data_in: ['condition'],
            data_out: ['value'],
            fields: [],
        },
    ],
    flags: [{ id: 'hasEvents', name: 'Has events' }],
    dependency_types: ['php'],
    events: [],
    cron_intervals: [],
    icons: ['puzzle'],
    presets: [{ id: 'blank', name: 'Blank plugin', description: 'Metadata only.' }],
};

const dryRun = {
    result: { ok: true },
    error: null,
    trace: [
        { id: 'start', type: 'route_request' },
        { id: 'iff', type: 'branch', output: true },
    ],
    response: null,
};

async function mockBuilder(api: {
    get: (path: string, handler: unknown) => void;
    post: (path: string, handler: unknown) => void;
}) {
    api.get(
        '/api/system/settings',
        ok({
            settings: { app_developer_mode: 'true', app_name: 'FeatherPanel', app_url: 'https://panel.example.com' },
            core: { version: '1.5.6' },
        }),
    );
    api.get('/api/system/plugin-widgets', ok({ widgets: {} }));
    api.get('/api/admin/plugin-builder/catalog', ok(catalog));
    api.get('/api/admin/plugin-builder/presets/:preset', ok({ spec: { meta: { identifier: 'blank' }, pages: [], widgets: [], routes: [], graphs: [] } }));
    api.post('/api/admin/plugin-builder/dry-run', ok(dryRun));
    api.post('/api/admin/plugin-builder/preview', ok({ html: '<p>preview</p>' }));
    api.post('/api/admin/plugin-builder/generate', ok({ files: [], errors: [], valid: true }));
}

async function addDemoPage(page: import('@playwright/test').Page) {
    await page.getByTestId('plugin-builder-add-page').click();
    await page.getByTestId('plugin-builder-palette-heading').click();
    await page.getByTestId('plugin-builder-palette-stat').click();
    await page.getByTestId('plugin-builder-palette-button').click();
}

test('the Logic tab does not toast a missing resource and uses the real builder routes', async ({
    page,
    api,
    signIn,
}) => {
    await signIn();
    await mockBuilder(api);
    await page.addInitScript(() => localStorage.setItem('theme', 'light'));
    await page.goto('/admin/dev/plugins/builder');
    await expect(page.getByTestId('plugin-builder-page')).toBeVisible();

    await page.getByTestId('plugin-builder-tab-logic').click();
    await expect(page.getByTestId('plugin-builder-logic')).toBeVisible();
    await page.getByTestId('plugin-builder-graph-add').click();
    await expect(page.getByTestId('plugin-builder-logic-canvas')).toBeVisible();
    await page.getByTestId('plugin-builder-node-branch').click();
    await page.getByTestId('plugin-builder-logic-run').click();
    await expect(page.getByTestId('plugin-builder-logic-trace')).toContainText('route_request');
    await expect(page.getByText('The requested resource was not found.')).toHaveCount(0);
    expect(api.unhandled.filter((entry) => entry.includes('plugin-builder'))).toEqual([]);
    await page.screenshot({ path: screenshotPath('after-logic-light.png'), fullPage: true });
});

test('the native preview follows the panel theme and the light/dark toggle actually switches', async ({
    page,
    api,
    signIn,
}) => {
    await signIn();
    await mockBuilder(api);

    await page.addInitScript(() => localStorage.setItem('theme', 'light'));
    await page.goto('/admin/dev/plugins/builder');
    await expect(page.getByTestId('plugin-builder-page')).toBeVisible();
    await addDemoPage(page);

    const canvasPreview = page.getByTestId('plugin-builder-native-preview');
    await expect(canvasPreview).toBeVisible();
    await page.screenshot({ path: screenshotPath('after-canvas-preview-light.png'), fullPage: true });

    await page.getByTestId('plugin-builder-tab-preview').click();
    const themeFrame = page.getByTestId('plugin-builder-preview-theme');
    const rendered = page.getByTestId('plugin-builder-rendered-page');
    await expect(themeFrame).toHaveAttribute('data-fp-theme', 'light');
    await expect(page.getByTestId('plugin-builder-preview-light')).toBeVisible();
    const lightBg = luminance(await rendered.evaluate((el) => getComputedStyle(el).backgroundColor));
    expect(lightBg).toBeGreaterThan(200);
    await expect(page.getByText('The requested resource was not found.')).toHaveCount(0);
    await page.screenshot({ path: screenshotPath('after-preview-light-on-light.png'), fullPage: true });

    await page.getByTestId('plugin-builder-preview-dark').click();
    await expect(themeFrame).toHaveAttribute('data-fp-theme', 'dark');
    const darkBg = luminance(await rendered.evaluate((el) => getComputedStyle(el).backgroundColor));
    expect(darkBg).toBeGreaterThanOrEqual(0);
    expect(darkBg).toBeLessThan(80);
    await page.screenshot({ path: screenshotPath('after-preview-dark-toggle.png'), fullPage: true });

    await page.addInitScript(() => localStorage.setItem('theme', 'dark'));
    await page.reload();
    await expect(page.getByTestId('plugin-builder-page')).toBeVisible();
    await addDemoPage(page);
    await page.getByTestId('plugin-builder-tab-preview').click();
    const darkPanelFrame = page.getByTestId('plugin-builder-preview-theme');
    await expect(darkPanelFrame).toHaveAttribute('data-fp-theme', 'dark');
    await page.getByTestId('plugin-builder-preview-light').click();
    await expect(darkPanelFrame).toHaveAttribute('data-fp-theme', 'light');
    const lightOnDark = luminance(
        await page.getByTestId('plugin-builder-rendered-page').evaluate((el) => getComputedStyle(el).backgroundColor),
    );
    expect(lightOnDark).toBeGreaterThan(200);
    await page.screenshot({ path: screenshotPath('after-preview-light-on-dark-panel.png'), fullPage: true });

    await page.getByTestId('plugin-builder-tab-logic').click();
    await page.getByTestId('plugin-builder-graph-add').click();
    await expect(page.getByTestId('plugin-builder-logic-canvas')).toBeVisible();
    await expect(page.getByText('The requested resource was not found.')).toHaveCount(0);
    await page.screenshot({ path: screenshotPath('after-logic-dark.png'), fullPage: true });
    expect(api.unhandled.filter((entry) => entry.includes('plugin-builder'))).toEqual([]);
});
