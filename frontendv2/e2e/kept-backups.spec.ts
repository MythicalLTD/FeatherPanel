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

import { test, expect, ok } from './support/fixtures';

const backupUuid = '5a2b3c4d-6e7f-4a8b-9c0d-1e2f3a4b5c6d';
const keptBackup = {
    id: 8,
    uuid: backupUuid,
    name: 'Before reset',
    adapter: 'wings',
    bytes: 52428800,
    is_successful: true,
    is_locked: false,
    created_at: '2026-12-01 03:00:00',
    completed_at: '2026-12-01 03:01:00',
    kept: true,
    kept_at: '2026-12-02 10:00:00',
    server_id: null,
    source_server: { uuid: '1c2d3e4f-5a6b-4c7d-8e9f-a0b1c2d3e4f5', uuid_short: null, name: 'Old Survival' },
    owner_id: 1,
    node: { id: 7, name: 'fra-1' },
    has_snapshot: true,
    allowed_node_ids: [7],
    restorable: true,
};

test('a kept backup is restored onto a server the panel offers', async ({ page, api, signIn }) => {
    await signIn();
    api.get('/api/user/kept-backups', ok({ backups: [keptBackup] }))
        .get(
            `/api/user/kept-backups/${backupUuid}/targets`,
            ok({ servers: [{ uuid_short: '9e8d7c6b', name: 'New Survival' }] }),
        )
        .post(`/api/user/kept-backups/${backupUuid}/restore`, ok(null, 'Backup restoration initiated successfully'));

    await page.goto('/dashboard/kept-backups');
    await expect(page.getByText('Before reset').first()).toBeVisible();
    await page.getByRole('button', { name: 'Restore' }).first().click();

    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('Restore backup')).toBeVisible();
    await dialog.locator('select').selectOption('9e8d7c6b');
    await dialog.getByRole('button', { name: 'Restore', exact: true }).click();

    await expect.poll(() => api.callsTo('POST', `/api/user/kept-backups/${backupUuid}/restore`).length).toBe(1);
    const [call] = api.callsTo('POST', `/api/user/kept-backups/${backupUuid}/restore`);
    expect(call.body).toMatchObject({ server: '9e8d7c6b', truncate_directory: true });
    await expect(page.getByText('Restore started')).toBeVisible();
});
