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

// Editing a step is a dialog on the task list now; old links open it there.
export default async function Page({ params }: { params: Promise<{ uuidShort: string; id: string; taskId: string }> }) {
    const { uuidShort, id, taskId } = await params;
    redirect(`/server/${uuidShort}/schedules/${id}/tasks?edit=${encodeURIComponent(taskId)}`);
}
