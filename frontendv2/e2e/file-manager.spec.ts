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

function entry(name: string, directory: boolean, size = 0) {
    return {
        name,
        mode: directory ? 'drwxr-xr-x' : '-rw-r--r--',
        mode_bits: directory ? '755' : '644',
        size,
        file: !directory,
        directory,
        symlink: false,
        mime: directory ? 'inode/directory' : 'text/plain',
        created: '2026-01-01T00:00:00Z',
        modified: '2026-01-01T00:00:00Z',
    };
}

test('file manager lists folders, opens one and creates a folder', async ({ page, api, signIn }) => {
    await signIn();

    // A tiny in-memory file tree standing in for Wings.
    const tree: Record<string, ReturnType<typeof entry>[]> = {
        '/': [entry('plugins', true), entry('server.properties', false, 1200)],
        '/plugins': [entry('EssentialsX.jar', false, 2048)],
    };

    api.get(`/api/user/servers/${SERVER_SHORT}`, ok(server))
        .get(`/api/user/servers/${SERVER_SHORT}/files`, (request) => {
            const path = new URL(request.url()).searchParams.get('path') || '/';
            return ok({ contents: tree[path] ?? [] });
        })
        .post(`/api/user/servers/${SERVER_SHORT}/create-directory`, (request) => {
            const { path, name } = request.postDataJSON() as { path: string; name: string };
            tree[path] = [...(tree[path] ?? []), entry(name, true)];
            tree[`${path === '/' ? '' : path}/${name}`] = [];
            return ok(null, 'Directory created');
        });

    await page.goto(`/server/${SERVER_SHORT}/files`);

    const rows = page.getByRole('main');
    await expect(rows.getByText('server.properties', { exact: true })).toBeVisible();
    await rows.getByText('plugins', { exact: true }).click();

    await expect(rows.getByText('EssentialsX.jar', { exact: true })).toBeVisible();
    await expect(rows.getByText('server.properties', { exact: true })).toHaveCount(0);
    expect(
        api
            .callsTo('GET', `/api/user/servers/${SERVER_SHORT}/files`)
            .some((call) => call.query.get('path') === '/plugins'),
    ).toBe(true);

    await page.getByRole('button', { name: 'New', exact: true }).click();
    await page.getByRole('menuitem', { name: 'New folder' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByPlaceholder('Folder Name').fill('world_backups');
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();

    await expect(rows.getByText('world_backups', { exact: true })).toBeVisible();
    expect(api.callsTo('POST', `/api/user/servers/${SERVER_SHORT}/create-directory`).map((c) => c.body)).toEqual([
        { path: '/plugins', name: 'world_backups' },
    ]);
});

test('file manager context menu includes plugin actions', async ({ page, api, signIn }) => {
    await signIn();
    api.get(`/api/user/servers/${SERVER_SHORT}`, ok(server)).get(
        `/api/user/servers/${SERVER_SHORT}/files`,
        ok({
            contents: [entry('server.properties', false, 1200)],
        }),
    );

    await page.goto(`/server/${SERVER_SHORT}/files`);
    await expect(page.getByRole('main').getByText('server.properties', { exact: true })).toBeVisible();
    await page.waitForFunction(() =>
        Boolean(
            (window as unknown as { FeatherPanel?: { actions?: { register?: (...args: unknown[]) => unknown } } })
                .FeatherPanel?.actions?.register,
        ),
    );
    await page.evaluate(() => {
        const host = window as unknown as {
            FeatherPanel: {
                actions: {
                    register: (
                        id: string,
                        registration: {
                            id: string;
                            handler: (ctx: { items?: unknown[] }, next: () => Promise<void>) => Promise<void>;
                        },
                    ) => void;
                };
            };
        };
        host.FeatherPanel.actions.register('fp:files:contextmenu', {
            id: 'e2e-scan',
            handler: async (ctx, next) => {
                const items = Array.isArray(ctx.items) ? ctx.items : [];
                items.push({ key: 'plugin-e2e-scan', label: 'Scan file' });
                ctx.items = items;
                await next();
            },
        });
    });

    await page.getByRole('main').getByText('server.properties', { exact: true }).click({ button: 'right' });
    await expect(page.getByTestId('plugin-file-context-plugin-item')).toContainText('Scan file');
});

test.describe('touch archive actions', () => {
    test.use({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });

    for (const archive of ['backup.zip', 'backup.tar.gz']) {
        test(`extracts ${archive} in the current folder without edit permission`, async ({ page, api, signIn }) => {
            await signIn([]);
            const base = `/api/user/servers/${SERVER_SHORT}`;
            const contents = [entry(archive, false)];
            api.get(
                base,
                ok({ ...server, owner_id: 2, is_subuser: true, subuser_permissions: ['file.read', 'file.archive'] }),
            )
                .get(`${base}/files`, (request) =>
                    ok({
                        contents:
                            new URL(request.url()).searchParams.get('path') === '/backups'
                                ? contents
                                : [entry('backups', true)],
                    }),
                )
                .post(`${base}/decompress-archive`, () => {
                    contents.push(entry('extracted.txt', false));
                    return ok(null);
                });

            await page.goto(`/server/${SERVER_SHORT}/files`);
            await page.getByText('backups', { exact: true }).tap();
            await expect(page.getByText(archive, { exact: true })).toBeVisible();
            await page
                .locator('[draggable]')
                .filter({ hasText: archive })
                .getByRole('button', { name: 'More actions', exact: true })
                .tap();
            await page.getByRole('menuitem', { name: 'Extract', exact: true }).tap();
            await expect(page.getByText('extracted.txt', { exact: true })).toBeVisible();
            expect(api.callsTo('POST', `${base}/decompress-archive`).map((call) => call.body)).toEqual([
                { root: '/backups', file: archive },
            ]);
        });
    }
});
