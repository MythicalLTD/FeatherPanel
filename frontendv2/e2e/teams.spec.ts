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
import type { MockApi } from './support/mock-api';

const TEAM = 'a1b2c3d4-0000-4000-8000-000000000001';
const now = new Date().toISOString().slice(0, 19).replace('T', ' ');

const user = (name: string) => ({
    uuid: `00000000-0000-4000-8000-${name
        .padEnd(12, '0')
        .slice(0, 12)
        .replace(/[^0-9a-f]/g, '0')}`,
    username: name,
    email: `${name}@example.com`,
    avatar: null,
});

const member = (id: number, name: string, extra: Record<string, unknown> = {}) => ({
    id,
    user: user(name),
    role: { id: 3, name: 'Viewer', priority: 10 },
    custom_permissions: null,
    permissions: [],
    status: 'active',
    invited_by: null,
    joined_at: now,
    created_at: now,
    invite_expires_at: null,
    invite_expired: false,
    rank: 10,
    is_self: false,
    can_manage: true,
    ...extra,
});

const detail = {
    team: { uuid: TEAM, name: 'Ops Team', description: 'Shared servers', created_at: now, updated_at: now },
    owner: { uuid: user('owner').uuid, username: 'owner', avatar: null },
    me: { is_owner: true, rank: null, role: null, permissions: [] },
    members: [
        member(1, 'alice'),
        member(2, 'bob', {
            status: 'invited',
            invited_by: 'owner',
            joined_at: null,
            invite_expires_at: now,
            invite_expired: true,
        }),
    ],
    roles: [
        {
            id: 3,
            name: 'Viewer',
            priority: 10,
            is_default: true,
            permissions: [],
            member_count: 1,
            can_manage: true,
        },
    ],
    servers: [
        {
            uuid: 'srv-uuid-1',
            uuidShort: 'srv1',
            name: 'Survival',
            description: null,
            status: 'offline',
            suspended: false,
            owner_username: 'owner',
            node_name: 'node-1',
            added_by: 'owner',
            attached_at: now,
            can_detach: true,
        },
    ],
    vds: [
        {
            id: 7,
            name: 'build-box',
            ip_address: '10.0.0.7',
            vm_type: 'qemu',
            status: 'running',
            suspended: false,
            owner_username: 'owner',
            node_name: 'pve-1',
            added_by: 'owner',
            attached_at: now,
            can_detach: true,
        },
    ],
    webspaces: [],
    permission_groups: { team: { permissions: [] } },
};

function teamMocks(api: MockApi): MockApi {
    return api
        .get(`/api/user/teams/${TEAM}`, ok(detail))
        .get(
            `/api/user/teams/${TEAM}/activity`,
            ok({
                activities: [
                    {
                        id: 1,
                        event: 'server.attached',
                        metadata: { server: 'Survival', uuidShort: 'srv1' },
                        ip_address: null,
                        created_at: now,
                        user: { uuid: user('owner').uuid, username: 'owner', avatar: null },
                    },
                    {
                        id: 2,
                        event: 'vds.detached',
                        metadata: { vds: 'build-box', reason: 'owner_changed' },
                        ip_address: null,
                        created_at: now,
                        user: { uuid: user('owner').uuid, username: 'owner', avatar: null },
                    },
                ],
                pagination: { current_page: 1, per_page: 20, total: 2, total_pages: 1 },
            }),
        )
        .get(
            `/api/user/teams/${TEAM}/servers/available`,
            ok({
                servers: [
                    { uuidShort: 'srv2', name: 'Creative', description: null },
                    { uuidShort: 'srv3', name: 'Lobby', description: null },
                ],
                vds: [],
                webspaces: [
                    { uuidShort: 'ab12cd34', name: 'shop-site', description: null },
                    { uuidShort: 'ef56ab78', name: 'blog', description: null },
                ],
            }),
        );
}

test('members: search, expired invites and inviting several usernames at once', async ({ page, api, signIn }) => {
    await signIn();
    teamMocks(api).post(`/api/user/teams/${TEAM}/members`, (request) => {
        const names = (request.postDataJSON() as { usernames: string[] }).usernames;
        return {
            status: 201,
            body: {
                success: true,
                data: {
                    sent: names.length - 1,
                    results: names.map((name) =>
                        name === 'ghost'
                            ? {
                                  username: name,
                                  ok: false,
                                  error_code: 'TEAM_INVITE_USER_NOT_FOUND',
                                  message: 'No user found with that username',
                              }
                            : { username: name, ok: true, member_id: 9 },
                    ),
                },
            },
        };
    });
    await page.goto(`/dashboard/teams/${TEAM}`);
    await page.getByTestId('team-tab-members').click();

    await expect(page.getByText('Expired', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Send invitation again' })).toBeVisible();

    await page.getByTestId('team-member-search').fill('ali');
    await expect(page.getByText('alice', { exact: true })).toBeVisible();
    await expect(page.getByText('bob', { exact: true })).toHaveCount(0);
    await page.getByTestId('team-member-search').fill('');

    await page.getByTestId('team-invite-open').click();
    await page.getByTestId('team-invite-identifier').fill('carol, dave ghost\ncarol');
    await expect(page.getByText('3 of at most 20', { exact: false })).toBeVisible();
    await page.getByTestId('team-member-save').click();

    await expect(page.getByTestId('team-invite-failures')).toContainText('ghost');
    await expect(page.getByTestId('team-invite-identifier')).toHaveValue('ghost');
    const invite = api.callsTo('POST', `/api/user/teams/${TEAM}/members`)[0];
    expect((invite.body as { usernames: string[] }).usernames).toEqual(['carol', 'dave', 'ghost']);
});

test('servers: add several at once', async ({ page, api, signIn }) => {
    await signIn();
    teamMocks(api).post(`/api/user/teams/${TEAM}/servers`, {
        status: 201,
        body: {
            success: true,
            data: {
                added: 2,
                results: [
                    { server: 'srv2', name: 'Creative', ok: true },
                    { server: 'srv3', name: 'Lobby', ok: true },
                ],
            },
        },
    });
    await page.goto(`/dashboard/teams/${TEAM}`);
    await expect(page.getByText('0 of 1 running')).toBeVisible();
    await expect(page.getByText('1 server · 1 VDS')).toBeVisible();

    await page.getByTestId('team-attach-open').click();
    await page.getByRole('button', { name: 'Select all' }).click();
    await page.getByTestId('team-attach').click();
    await expect.poll(() => api.callsTo('POST', `/api/user/teams/${TEAM}/servers`).length).toBe(1);
    expect(api.callsTo('POST', `/api/user/teams/${TEAM}/servers`)[0].body).toEqual({ servers: ['srv2', 'srv3'] });
});

test('vds and webspaces: listed on the overview, webspaces added and a vds removed', async ({ page, api, signIn }) => {
    await signIn();
    teamMocks(api)
        .post(`/api/user/teams/${TEAM}/webspaces`, {
            status: 201,
            body: {
                success: true,
                data: { added: 1, results: [{ resource: 'ef56ab78', name: 'blog', ok: true }] },
            },
        })
        .delete(`/api/user/teams/${TEAM}/vds/7`, ok({}));
    await page.goto(`/dashboard/teams/${TEAM}`);

    const vds = page.getByTestId('team-vds-section');
    await expect(vds.getByText('build-box')).toBeVisible();
    await expect(vds.getByText('10.0.0.7')).toBeVisible();
    await expect(vds.getByRole('link', { name: 'Open' })).toHaveAttribute('href', '/vds/7');
    await expect(page.getByText('No WebSpaces shared yet')).toBeVisible();

    await page.getByTestId('team-webspaces-attach-open').click();
    await page.getByTestId('team-webspaces-attach-list').getByText('blog').click();
    await page.getByTestId('team-webspaces-attach').click();
    await expect.poll(() => api.callsTo('POST', `/api/user/teams/${TEAM}/webspaces`).length).toBe(1);
    expect(api.callsTo('POST', `/api/user/teams/${TEAM}/webspaces`)[0].body).toEqual({ webspaces: ['ef56ab78'] });

    await vds.getByRole('button', { name: 'Remove from team' }).click();
    await page.getByRole('button', { name: 'Remove from team' }).last().click();
    await expect.poll(() => api.callsTo('DELETE', `/api/user/teams/${TEAM}/vds/7`).length).toBe(1);
});

test('activity: grouped by day and filtered by event type', async ({ page, api, signIn }) => {
    await signIn();
    teamMocks(api);
    await page.goto(`/dashboard/teams/${TEAM}`);
    await page.getByTestId('team-tab-activity').click();

    await expect(page.getByRole('heading', { name: 'Today' })).toBeVisible();
    await expect(page.getByTestId('team-activity')).toContainText('Survival');
    await expect(page.getByTestId('team-activity')).toContainText(
        'owner removed the VDS build-box (it has a new owner)',
    );

    await page.getByTestId('team-activity-category').selectOption('server');
    await expect
        .poll(() =>
            api
                .callsTo('GET', `/api/user/teams/${TEAM}/activity`)
                .some((call) => call.query.get('category') === 'server'),
        )
        .toBe(true);
});

test('vds list: a VDS shared through a team shows the team', async ({ page, api, signIn }) => {
    await signIn();
    api.get(
        '/api/user/vm-instances',
        ok({
            instances: [
                {
                    id: 7,
                    vmid: 107,
                    hostname: 'build-box',
                    vm_type: 'qemu',
                    status: 'running',
                    ip_address: '10.0.0.7',
                    is_subuser: true,
                    team_access: [{ uuid: TEAM, name: 'Ops Team' }],
                    created_at: now,
                    updated_at: now,
                },
            ],
            pagination: {
                current_page: 1,
                per_page: 25,
                total: 1,
                total_pages: 1,
                has_next: false,
                has_prev: false,
            },
        }),
    );
    await page.goto('/dashboard/vms');

    await expect(page.getByText('build-box').first()).toBeVisible();
    await expect(page.getByTestId('team-access-badge').first()).toHaveText('Team: Ops Team');
});
