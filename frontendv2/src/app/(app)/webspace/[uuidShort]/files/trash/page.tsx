/*
This file is part of FeatherPanel.
 */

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

import { use, useCallback, useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { WebSpacePageHeader as PageHeader } from '@/components/webspace/WebSpacePageHeader';
import { Button } from '@/components/featherui/Button';
import { ErrorState } from '@/components/featherui/ErrorState';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useWebSpacePermissions } from '@/hooks/useWebSpacePermissions';
import { WebSpaceSubuserPermissions } from '@/lib/webspace-permissions';
import {
    webspaceFilesApi,
    resolveWebSpaceFileCapabilities,
    type WebSpaceFileCapabilitiesMap,
} from '@/lib/webspace-files-api';
import { formatBytes } from '@/lib/format';
import { isEnabled } from '@/lib/utils';
import { toast } from 'sonner';
import { TrashList } from '@/app/(app)/server/[uuidShort]/files/components/trash/TrashList';
import { TrashActionToolbar } from '@/app/(app)/server/[uuidShort]/files/components/trash/TrashActionToolbar';
import { EmptyTrashDialog } from '@/app/(app)/server/[uuidShort]/files/components/dialogs/EmptyTrashDialog';
import { RestoreTrashDialog } from '@/app/(app)/server/[uuidShort]/files/components/dialogs/RestoreTrashDialog';
import { WebSpacePageWidgets } from '@/components/webspace/WebSpacePageWidgets';
import { ArrowLeft } from 'lucide-react';
import { getApiErrorMessage } from '@/lib/api-errors';

export default function WebSpaceTrashPage({ params }: { params: Promise<{ uuidShort: string }> }) {
    const { uuidShort } = use(params);
    const { t } = useTranslation();
    const { settings } = useSettings();
    const { hasPermission, loading: permissionsLoading } = useWebSpacePermissions(uuidShort);

    const [entries, setEntries] = useState<Awaited<ReturnType<typeof webspaceFilesApi.listTrash>>['entries']>([]);
    const [totalSize, setTotalSize] = useState(0);
    const [loading, setLoading] = useState(true);
    const [selected, setSelected] = useState<string[]>([]);
    const [emptyOpen, setEmptyOpen] = useState(false);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [restoreOpen, setRestoreOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [fileCaps, setFileCaps] = useState<WebSpaceFileCapabilitiesMap | null>(null);

    useEffect(() => {
        void webspaceFilesApi.getFileCapabilities(uuidShort).then(setFileCaps);
    }, [uuidShort]);

    const caps = useMemo(() => resolveWebSpaceFileCapabilities(fileCaps), [fileCaps]);
    const trashEnabled = isEnabled(settings?.file_trash_enabled) && caps.trash;
    const canUpdate = !permissionsLoading && hasPermission(WebSpaceSubuserPermissions['file.update']);
    const canDelete = !permissionsLoading && hasPermission(WebSpaceSubuserPermissions['file.delete']);

    const refresh = useCallback(async () => {
        if (!uuidShort || !trashEnabled) return;
        setLoading(true);
        try {
            const data = await webspaceFilesApi.listTrash(uuidShort);
            setEntries(data.entries ?? []);
            setTotalSize(data.total_size ?? 0);
            setSelected([]);
            setLoadError(null);
        } catch (error) {
            setLoadError(getApiErrorMessage(error, t, 'files.trash.messages.load_error'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, trashEnabled, t]);

    useEffect(() => {
        void refresh();
    }, [refresh]);

    const headerDescription = useMemo(() => {
        if (loadError && entries.length === 0) {
            return t('files.trash.subtitle');
        }
        if (entries.length === 0 && !loading) {
            return t('files.trash.empty');
        }
        return t('files.trash.description', {
            count: String(entries.length),
            size: formatBytes(totalSize),
        });
    }, [entries.length, loading, loadError, t, totalSize]);

    const toggleSelect = (id: string) => {
        setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const toggleSelectAll = () => {
        if (selected.length === entries.length) {
            setSelected([]);
        } else {
            setSelected(entries.map((e) => e.id));
        }
    };

    const handleRestore = async (overwrite: boolean) => {
        if (!selected.length) return;
        setBusy(true);
        try {
            await webspaceFilesApi.restoreTrash(uuidShort, selected, overwrite);
            toast.success(t('files.trash.messages.restored'));
            setRestoreOpen(false);
            await refresh();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'files.trash.messages.restore_error'));
        } finally {
            setBusy(false);
        }
    };

    const handleDeletePermanent = async () => {
        if (!selected.length) return;
        setBusy(true);
        try {
            await webspaceFilesApi.deleteTrashEntries(uuidShort, selected);
            toast.success(t('files.trash.messages.deleted'));
            await refresh();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'files.trash.messages.delete_error'));
        } finally {
            setBusy(false);
        }
    };

    const handleEmpty = async () => {
        setBusy(true);
        try {
            await webspaceFilesApi.emptyTrash(uuidShort);
            toast.success(t('files.trash.messages.emptied'));
            setEmptyOpen(false);
            await refresh();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'files.trash.messages.empty_error'));
        } finally {
            setBusy(false);
        }
    };

    if (!trashEnabled) {
        return (
            <WebSpacePageWidgets pageId='webspace-files-trash'>
                <div className='relative flex min-h-screen flex-col gap-6 pb-20'>
                    <PageHeader title={t('files.trash.title')} description={t('files.trash.disabled')} />
                    <Button asChild variant='outline'>
                        <Link href={`/webspace/${uuidShort}/files`}>
                            <ArrowLeft className='mr-2 h-4 w-4' />
                            {t('files.trash.back_to_files')}
                        </Link>
                    </Button>
                </div>
            </WebSpacePageWidgets>
        );
    }

    return (
        <WebSpacePageWidgets pageId='webspace-files-trash'>
            <div className='relative flex min-h-screen flex-col gap-6 pb-20'>
                <PageHeader title={t('files.trash.title')} description={headerDescription} />

                <TrashActionToolbar
                    serverUuid={uuidShort}
                    filesHref={`/webspace/${uuidShort}/files`}
                    loading={loading}
                    selectedCount={selected.length}
                    canUpdate={canUpdate}
                    canDelete={canDelete}
                    hasEntries={entries.length > 0}
                    busy={busy}
                    onRefresh={refresh}
                    onClearSelection={() => setSelected([])}
                    onRestore={() => setRestoreOpen(true)}
                    onDeletePermanent={handleDeletePermanent}
                    onEmpty={() => setEmptyOpen(true)}
                />

                {loadError && entries.length === 0 ? (
                    <ErrorState message={loadError} onRetry={() => void refresh()} />
                ) : (
                    <TrashList
                        entries={entries}
                        loading={loading}
                        selectedIds={selected}
                        onToggle={toggleSelect}
                        onToggleAll={toggleSelectAll}
                    />
                )}

                <RestoreTrashDialog
                    open={restoreOpen}
                    onOpenChange={setRestoreOpen}
                    count={selected.length}
                    onConfirm={handleRestore}
                    loading={busy}
                />

                <EmptyTrashDialog
                    open={emptyOpen}
                    onOpenChange={setEmptyOpen}
                    onConfirm={handleEmpty}
                    loading={busy}
                    disabled={entries.length === 0}
                />
            </div>
        </WebSpacePageWidgets>
    );
}
