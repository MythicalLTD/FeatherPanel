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
import axios from 'axios';
import { toast } from 'sonner';
import { AlertTriangle, CheckCircle2, EyeOff, Loader2, RotateCcw, XCircle } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListPagination } from '@/components/featherui/ListPagination';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatBytes } from '@/lib/format';
import { useTranslation } from '@/contexts/TranslationContext';

type FailedDeletion = {
    uuid: string;
    name: string;
    disk: string;
    bytes: number;
    is_locked: boolean;
    kept: boolean;
    server: { id: number; name: string; uuid_short: string } | null;
    source_server_name: string | null;
    node: { id: number; name: string } | null;
    error: string | null;
    attempts: number;
    last_tried_at: string | null;
    created_at: string | null;
};

type BatchResult = {
    attempted: number;
    succeeded: number;
    failed: number;
    remaining: number;
    results: { uuid: string; name?: string; success: boolean; error: string | null }[];
};

const PAGE_SIZE = 25;

interface FailedBackupDeletionsProps {
    search: string;
    canRetry: boolean;
    /** Lets the page show the failed count on its tab. */
    onTotalChange?: (total: number) => void;
}

/** Backups whose deletion failed on the node or storage, with retry and dismiss actions. */
export function FailedBackupDeletions({ search, canRetry, onTotalChange }: FailedBackupDeletionsProps) {
    const { t } = useTranslation();
    const [items, setItems] = useState<FailedDeletion[]>([]);
    const [loading, setLoading] = useState(true);
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);
    const [total, setTotal] = useState(0);
    const [busy, setBusy] = useState<string | null>(null);
    const [retryingAll, setRetryingAll] = useState(false);
    const [batch, setBatch] = useState<BatchResult | null>(null);

    useEffect(() => setPage(1), [search]);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('/api/admin/backups/failed-deletions', {
                params: { page, limit: PAGE_SIZE, search: search || undefined },
            });
            const next: FailedDeletion[] = data?.data?.failed_deletions ?? [];
            const records = Number(data?.data?.pagination?.total_records ?? 0);
            setItems(next);
            setTotal(records);
            setTotalPages(Number(data?.data?.pagination?.total_pages ?? 1));
            onTotalChange?.(records);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.serverBackups.failed.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [page, search, t, onTotalChange]);

    useEffect(() => {
        void load();
    }, [load]);

    const retryAll = async () => {
        setRetryingAll(true);
        try {
            const { data } = await axios.post('/api/admin/backups/failed-deletions/retry-all');
            const result: BatchResult = data?.data;
            setBatch(result);
            if (result.failed === 0) {
                toast.success(t('admin.serverBackups.failed.retryAllDone', { count: String(result.succeeded) }));
            } else {
                toast.warning(
                    t('admin.serverBackups.failed.retryAllPartial', {
                        succeeded: String(result.succeeded),
                        failed: String(result.failed),
                    }),
                );
            }
            void load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.serverBackups.failed.retryFailed'));
        } finally {
            setRetryingAll(false);
        }
    };

    const retryOne = async (item: FailedDeletion) => {
        setBusy(item.uuid);
        try {
            const { data } = await axios.post(`/api/admin/backups/failed-deletions/${item.uuid}/retry`);
            if (data?.data?.success) {
                toast.success(t('admin.serverBackups.failed.retryOk', { name: item.name }));
            } else {
                toast.error(
                    t('admin.serverBackups.failed.retryStillFailing', {
                        name: item.name,
                        error: String(data?.data?.error ?? ''),
                    }),
                );
            }
            void load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.serverBackups.failed.retryFailed'));
        } finally {
            setBusy(null);
        }
    };

    const dismiss = async (item: FailedDeletion) => {
        if (!confirm(t('admin.serverBackups.failed.dismissConfirm', { name: item.name }))) return;
        setBusy(item.uuid);
        try {
            await axios.post(`/api/admin/backups/failed-deletions/${item.uuid}/dismiss`);
            toast.success(t('admin.serverBackups.failed.dismissed'));
            void load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.serverBackups.failed.dismissFailed'));
        } finally {
            setBusy(null);
        }
    };

    return (
        <div className='space-y-4' data-testid='failed-deletions'>
            <div className='fp-surface flex flex-col gap-3 rounded-xl border p-4 sm:flex-row sm:items-center sm:justify-between'>
                <div className='flex items-start gap-3'>
                    <AlertTriangle className='mt-0.5 h-5 w-5 shrink-0 text-amber-500' />
                    <div>
                        <p className='text-sm font-semibold'>
                            {t('admin.serverBackups.failed.summary', { count: String(total) })}
                        </p>
                        <p className='text-muted-foreground text-xs'>{t('admin.serverBackups.failed.help')}</p>
                    </div>
                </div>
                {canRetry && (
                    <Button
                        onClick={() => void retryAll()}
                        disabled={retryingAll || total === 0}
                        data-testid='failed-deletions-retry-all'
                    >
                        {retryingAll ? (
                            <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                        ) : (
                            <RotateCcw className='mr-2 h-4 w-4' />
                        )}
                        {t('admin.serverBackups.failed.retryAll')}
                    </Button>
                )}
            </div>

            {batch && (
                <div className='fp-surface space-y-3 rounded-xl border p-4' data-testid='failed-deletions-batch'>
                    <div className='flex flex-wrap items-center justify-between gap-2'>
                        <p className='text-sm font-semibold'>{t('admin.serverBackups.failed.batchTitle')}</p>
                        <Button size='sm' variant='ghost' onClick={() => setBatch(null)}>
                            {t('common.close')}
                        </Button>
                    </div>
                    <div className='grid grid-cols-2 gap-2 sm:grid-cols-4'>
                        {(
                            [
                                ['attempted', batch.attempted, 'text-foreground'],
                                ['succeeded', batch.succeeded, 'text-emerald-600 dark:text-emerald-400'],
                                ['failedCount', batch.failed, 'text-destructive'],
                                ['remaining', batch.remaining, 'text-muted-foreground'],
                            ] as const
                        ).map(([key, value, color]) => (
                            <div key={key} className='bg-muted/40 rounded-lg px-3 py-2'>
                                <p className='text-muted-foreground text-[11px] font-medium uppercase'>
                                    {t(`admin.serverBackups.failed.${key}`)}
                                </p>
                                <p className={`text-lg font-semibold tabular-nums ${color}`}>{value}</p>
                            </div>
                        ))}
                    </div>
                    {batch.results.some((result) => !result.success) && (
                        <ul className='max-h-48 space-y-1 overflow-y-auto text-xs'>
                            {batch.results
                                .filter((result) => !result.success)
                                .map((result) => (
                                    <li key={result.uuid} className='flex items-start gap-2'>
                                        <XCircle className='text-destructive mt-0.5 h-3.5 w-3.5 shrink-0' />
                                        <span className='font-mono'>{result.name ?? result.uuid}</span>
                                        <span className='text-muted-foreground break-all'>{result.error}</span>
                                    </li>
                                ))}
                        </ul>
                    )}
                </div>
            )}

            {loading ? (
                <TableSkeleton count={4} />
            ) : items.length === 0 ? (
                <EmptyState
                    icon={CheckCircle2}
                    title={t('admin.serverBackups.failed.emptyTitle')}
                    description={t('admin.serverBackups.failed.emptyDescription')}
                />
            ) : (
                <>
                    <ResourceTable>
                        {items.map((item) => {
                            const badges: ResourceBadge[] = [
                                {
                                    label: t('admin.serverBackups.failed.attempts', { count: String(item.attempts) }),
                                    className: 'bg-destructive/15 text-destructive',
                                },
                            ];
                            if (item.kept) {
                                badges.push({
                                    label: t('admin.serverBackups.badgeKept'),
                                    className: 'bg-amber-500/15 text-amber-700 dark:text-amber-300',
                                });
                            }
                            const serverName =
                                item.server?.name ?? item.source_server_name ?? t('admin.serverBackups.unknownServer');
                            return (
                                <ResourceCard
                                    key={item.uuid}
                                    icon={AlertTriangle}
                                    iconClassName='text-amber-500'
                                    title={item.name}
                                    subtitle={t('admin.serverBackups.subtitle', {
                                        server: String(serverName),
                                        size: formatBytes(item.bytes),
                                    })}
                                    description={[
                                        item.node ? t('admin.serverBackups.onNode', { node: item.node.name }) : null,
                                        item.last_tried_at
                                            ? t('admin.serverBackups.failed.lastTried', {
                                                  time: String(item.last_tried_at),
                                              })
                                            : null,
                                        item.error
                                            ? t('admin.serverBackups.failed.lastError', { error: item.error })
                                            : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                    badges={badges}
                                    actions={
                                        canRetry ? (
                                            <div className='flex items-center gap-1'>
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    disabled={busy === item.uuid || retryingAll}
                                                    onClick={() => void retryOne(item)}
                                                    title={t('admin.serverBackups.failed.retry')}
                                                    data-testid='failed-deletion-retry'
                                                >
                                                    <RotateCcw className='mr-1 h-4 w-4' />
                                                    <span className='hidden md:inline'>
                                                        {t('admin.serverBackups.failed.retry')}
                                                    </span>
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    disabled={busy === item.uuid || retryingAll}
                                                    onClick={() => void dismiss(item)}
                                                    title={t('admin.serverBackups.failed.dismiss')}
                                                    data-testid='failed-deletion-dismiss'
                                                >
                                                    <EyeOff className='h-4 w-4' />
                                                </Button>
                                            </div>
                                        ) : undefined
                                    }
                                />
                            );
                        })}
                    </ResourceTable>
                    {totalPages > 1 && (
                        <ListPagination
                            page={page}
                            totalPages={totalPages}
                            totalItems={total}
                            pageSize={PAGE_SIZE}
                            onPageChange={setPage}
                            className='mt-4'
                        />
                    )}
                </>
            )}
        </div>
    );
}
