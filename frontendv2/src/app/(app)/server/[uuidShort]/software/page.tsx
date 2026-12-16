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
import type { FormEvent } from 'react';
import { Download, ExternalLink, Loader2, Package, RefreshCw, Search, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { useTranslation } from '@/contexts/TranslationContext';
import { filesApi } from '@/lib/files-api';
import type { FileObject } from '@/types/server';

interface ModrinthProject {
    project_id: string;
    slug: string;
    title: string;
    description: string;
    downloads: number;
    follows: number;
    author: string;
    icon_url?: string | null;
    categories?: string[];
}

interface ModrinthSearchResponse {
    hits: ModrinthProject[];
    total_hits: number;
}

interface ModrinthVersionFile {
    url: string;
    filename: string;
    primary: boolean;
    size: number;
}

interface ModrinthVersion {
    name: string;
    version_number: string;
    date_published: string;
    files: ModrinthVersionFile[];
}

const MODRINTH_API = 'https://api.modrinth.com/v2';
const MODRINTH_CDN = 'cdn.modrinth.com';

function isSafeModrinthFile(file: ModrinthVersionFile): boolean {
    try {
        const url = new URL(file.url);
        return (
            url.protocol === 'https:' &&
            url.hostname === MODRINTH_CDN &&
            !url.username &&
            !url.password &&
            /^[-A-Za-z0-9._ ]+\.jar$/i.test(file.filename) &&
            file.filename !== '.' &&
            file.filename !== '..'
        );
    } catch {
        return false;
    }
}

export default function ServerSoftwarePage({ params }: { params: Promise<{ uuidShort: string }> }) {
    const { uuidShort } = use(params);
    const { t } = useTranslation();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const canReadFiles = hasPermission('file.read');
    const canInstall = hasPermission('file.create');
    const canRemove = hasPermission('file.delete');

    const [query, setQuery] = useState('');
    const [gameVersion, setGameVersion] = useState('');
    const [results, setResults] = useState<ModrinthProject[]>([]);
    const [searching, setSearching] = useState(false);
    const [searchError, setSearchError] = useState(false);
    const [installed, setInstalled] = useState<FileObject[]>([]);
    const [installedLoading, setInstalledLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [installingId, setInstallingId] = useState<string | null>(null);
    const [removeTarget, setRemoveTarget] = useState<FileObject | null>(null);
    const [removing, setRemoving] = useState(false);

    const validGameVersion = /^\d+(?:\.\d+){1,2}$/.test(gameVersion.trim());

    const installedJars = useMemo(
        () => installed.filter((file) => file.name.toLowerCase().endsWith('.jar') && (file.isFile ?? !file.directory)),
        [installed],
    );

    const loadInstalled = useCallback(async (quiet = false) => {
        if (!uuidShort || !canReadFiles) {
            setInstalledLoading(false);
            return;
        }
        if (quiet) setRefreshing(true);
        else setInstalledLoading(true);
        try {
            const response = await filesApi.getFiles(uuidShort, '/plugins');
            setInstalled(response.contents);
        } catch {
            // A new server may not have a plugins directory yet.
            setInstalled([]);
        } finally {
            setInstalledLoading(false);
            setRefreshing(false);
        }
    }, [uuidShort, canReadFiles]);

    useEffect(() => {
        void loadInstalled();
    }, [loadInstalled]);

    const searchProjects = async (event?: FormEvent) => {
        event?.preventDefault();
        const value = query.trim();
        if (value.length < 2) {
            toast.error(t('serverSoftware.searchTooShort'));
            return;
        }
        setSearching(true);
        setSearchError(false);
        try {
            const params = new URLSearchParams({
                query: value,
                limit: '20',
                facets: JSON.stringify([['all_project_types:plugin']]),
            });
            const response = await fetch(`${MODRINTH_API}/search?${params.toString()}`, {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error(`Modrinth API returned ${response.status}`);
            const data = (await response.json()) as ModrinthSearchResponse;
            setResults(Array.isArray(data.hits) ? data.hits : []);
        } catch {
            setSearchError(true);
            setResults([]);
            toast.error(t('serverSoftware.searchFailed'));
        } finally {
            setSearching(false);
        }
    };

    const installProject = async (project: ModrinthProject) => {
        if (!canInstall) {
            toast.error(t('serverSoftware.noInstallPermission'));
            return;
        }
        if (!validGameVersion) {
            toast.error(t('serverSoftware.invalidMinecraftVersion'));
            return;
        }
        setInstallingId(project.project_id);
        try {
            const params = new URLSearchParams({
                loaders: JSON.stringify(['paper']),
                game_versions: JSON.stringify([gameVersion.trim()]),
            });
            const response = await fetch(
                `${MODRINTH_API}/project/${encodeURIComponent(project.project_id)}/version?${params.toString()}`,
                { headers: { Accept: 'application/json' } },
            );
            if (!response.ok) throw new Error(`Modrinth API returned ${response.status}`);
            const versions = (await response.json()) as ModrinthVersion[];
            const compatible = versions.find((version) => version.files?.some((file) => file.primary && isSafeModrinthFile(file)) || version.files?.some(isSafeModrinthFile));
            const file = compatible?.files?.find((candidate) => candidate.primary && isSafeModrinthFile(candidate))
                ?? compatible?.files?.find(isSafeModrinthFile);
            if (!compatible || !file) {
                toast.error(t('serverSoftware.noCompatibleRelease'));
                return;
            }

            const alreadyInstalled = installedJars.some((installedFile) => installedFile.name.toLowerCase() === file.filename.toLowerCase());
            if (alreadyInstalled) {
                toast.error(t('serverSoftware.fileAlreadyExists'));
                return;
            }

            await filesApi.pullFile(uuidShort, '/plugins', file.url, file.filename);
            toast.success(t('serverSoftware.installStarted', { name: project.title }));
            await loadInstalled(true);
        } catch {
            toast.error(t('serverSoftware.installFailed'));
        } finally {
            setInstallingId(null);
        }
    };

    const removePlugin = async () => {
        if (!removeTarget || !canRemove) return;
        setRemoving(true);
        try {
            await filesApi.deleteFiles(uuidShort, '/plugins', [removeTarget.name]);
            toast.success(t('serverSoftware.removeSuccess', { name: removeTarget.name }));
            setRemoveTarget(null);
            await loadInstalled(true);
        } catch {
            toast.error(t('serverSoftware.removeFailed'));
        } finally {
            setRemoving(false);
        }
    };

    if (permissionsLoading) {
        return <div className='flex min-h-64 items-center justify-center'><Loader2 className='text-muted-foreground h-6 w-6 animate-spin' /></div>;
    }

    if (!canReadFiles) {
        return (
            <EmptyState
                title={t('serverSoftware.noReadPermission')}
                description={t('serverSoftware.noReadPermissionDescription')}
                icon={Package}
            />
        );
    }

    return (
        <div className='space-y-6'>
            <ServerPageHeader
                title={t('serverSoftware.title')}
                description={t('serverSoftware.description')}
                actions={
                    <Button variant='outline' size='sm' onClick={() => void loadInstalled(true)} disabled={refreshing}>
                        {refreshing ? <Loader2 className='mr-2 h-4 w-4 animate-spin' /> : <RefreshCw className='mr-2 h-4 w-4' />}
                        {t('common.refresh')}
                    </Button>
                }
            />

            <section className='fp-surface rounded-lg border p-5'>
                <div className='mb-4 flex flex-wrap items-start justify-between gap-3'>
                    <div>
                        <h2 className='text-sm font-semibold'>{t('serverSoftware.catalogTitle')}</h2>
                        <p className='text-muted-foreground mt-1 text-xs'>{t('serverSoftware.catalogDescription')}</p>
                    </div>
                    <span className='rounded-md border px-2.5 py-1 text-xs font-medium'>Modrinth</span>
                </div>
                <form onSubmit={(event) => void searchProjects(event)} className='flex flex-col gap-2 sm:flex-row'>
                    <Input
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={t('serverSoftware.searchPlaceholder')}
                        aria-label={t('serverSoftware.searchPlaceholder')}
                        className='flex-1'
                    />
                    <Input
                        value={gameVersion}
                        onChange={(event) => setGameVersion(event.target.value)}
                        placeholder={t('serverSoftware.minecraftVersionPlaceholder')}
                        aria-label={t('serverSoftware.minecraftVersion')}
                        className='sm:max-w-44'
                        maxLength={16}
                    />
                    <Button type='submit' loading={searching} disabled={searching}>
                        <Search className='mr-2 h-4 w-4' />
                        {t('serverSoftware.search')}
                    </Button>
                </form>
                <p className='text-muted-foreground mt-2 text-xs'>{t('serverSoftware.installRequiresVersion')}</p>

                {searchError ? (
                    <p className='text-destructive mt-4 text-sm'>{t('serverSoftware.searchFailed')}</p>
                ) : results.length > 0 ? (
                    <div className='mt-4 divide-y'>
                        {results.map((project) => (
                            <article key={project.project_id} className='flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between'>
                                <div className='min-w-0 flex-1'>
                                    <div className='flex flex-wrap items-center gap-2'>
                                        <h3 className='truncate text-sm font-semibold'>{project.title}</h3>
                                        <span className='text-muted-foreground text-xs'>by {project.author}</span>
                                    </div>
                                    <p className='text-muted-foreground mt-1 line-clamp-2 text-xs'>{project.description}</p>
                                    <div className='text-muted-foreground mt-2 flex flex-wrap items-center gap-3 text-[11px]'>
                                        <span>{t('serverSoftware.downloads', { count: project.downloads.toLocaleString() })}</span>
                                        <a
                                            href={`https://modrinth.com/plugin/${encodeURIComponent(project.slug)}`}
                                            target='_blank'
                                            rel='noreferrer'
                                            className='inline-flex items-center gap-1 hover:text-foreground'
                                        >
                                            {t('serverSoftware.projectPage')} <ExternalLink className='h-3 w-3' />
                                        </a>
                                    </div>
                                </div>
                                <Button
                                    size='sm'
                                    onClick={() => void installProject(project)}
                                    disabled={!canInstall || installingId !== null || !validGameVersion}
                                    loading={installingId === project.project_id}
                                >
                                    <Download className='mr-2 h-4 w-4' />
                                    {t('serverSoftware.install')}
                                </Button>
                            </article>
                        ))}
                    </div>
                ) : query.trim() && !searching ? (
                    <EmptyState title={t('serverSoftware.noResults')} description={t('serverSoftware.noResultsDescription')} icon={Search} className='mt-4' />
                ) : null}
                <p className='text-muted-foreground mt-4 text-xs'>{t('serverSoftware.providerNotice')}</p>
            </section>

            <section className='fp-surface rounded-lg border p-5'>
                <div className='mb-4 flex items-center justify-between gap-3'>
                    <div>
                        <h2 className='text-sm font-semibold'>{t('serverSoftware.installedTitle')}</h2>
                        <p className='text-muted-foreground mt-1 text-xs'>{t('serverSoftware.installedDescription')}</p>
                    </div>
                    <span className='text-muted-foreground text-xs tabular-nums'>{installedJars.length}</span>
                </div>
                {installedLoading ? (
                    <div className='flex min-h-28 items-center justify-center'><Loader2 className='text-muted-foreground h-5 w-5 animate-spin' /></div>
                ) : installedJars.length === 0 ? (
                    <EmptyState title={t('serverSoftware.noInstalled')} description={t('serverSoftware.noInstalledDescription')} icon={Package} />
                ) : (
                    <div className='divide-y'>
                        {installedJars.map((plugin) => (
                            <div key={plugin.name} className='flex items-center justify-between gap-3 py-3'>
                                <div className='flex min-w-0 items-center gap-3'>
                                    <Package className='text-muted-foreground h-4 w-4 shrink-0' />
                                    <span className='truncate text-sm font-medium'>{plugin.name}</span>
                                </div>
                                <Button
                                    variant='destructive'
                                    size='sm'
                                    onClick={() => setRemoveTarget(plugin)}
                                    disabled={!canRemove}
                                >
                                    <Trash2 className='mr-1.5 h-3.5 w-3.5' />
                                    {t('serverSoftware.remove')}
                                </Button>
                            </div>
                        ))}
                    </div>
                )}
                <p className='text-muted-foreground mt-3 text-xs'>{t('serverSoftware.restartRequired')}</p>
            </section>

            <ConfirmDialog
                open={removeTarget !== null}
                onOpenChange={(open) => { if (!open && !removing) setRemoveTarget(null); }}
                title={t('serverSoftware.removeConfirmTitle')}
                description={t('serverSoftware.removeConfirmDescription', { name: removeTarget?.name ?? '' })}
                confirmLabel={t('serverSoftware.remove')}
                cancelLabel={t('common.cancel')}
                onConfirm={removePlugin}
                loading={removing}
            />
        </div>
    );
}
