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

import { redirect } from 'next/navigation';

// Creating a backup is a dialog on the list now; old links (with ?kind=) open it there.
export default async function Page({
    params,
    searchParams,
}: {
    params: Promise<{ uuidShort: string }>;
    searchParams: Promise<{ kind?: string | string[] }>;
}) {
    const { uuidShort } = await params;
    const { kind } = await searchParams;
    const picked = kind === 'database' || kind === 'full' ? kind : '1';
    redirect(`/server/${uuidShort}/backups?create=${picked}`);
}
