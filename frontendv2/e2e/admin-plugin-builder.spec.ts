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
import { mockBuilderStudioProjects, openBlankBuilderEditor, openBuilderEditorFromPreset } from './support/builder-studio';

function screenshotPath(name: string): string {
    const preferred = '/workspace/fp-plugin-builder-shots';
    try {
        mkdirSync(preferred, { recursive: true });
    } catch {
        // CI runners cannot write to /workspace; fall back to the test-results folder.
    }
    if (existsSync(preferred)) {
        return path.join(preferred, name);
    }
    const fallback = path.join(process.cwd(), 'test-results', 'fp-plugin-builder-shots');
    mkdirSync(fallback, { recursive: true });
    return path.join(fallback, name);
}

const catalog = {
    version: 1,
    components: [
        { id: 'section', name: 'Section / card', group: 'Layout', description: 'A titled card.', has_children: true },
        {
            id: 'grid',
            name: 'Two-column grid',
            group: 'Layout',
            description: 'Place blocks side by side.',
            has_children: true,
        },
        { id: 'heading', name: 'Heading', group: 'Display', description: 'A page or card title.', has_children: false },
        {
            id: 'text',
            name: 'Text / Markdown',
            group: 'Display',
            description: 'Paragraphs and links.',
            has_children: false,
        },
        {
            id: 'button',
            name: 'Button',
            group: 'Interactive',
            description: 'Call an API or show a toast.',
            has_children: false,
        },
        {
            id: 'form',
            name: 'Form',
            group: 'Interactive',
            description: 'Submit fields or save settings.',
            has_children: false,
        },
    ],
    page_areas: [
        { id: 'admin', name: 'Admin' },
        { id: 'client', name: 'Client' },
        { id: 'server', name: 'Server' },
        { id: 'public', name: 'Public' },
    ],
    widget_pages: [{ id: 'dashboard', name: 'Dashboard', group: 'Dashboard' }],
    widget_locations: [{ id: 'after-header', name: 'After header' }],
    widget_sizes: ['full', 'half'],
    setting_types: ['text', 'boolean'],
    column_types: ['varchar', 'int'],
    route_areas: ['admin', 'server'],
    route_methods: ['GET', 'POST'],
    route_handlers: [{ id: 'json', name: 'Return JSON', description: 'Fixed JSON.' }],
    flags: [{ id: 'hasEvents', name: 'Has events' }],
    dependency_types: ['php'],
    events: [{ id: 'onMailSent', label: 'onMailSent', group: 'Mail', mode: 'listen' }],
    cron_intervals: [{ id: '1H', name: 'Every hour' }],
    icons: ['puzzle', 'sparkles'],
    presets: [
        { id: 'blank', name: 'Blank plugin', description: 'Metadata only.' },
        { id: 'admin_dashboard', name: 'Admin dashboard + settings', description: 'An admin page and settings.' },
    ],
};

const blankSpec = {
    meta: {
        identifier: 'myplugin',
        name: 'My Plugin',
        version: '1.0.0',
        description: '',
        authors: [],
        website: '',
        icon: 'https://github.com/featherpanel-com.png',
        min_panel_version: '',
        max_panel_version: '',
        flags: [],
        dependencies: [{ type: 'php', value: '8.3' }],
    },
    settings: [],
    permissions: [],
    subuser_permissions: [],
    pages: [],
    widgets: [],
    routes: [],
    events: [],
    crons: [],
    tables: [],
};

const dashboardSpec = {
    ...blankSpec,
    meta: { ...blankSpec.meta, identifier: 'admindash', name: 'Admin Dashboard' },
    pages: [
        {
            id: 'overview',
            title: 'Overview',
            area: 'admin',
            path: '/overview',
            icon: 'puzzle',
            description: '',
            group: '',
            permission: '',
            allowed_spells: [],
            blocks: [
                {
                    id: 'bheading',
                    type: 'heading',
                    props: { text: 'Admin Dashboard', level: 1 },
                    children: [],
                },
            ],
        },
    ],
    settings: [
        {
            name: 'api_url',
            display_name: 'API URL',
            type: 'text',
            description: '',
            required: false,
            default: '',
            scope: 'global',
            options: [],
        },
    ],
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
    api.get('/api/admin/plugin-builder/presets/:preset', (request: { url: () => string }) => {
        const preset = request.url().split('/').pop() || '';
        if (preset === 'admin_dashboard') {
            return ok({
                id: 'admin_dashboard',
                name: 'Admin dashboard + settings',
                description: '',
                spec: dashboardSpec,
            });
        }
        return ok({ id: 'blank', name: 'Blank plugin', description: '', spec: blankSpec });
    });
    api.post(
        '/api/admin/plugin-builder/generate',
        (request: { postDataJSON: () => { spec?: { meta?: { identifier?: string; icon?: string } } } }) => {
            const spec = request.postDataJSON()?.spec;
            const icon = spec?.meta?.icon ?? '';
            const identifier = spec?.meta?.identifier ?? '';
            if (!/^[a-z][a-z0-9_]{1,47}$/.test(identifier) || !/^https?:\/\//i.test(icon)) {
                return fail(422, 'BUILDER_SPEC_INVALID', 'Icon must be an http(s) URL.');
            }
            return ok({
                valid: true,
                errors: [],
                spec: { ...blankSpec, ...spec, meta: { ...blankSpec.meta, ...(spec?.meta ?? {}) } },
                files: [
                    {
                        path: 'conf.yml',
                        language: 'yaml',
                        bytes: 120,
                        content: `plugin:\n  identifier: ${identifier}\n  name: MyPlugin\n`,
                    },
                    { path: 'builder.json', language: 'json', bytes: 80, content: '{"builder_version":1}' },
                    {
                        path: 'AdminDashboard.php',
                        language: 'php',
                        bytes: 200,
                        content: `<?php\nnamespace App\\Addons\\${identifier};\n`,
                    },
                ],
                existing: { exists: false, has_builder: false },
            });
        },
    );
    api.post(
        '/api/admin/plugin-builder/preview',
        ok({
            html: '<!DOCTYPE html><html><body><h1>Admin Dashboard</h1></body></html>',
            id: 'overview',
            kind: 'page',
        }),
    );
    api.post('/api/admin/plugin-builder/install', ok({ identifier: 'admindash', files: ['conf.yml'] }));
    mockBuilderStudioProjects(api, {
        resolveSpec: (body) => (body.preset === 'admin_dashboard' ? dashboardSpec : blankSpec),
    });
}

test('developer can build a plugin on the canvas and browse architecture, files and preview', async ({
    page,
    api,
    signIn,
}) => {
    await signIn();
    mockBuilderApis(api);

    await openBlankBuilderEditor(page);
    await expect(page.getByTestId('plugin-builder-palette')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-canvas')).toBeVisible();

    await page.getByTestId('plugin-builder-add-page').click();
    await page.getByTestId('plugin-builder-palette-heading').click();
    await expect(page.getByTestId('plugin-builder-block-heading')).toBeVisible();

    await page.screenshot({ path: screenshotPath('01-canvas.png'), fullPage: true });

    await page.getByTestId('builder-studio-stage-settings').click();
    await expect(page.getByTestId('plugin-builder-architecture')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-identifier')).toBeVisible();
    await page.screenshot({ path: screenshotPath('02-architecture.png'), fullPage: true });

    await openBuilderEditorFromPreset(page, 'admin_dashboard');
    await page.getByTestId('builder-studio-stage-ship').click();
    await expect(page.getByTestId('plugin-builder-files')).toBeVisible();
    await expect(page.getByRole('button', { name: 'conf.yml' })).toBeVisible();
    await page.screenshot({ path: screenshotPath('03-files.png'), fullPage: true });

    await page.getByTestId('builder-studio-preview-toggle').click();
    await expect(page.getByTestId('plugin-builder-preview')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-rendered-page')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-rendered-page')).toContainText('Admin Dashboard');
    await page.screenshot({ path: screenshotPath('04-preview.png'), fullPage: true });
});

test('the default Plugin Builder draft generates without validation errors', async ({ page, api, signIn }) => {
    await signIn();
    mockBuilderApis(api);

    await openBlankBuilderEditor(page);
    await page.getByTestId('builder-studio-stage-settings').click();
    await expect(page.getByTestId('plugin-builder-icon')).toHaveValue(/https?:\/\//);

    await page.getByTestId('builder-studio-stage-ship').click();
    const generate = page.waitForRequest((request) => request.url().includes('/api/admin/plugin-builder/generate'));
    await page.getByTestId('plugin-builder-generate').click();
    const request = await generate;
    const posted = request.postDataJSON() as { spec?: { meta?: { identifier?: string; icon?: string } } };
    expect(posted.spec?.meta?.identifier).toMatch(/^[a-z][a-z0-9_]{1,47}$/);
    expect(posted.spec?.meta?.icon).toMatch(/^https?:\/\//i);
    await expect(page.getByText('Plugin files generated')).toBeVisible();
    await expect(page.getByTestId('plugin-builder-errors')).toHaveCount(0);
});
