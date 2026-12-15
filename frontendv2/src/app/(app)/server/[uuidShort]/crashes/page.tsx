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

import * as React from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import { AlertCircle, FileText, History, Loader2, MemoryStick, RotateCw, ShieldAlert, Trash2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { PageCard } from '@/components/featherui/PageCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Button } from '@/components/featherui/Button';
import { ListPagination } from '@/components/featherui/ListPagination';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { CrashSettingsCard } from '@/components/server/CrashSettingsCard';
import { getApiErrorMessage } from '@/lib/api-errors';
import { safeBack } from '@/lib/safe-back';
import { cn, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { useSettings } from '@/contexts/SettingsContext';

interface CrashRow {
    id: number;
    crashed_at: string;
    exit_code: number | null;
    oom_killed: boolean;
    signal: string | null;
    auto_restarted: boolean;
    reason: string | null;
    has_log?: boolean;
    log?: string[];
}

interface CrashStats {
    total: number;
    last_24h: number;
    last_7d: number;
    oom: number;
    auto_restarted: number;
    last_crash_at: string | null;
}

interface CrashHistoryResponse {
    crashes: CrashRow[];
    pagination: { current_page: number; per_page: number; total: number; total_pages: number };
    stats: CrashStats;
    keep: number;
}

const REASONS = ['out_of_memory', 'signal', 'exit_code', 'unexpected_stop'];
const PER_PAGE = 20;

export default function ServerCrashHistoryPage() {
    const params = useParams();
    const router = useRouter();
    const uuidShort = params.uuidShort as string;
    const { t, locale } = useTranslation();
    const { settings } = useSettings();
    const historyEnabled = isEnabledUnlessExplicitlyFalse(settings?.server_crash_history_enabled);
    const { loading: permissionsLoading, hasPermission } = useServerPermissions(uuidShort);
    const canView = hasPermission('control.console');
    const canManage = hasPermission('control.restart');

    const [page, setPage] = React.useState(1);
    const [history, setHistory] = React.useState<CrashHistoryResponse | null>(null);
    const [loading, setLoading] = React.useState(true);
    const [error, setError] = React.useState<string | null>(null);
    const [detail, setDetail] = React.useState<CrashRow | null>(null);
    const [detailLoading, setDetailLoading] = React.useState(false);
    const [confirmClear, setConfirmClear] = React.useState(false);
    const [clearing, setClearing] = React.useState(false);
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}`;

    const load = React.useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const { data } = await axios.get(`${base}/crashes`, { params: { page, per_page: PER_PAGE } });
            if (data?.success) setHistory(data.data as CrashHistoryResponse);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'serverCrashes.fetchError'));
        } finally {
            setLoading(false);
        }
    }, [base, page, t]);

    React.useEffect(() => {
        if (permissionsLoading || !canView || !historyEnabled) return;
        void load();
    }, [permissionsLoading, canView, historyEnabled, load]);

    // The crash history can be switched off by an admin: go back to the server console.
    React.useEffect(() => {
        if (settings && !historyEnabled) router.replace(`/server/${uuidShort}`);
    }, [settings, historyEnabled, router, uuidShort]);

    const openLog = async (row: CrashRow) => {
        setDetail(row);
        setDetailLoading(true);
        try {
            const { data } = await axios.get(`${base}/crashes/${row.id}`);
            if (data?.success) setDetail(data.data.crash as CrashRow);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'serverCrashes.fetchError'));
            setDetail(null);
        } finally {
            setDetailLoading(false);
        }
    };

    const clear = async () => {
        setClearing(true);
        try {
            await axios.delete(`${base}/crashes`);
            toast.success(t('serverCrashes.cleared'));
            setConfirmClear(false);
            setPage(1);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'serverCrashes.clearFailed'));
        } finally {
            setClearing(false);
        }
    };

    if (permissionsLoading) {
        return (
            <div className='flex flex-col items-center justify-center py-24'>
                <Loader2 className='text-primary h-8 w-8 animate-spin' />
                <span className='text-muted-foreground mt-4'>{t('common.loading')}</span>
            </div>
        );
    }

    if (!canView) {
        return (
            <EmptyState
                title={t('common.accessDenied')}
                description={t('serverCrashes.noAccess')}
                icon={ShieldAlert}
                action={
                    <Button variant='secondary' onClick={() => safeBack(router)}>
                        {t('common.goBack')}
                    </Button>
                }
            />
        );
    }

    const stats = history?.stats;
    const rows = history?.crashes ?? [];
    const reasonLabel = (row: CrashRow) =>
        row.reason && REASONS.includes(row.reason)
            ? t(`serverCrashes.reasons.${row.reason}`)
            : t('serverCrashes.reasons.unexpected_stop');

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('serverCrashes.title')}
                description={t('serverCrashes.description')}
                icon={History}
                actions={
                    canManage && rows.length > 0 ? (
                        <Button variant='outline' size='sm' onClick={() => setConfirmClear(true)}>
                            <Trash2 className='mr-2 h-4 w-4' />
                            {t('serverCrashes.clear')}
                        </Button>
                    ) : undefined
                }
            />

            {error && (
                <div className='bg-destructive/10 border-destructive/20 flex items-center gap-2 rounded-lg border p-4'>
                    <AlertCircle className='text-destructive h-5 w-5' />
                    <p className='text-destructive text-sm font-medium'>{error}</p>
                </div>
            )}

            {stats && (
                <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-4' data-testid='crash-stats'>
                    {[
                        { label: t('serverCrashes.stats.total'), value: stats.total },
                        { label: t('serverCrashes.stats.last24h'), value: stats.last_24h },
                        { label: t('serverCrashes.stats.oom'), value: stats.oom },
                        { label: t('serverCrashes.stats.autoRestarted'), value: stats.auto_restarted },
                    ].map((s) => (
                        <div key={s.label} className='fp-surface border-border/50 rounded-lg border p-4'>
                            <p className='text-muted-foreground text-xs'>{s.label}</p>
                            <p className='mt-1 text-2xl font-semibold tabular-nums'>{s.value}</p>
                        </div>
                    ))}
                </div>
            )}

            <PageCard
                title={t('serverCrashes.listTitle')}
                description={t('serverCrashes.listDescription', { count: String(history?.keep ?? 100) })}
                icon={History}
            >
                {loading && !history ? (
                    <div className='flex items-center justify-center py-12' role='status'>
                        <Loader2 className='text-primary h-6 w-6 animate-spin' />
                    </div>
                ) : rows.length === 0 && error ? null : rows.length === 0 ? (
                    <p className='text-muted-foreground py-6 text-center text-sm' data-testid='crash-empty'>
                        {t('serverCrashes.empty')}
                    </p>
                ) : (
                    <ul className='divide-border/50 divide-y' data-testid='crash-list'>
                        {rows.map((row) => (
                            <li
                                key={row.id}
                                className='flex flex-col gap-3 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between'
                                data-testid='crash-row'
                            >
                                <div className='min-w-0 space-y-1'>
                                    <div className='flex flex-wrap items-center gap-2'>
                                        <span className='text-sm font-medium'>
                                            {new Date(row.crashed_at).toLocaleString(locale)}
                                        </span>
                                        {row.oom_killed && (
                                            <span
                                                className='border-border text-foreground/80 inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-xs font-medium'
                                                data-testid='crash-oom-badge'
                                            >
                                                <MemoryStick className='h-3 w-3 text-red-600 dark:text-red-400' />
                                                {t('serverCrashes.oomBadge')}
                                            </span>
                                        )}
                                        {row.auto_restarted && (
                                            <span className='border-border text-foreground/80 inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-xs font-medium'>
                                                <RotateCw className='h-3 w-3 text-emerald-600 dark:text-emerald-400' />
                                                {t('serverCrashes.restartedBadge')}
                                            </span>
                                        )}
                                    </div>
                                    <p className='text-muted-foreground text-xs'>
                                        {reasonLabel(row)}
                                        {row.exit_code !== null &&
                                            ` · ${t('serverCrashes.exitCode', { code: String(row.exit_code) })}`}
                                        {row.signal && ` · ${row.signal}`}
                                    </p>
                                </div>
                                <Button
                                    size='sm'
                                    variant='outline'
                                    onClick={() => void openLog(row)}
                                    disabled={row.has_log === false}
                                >
                                    <FileText className='mr-2 h-4 w-4' />
                                    {row.has_log === false ? t('serverCrashes.noLog') : t('serverCrashes.viewLog')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
                {history && history.pagination.total_pages > 1 && (
                    <ListPagination
                        className='mt-4'
                        page={page}
                        totalPages={history.pagination.total_pages}
                        totalItems={history.pagination.total}
                        pageSize={PER_PAGE}
                        disabled={loading}
                        onPageChange={setPage}
                    />
                )}
            </PageCard>

            <CrashSettingsCard uuidShort={uuidShort} canEdit={canManage} />

            <Dialog open={detail !== null} onClose={() => setDetail(null)} className='max-w-3xl'>
                <DialogHeader>
                    <DialogTitle>{t('serverCrashes.logTitle')}</DialogTitle>
                    <DialogDescription>
                        {detail ? new Date(detail.crashed_at).toLocaleString(locale) : ''}
                    </DialogDescription>
                </DialogHeader>
                <div className='pt-4' data-testid='crash-log'>
                    {detailLoading ? (
                        <div className='flex justify-center py-8'>
                            <Loader2 className='text-primary h-6 w-6 animate-spin' />
                        </div>
                    ) : detail?.log && detail.log.length > 0 ? (
                        <pre
                            className={cn(
                                'fp-surface-inset max-h-[60vh] overflow-auto rounded-lg border p-3',
                                'font-mono text-xs leading-relaxed whitespace-pre-wrap',
                            )}
                        >
                            {detail.log.join('\n')}
                        </pre>
                    ) : (
                        <p className='text-muted-foreground text-sm'>{t('servers.crash.noLines')}</p>
                    )}
                </div>
                <DialogFooter>
                    <Button variant='outline' onClick={() => setDetail(null)}>
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </Dialog>

            <Dialog open={confirmClear} onClose={() => setConfirmClear(false)}>
                <DialogHeader>
                    <DialogTitle>{t('serverCrashes.clearTitle')}</DialogTitle>
                    <DialogDescription>{t('serverCrashes.clearDescription')}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant='outline' onClick={() => setConfirmClear(false)} disabled={clearing}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant='destructive' onClick={() => void clear()} loading={clearing}>
                        {t('serverCrashes.clear')}
                    </Button>
                </DialogFooter>
            </Dialog>
        </div>
    );
}
