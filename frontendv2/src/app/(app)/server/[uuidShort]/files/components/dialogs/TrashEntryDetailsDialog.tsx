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

import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Loader2, RotateCcw, Undo2 } from 'lucide-react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Checkbox, CheckboxField } from '@/components/ui/checkbox';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { trashEntryApi, type TrashEntryDetail } from '@/lib/server-files-extras-api';
import type { TrashEntry } from '@/lib/files-api';
import { formatFileSize } from '@/lib/utils';

interface TrashEntryDetailsDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    uuidShort: string;
    entry: TrashEntry | null;
    canRestore: boolean;
    onChanged: () => void;
}

/** wings_rs only: restore part of a trashed folder, or move earlier restorations back into the trash. */
export function TrashEntryDetailsDialog({
    open,
    onOpenChange,
    uuidShort,
    entry,
    canRestore,
    onChanged,
}: TrashEntryDetailsDialogProps) {
    const { t } = useTranslation();
    const [detail, setDetail] = useState<TrashEntryDetail | null>(null);
    const [loading, setLoading] = useState(false);
    const [innerPath, setInnerPath] = useState('');
    const [destination, setDestination] = useState('');
    const [overwrite, setOverwrite] = useState(false);
    const [busy, setBusy] = useState(false);
    const [selectedRestorations, setSelectedRestorations] = useState<string[]>([]);

    const load = useCallback(async () => {
        if (!entry) return;
        setLoading(true);
        try {
            setDetail(await trashEntryApi.get(uuidShort, entry.id));
        } catch (error) {
            setDetail(null);
            toast.error(getApiErrorMessage(error, t, 'files.trash.entry.load_error'));
        } finally {
            setLoading(false);
        }
    }, [entry, uuidShort, t]);

    useEffect(() => {
        if (open) {
            setInnerPath('');
            setDestination('');
            setOverwrite(false);
            setSelectedRestorations([]);
            void load();
        }
    }, [open, load]);

    const restorePart = async () => {
        if (!entry) return;
        setBusy(true);
        try {
            const from = innerPath.trim().replace(/^\/+/, '');
            const to = destination.trim();
            const result = await trashEntryApi.restoreFiles(
                uuidShort,
                entry.id,
                [{ from, ...(to ? { to } : {}) }],
                overwrite,
            );
            if (result.conflicts && result.conflicts.length > 0) {
                toast.warning(t('files.trash.entry.conflicts', { count: String(result.conflicts.length) }));
            } else {
                toast.success(t('files.trash.entry.restored'));
            }
            onChanged();
            await load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'files.trash.messages.restore_error'));
        } finally {
            setBusy(false);
        }
    };

    const returnSelected = async () => {
        if (!entry || selectedRestorations.length === 0) return;
        setBusy(true);
        try {
            await trashEntryApi.returnRestorations(uuidShort, entry.id, selectedRestorations);
            toast.success(t('files.trash.entry.returned'));
            setSelectedRestorations([]);
            onChanged();
            await load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'files.trash.entry.return_error'));
        } finally {
            setBusy(false);
        }
    };

    const restorations = detail?.restorations ?? [];

    return (
        <Dialog open={open} onOpenChange={onOpenChange} className='max-w-xl'>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('files.trash.entry.title')}</DialogTitle>
                    <DialogDescription className='font-mono break-all'>
                        {entry
                            ? `${entry.original_root === '/' ? '' : entry.original_root}/${entry.original_name}`.replace(
                                  /\/+/g,
                                  '/',
                              )
                            : ''}
                    </DialogDescription>
                </DialogHeader>

                {loading ? (
                    <div className='flex items-center justify-center py-10'>
                        <Loader2 className='text-primary h-6 w-6 animate-spin' />
                    </div>
                ) : (
                    <div className='mt-4 space-y-6' data-testid='trash-entry-details'>
                        {entry && (
                            <p className='text-muted-foreground text-xs'>
                                {t('files.trash.entry.summary', {
                                    size: formatFileSize(entry.size),
                                    kind: entry.is_directory
                                        ? t('files.trash.entry.kind_folder')
                                        : t('files.trash.entry.kind_file'),
                                })}
                            </p>
                        )}

                        {canRestore && (
                            <section className='space-y-3'>
                                <h4 className='text-sm font-semibold'>{t('files.trash.entry.partial_title')}</h4>
                                {entry?.is_directory && (
                                    <div className='space-y-1.5'>
                                        <label htmlFor='trash-inner' className='text-xs font-medium'>
                                            {t('files.trash.entry.inner_path')}
                                        </label>
                                        <Input
                                            id='trash-inner'
                                            value={innerPath}
                                            onChange={(e) => setInnerPath(e.target.value)}
                                            placeholder={t('files.trash.entry.inner_path_placeholder')}
                                            className='font-mono text-sm'
                                        />
                                    </div>
                                )}
                                <div className='space-y-1.5'>
                                    <label htmlFor='trash-destination' className='text-xs font-medium'>
                                        {t('files.trash.entry.destination')}
                                    </label>
                                    <Input
                                        id='trash-destination'
                                        value={destination}
                                        onChange={(e) => setDestination(e.target.value)}
                                        placeholder={t('files.trash.entry.destination_placeholder')}
                                        className='font-mono text-sm'
                                    />
                                </div>
                                <CheckboxField
                                    checked={overwrite}
                                    onCheckedChange={setOverwrite}
                                    label={t('files.trash.entry.overwrite')}
                                />
                                <Button size='sm' className='gap-1.5' onClick={() => void restorePart()} loading={busy}>
                                    {!busy && <RotateCcw className='h-4 w-4' />}
                                    {t('files.trash.entry.restore')}
                                </Button>
                            </section>
                        )}

                        <section className='space-y-3'>
                            <h4 className='text-sm font-semibold'>{t('files.trash.entry.restorations_title')}</h4>
                            {restorations.length === 0 ? (
                                <p className='text-muted-foreground text-xs'>
                                    {t('files.trash.entry.no_restorations')}
                                </p>
                            ) : (
                                <ul className='border-border/60 divide-border/60 divide-y rounded-xl border'>
                                    {restorations.map((r) => (
                                        <li key={r.id} className='flex items-center gap-3 px-3 py-2 text-xs'>
                                            {canRestore && (
                                                <Checkbox
                                                    checked={selectedRestorations.includes(r.id)}
                                                    onCheckedChange={(checked) =>
                                                        setSelectedRestorations((prev) =>
                                                            checked
                                                                ? [...prev, r.id]
                                                                : prev.filter((id) => id !== r.id),
                                                        )
                                                    }
                                                    aria-label={r.destination}
                                                />
                                            )}
                                            <div className='min-w-0 flex-1'>
                                                <div className='truncate font-mono'>{r.destination}</div>
                                                {r.inner && (
                                                    <div className='text-muted-foreground truncate font-mono'>
                                                        {r.inner}
                                                    </div>
                                                )}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>
                    </div>
                )}

                <DialogFooter className='mt-6 gap-2'>
                    {canRestore && restorations.length > 0 && (
                        <Button
                            variant='outline'
                            className='gap-1.5'
                            disabled={selectedRestorations.length === 0 || busy}
                            onClick={() => void returnSelected()}
                        >
                            <Undo2 className='h-4 w-4' />
                            {t('files.trash.entry.return')}
                        </Button>
                    )}
                    <Button variant='ghost' onClick={() => onOpenChange(false)}>
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
