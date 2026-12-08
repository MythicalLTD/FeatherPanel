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

import { mkdirSync } from 'fs';
import path from 'path';
import { test, expect, ok } from './support/fixtures';

const node = {
    id: 7,
    uuid: '77777777-7777-4777-8777-777777777777',
    name: 'fra-1',
    description: '',
    fqdn: 'fra-1.e2e.invalid',
    location_id: 3,
    public: 1,
    scheme: 'https',
    behind_proxy: 0,
    maintenance_mode: 0,
    memory: 16384,
    memory_overallocate: 0,
    disk: 102400,
    disk_overallocate: 0,
    upload_size: 100,
    daemon_token_id: 'tokenid',
    daemon_token: 'token',
    daemonListen: 8443,
    daemonSFTP: 2022,
    daemonBase: '/var/lib/featherpanel/volumes',
    daemon_type: 'featherwings',
    allocation_firewall_enabled: 0,
    allocation_firewall_backend: 'auto',
    capabilities: { allocation_firewall: true, cpu_shares: true, install_exit_code: true },
};

const family = (fam: 'ipv4' | 'ipv6', applied: number, desired: number) => ({
    family: fam,
    available: true,
    chain: fam === 'ipv6' ? 'FEATHER-ALLOC6' : 'FEATHER-ALLOC',
    chain_present: applied > 0,
    jump_count: applied > 0 ? 1 : 0,
    applied_rules: applied,
    desired_rules: desired,
    in_sync: applied === desired,
});

const status = {
    dry_run: true,
    enabled: true,
    backend: 'auto',
    effective_backend: 'iptables',
    frontends: ['ufw'],
    notes: ['ufw is active; Docker-published ports bypass ufw INPUT rules, the allocation chain handles them.'],
    desired_rules: 4,
    families: [family('ipv4', 2, 4), family('ipv6', 0, 0)],
    in_sync: false,
    changed: false,
    last_reconcile_at: '2026-12-08T22:10:00Z',
    last_change_at: '2026-12-08T22:09:58Z',
};

const plan = {
    ...status,
    families: [
        {
            ...family('ipv4', 2, 4),
            add: ['tcp 10.0.0.10:25566', 'udp 10.0.0.10:25566'],
            remove: [],
            actions: ['restore FEATHER-ALLOC (4 rules)'],
        },
        family('ipv6', 0, 0),
    ],
};

function screenshotPath(name: string): string {
    const dir = process.env.E2E_SHOTS_DIR ?? path.join('test-results', 'shots');
    mkdirSync(dir, { recursive: true });
    return path.join(dir, name);
}

for (const theme of ['dark', 'light'] as const) {
    test(`node allocation firewall card (${theme})`, async ({ page, api, signIn }) => {
        await signIn();
        await page.addInitScript((value) => window.localStorage.setItem('theme', value), theme);
        api.get(`/api/admin/nodes/${node.id}`, ok({ node }))
            .get('/api/admin/locations/3', ok({ location: { id: 3, name: 'Frankfurt' } }))
            .get(
                `/api/admin/nodes/${node.id}/allocation-firewall`,
                ok({ panel: { enabled: true, backend: 'auto' }, status }),
            )
            .post(`/api/admin/nodes/${node.id}/allocation-firewall/reconcile`, (request) =>
                request.url().includes('dry_run=1')
                    ? ok({ panel: { enabled: true, backend: 'auto' }, plan })
                    : ok({
                          panel: { enabled: true, backend: 'auto' },
                          plan: { ...plan, dry_run: false, changed: true },
                          settings_sync: {
                              applied: false,
                              code: 'ALLOCATION_FIREWALL_CONFIG_IGNORED',
                              error: 'ignored',
                          },
                      }),
            )
            .patch(`/api/admin/nodes/${node.id}`, ok({ node, allocation_firewall_sync: { applied: true } }));

        await page.goto(`/admin/nodes/${node.id}/edit`);
        await page.getByRole('tab', { name: 'Advanced' }).click();

        await expect(page.getByText('Allocation firewall', { exact: true })).toBeVisible();
        await expect(page.getByText('FEATHER-ALLOC', { exact: true })).toBeVisible();
        await expect(page.getByText('IPv4: 2 of 4 rules applied')).toBeVisible();
        await expect(page.getByText('ufw detected')).toBeVisible();
        // Wings reports the firewall on while the saved node still has it off.
        await expect(
            page.getByText(
                'Wings does not have this setting yet. Save the node, or use Sync now if it is already saved.',
            ),
        ).toBeVisible();

        await page.getByRole('switch').click();
        await expect(
            page.getByText(
                'Wings does not have this setting yet. Save the node, or use Sync now if it is already saved.',
            ),
        ).toBeHidden();

        await page.getByRole('button', { name: 'Dry run' }).click();
        await expect(page.getByText('Dry run result')).toBeVisible();
        await expect(page.getByText('+ tcp 10.0.0.10:25566, udp 10.0.0.10:25566')).toBeVisible();
        await page.setViewportSize({ width: 1280, height: 1400 });
        await page.getByText('Dry run result').scrollIntoViewIfNeeded();
        await page.screenshot({ path: screenshotPath(`allocation-firewall-${theme}.png`), fullPage: true });

        await page.getByRole('button', { name: 'Sync now' }).click();
        await expect(page.getByText('Firewall rules updated')).toBeVisible();
        await expect(
            page.getByText(
                /The allocation firewall setting was not pushed to Wings: The node ignores panel config updates/,
            ),
        ).toBeVisible();
        const reconciles = api.callsTo('POST', `/api/admin/nodes/${node.id}/allocation-firewall/reconcile`);
        expect(reconciles.map((c) => c.query.get('dry_run'))).toEqual(['1', null]);

        await Promise.all([
            page.waitForResponse(
                (r) => r.url().includes(`/api/admin/nodes/${node.id}`) && r.request().method() === 'PATCH',
            ),
            page.getByRole('button', { name: 'Save Changes' }).first().click(),
        ]);
        const [save] = api.callsTo('PATCH', `/api/admin/nodes/${node.id}`);
        expect(save, 'the page saves the node').toBeTruthy();
        expect(save.body).toMatchObject({ allocation_firewall_enabled: 1, allocation_firewall_backend: 'auto' });
    });
}

test('allocation firewall card is hidden for wings_rs nodes', async ({ page, api, signIn }) => {
    await signIn();
    api.get(
        `/api/admin/nodes/${node.id}`,
        ok({ node: { ...node, daemon_type: 'wings_rs', capabilities: { allocation_firewall: false } } }),
    ).get('/api/admin/locations/3', ok({ location: { id: 3, name: 'Frankfurt' } }));
    await page.goto(`/admin/nodes/${node.id}/edit`);
    await page.getByRole('tab', { name: 'Advanced' }).click();
    await expect(page.getByText('Advanced', { exact: true }).first()).toBeVisible();
    await expect(page.getByText('Allocation firewall', { exact: true })).toHaveCount(0);
    expect(api.callsTo('GET', `/api/admin/nodes/${node.id}/allocation-firewall`)).toHaveLength(0);
});
