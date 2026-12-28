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
import type { MockApi } from './support/mock-api';

const PHONE = { width: 360, height: 740 };
/** What Chrome on Android reports with "Desktop site" switched on. */
const PHONE_DESKTOP_SITE = { width: 980, height: 1700 };
const PHONE_LANDSCAPE = { width: 800, height: 360 };

const CONTENT = Array.from({ length: 80 }, (_, i) => `key-${i}: value number ${i} with a fairly long line`).join('\n');
const EDIT_URL = `/server/${SERVER_SHORT}/files/edit?file=config.yml&directory=%2F`;

const serverList = ok({
    servers: [server],
    pagination: {
        current_page: 1,
        per_page: 10,
        total_records: 1,
        total_pages: 1,
        has_next: false,
        has_prev: false,
        from: 1,
        to: 1,
    },
});

function mockEditor(api: MockApi) {
    api.get(`/api/user/servers/${SERVER_SHORT}`, ok(server))
        .get('/api/system/plugin-widgets', ok({ widgets: {} }))
        .get(`/api/user/servers/${SERVER_SHORT}/file`, { text: CONTENT })
        .post(`/api/user/servers/${SERVER_SHORT}/write-file`, ok(null, 'File written'));
}

test.use({ hasTouch: true, isMobile: true });

for (const [name, viewport] of Object.entries({
    phone: PHONE,
    'phone with desktop site': PHONE_DESKTOP_SITE,
    'phone in landscape': PHONE_LANDSCAPE,
    'tablet in portrait': { width: 820, height: 1180 },
    'tablet with trackpad': { width: 1366, height: 1024 },
})) {
    test.describe(name, () => {
        test.use({ viewport });

        test('opens the touch editor, unclipped, and saves an edit', async ({ page, context, api, signIn }) => {
            if (name === 'tablet with trackpad') {
                // Chromium touch emulation only exposes one pointer. Keep touch, but model a fine primary pointer.
                await context.addInitScript(() => {
                    const matchMedia = window.matchMedia.bind(window);
                    window.matchMedia = (query) =>
                        matchMedia(
                            query.replace(/\(pointer: (coarse|fine)\)/g, (_, type) =>
                                type === 'fine' ? '(min-width: 0px)' : '(max-width: 0px)',
                            ),
                        );
                });
            }
            // A desktop preference must not override the touch default.
            await context.addInitScript(() => localStorage.setItem('featherpanel-file-editor-engine', 'monaco'));
            await signIn();
            mockEditor(api);
            await page.goto(EDIT_URL);

            const content = page.locator('.cm-content');
            await expect(content).toContainText('key-0');

            // Anything between the editor and the page that clips or scrolls hides part of the editor.
            const box = await page.locator('.cm-editor').evaluate((el) => {
                const editor = el.getBoundingClientRect();
                let overflow = 0;
                for (let node = el.parentElement; node && node.tagName !== 'MAIN'; node = node.parentElement) {
                    if (getComputedStyle(node).overflowY === 'visible') continue;
                    overflow = Math.max(overflow, editor.bottom - node.getBoundingClientRect().bottom);
                }
                return { overflow, height: editor.height };
            });
            expect(box.overflow).toBeLessThanOrEqual(0);
            expect(box.height).toBeGreaterThanOrEqual(300);

            await page.locator('.cm-line').first().tap();
            await expect(content).toBeFocused();
            await page.keyboard.insertText('edited ');
            await page.getByRole('button', { name: /Save changes/i }).tap();
            await expect
                .poll(() =>
                    api.callsTo('POST', `/api/user/servers/${SERVER_SHORT}/write-file`).map((call) => call.body),
                )
                .toEqual([expect.stringContaining('edited ')]);
        });
    });
}

test.describe('server list', () => {
    test.use({ viewport: PHONE_DESKTOP_SITE });

    test('loads with desktop site switched on', async ({ page, api, signIn }) => {
        await signIn();
        api.get('/api/user/servers', serverList);
        await page.goto('/dashboard/servers');
        await expect(page.getByText(server.name).first()).toBeVisible();
    });

    test('recovers from a gateway error without showing it', async ({ page, api, signIn }) => {
        await signIn();
        let requests = 0;
        api.get('/api/user/servers', () => {
            requests += 1;
            return requests === 1 ? { status: 502, text: '<html>Bad gateway</html>' } : serverList;
        });
        await page.goto('/dashboard/servers');
        await expect(page.getByText(server.name).first()).toBeVisible();
        await expect(page.getByText("Couldn't load servers", { exact: true })).toHaveCount(0);
    });
});

test.describe('server groups sheet', () => {
    test.use({ viewport: PHONE });

    test('closes with its button and by dragging the handle down', async ({ page, api, signIn }) => {
        await signIn();
        api.get('/api/user/servers', serverList).get('/api/user/server-groups', ok({ groups: [] }));
        await page.goto('/dashboard/servers');
        const dialog = page.getByTestId('server-groups-dialog');
        const open = page.locator('button:has(svg.lucide-layers)').first();

        await open.tap();
        await expect(dialog).toBeVisible();
        await page.getByTestId('server-groups-close').tap();
        await expect(dialog).toHaveCount(0);

        await open.tap();
        await expect(dialog).toBeVisible();
        const handle = page.getByTestId('dialog-sheet-handle');
        await expect(handle).toBeVisible();
        await page.waitForTimeout(400);
        const box = (await handle.boundingBox())!;
        await page.mouse.move(box.x + box.width / 2, box.y + 10);
        await page.mouse.down();
        await page.mouse.move(box.x + box.width / 2, box.y + 120, { steps: 5 });
        await page.mouse.up();
        await expect(dialog).toHaveCount(0);
    });
});

test.describe('web space', () => {
    test.use({ viewport: { width: 1280, height: 800 }, isMobile: false, hasTouch: false });

    const SPACE = 'ab12cd34';
    const base = `/api/user/webspaces/${SPACE}`;
    const space = {
        id: 1,
        uuid: 'ab12cd34-0000-4000-8000-000000000000',
        uuidShort: SPACE,
        name: 'E2E Site',
        status: 'installed',
        state: 'running',
        is_owner: true,
        owner_id: 1,
    };

    test('has the IDE in its file manager and power controls in the sidebar', async ({
        page,
        context,
        api,
        signIn,
    }) => {
        await signIn();
        let state = 'running';
        const current = () => ok({ webspace: { ...space, state } });
        api.get(base, current)
            .get(`${base}/status`, current)
            .get('/api/system/plugin-widgets', ok({ widgets: {} }))
            .get(`${base}/file-capabilities`, ok({ capabilities: {} }))
            .get(
                `${base}/files/list`,
                ok({ entries: [{ name: 'index.html', file: true, size: 12 }], total: 1, per_page: 250 }),
            )
            .get(`${base}/files/contents`, ok({ contents: '<h1>Hello site</h1>' }))
            .post(`${base}/files/write`, ok(null))
            .post(`${base}/power`, () => {
                state = 'stopped';
                return current();
            });
        await context.addInitScript(() => localStorage.setItem('featherpanel-file-editor-engine', 'codemirror'));

        await page.goto(`/webspace/${SPACE}/files`);
        await page.getByRole('button', { name: 'Stop', exact: true }).click();
        await expect.poll(() => api.callsTo('POST', `${base}/power`).length).toBe(1);
        expect(api.callsTo('POST', `${base}/power`)[0].body).toEqual({ action: 'stop' });
        await expect(page.getByRole('button', { name: 'Start', exact: true })).toBeEnabled();

        await page.getByRole('button', { name: 'More actions' }).first().click();
        const popup = context.waitForEvent('page');
        await page.getByRole('menuitem', { name: 'Open in IDE' }).click();
        const ide = await popup;
        await expect(ide).toHaveURL(new RegExp(`/webspace/${SPACE}/files/ide`));
        await ide.getByText('index.html').first().click();
        await expect(ide.locator('.cm-content')).toContainText('Hello site');
        await ide.locator('.cm-content').click();
        await ide.keyboard.insertText('edited');
        await ide.getByRole('button', { name: /Save changes/i }).click();
        await expect.poll(() => api.callsTo('POST', `${base}/files/write`).length).toBe(1);
        expect((api.callsTo('POST', `${base}/files/write`)[0].body as { file: string }).file).toBe('/index.html');
    });
});
