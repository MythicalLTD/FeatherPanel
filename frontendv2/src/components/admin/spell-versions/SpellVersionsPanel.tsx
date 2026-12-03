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

import { useCallback, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { GitBranch, History, Pin, RefreshCw, RotateCcw, ArrowUpCircle, Eye } from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Switch } from '@/components/ui/switch';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { SpellChangeDialog } from './SpellChangeDialog';
import { SpellDiffView } from './SpellDiffView';
import { revisionSourceLabel } from './labels';
import type {
    RemovedVariablesMode,
    SpellChangePreview,
    SpellDiff,
    SpellRevisionSummary,
    SpellVersionStatus,
} from './types';

interface Props {
    spellId: number;
    /** Called after an update or rollback so the editor reloads the spell. */
    onSpellChanged?: () => void;
    /** The editor has unsaved changes: an update or rollback would overwrite them. */
    hasUnsavedEdits?: boolean;
}

interface RevisionDetail {
    revision: SpellRevisionSummary & { snapshot: { spell: Record<string, unknown>; variables: unknown[] } };
    changes: SpellDiff | null;
    compared_to_current: SpellDiff;
}

function formatDate(value: string | null): string {
    if (!value) return '—';
    const date = new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z');
    return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

export function SpellVersionsPanel({ spellId, onSpellChanged, hasUnsavedEdits = false }: Props) {
    const { t } = useTranslation();
    const [status, setStatus] = useState<SpellVersionStatus | null>(null);
    const [revisions, setRevisions] = useState<SpellRevisionSummary[]>([]);
    const [loading, setLoading] = useState(true);
    const [checking, setChecking] = useState(false);
    const [savingSource, setSavingSource] = useState(false);
    const [sourceInput, setSourceInput] = useState('');

    const [dialogMode, setDialogMode] = useState<'update' | 'rollback' | null>(null);
    const [rollbackTarget, setRollbackTarget] = useState<number | null>(null);
    const [preview, setPreview] = useState<SpellChangePreview | null>(null);
    const [previewLoading, setPreviewLoading] = useState(false);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [applying, setApplying] = useState(false);

    const [detail, setDetail] = useState<RevisionDetail | null>(null);
    const [detailLoading, setDetailLoading] = useState(false);

    const base = `/api/admin/spells/${spellId}/versions`;

    const load = useCallback(async () => {
        try {
            const { data } = await axios.get(base);
            setStatus(data.data.status);
            setRevisions(data.data.revisions ?? []);
            setSourceInput(
                data.data.status?.source === 'feathercloud' ? (data.data.status.source_identifier ?? '') : '',
            );
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spells.versions.load_failed'));
        } finally {
            setLoading(false);
        }
    }, [base, t]);

    useEffect(() => {
        void load();
    }, [load]);

    const check = async () => {
        setChecking(true);
        try {
            const { data } = await axios.post(`${base}/check`);
            setStatus(data.data.status);
            toast.success(
                data.data.status?.update_available
                    ? t('admin.spells.versions.update_available')
                    : t('admin.spells.versions.up_to_date'),
            );
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spells.versions.check_failed'));
        } finally {
            setChecking(false);
        }
    };

    const saveSettings = async (body: { pinned?: boolean; upstream_identifier?: string | null }) => {
        setSavingSource(true);
        try {
            const { data } = await axios.patch(`${base}/settings`, body);
            setStatus(data.data.status);
            toast.success(t('admin.spells.versions.saved'));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spells.versions.save_failed'));
        } finally {
            setSavingSource(false);
        }
    };

    // Only the newest preview request may fill the dialog, so a slow older response
    // cannot show the plan for another revision.
    const previewRequest = useRef(0);

    const openUpdate = async () => {
        if (hasUnsavedEdits) {
            toast.warning(t('admin.spells.versions.unsaved_edits'));
            return;
        }
        const requestId = ++previewRequest.current;
        setDialogMode('update');
        setRollbackTarget(null);
        setPreview(null);
        setPreviewError(null);
        setPreviewLoading(true);
        try {
            const { data } = await axios.get(`${base}/update/preview`);
            if (requestId !== previewRequest.current) return;
            setPreview(data.data);
        } catch (error) {
            if (requestId !== previewRequest.current) return;
            setPreviewError(getApiErrorMessage(error, t, 'admin.spells.versions.preview_failed'));
        } finally {
            if (requestId === previewRequest.current) setPreviewLoading(false);
        }
    };

    const openRollback = async (revision: number) => {
        if (hasUnsavedEdits) {
            toast.warning(t('admin.spells.versions.unsaved_edits'));
            return;
        }
        const requestId = ++previewRequest.current;
        setDialogMode('rollback');
        setRollbackTarget(revision);
        setPreview(null);
        setPreviewError(null);
        setPreviewLoading(true);
        try {
            const { data } = await axios.get(`${base}/${revision}/rollback/preview`);
            if (requestId !== previewRequest.current) return;
            setPreview(data.data);
        } catch (error) {
            if (requestId !== previewRequest.current) return;
            setPreviewError(getApiErrorMessage(error, t, 'admin.spells.versions.preview_failed'));
        } finally {
            if (requestId === previewRequest.current) setPreviewLoading(false);
        }
    };

    const confirm = async (options: {
        removed_variables: RemovedVariablesMode;
        notify_servers: boolean;
        changelog?: string;
    }) => {
        if (!dialogMode || !preview) return;
        setApplying(true);
        try {
            if (dialogMode === 'update') {
                await axios.post(`${base}/update`, { hash: preview.hash, local_hash: preview.local_hash, ...options });
                toast.success(t('admin.spells.versions.update_done'));
            } else if (rollbackTarget !== null) {
                await axios.post(`${base}/${rollbackTarget}/rollback`, { local_hash: preview.local_hash, ...options });
                toast.success(t('admin.spells.versions.rollback_done', { revision: String(rollbackTarget) }));
            }
            setDialogMode(null);
            await load();
            onSpellChanged?.();
        } catch (error) {
            const message = getApiErrorMessage(error, t, 'admin.spells.versions.apply_failed');
            toast.error(message);
            if (axios.isAxiosError(error) && error.response?.status === 409) {
                // The source or the spell changed since the preview: load it again.
                if (dialogMode === 'update') {
                    await openUpdate();
                } else if (rollbackTarget !== null) {
                    await openRollback(rollbackTarget);
                }
            }
        } finally {
            setApplying(false);
        }
    };

    const viewRevision = async (revision: number) => {
        setDetailLoading(true);
        try {
            const { data } = await axios.get(`${base}/${revision}`);
            setDetail(data.data);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spells.versions.load_failed'));
        } finally {
            setDetailLoading(false);
        }
    };

    const sourceLabel =
        status?.source === 'feathercloud'
            ? t('admin.spells.versions.source_feathercloud', { id: status.source_identifier ?? '' })
            : status?.source === 'url'
              ? t('admin.spells.versions.source_url', { url: status.source_identifier ?? '' })
              : t('admin.spells.versions.source_none');

    const latest = revisions[0]?.revision ?? 0;

    return (
        <div className='space-y-6'>
            <PageCard title={t('admin.spells.versions.status_title')} icon={ArrowUpCircle}>
                {loading || !status ? (
                    <p className='text-muted-foreground text-sm'>{t('admin.spells.versions.loading')}</p>
                ) : (
                    <div className='space-y-4'>
                        <div className='flex flex-wrap items-center gap-2'>
                            {status.pinned ? (
                                <Badge variant='outline' className='gap-1'>
                                    <Pin className='h-3 w-3' />
                                    {t('admin.spells.versions.pinned')}
                                </Badge>
                            ) : status.update_available ? (
                                <Badge className='bg-amber-500/15 text-amber-700 hover:bg-amber-500/15 dark:text-amber-300'>
                                    {t('admin.spells.versions.update_available')}
                                </Badge>
                            ) : status.source ? (
                                <Badge
                                    variant='outline'
                                    className='border-emerald-500/30 text-emerald-700 dark:text-emerald-300'
                                >
                                    {t('admin.spells.versions.up_to_date')}
                                </Badge>
                            ) : null}
                            <span className='text-muted-foreground text-sm break-all'>{sourceLabel}</span>
                        </div>
                        <dl className='grid gap-3 text-sm sm:grid-cols-3'>
                            <div>
                                <dt className='text-muted-foreground text-xs'>
                                    {t('admin.spells.versions.current_revision')}
                                </dt>
                                <dd>#{status.revision}</dd>
                            </div>
                            <div>
                                <dt className='text-muted-foreground text-xs'>
                                    {t('admin.spells.versions.current_version')}
                                </dt>
                                <dd>{status.current_version ?? '—'}</dd>
                            </div>
                            <div>
                                <dt className='text-muted-foreground text-xs'>
                                    {t('admin.spells.versions.checked_at')}
                                </dt>
                                <dd>{formatDate(status.checked_at)}</dd>
                            </div>
                        </dl>
                        <div className='flex flex-wrap gap-2'>
                            <Button variant='outline' onClick={check} loading={checking} disabled={!status.source}>
                                <RefreshCw className='mr-2 h-4 w-4' />
                                {t('admin.spells.versions.check')}
                            </Button>
                            <Button onClick={openUpdate} disabled={!status.source || status.pinned}>
                                <ArrowUpCircle className='mr-2 h-4 w-4' />
                                {t('admin.spells.versions.update')}
                            </Button>
                        </div>
                        {status.pinned && (
                            <p className='text-muted-foreground text-xs'>{t('admin.spells.versions.pinned_help')}</p>
                        )}

                        <div className='border-border/70 grid gap-4 border-t pt-4 md:grid-cols-2'>
                            <div className='flex items-start justify-between gap-3'>
                                <div>
                                    <Label htmlFor='spell-version-pin'>{t('admin.spells.versions.pin_label')}</Label>
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.spells.versions.pin_help')}
                                    </p>
                                </div>
                                <Switch
                                    id='spell-version-pin'
                                    checked={status.pinned}
                                    disabled={savingSource}
                                    onCheckedChange={(value: boolean) => saveSettings({ pinned: value })}
                                />
                            </div>
                            <div className='space-y-1'>
                                <Label htmlFor='spell-version-source'>
                                    {t('admin.spells.versions.feathercloud_link')}
                                </Label>
                                <div className='flex gap-2'>
                                    <Input
                                        id='spell-version-source'
                                        value={sourceInput}
                                        onChange={(e) => setSourceInput(e.target.value)}
                                        placeholder={t('admin.spells.versions.feathercloud_placeholder')}
                                    />
                                    <Button
                                        variant='outline'
                                        loading={savingSource}
                                        onClick={() =>
                                            saveSettings({
                                                upstream_identifier:
                                                    sourceInput.trim() === '' ? null : sourceInput.trim(),
                                            })
                                        }
                                    >
                                        {t('common.save')}
                                    </Button>
                                </div>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spells.versions.feathercloud_help')}
                                </p>
                            </div>
                        </div>
                    </div>
                )}
            </PageCard>

            <PageCard title={t('admin.spells.versions.history_title')} icon={History}>
                {revisions.length === 0 ? (
                    <p className='text-muted-foreground text-sm'>{t('admin.spells.versions.no_history')}</p>
                ) : (
                    <ol className='divide-border/70 border-border/70 divide-y rounded-md border'>
                        {revisions.map((revision) => {
                            return (
                                <li
                                    key={revision.id}
                                    className='flex flex-col gap-2 p-3 sm:flex-row sm:items-center sm:justify-between'
                                >
                                    <div className='min-w-0 space-y-1'>
                                        <div className='flex flex-wrap items-center gap-2'>
                                            <span className='font-medium'>#{revision.revision}</span>
                                            <Badge variant='secondary' className='gap-1'>
                                                <GitBranch className='h-3 w-3' />
                                                {revisionSourceLabel(t, revision.source)}
                                            </Badge>
                                            {revision.revision === latest && (
                                                <Badge variant='outline'>{t('admin.spells.versions.current')}</Badge>
                                            )}
                                            {revision.version_label && (
                                                <span className='text-muted-foreground text-xs'>
                                                    {revision.version_label}
                                                </span>
                                            )}
                                        </div>
                                        {revision.changelog && (
                                            <p className='text-sm break-words whitespace-pre-wrap'>
                                                {revision.changelog}
                                            </p>
                                        )}
                                        <p className='text-muted-foreground text-xs'>
                                            {formatDate(revision.created_at)}
                                            {revision.created_by_username
                                                ? ' · ' +
                                                  t('admin.spells.versions.by', { user: revision.created_by_username })
                                                : ''}
                                        </p>
                                    </div>
                                    <div className='flex shrink-0 gap-2'>
                                        <Button
                                            variant='outline'
                                            size='sm'
                                            loading={detailLoading}
                                            onClick={() => viewRevision(revision.revision)}
                                        >
                                            <Eye className='mr-1 h-4 w-4' />
                                            {t('admin.spells.versions.view')}
                                        </Button>
                                        {revision.revision !== latest && (
                                            <Button
                                                variant='outline'
                                                size='sm'
                                                onClick={() => openRollback(revision.revision)}
                                            >
                                                <RotateCcw className='mr-1 h-4 w-4' />
                                                {t('admin.spells.versions.rollback')}
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ol>
                )}
            </PageCard>

            <SpellChangeDialog
                open={dialogMode !== null}
                mode={dialogMode ?? 'update'}
                title={
                    dialogMode === 'rollback'
                        ? t('admin.spells.versions.dialog.rollback_title', { revision: String(rollbackTarget ?? '') })
                        : t('admin.spells.versions.dialog.update_title')
                }
                preview={preview}
                loading={previewLoading}
                applying={applying}
                error={previewError}
                onClose={() => {
                    previewRequest.current++;
                    setDialogMode(null);
                }}
                onConfirm={confirm}
            />

            <Dialog open={detail !== null} onOpenChange={(value) => !value && setDetail(null)} className='max-w-4xl'>
                <DialogContent className='max-h-[85vh] overflow-y-auto'>
                    {detail && (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    {t('admin.spells.versions.detail_title', {
                                        revision: String(detail.revision.revision),
                                    })}
                                </DialogTitle>
                                <DialogDescription>{detail.revision.changelog ?? ''}</DialogDescription>
                            </DialogHeader>
                            <div className='space-y-6'>
                                {detail.changes && (
                                    <div className='space-y-2'>
                                        <h3 className='text-sm font-semibold'>
                                            {t('admin.spells.versions.detail_changes')}
                                        </h3>
                                        <SpellDiffView diff={detail.changes} />
                                    </div>
                                )}
                                <div className='space-y-2'>
                                    <h3 className='text-sm font-semibold'>
                                        {t('admin.spells.versions.detail_vs_current')}
                                    </h3>
                                    <SpellDiffView diff={detail.compared_to_current} />
                                </div>
                            </div>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
}
