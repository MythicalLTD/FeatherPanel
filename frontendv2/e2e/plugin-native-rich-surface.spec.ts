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

import { test, expect, ok, server, SERVER_SHORT } from './support/fixtures';

const plugin = 'mcmanager';
const addon = `/api/user/servers/${SERVER_SHORT}/addons/${plugin}`;

const sidebar = {
    sidebar: {
        server: {
            '/plugin-manager': {
                name: 'Plugin Manager',
                icon: '',
                lucideIcon: 'package',
                redirect: '/plugin-manager',
                component: `/${plugin}/dist/index.html`,
                category: 'server',
                plugin,
                render: 'native',
                routes: {
                    search: { area: 'server', method: 'GET', path: 'search', handler: 'graph' },
                    versions: { area: 'server', method: 'GET', path: 'versions', handler: 'graph' },
                    install: { area: 'server', method: 'POST', path: 'install', handler: 'graph' },
                    installed: { area: 'server', method: 'GET', path: 'installed', handler: 'graph' },
                    delete_installed: { area: 'server', method: 'POST', path: 'delete', handler: 'graph' },
                    check_updates: { area: 'server', method: 'POST', path: 'check-updates', handler: 'graph' },
                    info: { area: 'server', method: 'GET', path: 'info' },
                    stats_data: {
                        area: 'server',
                        method: 'POST',
                        path: 'stats-data',
                        handler: 'graph',
                        graph_id: 'stats',
                    },
                },
                blocks: [
                    {
                        id: 'head',
                        type: 'heading',
                        props: { text: 'Minecraft Plugin Manager', level: 1 },
                        children: [],
                    },
                    {
                        id: 'main_tabs',
                        type: 'tabs',
                        props: {
                            tabs: [
                                { id: 'browse', label: 'Browse' },
                                { id: 'installed', label: 'Installed' },
                            ],
                        },
                        children: [
                            [
                                {
                                    id: 'filters',
                                    type: 'filter_bar',
                                    props: {
                                        target_table: 'results',
                                        submit: 'Search',
                                        fields: [
                                            {
                                                name: 'query',
                                                label: 'Search',
                                                type: 'text',
                                                placeholder: 'LuckPerms',
                                            },
                                            {
                                                name: 'loader',
                                                label: 'Loader',
                                                type: 'select',
                                                options: ['paper', 'spigot'],
                                            },
                                        ],
                                    },
                                    children: [],
                                },
                                {
                                    id: 'results',
                                    type: 'data_table',
                                    props: {
                                        route: 'search',
                                        icon_key: 'icon_url',
                                        pagination: true,
                                        detail_panel: 'picker',
                                        empty: 'Search for plugins to get started.',
                                        columns: [
                                            { key: 'name', label: 'Name' },
                                            { key: 'downloads', label: 'Downloads' },
                                        ],
                                    },
                                    children: [],
                                },
                                {
                                    id: 'picker',
                                    type: 'detail_panel',
                                    props: {
                                        title: 'Install',
                                        versions_route: 'versions',
                                        install_route: 'install',
                                        map: { project_id: 'id' },
                                        version_id_key: 'id',
                                        version_label_key: 'name',
                                        install_map: { version_id: 'id' },
                                        install_label: 'Install',
                                        empty: 'Select a plugin to choose a version.',
                                    },
                                    children: [],
                                },
                            ],
                            [
                                {
                                    id: 'installed_table',
                                    type: 'data_table',
                                    props: {
                                        route: 'installed',
                                        pagination: false,
                                        empty: 'No tracked installs yet.',
                                        columns: [
                                            { key: 'plugin_name', label: 'Plugin' },
                                            { key: 'version_name', label: 'Version' },
                                        ],
                                        row_actions: [
                                            {
                                                id: 'delete',
                                                label: 'Delete',
                                                route: 'delete_installed',
                                                map: { id: 'id' },
                                            },
                                            {
                                                id: 'info',
                                                label: 'Info',
                                                route: 'info',
                                                map: { id: 'id' },
                                            },
                                        ],
                                    },
                                    children: [],
                                },
                                {
                                    id: 'graph_table',
                                    type: 'data_table',
                                    props: {
                                        source: 'graph',
                                        graph_id: 'stats',
                                        pagination: false,
                                        empty: 'No graph rows.',
                                        columns: [{ key: 'metric', label: 'Metric' }],
                                    },
                                    children: [],
                                },
                                {
                                    id: 'check',
                                    type: 'button',
                                    props: {
                                        label: 'Check for updates',
                                        variant: 'outline',
                                        action: 'route',
                                        route: 'check_updates',
                                        message: 'Update check finished',
                                        refresh_table: 'installed_table',
                                    },
                                    children: [],
                                },
                            ],
                        ],
                    },
                ],
            },
        },
    },
};

const projects = [
    { id: 'Vebnzrzj', name: 'LuckPerms', downloads: 1200, icon_url: '' },
    { id: 'hXiIvTyT', name: 'EssentialsX', downloads: 900, icon_url: '' },
];

test('native Builder Studio page shows rich components without the iframe loading overlay', async ({
    page,
    api,
    signIn,
}) => {
    await signIn();
    const searchQueries: string[] = [];
    const installBodies: unknown[] = [];
    let checked = false;
    const infoQueries: string[] = [];

    api.get(`/api/user/servers/${SERVER_SHORT}`, ok(server))
        .get('/api/system/plugin-sidebar', ok(sidebar))
        .get(`${addon}/search`, (request) => {
            const params = new URL(request.url()).searchParams;
            searchQueries.push(params.toString());
            const query = (params.get('query') || '').toLowerCase();
            const pageNumber = Number(params.get('page') || '1');
            const rows = projects.filter((item) => item.name.toLowerCase().includes(query));
            return ok({
                data: rows,
                meta: { pagination: { current_page: pageNumber, total_pages: 2, total: 4, per_page: 2 } },
            });
        })
        .get(`${addon}/versions`, (request) => {
            const projectId = new URL(request.url()).searchParams.get('project_id');
            return ok([
                { id: `${projectId}-v1`, name: '1.0.0' },
                { id: `${projectId}-v2`, name: '2.0.0' },
            ]);
        })
        .post(`${addon}/install`, (request) => {
            installBodies.push(request.postDataJSON());
            return ok({ installed: true }, 'Installed');
        })
        .get(`${addon}/installed`, () =>
            ok([{ id: 7, plugin_name: 'LuckPerms', version_name: checked ? '5.4.1' : '5.4.0' }]),
        )
        .post(`${addon}/check-updates`, () => {
            checked = true;
            return ok({ updates: 1 });
        })
        .get(`${addon}/info`, (request) => {
            infoQueries.push(new URL(request.url()).searchParams.toString());
            return ok({ shown: true });
        })
        .post(`${addon}/stats-data`, () => ok([{ metric: 'tps-20' }]));

    await page.addInitScript((theme) => window.localStorage.setItem('theme', theme), process.env.E2E_THEME ?? 'dark');
    await page.goto(`/server/${SERVER_SHORT}/plugin-manager`);

    const native = page.getByTestId('plugin-native-page');
    await expect(native.getByRole('heading', { name: 'Minecraft Plugin Manager' })).toBeVisible();
    await expect(page.getByText('Loading content...')).toHaveCount(0);

    // Rich components render.
    await expect(native.getByTestId('plugin-surface-filter-bar')).toBeVisible();
    const results = native.getByTestId('plugin-surface-data-table').first();
    await expect(results.getByText('LuckPerms')).toBeVisible();
    await expect(results.getByText('EssentialsX')).toBeVisible();
    await expect(native.getByText('Select a plugin to choose a version.')).toBeVisible();
    // The table owns its request: the route runs once on load, not once more through the generic loader.
    expect(api.callsTo('GET', `${addon}/search`)).toHaveLength(1);

    // Filter bar searches the target table.
    await native.getByPlaceholder('LuckPerms').fill('luck');
    await native.getByTestId('plugin-surface-filter-bar').getByRole('button', { name: 'Search' }).click();
    await expect(results.getByText('EssentialsX')).toHaveCount(0);
    await expect(results.getByText('LuckPerms')).toBeVisible();
    expect(searchQueries.some((query) => query.includes('query=luck'))).toBe(true);

    // Pagination asks for the next page.
    await results.getByRole('button', { name: 'Next' }).click();
    await expect.poll(() => searchQueries.some((query) => query.includes('page=2'))).toBe(true);

    // Rows can be picked with the keyboard.
    const luckRow = results.getByTestId('plugin-surface-data-row').filter({ hasText: 'LuckPerms' });
    await luckRow.focus();
    await page.keyboard.press('Enter');
    const detail = native.getByTestId('plugin-surface-detail-panel');
    await expect(detail.getByText('Install: LuckPerms')).toBeVisible();
    await expect(detail.getByRole('option', { name: '2.0.0' })).toHaveCount(1);
    await detail.getByRole('combobox').selectOption({ label: '2.0.0' });
    await detail.getByRole('button', { name: 'Install' }).click();
    await expect(detail.getByText('Installed')).toBeVisible();
    expect(installBodies).toEqual([
        expect.objectContaining({ plugin_id: 'Vebnzrzj', version_id: 'Vebnzrzj-v2', version_name: '2.0.0' }),
    ]);

    // Installed tab: row actions and a button that refreshes the table.
    await native.getByRole('tab', { name: 'Installed' }).click();
    // The button route only runs when the button is clicked.
    expect(api.callsTo('POST', `${addon}/check-updates`)).toHaveLength(0);
    await expect(native.getByText('5.4.0')).toBeVisible();
    // A table bound to a logic graph shows the graph's rows.
    await expect(native.getByText('tps-20')).toBeVisible();
    // A GET row action sends its mapped values as query parameters.
    await native.getByRole('button', { name: 'Info' }).click();
    await expect.poll(() => infoQueries).toEqual(['id=7']);
    await native.getByRole('button', { name: 'Check for updates' }).click();
    await expect(native.getByText('5.4.1')).toBeVisible();
    expect(api.callsTo('POST', `${addon}/check-updates`)).toHaveLength(1);
    await expect(native.getByRole('button', { name: 'Delete' })).toBeVisible();
});
