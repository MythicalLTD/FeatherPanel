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

import { useState, useEffect, use, useMemo } from 'react';
import axios from 'axios';
import { ArrowLeft, ChevronRight, Download, FileText, LifeBuoy } from 'lucide-react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { cn, isEnabled } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { Button } from '@/components/featherui/Button';
import { ArticleMarkdown } from '@/components/knowledgebase/ArticleMarkdown';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { toast } from 'sonner';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { formatBytes } from '@/lib/format';
import { articleHeadings, readingMinutes } from '@/lib/knowledgebase';

interface Category {
    id: number;
    name: string;
}

interface Attachment {
    id: number;
    file_name: string;
    file_size: number;
    url: string;
}

interface Tag {
    id: number;
    name: string;
}

interface Article {
    id: number;
    title: string;
    content: string;
    category_id: number;
    category?: Category;
    attachments?: Attachment[];
    tags?: Tag[];
    updated_at: string;
}

export default function ArticlePage({ params }: { params: Promise<{ id: string }> }) {
    const { id } = use(params);
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const { settings } = useSettings();
    const pathname = usePathname();
    const isPublicKnowledgebasePage = pathname.startsWith('/knowledgebase');
    const knowledgebaseBasePath = isPublicKnowledgebasePage ? '/knowledgebase' : '/dashboard/knowledgebase';
    const ticketsEnabled = !isPublicKnowledgebasePage && isEnabled(settings?.ticket_system_enabled);
    const [article, setArticle] = useState<Article | null>(null);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState('');

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-knowledgebase-article');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const fetchArticle = async () => {
            setLoading(true);
            setLoadError('');
            try {
                const { data } = await axios.get(`/api/knowledgebase/articles/${id}`);
                setArticle(data.data.article);
            } catch (err) {
                console.error('Failed to fetch article:', err);
                const message = getApiErrorMessage(err, t, 'dashboard.knowledgebase.articleLoadFailed');
                setLoadError(message);
                toast.error(message);
                setArticle(null);
            } finally {
                setLoading(false);
            }
        };
        fetchArticle();
    }, [id, t]);

    const headings = useMemo(() => articleHeadings(article?.content), [article?.content]);

    if (loading) {
        return (
            <div className='flex h-[50vh] items-center justify-center'>
                <div className='text-muted-foreground flex items-center gap-3'>
                    <div className='border-primary h-6 w-6 animate-spin rounded-full border-2 border-t-transparent' />
                    <span>{t('dashboard.knowledgebase.loadingArticle')}</span>
                </div>
            </div>
        );
    }

    if (!article) {
        return (
            <div className='flex h-[50vh] flex-col items-center justify-center gap-3 text-center'>
                <p className='text-muted-foreground'>{loadError || t('dashboard.knowledgebase.articleLoadFailed')}</p>
                <Link href={knowledgebaseBasePath}>
                    <Button variant='secondary'>{t('common.goBack')}</Button>
                </Link>
            </div>
        );
    }

    const hasAside =
        headings.length > 1 || Boolean(article.attachments?.length) || Boolean(article.tags?.length) || ticketsEnabled;

    return (
        <div
            className={cn(
                'mx-auto w-full max-w-6xl space-y-6 pt-2 pb-12',
                isPublicKnowledgebasePage && 'max-w-7xl px-4 pt-8 md:px-8',
            )}
        >
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-article', 'top-of-page')} />

            <nav
                aria-label={t('dashboard.knowledgebase.title')}
                className='text-muted-foreground flex min-w-0 flex-wrap items-center gap-1.5 text-sm'
            >
                <Link href={knowledgebaseBasePath} className='hover:text-foreground transition-colors'>
                    {t('dashboard.knowledgebase.title')}
                </Link>
                {article.category && (
                    <>
                        <ChevronRight className='h-3.5 w-3.5 shrink-0' />
                        <Link
                            href={`${knowledgebaseBasePath}/category/${article.category_id}`}
                            className='hover:text-foreground truncate transition-colors'
                        >
                            {article.category.name}
                        </Link>
                    </>
                )}
            </nav>

            <header className='max-w-3xl'>
                <h1 className='text-2xl font-semibold tracking-tight sm:text-3xl'>{article.title}</h1>
                <p className='text-muted-foreground mt-2 flex flex-wrap items-center gap-x-2 text-sm'>
                    <span title={formatDateTimeInTz(article.updated_at, dateOpts)}>
                        {t('dashboard.knowledgebase.updated', {
                            time: formatRelativeTime(article.updated_at, dateOpts),
                        })}
                    </span>
                    <span aria-hidden>·</span>
                    <span>
                        {t('dashboard.knowledgebase.read_time', { count: String(readingMinutes(article.content)) })}
                    </span>
                </p>
            </header>
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-article', 'after-header')} />

            <div className={cn('grid gap-6', hasAside && 'lg:grid-cols-[minmax(0,1fr)_16rem]')}>
                <div className='min-w-0 space-y-6'>
                    <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-article', 'before-article-content')} />
                    <article className='fp-surface rounded-lg border p-5 sm:p-8'>
                        <ArticleMarkdown content={article.content} />
                    </article>
                    <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-article', 'after-article-content')} />
                </div>

                {hasAside && (
                    <aside className='space-y-4 lg:sticky lg:top-6 lg:self-start'>
                        {headings.length > 1 && (
                            <nav className='fp-surface rounded-lg border' aria-labelledby='kb-toc'>
                                <h2 id='kb-toc' className='border-border/60 border-b px-4 py-3 text-sm font-medium'>
                                    {t('dashboard.knowledgebase.on_this_page')}
                                </h2>
                                <ul className='custom-scrollbar max-h-[50vh] space-y-0.5 overflow-y-auto p-2 text-sm'>
                                    {headings.map((heading, index) => (
                                        <li key={`${heading.id}-${index}`}>
                                            <a
                                                href={`#${heading.id}`}
                                                className={cn(
                                                    'text-muted-foreground hover:text-foreground hover:bg-foreground/[0.04] block truncate rounded-md py-1.5 pr-2 transition-colors',
                                                    heading.level === 3 ? 'pl-6' : 'pl-2',
                                                )}
                                            >
                                                {heading.text}
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            </nav>
                        )}

                        {article.attachments && article.attachments.length > 0 && (
                            <section className='fp-surface rounded-lg border'>
                                <WidgetRenderer
                                    widgets={getWidgets('dashboard-knowledgebase-article', 'before-attachments')}
                                />
                                <h2 className='border-border/60 border-b px-4 py-3 text-sm font-medium'>
                                    {t('dashboard.knowledgebase.attachments')}
                                </h2>
                                <ul className='divide-border/60 divide-y'>
                                    {article.attachments.map((attachment) => (
                                        <li key={attachment.id}>
                                            <a
                                                href={attachment.url}
                                                className='group hover:bg-foreground/[0.03] flex items-center gap-2.5 px-4 py-2.5 transition-colors'
                                            >
                                                <FileText className='text-muted-foreground h-4 w-4 shrink-0' />
                                                <span className='min-w-0 flex-1'>
                                                    <span className='block truncate text-sm font-medium'>
                                                        {attachment.file_name}
                                                    </span>
                                                    <span className='text-muted-foreground text-xs'>
                                                        {formatBytes(attachment.file_size, 1)}
                                                    </span>
                                                </span>
                                                <Download className='text-muted-foreground group-hover:text-foreground h-4 w-4 shrink-0' />
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                                <WidgetRenderer
                                    widgets={getWidgets('dashboard-knowledgebase-article', 'after-attachments')}
                                />
                            </section>
                        )}

                        {article.tags && article.tags.length > 0 && (
                            <section className='fp-surface rounded-lg border'>
                                <h2 className='border-border/60 border-b px-4 py-3 text-sm font-medium'>
                                    {t('dashboard.knowledgebase.tags')}
                                </h2>
                                <div className='flex flex-wrap gap-1.5 p-3'>
                                    {article.tags.map((tag) => (
                                        <span
                                            key={tag.id}
                                            className='border-border/70 text-muted-foreground rounded-full border px-2.5 py-0.5 text-xs'
                                        >
                                            {tag.name}
                                        </span>
                                    ))}
                                </div>
                            </section>
                        )}

                        {ticketsEnabled && (
                            <section className='fp-surface rounded-lg border p-4'>
                                <div className='flex items-center gap-2 text-sm font-semibold'>
                                    <LifeBuoy className='text-muted-foreground h-4 w-4' />
                                    {t('dashboard.knowledgebase.helpful_title')}
                                </div>
                                <p className='text-muted-foreground mt-1 text-sm'>
                                    {t('dashboard.knowledgebase.helpful_desc')}
                                </p>
                                <Button asChild variant='outline' size='sm' className='mt-3 w-full'>
                                    <Link href='/dashboard/tickets/create'>
                                        {t('dashboard.knowledgebase.cta_button')}
                                    </Link>
                                </Button>
                            </section>
                        )}
                    </aside>
                )}
            </div>

            <Link
                href={
                    article.category
                        ? `${knowledgebaseBasePath}/category/${article.category_id}`
                        : knowledgebaseBasePath
                }
                className='text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-sm transition-colors'
            >
                <ArrowLeft className='h-3.5 w-3.5' />
                {article.category?.name ?? t('dashboard.knowledgebase.title')}
            </Link>
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase-article', 'bottom-of-page')} />
        </div>
    );
}
