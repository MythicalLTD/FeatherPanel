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

import { test, expect, ok, adminUser } from './support/fixtures';

const location = { id: 3, name: 'Frankfurt', type: 'game' };
const node = { id: 7, name: 'fra-1', fqdn: 'fra-1.e2e.invalid', location_id: 3 };
const allocation = { id: 42, node_id: 7, ip: '10.0.0.10', port: 25565, server_id: null };
const realm = { id: 2, name: 'Minecraft' };
const spell = {
    id: 9,
    realm_id: 2,
    name: 'Paper',
    startup: 'java -Xms128M -jar {{SERVER_JARFILE}}',
    docker_images: JSON.stringify({ 'Java 21': 'ghcr.io/pterodactyl/yolks:java_21' }),
};
const variable = {
    id: 1,
    spell_id: 9,
    name: 'Server Jar File',
    description: 'Jar to run',
    env_variable: 'SERVER_JARFILE',
    default_value: 'server.jar',
    user_viewable: 1,
    user_editable: 1,
    rules: 'required|string|max:64',
    field_type: 'text',
};
const backupUuid = '4f1c2d3e-5a6b-4c7d-8e9f-0a1b2c3d4e5f';
const keptBackup = {
    uuid: backupUuid,
    name: 'Nightly',
    adapter: 'wings',
    bytes: 104857600,
    is_successful: true,
    is_locked: false,
    created_at: '2026-12-01 03:00:00',
    completed_at: '2026-12-01 03:02:00',
    kept: true,
    kept_at: '2026-12-02 10:00:00',
    has_snapshot: true,
    server: null,
    source_server: { uuid: '0b9b7d6e-1c1e-4a55-9a0b-6d3f7d8a0c11', name: 'Old SMP' },
    node: { id: node.id, name: node.name },
    owner: { id: adminUser.id, username: adminUser.username, email: adminUser.email },
    restorable: true,
};
const page1 = (total: number) => ({ current_page: 1, per_page: 20, total_records: total, total_pages: 1 });

test('admin creates a server from a kept backup', async ({ page, api, signIn }) => {
    await signIn();
    api.get('/api/admin/server-backups', ok({ backups: [keptBackup], pagination: page1(1) }))
        .get(
            `/api/admin/server-backups/${backupUuid}`,
            ok({
                backup: { ...keptBackup, id: 5, server_id: null, allowed_node_ids: [node.id] },
                allowed_nodes: [{ id: node.id, name: node.name, location_id: node.location_id, fqdn: node.fqdn }],
                owner: adminUser,
                settings: {
                    source: 'backup',
                    warnings: ['variable_dropped:OLD_VAR'],
                    prefill: {
                        name: 'Old SMP',
                        description: 'Restored world',
                        owner_id: adminUser.id,
                        node_id: node.id,
                        realms_id: realm.id,
                        spell_id: spell.id,
                        image: 'ghcr.io/pterodactyl/yolks:java_17',
                        startup: 'java -Xmx2G -jar {{SERVER_JARFILE}}',
                        memory: 2048,
                        swap: 0,
                        disk: 10240,
                        io: 500,
                        cpu: 200,
                        oom_killer: true,
                        allocation_limit: 2,
                        database_limit: 1,
                        backup_limit: 3,
                        variables: { SERVER_JARFILE: 'paper.jar' },
                    },
                },
            }),
        )
        .get(`/api/admin/realms/${realm.id}`, ok({ realm }))
        .get(`/api/admin/nodes/${node.id}`, ok({ node }))
        .get(`/api/admin/locations/${location.id}`, ok({ location }))
        .get('/api/admin/locations', ok({ locations: [location], pagination: page1(1) }))
        .get('/api/admin/nodes', ok({ nodes: [node], pagination: page1(1) }))
        .get('/api/admin/allocations', ok({ allocations: [allocation], pagination: page1(1) }))
        .get('/api/admin/realms', ok({ realms: [realm], pagination: page1(1) }))
        .get('/api/admin/spells', ok({ spells: [spell], pagination: page1(1) }))
        .get(`/api/admin/spells/${spell.id}`, ok({ spell }))
        .get(`/api/admin/spells/${spell.id}/variables`, ok({ variables: [variable] }))
        .get('/api/admin/users', ok({ users: [adminUser], pagination: page1(1) }))
        .get('/api/admin/servers', ok({ servers: [], pagination: page1(0) }))
        .put('/api/admin/servers', ok({ server_id: 99, restore_backup_uuid: backupUuid }, 'Server created'));

    await page.goto('/admin/server-backups');
    await expect(page.getByText('Nightly').first()).toBeVisible();
    await expect(page.getByText('Kept', { exact: true }).first()).toBeVisible();
    await page.getByRole('button', { name: 'Create server' }).first().click();

    await expect(page).toHaveURL(new RegExp(`/admin/servers/create\\?from_backup=${backupUuid}`));
    await expect(page.getByText('Creating a server from backup "Nightly" of Old SMP')).toBeVisible();
    await expect(page.getByText('The variable OLD_VAR is not part of the spell anymore')).toBeVisible();
    await expect(page.getByPlaceholder('My Server')).toHaveValue('Old SMP');

    // Step 1 -> 2: the node that holds the backup is already chosen; the first free allocation is picked.
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    await expect(page.getByText('10.0.0.10:25565').first()).toBeVisible();
    await page.getByRole('button', { name: 'Next', exact: true }).click();

    // Step 3: realm and spell come from the backup.
    await expect(page.getByText('Paper').first()).toBeVisible();
    await page.getByRole('button', { name: 'Use defaults and review' }).click();
    await page.getByRole('button', { name: 'Create Server' }).click();
    await expect(page).toHaveURL(/\/admin\/servers$/);

    const [create] = api.callsTo('PUT', '/api/admin/servers');
    expect(create, 'the wizard sends PUT /api/admin/servers').toBeTruthy();
    expect(create.body).toMatchObject({
        name: 'Old SMP',
        owner_id: adminUser.id,
        node_id: node.id,
        allocation_id: allocation.id,
        realms_id: realm.id,
        spell_id: spell.id,
        image: 'ghcr.io/pterodactyl/yolks:java_17',
        startup: 'java -Xmx2G -jar {{SERVER_JARFILE}}',
        memory: 2048,
        disk: 10240,
        cpu: 200,
        variables: { SERVER_JARFILE: 'paper.jar' },
        skip_scripts: true,
        restore_backup_uuid: backupUuid,
        restore_start_on_completion: true,
    });
});

test('admin keeps backups when deleting a server', async ({ page, api, signIn }) => {
    await signIn();
    const server = {
        id: 12,
        uuid: '7c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f',
        uuidShort: '7c1d2e3f',
        name: 'To delete',
        status: 'installed',
        suspended: 0,
        owner: { id: adminUser.id, username: adminUser.username, email: adminUser.email },
        node: { id: node.id, name: node.name },
        allocation: allocation,
        memory: 1024,
        disk: 5120,
        cpu: 100,
        created_at: '2026-12-01 00:00:00',
    };
    api.get('/api/admin/servers', ok({ servers: [server], pagination: page1(1) }))
        .get(
            `/api/admin/servers/${server.id}/keep-backups`,
            ok({ node_keeps: false, node_backups: 3, remote_backups: 2 }),
        )
        .delete(`/api/admin/servers/${server.id}`, ok({ kept_backups: 2 }, 'Server deleted'));

    await page.goto('/admin/servers');
    await expect(page.getByText('To delete').first()).toBeVisible();
    await page.getByRole('button', { name: 'More actions' }).first().click();
    await page.getByRole('menuitem', { name: 'Delete server' }).click();
    await page.getByText('Keep backups', { exact: true }).click();
    // The node cannot keep its local backups: the dialog says so before the delete.
    await expect(page.getByText(/Its 3 backup\(s\) stored on the node will be deleted/)).toBeVisible();
    await page.getByRole('button', { name: 'Confirm Delete' }).click();

    await expect.poll(() => api.callsTo('DELETE', `/api/admin/servers/${server.id}`).length).toBe(1);
    const [call] = api.callsTo('DELETE', `/api/admin/servers/${server.id}`);
    expect(call.query.get('keep_backups')).toBe('1');
    await expect(page.getByText('2 backup(s) kept')).toBeVisible();
});

test('the keep backups option is off when there is nothing to keep', async ({ page, api, signIn }) => {
    await signIn();
    const server = {
        id: 13,
        uuid: '8d2e3f4a-5b6c-4d7e-8f90-a1b2c3d4e5f6',
        uuidShort: '8d2e3f4a',
        name: 'No backups',
        status: 'installed',
        suspended: 0,
        owner: { id: adminUser.id, username: adminUser.username, email: adminUser.email },
        node: { id: node.id, name: node.name },
        allocation: allocation,
        memory: 1024,
        disk: 5120,
        cpu: 100,
        created_at: '2026-12-01 00:00:00',
    };
    api.get('/api/admin/servers', ok({ servers: [server], pagination: page1(1) }))
        .get(
            `/api/admin/servers/${server.id}/keep-backups`,
            ok({ node_keeps: true, node_backups: 0, remote_backups: 0 }),
        )
        .delete(`/api/admin/servers/${server.id}`, ok({ kept_backups: 0 }, 'Server deleted'));

    await page.goto('/admin/servers');
    await expect(page.getByText('No backups').first()).toBeVisible();
    await page.getByRole('button', { name: 'More actions' }).first().click();
    await page.getByRole('menuitem', { name: 'Delete server' }).click();
    await expect(page.getByText('This server has no finished backups to keep.')).toBeVisible();
    await page.getByRole('button', { name: 'Confirm Delete' }).click();

    await expect.poll(() => api.callsTo('DELETE', `/api/admin/servers/${server.id}`).length).toBe(1);
    const [call] = api.callsTo('DELETE', `/api/admin/servers/${server.id}`);
    expect(call.query.get('keep_backups')).toBeNull();
});
