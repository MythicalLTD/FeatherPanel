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
import { mockBuilderStudioProjects, openBlankBuilderEditor } from './support/builder-studio';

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

const catalog = {
    version: 1,
    components: [
        { id: 'section', name: 'Section / card', group: 'Layout', description: 'A titled card.', has_children: true },
        { id: 'heading', name: 'Heading', group: 'Display', description: 'A page or card title.', has_children: false },
        { id: 'stat', name: 'Stat / KPI card', group: 'Display', description: 'A large number.', has_children: false },
        { id: 'table', name: 'Table', group: 'Display', description: 'Rows from a route or graph.', has_children: false },
        { id: 'chart', name: 'Chart', group: 'Display', description: 'A bound chart.', has_children: false },
        { id: 'button', name: 'Button', group: 'Interactive', description: 'Run a graph or show a toast.', has_children: false },
        { id: 'tabs', name: 'Tabs', group: 'Layout', description: 'Switch panels.', has_children: true },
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

test('the page designer builds a native shadcn page and a logic graph can be test-run', async ({
    page,
    api,
    signIn,
}) => {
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
    api.post('/api/admin/plugin-builder/dry-run', ok({
        result: { ok: true },
        error: null,
        trace: [
            { id: 'start', type: 'route_request' },
            { id: 'iff', type: 'branch', output: true },
        ],
        response: null,
    }));
    mockBuilderStudioProjects(api);

    await openBlankBuilderEditor(page);
    await page.getByTestId('plugin-builder-add-page').click();
    await page.getByTestId('plugin-builder-palette-heading').click();
    await page.getByTestId('plugin-builder-palette-stat').click();
    await page.getByTestId('plugin-builder-palette-button').click();
    await expect(page.getByTestId('plugin-builder-block-heading')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-native-preview')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-device-tablet')).toBeVisible();
    await page.getByTestId('plugin-builder-device-tablet').click();
    await page.screenshot({ path: screenshotPath('page-designer.png'), fullPage: true });

    await page.getByTestId('builder-studio-preview-toggle').click();
    await expect(page.getByTestId('plugin-builder-rendered-page')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-rendered-page').getByTestId('plugin-builder-surface')).toBeVisible();
    await page.screenshot({ path: screenshotPath('rendered-plugin-page.png'), fullPage: true });

    await page.getByTestId('builder-studio-stage-logic').click();
    await expect(page.getByTestId('plugin-builder-logic')).toBeVisible();
    await page.getByTestId('plugin-builder-graph-add').click();
    await expect(page.getByTestId('plugin-builder-logic-canvas')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-node-branch')).toBeVisible();
    await page.getByTestId('plugin-builder-node-branch').click();
    await page.getByTestId('plugin-builder-logic-run').click();
    await expect(page.getByTestId('plugin-builder-logic-trace')).toContainText('branch');
    await expect(page.getByText('The requested resource was not found.')).toHaveCount(0);
    await page.screenshot({ path: screenshotPath('logic-flow-if-else-test-run.png'), fullPage: true });
});
