/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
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
    components: [],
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
        {
            id: 'json_response',
            name: 'JSON response',
            group: 'actions',
            description: 'Finish a route with a JSON body.',
            exec_in: true,
            exec_out: [],
            data_in: ['data'],
            data_out: ['value'],
            fields: ['message'],
        },
    ],
    flags: [],
    dependency_types: ['php'],
    events: [],
    cron_intervals: [{ id: '1H', name: 'Every hour' }],
    icons: ['puzzle'],
    presets: [],
};

function mockBuilderApis(api: {
    get: (path: string | RegExp, respond: unknown) => unknown;
    post: (path: string | RegExp, respond: unknown) => unknown;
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
    api.post(
        '/api/admin/plugin-builder/dry-run',
        ok({
            result: { ok: true },
            trace: [
                { id: 'start', type: 'route_request', inputs: {}, outputs: {}, error: null },
                { id: 'iff', type: 'branch', inputs: { condition: true }, outputs: { value: true }, error: null },
            ],
            error: null,
        }),
    );
    api.post('/api/admin/plugin-builder/generate', ok({ files: [], errors: [] }));
    mockBuilderStudioProjects(api);
}

test('the logic tab can add a graph, place an if/else node, and show a test-run trace', async ({
    page,
    api,
    signIn,
}) => {
    await signIn();
    mockBuilderApis(api);

    await openBlankBuilderEditor(page);
    await page.getByTestId('builder-studio-stage-logic').click();
    await expect(page.getByTestId('plugin-builder-logic')).toBeVisible();
    await page.getByTestId('plugin-builder-graph-add').click();
    await expect(page.getByTestId('plugin-builder-logic-canvas')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-node-branch')).toBeVisible();
    await page.getByTestId('plugin-builder-node-branch').click();
    await page.getByTestId('plugin-builder-logic-run').click();
    await expect(page.getByTestId('plugin-builder-logic-trace')).toContainText('branch');
    await page.screenshot({ path: screenshotPath('logic-flow-if-else-test-run.png'), fullPage: true });
});
