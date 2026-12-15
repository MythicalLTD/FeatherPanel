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

import { useState, useEffect, use } from 'react';
import axios from 'axios';
import { ArrowLeft, BookOpen, ChevronRight, Pin, Search, X } from 'lucide-react';
import Link from 'next/link';
import Image from 'next/image';
import { usePathname } from 'next/navigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { cn } from '@/lib/utils';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { ListPagination } from '@/components/featherui/ListPagination';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { markdownExcerpt, readingMinutes } from '@/lib/knowledgebase';

interface Category {
    id: number;
    name: string;
    slug: string;
    icon: string;
    description?: string;
}

interface Article {
    id: number;
    title: string;
    slug: string;
    icon?: string | null;
    content: string;
    pinned: 'true' | 'false';
    created_at: string;
    updated_at: string;
    published_at?: string | null;
}

interface Pagination {
    current_page: number;
    total_pages: number;
    has_next: boolean;
    has_prev: boolean;
    total: number;
}

export default function CategoryArticlesPage({ params }: { params: Promise<{ id: string }> }) {
    const { id } = use(params);
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const pathname = usePathname();
    const isPublicKnowledgebasePage = pathname.startsWith('/knowledgebase');
    const knowledgebaseBasePath = isPublicKnowledgebasePage ? '/knowledgebase' : '/dashboard/knowledgebase';
    const [category, setCategory] = useState<Category | null>(null);
    const [articles, setArticles] = useState<Article[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [reloadKey, setReloadKey] = useState(0);
    const [currentPage, setCurrentPage] = useState(1);
    const [pagination, setPagination] = useState<Pagination | null>(null);
    const [query, setQuery] = useState('');
    const [search, setSearch] = useState('');

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-knowledgebase-category');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setSearch(query.trim());
            setCurrentPage(1);
        }, 300);
        return () => clearTimeout(timer);
    }, [query]);

    useEffect(() => {
        const fetchArticles = async () => {
            setLoading(true);
            try {
                const { data } = await axios.get(`/api/knowledgebase/categories/${id}/articles`, {
                    params: { page: currentPage, limit: 15, search: search || undefined },
                });
                setLoadError(null);
                setCategory(data.data.category);
                const list: Article[] = data.data.articles || [];
                // Pinned articles first; the API keeps its own order inside each group.
                setArticles([...list.filter((a) => a.pinned === 'true'), ...list.filter((a) => a.pinned !== 'true')]);
                setPagination({
                    current_page: data.data.pagination.current_page,
                    total_pages: data.data.pagination.total_pages,
                    has_next: data.data.pagination.has_next,
                    has_prev: data.data.pagination.has_prev,
                    total: data.data.pagination.total ?? data.data.pagination.total_records ?? list.length,
                });
            } catch (err) {
                console.error('Failed to fetch articles:', err);
                setLoadError(getApiErrorMessage(err, t, 'dashboard.knowledgebase.categoryLoadFailed'));
            } finally {
                setLoading(false);
            }
        };
        fetchArticles();
    }, [id, currentPage, search, reloadKey, t]);

    if (loading && !category) {
        return (
            <div className='flex h-[50vh] items-center justify-center'>
                <div className='text-muted-foreground flex items-center gap-3'>
                    <div className='border-primary h-6 w-6 animate-spin rounded-full border-2 border-t-transparent' />
                    <span>{t('dashboard.knowledgebase.loadingArticles')}</span>
                </div>
            </div>
        );
    }

    if (!category) {
        return loadError ? <ErrorState message={loadError} onRetry={() => setReloadKey((k) => k + 1)} /> : null;
    }

    return (
        <div
            className={cn(
                'space-y-6',
                isPublicKnowledgebasePage && 'mx-auto w-full max-w-7xl px-4 pt-8 pb-12 md:px-8 md:pt-10',
            )}
        >
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-category', 'top-of-page')} />

            <nav aria-label={t('dashboard.knowledgebase.title')} className='text-muted-foreground text-sm'>
                <Link
                    href={knowledgebaseBasePath}
                    className='hover:text-foreground inline-flex items-center gap-1.5 transition-colors'
                >
                    <ArrowLeft className='h-3.5 w-3.5' />
                    {t('dashboard.knowledgebase.title')}
                </Link>
            </nav>

            <header className='flex flex-col gap-4 sm:flex-row sm:items-end'>
                <div className='flex min-w-0 flex-1 items-start gap-4'>
                    <span className='border-border/70 text-muted-foreground flex h-12 w-12 shrink-0 items-center justify-center rounded-lg border'>
                        {category.icon ? (
                            <span className='relative h-6 w-6 overflow-hidden rounded-sm'>
                                <Image src={category.icon} fill unoptimized alt='' className='object-cover' />
                            </span>
                        ) : (
                            <BookOpen className='h-5 w-5' />
                        )}
                    </span>
                    <div className='min-w-0'>
                        <h1 className='text-xl font-semibold tracking-tight sm:text-2xl'>{category.name}</h1>
                        {category.description && (
                            <p className='text-muted-foreground mt-1 text-sm'>{category.description}</p>
                        )}
                        {pagination && (
                            <p className='text-muted-foreground mt-1 text-xs'>
                                {t('dashboard.knowledgebase.article_count', { count: String(pagination.total) })}
                            </p>
                        )}
                    </div>
                </div>
                <div className='relative w-full sm:w-72'>
                    <Search className='text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                    <input
                        type='search'
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('dashboard.knowledgebase.search_category')}
                        aria-label={t('dashboard.knowledgebase.search_category')}
                        className='fp-surface-field placeholder:text-muted-foreground/70 focus:border-primary/50 focus:ring-primary/15 h-10 w-full rounded-lg border pr-9 pl-9 text-sm transition-colors outline-none focus:ring-2 [&::-webkit-search-cancel-button]:hidden'
                    />
                    {query && (
                        <button
                            type='button'
                            onClick={() => setQuery('')}
                            aria-label={t('common.clear')}
                            className='text-muted-foreground hover:text-foreground absolute top-1/2 right-2.5 -translate-y-1/2 rounded p-0.5'
                        >
                            <X className='h-3.5 w-3.5' />
                        </button>
                    )}
                </div>
            </header>
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-category', 'after-header')} />

            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-category', 'before-articles-list')} />
            {articles.length === 0 ? (
                search ? (
                    <div className='fp-surface text-muted-foreground rounded-lg border px-4 py-8 text-center text-sm'>
                        {t('dashboard.knowledgebase.no_results')}
                    </div>
                ) : (
                    <EmptyState
                        icon={BookOpen}
                        title={t('dashboard.knowledgebase.noArticles')}
                        description={t('dashboard.knowledgebase.no_articles_desc')}
                    />
                )
            ) : (
                <ul
                    className={cn(
                        'fp-surface divide-border/60 divide-y overflow-hidden rounded-lg border transition-opacity',
                        loading && 'opacity-60',
                    )}
                >
                    {articles.map((article) => {
                        const excerpt = markdownExcerpt(article.content, 180);
                        const isPinned = article.pinned === 'true';
                        return (
                            <li key={article.id}>
                                <Link
                                    href={`${knowledgebaseBasePath}/article/${article.id}`}
                                    className='group hover:bg-foreground/[0.03] focus-visible:ring-ring flex items-start gap-4 px-4 py-4 transition-colors focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset sm:px-5'
                                >
                                    <div className='min-w-0 flex-1'>
                                        <div className='flex min-w-0 items-center gap-2'>
                                            {isPinned && (
                                                <Pin
                                                    className='text-muted-foreground h-3.5 w-3.5 shrink-0'
                                                    aria-label={t('dashboard.knowledgebase.pinned')}
                                                />
                                            )}
                                            <h2 className='truncate text-sm font-semibold sm:text-[0.95rem]'>
                                                {article.title}
                                            </h2>
                                        </div>
                                        {excerpt && (
                                            <p className='text-muted-foreground mt-1 line-clamp-2 text-sm'>{excerpt}</p>
                                        )}
                                        <p className='text-muted-foreground mt-2 flex flex-wrap items-center gap-x-2 text-xs'>
                                            <span title={formatDateTimeInTz(article.updated_at, dateOpts)}>
                                                {t('dashboard.knowledgebase.updated', {
                                                    time: formatRelativeTime(article.updated_at, dateOpts),
                                                })}
                                            </span>
                                            <span aria-hidden>·</span>
                                            <span>
                                                {t('dashboard.knowledgebase.read_time', {
                                                    count: String(readingMinutes(article.content)),
                                                })}
                                            </span>
                                        </p>
                                    </div>
                                    <ChevronRight className='text-muted-foreground group-hover:text-foreground mt-1 h-4 w-4 shrink-0 transition-colors' />
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            )}
            {pagination && pagination.total_pages > 1 && (
                <ListPagination
                    page={currentPage}
                    totalPages={pagination.total_pages}
                    onPageChange={(next) => setCurrentPage(next)}
                />
            )}
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-category', 'after-articles-list')} />
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-category', 'bottom-of-page')} />
        </div>
    );
}
