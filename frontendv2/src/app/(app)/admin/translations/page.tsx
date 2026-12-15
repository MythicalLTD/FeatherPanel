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

import { AdminListToolbar } from '@/components/admin/AdminListToolbar';
import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { APP_MONO_FONT_STACK } from '@/lib/mono-font';
import React, { useState, useEffect } from 'react';
import { useRouter } from 'next/navigation';
import axios, { isAxiosError } from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { StatusBadge } from '@/components/servers/StatusBadge';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Sheet, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import { Label } from '@/components/ui/label';
import { toast } from 'sonner';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { Editor } from '@monaco-editor/react';
import { useTheme } from '@/contexts/ThemeContext';
import { Globe, Plus, Pencil, Trash2, Download, Upload, FileCode, ExternalLink, MoreHorizontal } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDiscardConfirm } from '@/hooks/useUnsavedChangesGuard';
import { formatApiDate } from '@/lib/dateUtils';

interface TranslationFile {
    code: string;
    name: string;
    file: string;
    size: number;
    modified: string | null;
    enabled: boolean;
}

export default function TranslationsPage() {
    const router = useRouter();
    const { t } = useTranslation();
    const { theme } = useTheme();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [translationFiles, setTranslationFiles] = useState<TranslationFile[]>([]);
    const [searchQuery, setSearchQuery] = useState('');
    const [debouncedSearchQuery, setDebouncedSearchQuery] = useState('');

    const [editOpen, setEditOpen] = useState(false);
    const [createOpen, setCreateOpen] = useState(false);
    const [selectedLang, setSelectedLang] = useState<string | null>(null);
    const [editingContent, setEditingContent] = useState('');
    const [originalContent, setOriginalContent] = useState('');
    const guardEditClose = useDiscardConfirm(
        editOpen && editingContent !== originalContent,
        t('common.unsavedChanges.leaveConfirm'),
    );

    const [isSubmitting, setIsSubmitting] = useState(false);
    const [isImporting, setIsImporting] = useState(false);
    const [isUploading, setIsUploading] = useState(false);
    const [newLangCode, setNewLangCode] = useState('');
    const [refreshKey, setRefreshKey] = useState(0);
    const fileInputRef = React.useRef<HTMLInputElement>(null);
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-translations');

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearchQuery(searchQuery);
        }, 500);
        return () => clearTimeout(timer);
    }, [searchQuery]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const fetchFiles = async () => {
            setLoading(true);
            try {
                setLoadError(null);
                const { data } = await axios.get('/api/admin/translations');
                let files = data.data || [];

                if (debouncedSearchQuery) {
                    files = files.filter(
                        (file: TranslationFile) =>
                            file.code.toLowerCase().includes(debouncedSearchQuery.toLowerCase()) ||
                            file.name.toLowerCase().includes(debouncedSearchQuery.toLowerCase()),
                    );
                }

                setTranslationFiles(files);
            } catch (error) {
                console.error('Error fetching translation files:', error);
                setLoadError(getApiErrorMessage(error, t, 'admin.translations.messages.fetch_failed'));
            } finally {
                setLoading(false);
            }
        };

        fetchFiles();
    }, [debouncedSearchQuery, refreshKey, t]);

    const loadTranslationContent = async (lang: string) => {
        try {
            const { data } = await axios.get(`/api/admin/translations/${lang}`);
            const content = JSON.stringify(data.data, null, 2);
            setEditingContent(content);
            setOriginalContent(content);
            setSelectedLang(lang);
            setEditOpen(true);
        } catch (error) {
            console.error('Error loading translation content:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.translations.messages.fetch_content_failed'));
        }
    };

    const handleImportDefault = async () => {
        setIsImporting(true);
        try {
            const response = await fetch('/locales/en.json');
            if (!response.ok) {
                throw new Error(t('admin.translations.messages.import_failed'));
            }
            const frontendTranslations = await response.json();
            const blob = new Blob([JSON.stringify(frontendTranslations)], { type: 'application/json' });
            const formData = new FormData();
            formData.append('file', new File([blob], 'en.json', { type: 'application/json' }));
            formData.append('overwrite', '1');
            await axios.post('/api/admin/translations/upload', formData, {
                headers: {
                    'Content-Type': 'multipart/form-data',
                },
            });

            toast.success(t('admin.translations.messages.imported'));
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error importing translations:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.translations.messages.import_failed'));
        } finally {
            setIsImporting(false);
        }
    };

    const handleFileUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;

        setIsUploading(true);
        try {
            const formData = new FormData();
            formData.append('file', file);

            await axios.post('/api/admin/translations/upload', formData, {
                headers: {
                    'Content-Type': 'multipart/form-data',
                },
            });

            toast.success(t('admin.translations.messages.uploaded'));
            setRefreshKey((prev) => prev + 1);
            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }
        } catch (error) {
            console.error('Error uploading translation file:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.translations.messages.upload_failed'));
        } finally {
            setIsUploading(false);
        }
    };

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        setIsSubmitting(true);
        try {
            const langCode = newLangCode.trim().toLowerCase();
            if (!langCode || !/^[a-z]{2}(-[a-z]{2})?$/.test(langCode)) {
                toast.error(t('admin.translations.messages.invalid_language_code'));
                setIsSubmitting(false);
                return;
            }

            const existingLanguage = translationFiles.some((file) => file.code === langCode);
            if (existingLanguage) {
                toast.info(t('admin.translations.messages.file_exists_opening', { lang: langCode }));
                setCreateOpen(false);
                setNewLangCode('');
                await loadTranslationContent(langCode);
                setIsSubmitting(false);
                return;
            }

            await axios.post(`/api/admin/translations/${langCode}`, {});
            toast.success(t('admin.translations.messages.created'));
            setCreateOpen(false);
            setNewLangCode('');
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error creating translation file:', error);
            if (isAxiosError(error) && error.response?.data?.error_code === 'FILE_EXISTS') {
                const langCode = newLangCode.trim().toLowerCase();
                toast.info(t('admin.translations.messages.file_exists_opening', { lang: langCode }));
                setCreateOpen(false);
                await loadTranslationContent(langCode);
                setNewLangCode('');
                return;
            }
            toast.error(getApiErrorMessage(error, t, 'admin.translations.messages.create_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleUpdate = async () => {
        if (!selectedLang) return;

        try {
            JSON.parse(editingContent);
        } catch {
            toast.error(t('errors.codes.INVALID_JSON'));
            return;
        }

        setIsSubmitting(true);
        try {
            const translations = JSON.parse(editingContent);
            await axios.put(`/api/admin/translations/${selectedLang}`, translations, {
                headers: {
                    'Content-Type': 'application/json',
                },
            });
            toast.success(t('admin.translations.messages.updated'));
            setEditOpen(false);
            setSelectedLang(null);
            setEditingContent('');
            setOriginalContent('');
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error updating translation file:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.translations.messages.update_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleDelete = async (lang: string) => {
        if (!confirm(t('admin.translations.messages.delete_confirm'))) return;
        try {
            await axios.delete(`/api/admin/translations/${lang}`);
            toast.success(t('admin.translations.messages.deleted'));
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error deleting translation file:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.translations.messages.delete_failed'));
        }
    };

    const handleDownload = async (lang: string) => {
        try {
            const response = await axios.get(`/api/admin/translations/${lang}/download`, {
                responseType: 'blob',
            });
            const url = window.URL.createObjectURL(new Blob([response.data]));
            const link = document.createElement('a');
            link.href = url;
            link.setAttribute('download', `${lang}.json`);
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.URL.revokeObjectURL(url);
        } catch (error) {
            console.error('Error downloading translation file:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.translations.messages.download_failed'));
        }
    };

    const hasEnglishTranslations = translationFiles.some((file) => file.code === 'en');

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-translations', 'top-of-page')} />
            <PageHeader
                title={t('admin.translations.title')}
                description={t('admin.translations.subtitle')}
                icon={Globe}
                actions={
                    <div className='flex gap-2'>
                        <input
                            ref={fileInputRef}
                            type='file'
                            accept='.json'
                            onChange={handleFileUpload}
                            className='hidden'
                            id='translation-file-upload'
                        />
                        <Button onClick={() => setCreateOpen(true)}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.translations.create')}
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger className='focus-visible:ring-ring text-foreground hover:bg-foreground/[0.05] inline-flex h-9 items-center justify-center rounded-md border border-[var(--fp-surface-border)] bg-[hsl(var(--fp-surface-tint))] px-3.5 text-sm font-medium whitespace-nowrap transition-colors focus-visible:ring-1 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-50'>
                                <MoreHorizontal className='mr-2 h-4 w-4' />
                                {t('common.actions')}
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align='end' className='w-64'>
                                <DropdownMenuItem onClick={() => fileInputRef.current?.click()} disabled={isUploading}>
                                    <Upload className='mr-2 h-4 w-4' />
                                    {isUploading
                                        ? t('ui.admin.translations.uploading')
                                        : t('admin.translations.upload')}
                                </DropdownMenuItem>
                                {!hasEnglishTranslations && (
                                    <DropdownMenuItem onClick={handleImportDefault} disabled={isImporting}>
                                        <Upload className='mr-2 h-4 w-4' />
                                        {isImporting ? t('common.importing') : t('admin.translations.import_default')}
                                    </DropdownMenuItem>
                                )}
                                <DropdownMenuItem
                                    onClick={() =>
                                        window.open(
                                            'https://translate.mythicalsystems.org/featherpanel',
                                            '_blank',
                                            'noopener,noreferrer',
                                        )
                                    }
                                >
                                    <ExternalLink className='mr-2 h-4 w-4' />
                                    {t('admin.translations.community_made')}
                                </DropdownMenuItem>
                                <DropdownMenuItem onClick={() => router.push('/admin/feathercloud/translations')}>
                                    <Globe className='mr-2 h-4 w-4' />
                                    {t('ui.admin.translations.mythicTranslateInstall')}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-translations', 'after-header')} />

            <AdminListToolbar
                searchPlaceholder={t('admin.translations.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => setSearchQuery(value)}
            />

            {loading ? (
                <TableSkeleton count={5} />
            ) : loadError && translationFiles.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => setRefreshKey((k) => k + 1)} />
            ) : translationFiles.length === 0 ? (
                <EmptyState
                    icon={Globe}
                    title={t('admin.translations.no_results')}
                    description={t('admin.translations.no_results_desc')}
                    action={<Button onClick={() => setCreateOpen(true)}>{t('admin.translations.create')}</Button>}
                />
            ) : (
                <ResourceTable>
                    {translationFiles.map((file) => (
                        <ResourceCard
                            key={file.code}
                            title={file.name}
                            subtitle={
                                <div className='flex items-center gap-2 text-xs'>
                                    <StatusBadge
                                        status={file.enabled ? 'enabled' : 'disabled'}
                                        label={file.enabled ? t('common.enabled') : t('common.disabled')}
                                    />
                                </div>
                            }
                            icon={Globe}
                            badges={[
                                {
                                    label: file.code,
                                    className:
                                        'font-mono bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                                },
                                {
                                    label: `${(file.size / 1024).toFixed(1)} KB`,
                                    className: 'bg-muted text-muted-foreground',
                                },
                            ]}
                            description={
                                <div className='text-muted-foreground mt-2 flex flex-col gap-1 text-sm'>
                                    <div className='flex items-center gap-2'>
                                        <FileCode className='h-3 w-3 shrink-0 opacity-50' />
                                        <span>{file.file}</span>
                                    </div>
                                    {file.modified && (
                                        <div className='flex items-center gap-2'>
                                            <span className='text-muted-foreground text-xs'>
                                                {t('ui.admin.translations.modified')}{' '}
                                                {formatApiDate(file.modified, 'datetime')}
                                            </span>
                                        </div>
                                    )}
                                </div>
                            }
                            actions={
                                <div className='flex items-center gap-2'>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        aria-label={t('common.edit')}
                                        onClick={() => loadTranslationContent(file.code)}
                                    >
                                        <Pencil className='h-4 w-4' />
                                    </Button>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        aria-label={t('common.download')}
                                        onClick={() => handleDownload(file.code)}
                                    >
                                        <Download className='h-4 w-4' />
                                    </Button>
                                    {file.code !== 'en' && (
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            className='hover:text-destructive hover:bg-destructive/10'
                                            aria-label={t('common.delete')}
                                            onClick={() => handleDelete(file.code)}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    )}
                                </div>
                            }
                        />
                    ))}
                </ResourceTable>
            )}

            <TipGrid>
                <TipCard title={t('admin.translations.help.what_is.title')} icon={Globe}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.translations.help.what_is.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.translations.help.fallback.title')} icon={Globe}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.translations.help.fallback.description')}
                    </p>
                </TipCard>
            </TipGrid>

            <Sheet open={editOpen} onOpenChange={guardEditClose(setEditOpen)} className='max-w-6xl'>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.translations.form.edit_title')}</SheetTitle>
                        <SheetDescription>
                            {t('admin.translations.form.edit_description', { lang: selectedLang || '' })}
                        </SheetDescription>
                    </SheetHeader>
                    <div className='h-[calc(100vh-300px)] min-h-[500px] overflow-hidden rounded-lg border'>
                        <Editor
                            height='100%'
                            defaultLanguage='json'
                            value={editingContent}
                            theme={theme === 'dark' ? 'vs-dark' : 'light'}
                            onChange={(value) => setEditingContent(value || '')}
                            options={{
                                minimap: { enabled: true },
                                fontSize: 14,
                                lineNumbers: 'on',
                                scrollBeyondLastLine: false,
                                automaticLayout: true,
                                padding: { top: 20 },
                                fontFamily: APP_MONO_FONT_STACK,
                                fontLigatures: true,
                                formatOnPaste: true,
                                formatOnType: true,
                            }}
                        />
                    </div>
                    <SheetFooter>
                        <Button variant='outline' onClick={() => setEditOpen(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={handleUpdate} loading={isSubmitting} data-fp-save-shortcut>
                            {t('admin.translations.form.submit_update')}
                        </Button>
                    </SheetFooter>
                </div>
            </Sheet>

            <Sheet open={createOpen} onOpenChange={setCreateOpen}>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.translations.form.create_title')}</SheetTitle>
                        <SheetDescription>{t('admin.translations.form.create_description')}</SheetDescription>
                    </SheetHeader>
                    <form onSubmit={handleCreate} className='space-y-4' data-fp-save-shortcut>
                        <div className='space-y-2'>
                            <Label>{t('admin.translations.form.language_code')}</Label>
                            <Input
                                value={newLangCode}
                                onChange={(e) => setNewLangCode(e.target.value)}
                                placeholder={t('admin.translations.form.language_code_placeholder')}
                                required
                            />
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.translations.form.language_code_help')}
                            </p>
                        </div>
                        <SheetFooter>
                            <Button type='submit' loading={isSubmitting}>
                                {t('admin.translations.form.submit_create')}
                            </Button>
                        </SheetFooter>
                    </form>
                </div>
            </Sheet>
            <WidgetRenderer widgets={getWidgets('admin-translations', 'bottom-of-page')} />
        </div>
    );
}
