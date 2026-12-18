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

'use client';

import { useCallback, useEffect, useState } from 'react';
import { useParams, useRouter, useSearchParams } from 'next/navigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { RoleEditor } from '@/components/admin/RoleEditor';
import { useRoleEditor } from '@/hooks/useRoleEditor';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { RoleDeleteDialog } from '@/components/admin/RoleDeleteDialog';

export default function EditRolePage() {
    const { t } = useTranslation();
    const params = useParams();
    const searchParams = useSearchParams();
    const roleId = Number(params.id);
    const initialTab = searchParams.get('tab') === 'permissions' ? 'permissions' : 'details';

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-roles-edit');
    const router = useRouter();
    const [deleteOpen, setDeleteOpen] = useState(false);
    const handleRoleDeleted = useCallback(() => {
        router.push('/admin/roles');
    }, [router]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const editor = useRoleEditor({
        mode: 'edit',
        roleId: Number.isFinite(roleId) ? roleId : undefined,
        initialTab,
    });

    return (
        <>
            <WidgetRenderer widgets={getWidgets('admin-roles-edit', 'top-of-page')} />
            <RoleEditor
                mode='edit'
                loading={editor.loading}
                form={editor.form}
                onFormChange={editor.setForm}
                onDisplayNameChange={editor.handleDisplayNameChange}
                onNameManualEdit={() => {
                    editor.nameManuallyEdited.current = true;
                }}
                activeTab={editor.activeTab}
                onTabChange={editor.setActiveTab}
                roleId={editor.editorRoleId}
                isYourRole={editor.isYourRole}
                isSubmitting={editor.isSubmitting}
                onSave={editor.handleSaveRole}
                unsaved={editor.unsaved}
                onDiscard={editor.discardChanges}
                onDelete={() => setDeleteOpen(true)}
                loadingPermissions={editor.loadingPermissions}
                assignedPermissionMap={editor.assignedPermissionMap}
                onTogglePermission={editor.togglePermission}
                onBulkTogglePermissions={editor.bulkTogglePermissions}
                togglingPermission={editor.togglingPermission}
                isRootLocked={editor.isRootLocked}
                canEditPermissions={editor.canEditPermissions}
                t={t}
            />
            <RoleDeleteDialog
                roleId={editor.editorRoleId ?? null}
                roleName={editor.form.display_name}
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                onDeleted={handleRoleDeleted}
            />
            <WidgetRenderer widgets={getWidgets('admin-roles-edit', 'bottom-of-page')} />
        </>
    );
}
