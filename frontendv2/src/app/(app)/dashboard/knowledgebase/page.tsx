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

import { useState, useEffect, useMemo } from 'react';
import axios from 'axios';
import { BookOpen, ChevronRight, LifeBuoy, Pin, Search, X } from 'lucide-react';
import Link from 'next/link';
import Image from 'next/image';
import { usePathname } from 'next/navigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { cn, isEnabled } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { markdownExcerpt, readingMinutes } from '@/lib/knowledgebase';

interface Category {
    id: number;
    name: string;
    slug: string;
    icon: string;
    description?: string;
    position: number;
}

interface ArticleSummary {
    id: number;
    title: string;
    content?: string;
    category_id: number;
    icon?: string | null;
}

function CategoryIcon({ icon, className }: { icon?: string | null; className?: string }) {
    return (
        <span
            className={cn(
                'border-border/70 text-muted-foreground flex shrink-0 items-center justify-center rounded-lg border',
                className,
            )}
        >
            {icon ? (
                <span className='relative h-5 w-5 overflow-hidden rounded-sm'>
                    <Image src={icon} fill unoptimized alt='' className='object-cover' />
                </span>
            ) : (
                <BookOpen className='h-4 w-4' />
            )}
        </span>
    );
}

export default function KnowledgeBasePage() {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const pathname = usePathname();
    const isPublicKnowledgebasePage = pathname.startsWith('/knowledgebase');
    const knowledgebaseBasePath = isPublicKnowledgebasePage ? '/knowledgebase' : '/dashboard/knowledgebase';
    const ticketsEnabled = !isPublicKnowledgebasePage && isEnabled(settings?.ticket_system_enabled);
    const [categories, setCategories] = useState<Category[]>([]);
    const [pinned, setPinned] = useState<ArticleSummary[]>([]);
    const [loading, setLoading] = useState(true);
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<ArticleSummary[] | null>(null);
    const [searching, setSearching] = useState(false);

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-knowledgebase');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const fetchCategories = async () => {
            try {
                const [catRes, pinnedRes] = await Promise.all([
                    axios.get('/api/knowledgebase/categories', { params: { page: 1, limit: 100 } }),
                    axios.get('/api/knowledgebase/articles', { params: { pinned: true, limit: 6 } }).catch(() => null),
                ]);
                const fetched = (catRes.data.data?.categories || []).sort((a: Category, b: Category) => {
                    if (a.position !== b.position) return a.position - b.position;
                    return a.name.localeCompare(b.name);
                });
                setCategories(fetched);
                setPinned(pinnedRes?.data?.data?.articles || []);
            } catch (err) {
                console.error('Failed to fetch categories:', err);
            } finally {
                setLoading(false);
            }
        };
        fetchCategories();
    }, []);

    const trimmed = query.trim();
    useEffect(() => {
        if (trimmed.length < 2) {
            setResults(null);
            setSearching(false);
            return;
        }
        setSearching(true);
        const controller = new AbortController();
        const timer = setTimeout(() => {
            axios
                .get('/api/knowledgebase/articles', {
                    params: { search: trimmed, limit: 10 },
                    signal: controller.signal,
                })
                .then(({ data }) => setResults(data?.data?.articles || []))
                .catch((err) => {
                    if (!axios.isCancel(err)) setResults([]);
                })
                .finally(() => {
                    if (!controller.signal.aborted) setSearching(false);
                });
        }, 300);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [trimmed]);

    const categoryById = useMemo(() => new Map(categories.map((c) => [c.id, c])), [categories]);

    if (loading) {
        return (
            <div className='flex h-[50vh] items-center justify-center'>
                <div className='text-muted-foreground flex items-center gap-3'>
                    <div className='border-muted-foreground/40 h-4 w-4 animate-spin rounded-full border-2 border-t-transparent' />
                    <span>{t('dashboard.knowledgebase.loading')}</span>
                </div>
            </div>
        );
    }

    const articleRow = (article: ArticleSummary) => {
        const category = categoryById.get(article.category_id);
        const excerpt = markdownExcerpt(article.content, 150);
        return (
            <li key={article.id}>
                <Link
                    href={`${knowledgebaseBasePath}/article/${article.id}`}
                    className='group hover:bg-foreground/[0.03] focus-visible:ring-ring flex items-start gap-3 px-4 py-3.5 transition-colors focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset'
                >
                    <CategoryIcon icon={article.icon || category?.icon} className='mt-0.5 h-9 w-9' />
                    <div className='min-w-0 flex-1'>
                        <p className='truncate text-sm font-medium'>{article.title}</p>
                        {excerpt && <p className='text-muted-foreground mt-0.5 line-clamp-1 text-sm'>{excerpt}</p>}
                        {category && <p className='text-muted-foreground mt-1 text-xs'>{category.name}</p>}
                    </div>
                    <ChevronRight className='text-muted-foreground group-hover:text-foreground mt-2 h-4 w-4 shrink-0 transition-colors' />
                </Link>
            </li>
        );
    };

    return (
        <div
            className={cn(
                'space-y-8',
                isPublicKnowledgebasePage && 'mx-auto w-full max-w-7xl px-4 pt-8 pb-12 md:px-8 md:pt-10',
            )}
        >
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'top-of-page')} />

            <header className='fp-surface rounded-lg border px-5 py-8 sm:px-8 sm:py-10'>
                {isPublicKnowledgebasePage && (
                    <div className='mb-4 flex flex-wrap items-center gap-2'>
                        <Badge className='bg-primary/15 text-muted-foreground border-primary/20 border text-xs font-medium'>
                            {t('public_portal.badges.public')}
                        </Badge>
                        <Badge className='border border-amber-500/25 bg-amber-500/10 text-xs font-medium text-amber-700 dark:text-amber-400'>
                            {t('public_portal.badges.docs')}
                        </Badge>
                    </div>
                )}
                <h1 className='text-2xl font-semibold tracking-tight sm:text-3xl'>
                    {t('dashboard.knowledgebase.title')}
                </h1>
                <p className='text-muted-foreground mt-2 max-w-xl text-sm sm:text-base'>
                    {t('dashboard.knowledgebase.hero_desc')}
                </p>
                <div className='relative mt-6 max-w-2xl'>
                    <Search className='text-muted-foreground pointer-events-none absolute top-1/2 left-4 h-4 w-4 -translate-y-1/2' />
                    <input
                        type='search'
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('dashboard.knowledgebase.search_placeholder')}
                        aria-label={t('dashboard.knowledgebase.search_placeholder')}
                        className='fp-surface-field placeholder:text-muted-foreground/70 focus:border-primary/50 focus:ring-primary/15 h-12 w-full rounded-xl border pr-11 pl-11 text-base transition-colors outline-none focus:ring-2 [&::-webkit-search-cancel-button]:hidden'
                    />
                    {query && (
                        <button
                            type='button'
                            onClick={() => setQuery('')}
                            aria-label={t('common.clear')}
                            className='text-muted-foreground hover:text-foreground hover:bg-foreground/[0.06] absolute top-1/2 right-3 -translate-y-1/2 rounded-md p-1'
                        >
                            <X className='h-4 w-4' />
                        </button>
                    )}
                </div>
            </header>
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'after-header')} />

            {trimmed.length >= 2 ? (
                <section className='space-y-3' aria-live='polite'>
                    <h2 className='text-sm font-medium'>
                        {searching
                            ? t('dashboard.knowledgebase.searching')
                            : t('dashboard.knowledgebase.results_for', {
                                  count: String(results?.length ?? 0),
                                  query: trimmed,
                              })}
                    </h2>
                    {!searching && results && results.length === 0 ? (
                        <div className='fp-surface text-muted-foreground rounded-lg border px-4 py-8 text-center text-sm'>
                            {t('dashboard.knowledgebase.no_results')}
                        </div>
                    ) : (
                        <ul
                            className={cn(
                                'fp-surface divide-border/60 divide-y overflow-hidden rounded-lg border transition-opacity',
                                searching && 'opacity-60',
                            )}
                        >
                            {(results ?? []).map(articleRow)}
                        </ul>
                    )}
                </section>
            ) : (
                <>
                    {pinned.length > 0 && (
                        <section className='space-y-3'>
                            <h2 className='text-sm font-medium'>{t('dashboard.knowledgebase.popular')}</h2>
                            <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-3'>
                                {pinned.map((article) => {
                                    const category = categoryById.get(article.category_id);
                                    return (
                                        <Link
                                            key={article.id}
                                            href={`${knowledgebaseBasePath}/article/${article.id}`}
                                            className='fp-surface group hover:border-foreground/20 focus-visible:ring-ring flex flex-col rounded-lg border p-4 transition-colors focus-visible:ring-2 focus-visible:outline-none'
                                        >
                                            <span className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                                <Pin className='h-3 w-3' />
                                                {category?.name ?? t('dashboard.knowledgebase.pinned')}
                                            </span>
                                            <span className='mt-2 line-clamp-2 text-sm font-semibold'>
                                                {article.title}
                                            </span>
                                            <span className='text-muted-foreground mt-1 line-clamp-2 flex-1 text-sm'>
                                                {markdownExcerpt(article.content, 140)}
                                            </span>
                                            <span className='text-muted-foreground mt-3 text-xs'>
                                                {t('dashboard.knowledgebase.read_time', {
                                                    count: String(readingMinutes(article.content)),
                                                })}
                                            </span>
                                        </Link>
                                    );
                                })}
                            </div>
                        </section>
                    )}

                    <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'before-categories-list')} />
                    <section className='space-y-3'>
                        <h2 className='text-sm font-medium'>{t('dashboard.knowledgebase.browseByCategory')}</h2>
                        {categories.length === 0 ? (
                            <EmptyState
                                icon={BookOpen}
                                title={t('dashboard.knowledgebase.noCategories')}
                                description={t('dashboard.knowledgebase.no_categories_desc')}
                            />
                        ) : (
                            <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-3'>
                                {categories.map((cat) => (
                                    <Link
                                        key={cat.id}
                                        href={`${knowledgebaseBasePath}/category/${cat.id}`}
                                        className='fp-surface group hover:border-foreground/20 focus-visible:ring-ring flex items-start gap-3 rounded-lg border p-4 transition-colors focus-visible:ring-2 focus-visible:outline-none'
                                    >
                                        <CategoryIcon icon={cat.icon} className='h-10 w-10' />
                                        <span className='min-w-0 flex-1'>
                                            <span className='block truncate text-sm font-semibold'>{cat.name}</span>
                                            {cat.description && (
                                                <span className='text-muted-foreground mt-0.5 line-clamp-2 block text-sm'>
                                                    {cat.description}
                                                </span>
                                            )}
                                        </span>
                                        <ChevronRight className='text-muted-foreground group-hover:text-foreground mt-0.5 h-4 w-4 shrink-0 transition-colors' />
                                    </Link>
                                ))}
                            </div>
                        )}
                    </section>
                    <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'after-categories-list')} />
                </>
            )}

            {ticketsEnabled && (
                <section className='fp-surface flex flex-col gap-4 rounded-lg border p-4 sm:flex-row sm:items-center sm:p-5'>
                    <span className='border-border/70 text-muted-foreground flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border'>
                        <LifeBuoy className='h-5 w-5' />
                    </span>
                    <div className='min-w-0 flex-1'>
                        <p className='text-sm font-semibold'>{t('dashboard.knowledgebase.cta_title')}</p>
                        <p className='text-muted-foreground text-sm'>{t('dashboard.knowledgebase.cta_desc')}</p>
                    </div>
                    <Button asChild variant='outline'>
                        <Link href='/dashboard/tickets/create'>{t('dashboard.knowledgebase.cta_button')}</Link>
                    </Button>
                </section>
            )}
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'bottom-of-page')} />
        </div>
    );
}
