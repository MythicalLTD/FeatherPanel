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
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { Archive, Plus, FileX, HardDrive, Database, Check, Layers, X } from 'lucide-react';
import { toast } from 'sonner';

import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { cn } from '@/lib/utils';
import { formatBackupLimitLabel, isBackupLimitDisabled } from '@/lib/server-utils';
import type { BackupLimitUsage, Database as ServerDatabase, Server } from '@/types/server';
import { BackupTaskFields } from '@/components/server/backup/BackupTaskFields';
import { BackupDestinationPicker } from '@/components/server/backup/BackupDestinationPicker';
import {
    buildBackupPayload,
    emptyBackupFields,
    DEFAULT_DB_DIRECTORY,
    type BackupFields,
    type BackupKind,
} from '@/components/server/backup/backup-payload';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';

interface BackupCreateDialogProps {
    uuidShort: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Which kind of backup is picked when the dialog opens. */
    initialKind: BackupKind;
    onCreated: (kind: BackupKind) => void;
}

/** Create a file, database or full backup on top of the backup list (was its own page). */
export function BackupCreateDialog({ uuidShort, open, onOpenChange, initialKind, onCreated }: BackupCreateDialogProps) {
    const { t } = useTranslation();

    const [saving, setSaving] = React.useState(false);
    const [server, setServer] = React.useState<Server | null>(null);
    const [backupCountTotal, setBackupCountTotal] = React.useState(0);
    const [byoCounts, setByoCounts] = React.useState(false);
    const [databases, setDatabases] = React.useState<ServerDatabase[]>([]);
    const [kind, setKind] = React.useState<BackupKind>(initialKind);
    const [backupName, setBackupName] = React.useState('');
    const [destinationId, setDestinationId] = React.useState<number | null>(null);
    const [ignoredFiles, setIgnoredFiles] = React.useState<string[]>([]);
    const [newIgnorePattern, setNewIgnorePattern] = React.useState('');
    const [advancedFields, setAdvancedFields] = React.useState<BackupFields>(() => ({
        ...emptyBackupFields(),
        kind: initialKind === 'files' ? 'database' : initialKind,
    }));

    const { getWidgets, fetchWidgets } = usePluginWidgets('server-backups-new');

    const backupsDisabled = server ? isBackupLimitDisabled(server.backup_limit) : false;
    const fifoRolling = Boolean(server?.fifo_rolling_enabled);
    const atFileLimit =
        !!server && !backupsDisabled && server.backup_limit > 0 && backupCountTotal >= server.backup_limit;
    // Backups on the user's own storage do not use the host's backup limit (unless the admin counts them).
    const usesHostQuota = destinationId === null || byoCounts;
    const filesBlocked = backupsDisabled || (atFileLimit && !fifoRolling && usesHostQuota);
    const limitOnlyForHost = atFileLimit && !fifoRolling && !byoCounts && !backupsDisabled;

    React.useEffect(() => {
        if (!open) return;
        fetchWidgets();
        setKind(initialKind);
        setAdvancedFields({ ...emptyBackupFields(), kind: initialKind === 'files' ? 'database' : initialKind });
        setDestinationId(null);
        setIgnoredFiles([]);
        setNewIgnorePattern('');
        const load = async () => {
            try {
                const [serverRes, databasesRes, backupsRes] = await Promise.all([
                    axios.get<{ success: boolean; data: Server }>(`/api/user/servers/${uuidShort}`),
                    axios.get<{ success: boolean; data: { data: ServerDatabase[] } }>(
                        `/api/user/servers/${uuidShort}/databases`,
                        { params: { page: 1, per_page: 100 } },
                    ),
                    axios.get<{
                        success: boolean;
                        data: { pagination?: { total?: number }; limit_usage?: BackupLimitUsage };
                    }>(`/api/user/servers/${uuidShort}/backups`, { params: { page: 1, per_page: 1 } }),
                ]);
                if (serverRes.data?.success) {
                    setServer(serverRes.data.data);
                }
                if (databasesRes.data?.success) {
                    setDatabases(databasesRes.data.data.data || []);
                }
                const usage = backupsRes.data?.data?.limit_usage;
                const total = usage ? usage.used : backupsRes.data?.data?.pagination?.total;
                if (typeof total === 'number') {
                    setBackupCountTotal(total);
                }
                setByoCounts(Boolean(usage?.byo_counts_toward_limit));
            } catch (error) {
                console.error('Failed to load backup create context:', error);
            }
        };
        load();
        setBackupName(generateBackupName());
        // Reset and load once per opening.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, uuidShort]);

    const generateBackupName = () => {
        const now = new Date();
        const formatted = now.toISOString().replace(/T/, '-').replace(/\..+/, '').replace(/:/g, '-');
        return `backup-${formatted}-${Math.random().toString(36).substring(2, 7)}`;
    };

    const addIgnorePattern = () => {
        const pattern = newIgnorePattern.trim();
        if (!pattern || ignoredFiles.includes(pattern)) return;
        setIgnoredFiles((prev) => [...prev, pattern]);
        setNewIgnorePattern('');
    };

    const removeIgnorePattern = (pattern: string) => {
        setIgnoredFiles((prev) => prev.filter((p) => p !== pattern));
    };

    const handleCreate = async () => {
        setSaving(true);
        try {
            if (kind === 'files') {
                if (filesBlocked) {
                    toast.error(
                        backupsDisabled ? t('serverBackups.noBackupsNoLimit') : t('serverBackups.backupLimitReached'),
                    );
                    return;
                }
                if (!backupName.trim()) {
                    toast.error(t('serverBackups.namePlaceholder'));
                    return;
                }
                const pending = newIgnorePattern.trim();
                const patterns = pending && !ignoredFiles.includes(pending) ? [...ignoredFiles, pending] : ignoredFiles;
                const { data } = await axios.post(`/api/user/servers/${uuidShort}/backups`, {
                    name: backupName.trim(),
                    ignore: JSON.stringify(patterns),
                    destination_id: destinationId,
                });
                if (data?.success) {
                    toast.success(t('serverBackups.createSuccess'));
                    onOpenChange(false);
                    onCreated('files');
                } else {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.createFailed'));
                }
                return;
            }

            if (kind === 'full') {
                if (filesBlocked) {
                    toast.error(
                        backupsDisabled ? t('serverBackups.noBackupsNoLimit') : t('serverBackups.backupLimitReached'),
                    );
                    return;
                }
                if (!backupName.trim()) {
                    toast.error(t('serverBackups.namePlaceholder'));
                    return;
                }
                const built = buildBackupPayload({ ...advancedFields, kind: 'full' });
                if (!built) {
                    toast.error(t('serverTasks.selectAtLeastOneDatabase'));
                    return;
                }
                const parsed = JSON.parse(built) as {
                    ignored_files?: string;
                    databases: 'all' | number[];
                    directory: string;
                    include_metadata: boolean;
                    include_encrypted: boolean;
                    include_activities: boolean;
                };
                const { data } = await axios.post(`/api/user/servers/${uuidShort}/backups`, {
                    type: 'full',
                    name: backupName.trim(),
                    ignore: parsed.ignored_files || '',
                    databases: parsed.databases,
                    include_metadata: parsed.include_metadata,
                    include_encrypted: parsed.include_encrypted,
                    include_activities: parsed.include_activities,
                    destination_id: destinationId,
                });
                if (data?.success) {
                    toast.success(t('serverBackups.fullBackupSuccess'));
                    if (Array.isArray(data.data?.dump_errors) && data.data.dump_errors.length > 0) {
                        toast.error(data.data.dump_errors[0]);
                    }
                    onOpenChange(false);
                    onCreated('full');
                } else {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.fullBackupFailed'));
                }
                return;
            }

            const built = buildBackupPayload({ ...advancedFields, kind: 'database' });
            if (!built) {
                toast.error(t('serverTasks.selectAtLeastOneDatabase'));
                return;
            }
            const parsed = JSON.parse(built) as { databases: 'all' | number[] };
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/backups/databases`, {
                databases: parsed.databases,
            });
            if (data?.success) {
                const count = data.data?.backed_up?.length ?? 0;
                toast.success(
                    t('serverBackups.databaseBackupSuccess', {
                        count: String(count),
                        directory: DEFAULT_DB_DIRECTORY,
                    }),
                );
                if (Array.isArray(data.data?.errors) && data.data.errors.length > 0) {
                    toast.error(data.data.errors[0]);
                }
                onOpenChange(false);
                onCreated('database');
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.databaseBackupFailed'));
            }
        } catch (error) {
            const fallbackKey =
                kind === 'files'
                    ? 'serverBackups.createFailed'
                    : kind === 'full'
                      ? 'serverBackups.fullBackupFailed'
                      : 'serverBackups.databaseBackupFailed';
            toast.error(getApiErrorMessage(error, t, fallbackKey));
        } finally {
            setSaving(false);
        }
    };

    const blockedForKind = (kind === 'files' || kind === 'full') && filesBlocked;
    const kindOptions = [
        {
            id: 'files' as const,
            icon: HardDrive,
            title: t('serverTasks.backupTypeFiles'),
            help: t('serverBackups.fileBackupTypeHelp'),
        },
        {
            id: 'database' as const,
            icon: Database,
            title: t('serverTasks.backupTypeDatabases'),
            help: t('serverBackups.databaseBackupTypeHelp'),
        },
        {
            id: 'full' as const,
            icon: Layers,
            title: t('serverTasks.backupTypeFull'),
            help: t('serverBackups.fullBackupTypeHelp'),
        },
    ];

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Archive}
            size='xl'
            title={t('serverBackups.createBackup')}
            description={t('serverBackups.createBackupDescription')}
            submitLabel={t('serverBackups.create')}
            onSubmit={handleCreate}
            submitting={saving}
            submitDisabled={blockedForKind}
        >
            <WidgetRenderer widgets={getWidgets('server-backups-new', 'top-of-page')} />
            <WidgetRenderer widgets={getWidgets('server-backups-new', 'after-header')} />

            <FormField label={t('serverTasks.backupType')} hint={t('serverTasks.backupTypeHelp')}>
                <div className='grid gap-2 sm:grid-cols-3' role='radiogroup'>
                    {kindOptions.map((option) => {
                        const selected = kind === option.id;
                        const Icon = option.icon;
                        return (
                            <button
                                key={option.id}
                                type='button'
                                role='radio'
                                aria-checked={selected}
                                disabled={saving}
                                title={option.help}
                                onClick={() => {
                                    setKind(option.id);
                                    if (option.id === 'database' || option.id === 'full') {
                                        setAdvancedFields((prev) => ({ ...prev, kind: option.id }));
                                    }
                                }}
                                className={cn(
                                    'flex items-center gap-2.5 rounded-lg border px-3 py-2.5 text-left text-sm transition-colors',
                                    selected
                                        ? 'border-primary/60 bg-primary/10 text-foreground'
                                        : 'hover:bg-muted/60 text-muted-foreground border-[var(--fp-surface-border)]',
                                )}
                            >
                                <Icon className={cn('h-4 w-4 shrink-0', selected && 'text-primary')} />
                                <span className='min-w-0 flex-1 truncate font-medium'>{option.title}</span>
                                {selected && <Check className='text-primary h-4 w-4 shrink-0' />}
                            </button>
                        );
                    })}
                </div>
            </FormField>
            {server && (
                <p className='text-muted-foreground -mt-2 text-xs'>
                    {kind === 'files'
                        ? t('serverBackups.fileBackupHint', {
                              limit: formatBackupLimitLabel(server.backup_limit, t('common.disabled')),
                          })
                        : kind === 'full'
                          ? t('serverBackups.fullBackupHint', {
                                limit: formatBackupLimitLabel(server.backup_limit, t('common.disabled')),
                            })
                          : t('serverBackups.databaseBackupHint')}
                </p>
            )}

            {(kind === 'files' || kind === 'full') && (
                <>
                    {(filesBlocked || limitOnlyForHost) && (
                        <p className='text-foreground rounded-lg border border-yellow-500/30 bg-yellow-500/[0.04] px-3 py-2 text-sm [&_svg]:text-yellow-500'>
                            {backupsDisabled
                                ? t('serverBackups.noBackupsNoLimit')
                                : filesBlocked
                                  ? t('serverBackups.backupLimitReachedDescription', {
                                        limit: String(server?.backup_limit ?? 0),
                                    })
                                  : t('serverBackups.storageTarget.limitOwnStorageOk', {
                                        limit: String(server?.backup_limit ?? 0),
                                    })}
                            {filesBlocked && !backupsDisabled && !byoCounts
                                ? ` ${t('serverBackups.storageTarget.limitHint')}`
                                : ''}
                        </p>
                    )}

                    <FormField label={t('serverBackups.name')} required htmlFor='backup-name'>
                        <Input
                            id='backup-name'
                            value={backupName}
                            onChange={(e) => setBackupName(e.target.value)}
                            placeholder={t('serverBackups.namePlaceholder')}
                            disabled={saving || filesBlocked}
                        />
                    </FormField>

                    <BackupDestinationPicker
                        value={destinationId}
                        onChange={setDestinationId}
                        disabled={saving || backupsDisabled}
                        countsTowardLimit={byoCounts}
                    />

                    {kind === 'files' && (
                        <FormField label={t('serverBackups.ignoreFiles')} hint={t('serverBackups.ignoreFilesHelp')}>
                            <div className='flex gap-2'>
                                <Input
                                    value={newIgnorePattern}
                                    onChange={(e) => setNewIgnorePattern(e.target.value)}
                                    placeholder={t('serverBackups.ignoreFilesPlaceholder')}
                                    disabled={saving || filesBlocked}
                                    onKeyDown={(e) => e.key === 'Enter' && (e.preventDefault(), addIgnorePattern())}
                                />
                                <Button
                                    type='button'
                                    variant='outline'
                                    size='icon'
                                    className='h-10 w-10 shrink-0'
                                    onClick={addIgnorePattern}
                                    disabled={saving || filesBlocked}
                                    aria-label={t('serverBackups.ignoreFiles')}
                                >
                                    <Plus className='h-4 w-4' />
                                </Button>
                            </div>
                            {ignoredFiles.length > 0 && (
                                <div className='flex flex-wrap gap-1.5 pt-1'>
                                    {ignoredFiles.map((pattern) => (
                                        <span
                                            key={pattern}
                                            className='bg-muted flex items-center gap-1 rounded-md py-1 pr-1 pl-2 font-mono text-xs'
                                        >
                                            <FileX className='text-muted-foreground h-3 w-3' />
                                            {pattern}
                                            <button
                                                type='button'
                                                onClick={() => removeIgnorePattern(pattern)}
                                                className='hover:bg-background rounded p-0.5'
                                                aria-label={t('common.remove')}
                                            >
                                                <X className='h-3 w-3' />
                                            </button>
                                        </span>
                                    ))}
                                </div>
                            )}
                        </FormField>
                    )}
                </>
            )}

            {(kind === 'database' || kind === 'full') && (
                <div className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-3 sm:p-4'>
                    <span className='block text-sm font-medium'>
                        {kind === 'full' ? t('serverTasks.fullMetadataSection') : t('serverTasks.backupTypeDatabases')}
                    </span>
                    <BackupTaskFields
                        fields={advancedFields}
                        setFields={setAdvancedFields}
                        databases={databases}
                        disabled={saving || (kind === 'full' && filesBlocked)}
                        lockKind={kind === 'full' ? 'full' : 'database'}
                        hideDestination
                    />
                </div>
            )}
            <WidgetRenderer widgets={getWidgets('server-backups-new', 'bottom-of-page')} />
        </FormDialog>
    );
}
