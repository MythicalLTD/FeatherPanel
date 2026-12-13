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

import { useState, useEffect } from 'react';
import axios from 'axios';
import { BookOpen, ChevronRight } from 'lucide-react';
import Link from 'next/link';
import Image from 'next/image';
import { usePathname } from 'next/navigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { cn } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { EmptyState } from '@/components/featherui/EmptyState';

interface Category {
    id: number;
    name: string;
    slug: string;
    icon: string;
    description?: string;
    position: number;
}

export default function KnowledgeBasePage() {
    const { t } = useTranslation();
    const pathname = usePathname();
    const isPublicKnowledgebasePage = pathname.startsWith('/knowledgebase');
    const knowledgebaseBasePath = pathname.startsWith('/knowledgebase') ? '/knowledgebase' : '/dashboard/knowledgebase';
    const [categories, setCategories] = useState<Category[]>([]);
    const [loading, setLoading] = useState(true);

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-knowledgebase');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const fetchCategories = async () => {
            try {
                const { data } = await axios.get('/api/knowledgebase/categories', {
                    params: { page: 1, limit: 100 },
                });
                const fetched = (data.data?.categories || []).sort((a: Category, b: Category) => {
                    if (a.position !== b.position) return a.position - b.position;
                    return a.name.localeCompare(b.name);
                });
                setCategories(fetched);
            } catch (err) {
                console.error('Failed to fetch categories:', err);
            } finally {
                setLoading(false);
            }
        };
        fetchCategories();
    }, []);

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

    return (
        <div
            className={cn(
                'space-y-6',
                isPublicKnowledgebasePage && 'mx-auto w-full max-w-7xl px-4 pt-8 pb-12 md:px-8 md:pt-10',
            )}
        >
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'top-of-page')} />

            <div
                className={cn(
                    'flex flex-col justify-between gap-4 sm:flex-row sm:items-center',
                    isPublicKnowledgebasePage && 'fp-surface rounded-lg border p-5 md:p-6',
                )}
            >
                <div>
                    {isPublicKnowledgebasePage && (
                        <div className='mb-3 flex flex-wrap items-center gap-2'>
                            <Badge className='bg-primary/15 text-muted-foreground border-primary/20 border text-xs font-medium'>
                                {t('public_portal.badges.public')}
                            </Badge>
                            <Badge className='border border-amber-500/25 bg-amber-500/10 text-xs font-medium text-amber-700 dark:text-amber-400'>
                                {t('public_portal.badges.docs')}
                            </Badge>
                        </div>
                    )}
                    <h1 className='text-xl font-semibold tracking-tight sm:text-[1.375rem] sm:leading-8'>
                        {t('dashboard.knowledgebase.title')}
                    </h1>
                    <p className='text-muted-foreground mt-1 text-sm'>
                        {t('dashboard.knowledgebase.browseByCategory')}
                    </p>
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'after-header')} />

            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'before-categories-list')} />
            {categories.length === 0 ? (
                <EmptyState
                    icon={BookOpen}
                    title={t('dashboard.knowledgebase.noCategories')}
                    description={t('dashboard.knowledgebase.no_categories_desc')}
                />
            ) : (
                <div className='fp-surface overflow-hidden rounded-lg border'>
                    <div className='divide-border divide-y'>
                        {categories.map((cat) => (
                            <Link key={cat.id} href={`${knowledgebaseBasePath}/category/${cat.id}`} className='block'>
                                <div className='group hover:bg-foreground/[0.03] flex cursor-pointer items-center justify-between gap-4 px-4 py-3.5 transition-colors'>
                                    <div className='flex flex-1 items-center gap-4'>
                                        <div className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-md'>
                                            {cat.icon ? (
                                                <div className='relative h-5 w-5 overflow-hidden rounded-sm'>
                                                    <Image
                                                        src={cat.icon}
                                                        fill
                                                        unoptimized
                                                        alt={cat.name}
                                                        className='object-cover'
                                                    />
                                                </div>
                                            ) : (
                                                <BookOpen className='h-4 w-4' />
                                            )}
                                        </div>
                                        <div className='min-w-0'>
                                            <h3 className='text-foreground truncate text-sm font-medium'>{cat.name}</h3>
                                            {cat.description && (
                                                <p className='text-muted-foreground mt-0.5 line-clamp-1 text-sm'>
                                                    {cat.description}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                    <ChevronRight className='text-muted-foreground group-hover:text-foreground h-4 w-4 shrink-0 transition-colors' />
                                </div>
                            </Link>
                        ))}
                    </div>
                </div>
            )}
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'after-categories-list')} />
            <WidgetRenderer widgets={getWidgets('dashboard-knowledgebase', 'bottom-of-page')} />
        </div>
    );
}
