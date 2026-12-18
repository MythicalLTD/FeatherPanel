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

import { useCallback, useEffect, useMemo, useState } from 'react';
import { ChevronRight, Code2, Download, ExternalLink, FileText, Search } from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ErrorState } from '@/components/featherui/ErrorState';
import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { getSourceCodeUrl } from '@/lib/configured-links';
import { FEATHERPANEL_REPO_URL } from '@/lib/premium-links';
import { cn } from '@/lib/utils';

const LICENSE_URL = 'https://www.gnu.org/licenses/agpl-3.0.html';
// Written by `pnpm licenses:generate` (scripts/generate-open-source-licenses.mjs).
const DATA_URL = '/open-source.json';
const TEXTS_URL = '/open-source-texts.json';
const NOTICES_URL = '/third-party-notices.txt';
const PAGE_SIZE = 60;

interface NoticePackage {
    name: string;
    version: string;
    license: string;
    url: string;
    /** Index into the license texts file. */
    text: number;
}

interface NoticeData {
    generatedAt: string;
    packages: NoticePackage[];
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <div className='min-w-0'>
            <dt className='text-muted-foreground text-xs'>{label}</dt>
            <dd className='text-foreground mt-0.5 truncate text-sm font-medium'>{children}</dd>
        </div>
    );
}

function FilterChip({
    active,
    onClick,
    children,
}: {
    active: boolean;
    onClick: () => void;
    children: React.ReactNode;
}) {
    return (
        <button
            type='button'
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'h-7 rounded-md border px-2.5 text-xs font-medium transition-colors',
                active
                    ? 'border-foreground/20 bg-foreground/[0.08] text-foreground'
                    : 'text-muted-foreground hover:text-foreground border-transparent',
            )}
        >
            {children}
        </button>
    );
}

export default function OpenSourcePage() {
    const { t } = useTranslation();
    const { settings, core } = useSettings();
    const [data, setData] = useState<NoticeData | null>(null);
    const [failed, setFailed] = useState(false);
    const [texts, setTexts] = useState<string[] | null>(null);
    const [textsFailed, setTextsFailed] = useState(false);
    const [query, setQuery] = useState('');
    const [license, setLicense] = useState<string | null>(null);
    const [open, setOpen] = useState<string | null>(null);
    const [shown, setShown] = useState(PAGE_SIZE);

    const load = useCallback(() => {
        setFailed(false);
        fetch(DATA_URL)
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
            .then((json: NoticeData) => setData(json))
            .catch(() => setFailed(true));
    }, []);

    useEffect(() => {
        load();
    }, [load]);

    // License texts are most of the weight, so they load the first time someone opens one.
    const loadTexts = useCallback(() => {
        if (texts) return;
        setTextsFailed(false);
        fetch(TEXTS_URL)
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
            .then((json: string[]) => setTexts(json))
            .catch(() => setTextsFailed(true));
    }, [texts]);

    const appName = settings?.app_name || 'FeatherPanel';
    const version = (core?.version || settings?.app_version || '').replace(/^v/i, '');
    const sourceUrl = getSourceCodeUrl(settings);
    const isFork = sourceUrl !== FEATHERPANEL_REPO_URL;

    const licenseCounts = useMemo(() => {
        const counts = new Map<string, number>();
        for (const pkg of data?.packages ?? []) counts.set(pkg.license, (counts.get(pkg.license) ?? 0) + 1);
        return [...counts.entries()].sort((a, b) => b[1] - a[1]);
    }, [data]);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return (data?.packages ?? []).filter(
            (pkg) => (license === null || pkg.license === license) && (q === '' || pkg.name.toLowerCase().includes(q)),
        );
    }, [data, query, license]);

    // A new filter starts the list from the top again.
    useEffect(() => {
        setShown(PAGE_SIZE);
    }, [query, license]);

    const toggle = (key: string) => {
        loadTexts();
        setOpen((current) => (current === key ? null : key));
    };

    return (
        <div className='w-full space-y-6 pb-10'>
            <PageHeader title={t('openSource.title')} description={t('openSource.subtitle')} />

            {/* The AGPL-3.0 source offer (section 13). */}
            <PageCard
                title={t('openSource.license.title', { name: appName })}
                description={t('openSource.license.description')}
            >
                <div className='space-y-5'>
                    <dl className='grid grid-cols-2 gap-4 sm:grid-cols-4'>
                        <Fact label={t('openSource.license.software')}>FeatherPanel</Fact>
                        <Fact label={t('openSource.license.version')}>{version ? `v${version}` : '—'}</Fact>
                        <Fact label={t('openSource.license.licenseLabel')}>AGPL-3.0-or-later</Fact>
                        <Fact label={t('openSource.license.copyright')}>MythicalSystems Studios</Fact>
                    </dl>

                    <div className='fp-surface-inset space-y-2 rounded-lg border p-4'>
                        <p className='text-foreground text-sm font-medium'>{t('openSource.license.rightsTitle')}</p>
                        <ul className='text-muted-foreground list-disc space-y-1 pl-5 text-sm leading-relaxed'>
                            <li>{t('openSource.license.rightUse')}</li>
                            <li>{t('openSource.license.rightStudy')}</li>
                            <li>{t('openSource.license.rightShare')}</li>
                            <li>{t('openSource.license.rightNetwork')}</li>
                        </ul>
                    </div>

                    {isFork && (
                        <p className='text-muted-foreground text-xs'>
                            {t('openSource.license.forkNote', { name: appName })}
                        </p>
                    )}

                    <div className='flex flex-wrap gap-2'>
                        <Button asChild>
                            <a href={sourceUrl} target='_blank' rel='noopener noreferrer'>
                                <Code2 className='mr-2 h-4 w-4' aria-hidden />
                                {t('openSource.license.viewSource')}
                            </a>
                        </Button>
                        <Button asChild variant='outline'>
                            <a href={LICENSE_URL} target='_blank' rel='noopener noreferrer'>
                                <FileText className='mr-2 h-4 w-4' aria-hidden />
                                {t('openSource.license.readLicense')}
                            </a>
                        </Button>
                    </div>
                </div>
            </PageCard>

            {/* Notices the licenses of the bundled browser code require. */}
            <PageCard
                title={t('openSource.notices.title')}
                description={t('openSource.notices.description')}
                action={
                    <Button asChild variant='outline' size='sm'>
                        <a href={NOTICES_URL} target='_blank' rel='noopener noreferrer'>
                            <Download className='mr-2 h-4 w-4' aria-hidden />
                            {t('openSource.notices.download')}
                        </a>
                    </Button>
                }
            >
                {failed ? (
                    <ErrorState title={t('openSource.notices.loadFailed')} onRetry={load} />
                ) : (
                    <div className='space-y-4'>
                        {licenseCounts.length > 0 && (
                            <div
                                className='flex flex-wrap gap-1.5'
                                role='group'
                                aria-label={t('openSource.notices.licenseFilter')}
                            >
                                <FilterChip active={license === null} onClick={() => setLicense(null)}>
                                    {t('openSource.notices.allLicenses')}
                                </FilterChip>
                                {licenseCounts.map(([name, count]) => (
                                    <FilterChip
                                        key={name}
                                        active={license === name}
                                        onClick={() => setLicense(license === name ? null : name)}
                                    >
                                        {name} <span className='text-muted-foreground ml-1 tabular-nums'>{count}</span>
                                    </FilterChip>
                                ))}
                            </div>
                        )}

                        <div className='relative'>
                            <Search
                                className='text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2'
                                aria-hidden
                            />
                            <Input
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t('openSource.notices.search')}
                                aria-label={t('openSource.notices.search')}
                                className='pl-9'
                            />
                        </div>

                        <div className='overflow-hidden rounded-lg border border-[var(--fp-surface-border)]'>
                            {!data ? (
                                <ul aria-busy='true'>
                                    {Array.from({ length: 6 }, (_, i) => (
                                        <li
                                            key={i}
                                            className='border-border/50 flex items-center gap-4 border-b px-4 py-3 last:border-b-0'
                                        >
                                            <span className='bg-muted/50 h-3.5 w-40 animate-pulse rounded' />
                                            <span className='bg-muted/40 ml-auto h-3.5 w-16 animate-pulse rounded' />
                                        </li>
                                    ))}
                                </ul>
                            ) : filtered.length === 0 ? (
                                <p className='text-muted-foreground px-4 py-8 text-center text-sm'>
                                    {t('openSource.notices.noMatch')}
                                </p>
                            ) : (
                                <ul>
                                    {filtered.slice(0, shown).map((pkg) => {
                                        const key = `${pkg.name}@${pkg.version}`;
                                        const expanded = open === key;
                                        return (
                                            <li key={key} className='border-border/50 border-b last:border-b-0'>
                                                <div className='flex items-center gap-2 pr-3'>
                                                    <button
                                                        type='button'
                                                        aria-expanded={expanded}
                                                        onClick={() => toggle(key)}
                                                        className='hover:bg-muted/30 flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2.5 text-left transition-colors'
                                                    >
                                                        <ChevronRight
                                                            className={cn(
                                                                'text-muted-foreground h-3.5 w-3.5 shrink-0 transition-transform',
                                                                expanded && 'rotate-90',
                                                            )}
                                                            aria-hidden
                                                        />
                                                        <span className='text-foreground min-w-0 truncate font-mono text-[13px]'>
                                                            {pkg.name}
                                                        </span>
                                                        <span className='text-muted-foreground font-mono text-xs'>
                                                            {pkg.version}
                                                        </span>
                                                        <span className='text-foreground/80 bg-foreground/[0.06] ml-auto rounded px-2 py-0.5 text-xs font-medium'>
                                                            {pkg.license}
                                                        </span>
                                                    </button>
                                                    <a
                                                        href={pkg.url}
                                                        target='_blank'
                                                        rel='noopener noreferrer'
                                                        aria-label={t('openSource.notices.openProject', {
                                                            name: pkg.name,
                                                        })}
                                                        className='text-muted-foreground hover:text-foreground flex h-8 w-8 shrink-0 items-center justify-center rounded-md transition-colors'
                                                    >
                                                        <ExternalLink className='h-3.5 w-3.5' aria-hidden />
                                                    </a>
                                                </div>
                                                {expanded && (
                                                    <div className='px-4 pb-4'>
                                                        {texts ? (
                                                            <pre className='fp-surface-inset text-muted-foreground max-h-80 overflow-auto rounded-md border p-3 font-mono text-xs leading-relaxed whitespace-pre-wrap'>
                                                                {texts[pkg.text]}
                                                            </pre>
                                                        ) : textsFailed ? (
                                                            <ErrorState
                                                                title={t('openSource.notices.textFailed')}
                                                                onRetry={loadTexts}
                                                            />
                                                        ) : (
                                                            <div className='bg-muted/40 h-24 animate-pulse rounded-md' />
                                                        )}
                                                    </div>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </div>

                        {data && (
                            <div className='flex flex-wrap items-center justify-between gap-3'>
                                <p className='text-muted-foreground text-xs'>
                                    {t('openSource.notices.showing', {
                                        shown: String(Math.min(shown, filtered.length)),
                                        total: String(filtered.length),
                                    })}{' '}
                                    · {t('openSource.notices.generated', { date: data.generatedAt })}
                                </p>
                                {shown < filtered.length && (
                                    <Button variant='outline' size='sm' onClick={() => setShown((n) => n + PAGE_SIZE)}>
                                        {t('openSource.notices.showMore')}
                                    </Button>
                                )}
                            </div>
                        )}

                        <p className='text-muted-foreground text-xs leading-relaxed'>{t('openSource.notices.scope')}</p>
                    </div>
                )}
            </PageCard>
        </div>
    );
}
