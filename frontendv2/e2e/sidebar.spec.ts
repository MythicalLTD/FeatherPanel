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

import { test, expect } from './support/fixtures';

test('admin sidebar groups stay expanded unless manually collapsed', async ({ page, signIn }) => {
    await signIn();
    await page.goto('/admin/nodes');

    const infrastructure = page.getByRole('button', { name: 'Infrastructure', exact: true });
    const servers = page.getByRole('button', { name: 'Servers', exact: true });
    await expect(infrastructure).toHaveAttribute('aria-expanded', 'true');
    await expect(servers).toHaveAttribute('aria-expanded', 'true');

    await servers.click();
    await expect(servers).toHaveAttribute('aria-expanded', 'false');
    await page.reload();
    await expect(servers).toHaveAttribute('aria-expanded', 'false');
    await expect(infrastructure).toHaveAttribute('aria-expanded', 'true');

    await servers.click();
    await expect(servers).toHaveAttribute('aria-expanded', 'true');
});
