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

import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import {
    ArrowLeft,
    CheckCircle2,
    Download,
    ExternalLink,
    Languages,
    Loader2,
    RefreshCw,
    Search,
    Users,
} from 'lucide-react';
import { useRouter } from 'next/navigation';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Input } from '@/components/featherui/Input';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';

interface LocaleContributor {
    user?: { id?: number; name?: string; profilePhotoUrl?: string | null };
    lastContributedAt?: string | null;
    keysChanged?: number;
    contributionCount?: number;
}

interface LocaleRow {
    locale?: string;
    code?: string;
    name?: string;
    nativeName?: string;
    displayName?: string;
    completion?: number | string;
    completionPercent?: number;
    translatedKeys?: number;
    totalKeys?: number;
    missingKeys?: number;
    emptyKeys?: number;
    status?: string;
    source?: string;
    published?: boolean;
    isApiPublished?: boolean;
    isBaseLanguage?: boolean;
    syncedAt?: string | null;
    lastContributor?: { id?: number; name?: string; profilePhotoUrl?: string | null } | null;
    lastContributedAt?: string | null;
    contributors?: LocaleContributor[];
}

interface ProjectInfo {
    slug?: string;
    name?: string;
    description?: string;
    iconUrl?: string | null;
    githubRepoUrl?: string | null;
    upstreamSyncedAt?: string | null;
}

function normalizeLocales(data: unknown): LocaleRow[] {
    if (!data) return [];
    if (Array.isArray(data)) return data as LocaleRow[];
    if (typeof data === 'object') {
        const d = data as Record<string, unknown>;
        if (Array.isArray(d.locales)) return d.locales as LocaleRow[];
        if (Array.isArray(d.data)) return d.data as LocaleRow[];
        if (Array.isArray(d.items)) return d.items as LocaleRow[];
    }
    return [];
}

function localeCode(row: LocaleRow): string {
    return String(row.locale || row.code || '').trim();
}

function localeName(row: LocaleRow): string {
    return String(row.displayName || row.name || row.nativeName || localeCode(row)).trim();
}

function completionOf(row: LocaleRow): number {
    if (typeof row.completionPercent === 'number') return row.completionPercent;
    const raw = Number(row.completion);
    return Number.isFinite(raw) ? raw : 0;
}

function panelLangKey(code: string): string {
    return code.trim().toLowerCase().replace(/_/g, '-');
}

const MYTHIC_TRANSLATE_URL = 'https://translate.mythicalsystems.org/featherpanel';

export default function MythicTranslationsPage() {
    const router = useRouter();
    const { t } = useTranslation();
    const [project, setProject] = useState('featherpanel');
    const [projectInfo, setProjectInfo] = useState<ProjectInfo | null>(null);
    const [locales, setLocales] = useState<LocaleRow[]>([]);
    const [installedLangs, setInstalledLangs] = useState<Set<string>>(new Set());
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState<'all' | 'complete' | 'in_progress' | 'installed'>('all');
    const [busyLocale, setBusyLocale] = useState<string | null>(null);
    const [selected, setSelected] = useState<Set<string>>(new Set());
    const [bulkBusy, setBulkBusy] = useState(false);

    const loadInstalled = useCallback(async () => {
        try {
            const response = await axios.get('/api/admin/translations');
            const files = response.data?.data?.translations || response.data?.data || [];
            const ids = new Set<string>();
            const list = Array.isArray(files) ? files : Object.values(files);
            for (const file of list as Array<{ code?: string; lang?: string; file?: string }>) {
                const code = String(file.code || file.lang || '').trim();
                if (code) ids.add(panelLangKey(code));
                const fromFile = String(file.file || '')
                    .replace(/\.json$/i, '')
                    .trim();
                if (fromFile) ids.add(panelLangKey(fromFile));
            }
            setInstalledLangs(ids);
        } catch {
            setInstalledLangs(new Set());
        }
    }, []);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            setLoadError(null);
            const settings = await axios.get('/api/admin/cloud/translations/settings').catch(() => null);
            const useSlug = String(settings?.data?.data?.project || 'featherpanel').trim() || 'featherpanel';
            setProject(useSlug);

            const [projectRes, localesRes] = await Promise.all([
                axios.get(`/api/admin/cloud/translations/projects/${encodeURIComponent(useSlug)}`),
                axios.get(`/api/admin/cloud/translations/projects/${encodeURIComponent(useSlug)}/locales`),
            ]);
            await loadInstalled();

            const projectPayload = projectRes.data?.data;
            if (projectPayload && typeof projectPayload === 'object') {
                setProjectInfo(projectPayload as ProjectInfo);
                if (Array.isArray((projectPayload as { locales?: LocaleRow[] }).locales)) {
                    setLocales((projectPayload as { locales: LocaleRow[] }).locales);
                } else {
                    setLocales(normalizeLocales(localesRes.data?.data));
                }
            } else {
                setProjectInfo({ slug: useSlug, name: useSlug });
                setLocales(normalizeLocales(localesRes.data?.data));
            }
            setSelected(new Set());
        } catch (err) {
            setLoadError(getApiErrorMessage(err, t, 'admin.feathercloud.translations.load_failed'));
            setLocales([]);
        } finally {
            setLoading(false);
        }
    }, [loadInstalled, t]);

    useEffect(() => {
        void load();
    }, [load]);

    const filtered = useMemo(() => {
        const q = search.trim().toLowerCase();
        return locales.filter((row) => {
            const code = localeCode(row);
            if (!code) return false;
            const installed = installedLangs.has(panelLangKey(code));
            const completion = completionOf(row);
            const status = String(row.status || '').toLowerCase();
            if (filter === 'complete' && !(status === 'complete' || completion >= 100)) return false;
            if (filter === 'in_progress' && (status === 'complete' || completion >= 100)) return false;
            if (filter === 'installed' && !installed) return false;
            if (!q) return true;
            return `${localeName(row)} ${code} ${row.source || ''}`.toLowerCase().includes(q);
        });
    }, [locales, search, filter, installedLangs]);

    const stats = useMemo(() => {
        let complete = 0;
        let installed = 0;
        for (const row of locales) {
            const code = localeCode(row);
            if (!code) continue;
            if (completionOf(row) >= 100 || row.status === 'complete') complete += 1;
            if (installedLangs.has(panelLangKey(code))) installed += 1;
        }
        return { total: locales.length, complete, installed };
    }, [locales, installedLangs]);

    const downloadLocale = async (locale: string) => {
        setBusyLocale(locale);
        try {
            const response = await axios.get(
                `/api/admin/cloud/translations/projects/${encodeURIComponent(project)}/locales/${encodeURIComponent(locale)}/download`,
                { responseType: 'blob' },
            );
            const blob = new Blob([response.data], { type: 'application/json' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${locale}.json`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
            toast.success(t('admin.feathercloud.translations.download_success', { locale }));
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'admin.feathercloud.translations.download_failed'));
        } finally {
            setBusyLocale(null);
        }
    };

    const installLocale = async (locale: string) => {
        setBusyLocale(locale);
        try {
            await axios.post(
                `/api/admin/cloud/translations/projects/${encodeURIComponent(project)}/locales/${encodeURIComponent(locale)}/install`,
            );
            toast.success(t('admin.feathercloud.translations.install_success', { locale }));
            await loadInstalled();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'admin.feathercloud.translations.install_failed'));
        } finally {
            setBusyLocale(null);
        }
    };

    const bulkInstall = async () => {
        const codes = [...selected];
        if (codes.length === 0) {
            toast.error(t('admin.feathercloud.translations.select_one'));
            return;
        }
        setBulkBusy(true);
        let ok = 0;
        let fail = 0;
        for (const code of codes) {
            try {
                await axios.post(
                    `/api/admin/cloud/translations/projects/${encodeURIComponent(project)}/locales/${encodeURIComponent(code)}/install`,
                );
                ok += 1;
            } catch {
                fail += 1;
            }
        }
        setBulkBusy(false);
        setSelected(new Set());
        await loadInstalled();
        if (ok) {
            toast.success(
                t(
                    ok === 1
                        ? 'admin.feathercloud.translations.bulk_installed_one'
                        : 'admin.feathercloud.translations.bulk_installed_other',
                    { count: String(ok) },
                ),
            );
        }
        if (fail) {
            toast.error(
                t(
                    fail === 1
                        ? 'admin.feathercloud.translations.bulk_failed_one'
                        : 'admin.feathercloud.translations.bulk_failed_other',
                    { count: String(fail) },
                ),
            );
        }
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={projectInfo?.name || t('admin.feathercloud.translations.title')}
                description={t('admin.feathercloud.translations.subtitle')}
                icon={Languages}
                actions={
                    <div className='flex flex-wrap gap-2'>
                        <Button
                            variant='outline'
                            size='sm'
                            onClick={() => router.push('/admin/feathercloud/marketplace')}
                        >
                            <ArrowLeft className='mr-2 h-4 w-4' />
                            {t('admin.feathercloud.translations.marketplace')}
                        </Button>
                        <Button variant='outline' size='sm' onClick={() => router.push('/admin/translations')}>
                            {t('admin.feathercloud.translations.local_files')}
                        </Button>
                        <Button
                            size='sm'
                            onClick={() => window.open(MYTHIC_TRANSLATE_URL, '_blank', 'noopener,noreferrer')}
                        >
                            <ExternalLink className='mr-2 h-4 w-4' />
                            {t('admin.feathercloud.translations.contribute')}
                        </Button>
                        <Button variant='outline' size='sm' onClick={() => void load()} disabled={loading}>
                            <RefreshCw className={cn('mr-2 h-4 w-4', loading && 'animate-spin')} />
                            {t('admin.feathercloud.translations.refresh')}
                        </Button>
                    </div>
                }
            />

            <div className='grid gap-3 sm:grid-cols-3'>
                <div className='fp-surface rounded-lg border px-4 py-3'>
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.feathercloud.translations.stats.locales')}
                    </p>
                    <p className='mt-1 text-sm font-medium'>{stats.total}</p>
                </div>
                <div className='fp-surface rounded-lg border px-4 py-3'>
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.feathercloud.translations.stats.complete')}
                    </p>
                    <p className='mt-1 text-sm font-medium'>{stats.complete}</p>
                </div>
                <div className='fp-surface rounded-lg border px-4 py-3'>
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.feathercloud.translations.stats.installed')}
                    </p>
                    <p className='mt-1 text-sm font-medium'>{stats.installed}</p>
                </div>
            </div>

            {projectInfo ? (
                <div className='fp-surface flex flex-wrap items-center gap-4 rounded-lg border px-4 py-3'>
                    {projectInfo.iconUrl ? (
                        // eslint-disable-next-line @next/next/no-img-element
                        <img src={projectInfo.iconUrl} alt='' className='h-10 w-10 rounded-lg object-cover' />
                    ) : (
                        <div className='bg-muted flex h-10 w-10 items-center justify-center rounded-lg'>
                            <Languages className='text-muted-foreground h-5 w-5' />
                        </div>
                    )}
                    <div className='min-w-0 flex-1'>
                        <p className='truncate text-sm font-medium'>{projectInfo.name || project}</p>
                        <p className='text-muted-foreground truncate font-mono text-xs'>{project}</p>
                    </div>
                    <Button
                        size='sm'
                        variant='outline'
                        onClick={() => window.open(MYTHIC_TRANSLATE_URL, '_blank', 'noopener,noreferrer')}
                    >
                        <ExternalLink className='mr-2 h-4 w-4' />
                        {t('admin.feathercloud.translations.open_on_mythic')}
                    </Button>
                    {projectInfo.githubRepoUrl ? (
                        <Button
                            size='sm'
                            variant='outline'
                            onClick={() => window.open(projectInfo.githubRepoUrl!, '_blank', 'noopener,noreferrer')}
                        >
                            {t('admin.feathercloud.translations.github')}
                        </Button>
                    ) : null}
                </div>
            ) : null}

            <div className='flex flex-col gap-3 sm:flex-row sm:items-center'>
                <div className='relative min-w-0 flex-1'>
                    <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('admin.feathercloud.translations.search_placeholder')}
                        variant='surface'
                        className='pl-9'
                    />
                </div>
                <div className='flex flex-wrap gap-2'>
                    {(
                        [
                            { key: 'all' as const, labelKey: 'admin.feathercloud.translations.filters.all' },
                            { key: 'complete' as const, labelKey: 'admin.feathercloud.translations.filters.complete' },
                            {
                                key: 'in_progress' as const,
                                labelKey: 'admin.feathercloud.translations.filters.in_progress',
                            },
                            {
                                key: 'installed' as const,
                                labelKey: 'admin.feathercloud.translations.filters.installed',
                            },
                        ] as const
                    ).map((item) => (
                        <Button
                            key={item.key}
                            size='sm'
                            variant={filter === item.key ? 'selected' : 'outline'}
                            onClick={() => setFilter(item.key)}
                            className='h-11'
                        >
                            {t(item.labelKey)}
                        </Button>
                    ))}
                    {selected.size > 0 ? (
                        <Button size='sm' onClick={() => void bulkInstall()} disabled={bulkBusy} className='h-11'>
                            {bulkBusy ? (
                                <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                            ) : (
                                <Download className='mr-2 h-4 w-4' />
                            )}
                            {t('admin.feathercloud.translations.install_selected', {
                                count: String(selected.size),
                            })}
                        </Button>
                    ) : null}
                </div>
            </div>

            {loading ? (
                <div className='text-muted-foreground flex items-center gap-2 py-16 text-sm'>
                    <Loader2 className='h-4 w-4 animate-spin' /> {t('admin.feathercloud.translations.loading')}
                </div>
            ) : loadError && filtered.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : filtered.length === 0 ? (
                <EmptyState
                    title={t('admin.feathercloud.translations.empty_title')}
                    description={t('admin.feathercloud.translations.empty_description')}
                    icon={Languages}
                    action={
                        <Button onClick={() => window.open(MYTHIC_TRANSLATE_URL, '_blank', 'noopener,noreferrer')}>
                            <ExternalLink className='mr-2 h-4 w-4' />
                            {t('admin.feathercloud.translations.open_mythic')}
                        </Button>
                    }
                />
            ) : (
                <div className='grid gap-4 sm:grid-cols-2 xl:grid-cols-3'>
                    {filtered.map((row) => {
                        const code = localeCode(row);
                        if (!code) return null;
                        const name = localeName(row);
                        const completion = completionOf(row);
                        const installed = installedLangs.has(panelLangKey(code));
                        const busy = busyLocale === code || bulkBusy;
                        const checked = selected.has(code);
                        const translated = Number(row.translatedKeys || 0);
                        const total = Number(row.totalKeys || 0);
                        const contributors = row.contributors || [];

                        return (
                            <article
                                key={code}
                                className={cn(
                                    'fp-surface flex flex-col overflow-hidden rounded-lg border ring-1 transition-colors',
                                    'hover:border-primary/30',
                                    checked ? 'ring-primary/50' : 'ring-transparent',
                                )}
                            >
                                <div className='flex flex-1 flex-col space-y-3 p-4'>
                                    <div className='flex items-start gap-3'>
                                        <Checkbox
                                            checked={checked}
                                            disabled={busy}
                                            onCheckedChange={(value) => {
                                                setSelected((prev) => {
                                                    const next = new Set(prev);
                                                    if (value) next.add(code);
                                                    else next.delete(code);
                                                    return next;
                                                });
                                            }}
                                        />
                                        <div className='min-w-0 flex-1'>
                                            <h3 className='truncate text-sm font-semibold'>{name}</h3>
                                            <p className='text-muted-foreground font-mono text-xs'>{code}</p>
                                        </div>
                                        <div className='flex shrink-0 flex-col items-end gap-1'>
                                            {installed ? (
                                                <span className='border-border text-foreground/80 inline-flex items-center gap-1.5 rounded-md border px-1.5 py-0.5 text-xs font-medium'>
                                                    {t('admin.feathercloud.translations.labels.installed')}
                                                </span>
                                            ) : null}
                                            {row.isBaseLanguage ? (
                                                <span className='border-border text-foreground/80 inline-flex items-center gap-1.5 rounded-md border px-1.5 py-0.5 text-xs font-medium'>
                                                    <span className='h-1.5 w-1.5 shrink-0 rounded-full bg-emerald-500' />
                                                    {t('admin.feathercloud.translations.labels.base')}
                                                </span>
                                            ) : null}
                                        </div>
                                    </div>

                                    <div>
                                        <div className='mb-1 flex items-center justify-between text-xs'>
                                            <span className='text-muted-foreground'>
                                                {t('admin.feathercloud.translations.labels.completion')}
                                            </span>
                                            <span className='font-medium'>{completion}%</span>
                                        </div>
                                        <div className='bg-muted h-1.5 overflow-hidden rounded-full'>
                                            <div
                                                className={cn(
                                                    'h-full rounded-full transition-all',
                                                    completion >= 100
                                                        ? 'bg-emerald-500'
                                                        : completion >= 50
                                                          ? 'bg-amber-500'
                                                          : 'bg-primary/70',
                                                )}
                                                style={{ width: `${Math.max(0, Math.min(100, completion))}%` }}
                                            />
                                        </div>
                                    </div>

                                    <div className='text-muted-foreground flex flex-wrap gap-x-3 gap-y-1 text-xs'>
                                        {total > 0 ? (
                                            <span>
                                                {t('admin.feathercloud.translations.labels.keys', {
                                                    translated: translated.toLocaleString(),
                                                    total: total.toLocaleString(),
                                                })}
                                            </span>
                                        ) : null}
                                        {row.source ? <span className='capitalize'>{row.source}</span> : null}
                                        {row.status ? (
                                            <span className='capitalize'>{row.status.replace(/_/g, ' ')}</span>
                                        ) : null}
                                    </div>

                                    {row.lastContributor?.name || contributors.length > 0 ? (
                                        <div className='text-muted-foreground flex items-center gap-2 text-xs'>
                                            {row.lastContributor?.profilePhotoUrl ? (
                                                // eslint-disable-next-line @next/next/no-img-element
                                                <img
                                                    src={row.lastContributor.profilePhotoUrl}
                                                    alt=''
                                                    className='h-4 w-4 rounded-full object-cover'
                                                />
                                            ) : (
                                                <Users className='h-3.5 w-3.5' />
                                            )}
                                            <span className='truncate'>
                                                {row.lastContributor?.name ||
                                                    contributors[0]?.user?.name ||
                                                    t('admin.feathercloud.translations.labels.community')}
                                                {contributors.length > 1 ? ` +${contributors.length - 1}` : ''}
                                            </span>
                                        </div>
                                    ) : null}
                                </div>

                                <div className='flex items-center gap-2 px-4 pb-4'>
                                    <Button
                                        size='sm'
                                        variant='outline'
                                        className='flex-1'
                                        disabled={busy}
                                        onClick={() => void downloadLocale(code)}
                                    >
                                        {busyLocale === code ? (
                                            <Loader2 className='mr-1.5 h-3.5 w-3.5 animate-spin' />
                                        ) : (
                                            <Download className='mr-1.5 h-3.5 w-3.5' />
                                        )}
                                        {t('admin.feathercloud.translations.download')}
                                    </Button>
                                    <Button
                                        size='sm'
                                        disabled={busy}
                                        onClick={() => void installLocale(code)}
                                        title={
                                            installed
                                                ? t('admin.feathercloud.translations.reinstall')
                                                : t('admin.feathercloud.translations.install')
                                        }
                                    >
                                        {installed ? (
                                            <>
                                                <CheckCircle2 className='mr-1.5 h-3.5 w-3.5' />
                                                {t('admin.feathercloud.translations.update')}
                                            </>
                                        ) : (
                                            t('admin.feathercloud.translations.install')
                                        )}
                                    </Button>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
