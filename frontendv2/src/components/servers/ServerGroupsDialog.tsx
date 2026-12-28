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

import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { Check, Layers, Loader2, Pencil, Plus, Search, Trash2, X } from 'lucide-react';
import { Dialog, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { cn } from '@/lib/utils';
import { getApiErrorMessage } from '@/lib/api-errors';
import { serversApi } from '@/lib/servers-api';
import { SERVER_GROUP_COLORS, serverGroupsApi, type ServerGroup } from '@/lib/server-groups';

interface ServerOption {
    uuidShort: string;
    name: string;
}

interface ServerGroupsDialogProps {
    open: boolean;
    onClose: () => void;
    groups: ServerGroup[];
    onGroupsChange: (groups: ServerGroup[]) => void;
    t: (key: string, params?: Record<string, string>) => string;
}

function ColorPicker({
    value,
    onChange,
    t,
}: {
    value: string | null;
    onChange: (color: string | null) => void;
    t: ServerGroupsDialogProps['t'];
}) {
    return (
        <div className='flex flex-wrap items-center gap-1.5' role='radiogroup' aria-label={t('servers.groups.color')}>
            <button
                type='button'
                role='radio'
                aria-checked={value === null}
                aria-label={t('servers.groups.noColor')}
                title={t('servers.groups.noColor')}
                onClick={() => onChange(null)}
                className={cn(
                    'border-border text-muted-foreground flex h-6 w-6 items-center justify-center rounded-full border',
                    value === null && 'ring-primary ring-2 ring-offset-1 ring-offset-transparent',
                )}
            >
                <X className='h-3 w-3' />
            </button>
            {SERVER_GROUP_COLORS.map((color) => (
                <button
                    key={color}
                    type='button'
                    role='radio'
                    aria-checked={value === color}
                    aria-label={color}
                    onClick={() => onChange(color)}
                    className={cn(
                        'h-6 w-6 rounded-full border border-black/10 dark:border-white/10',
                        value === color && 'ring-primary ring-2 ring-offset-1 ring-offset-transparent',
                    )}
                    style={{ backgroundColor: color }}
                />
            ))}
        </div>
    );
}

/** Create, rename, recolor and delete server groups, and choose the servers of each group. */
export function ServerGroupsDialog({ open, onClose, groups, onGroupsChange, t }: ServerGroupsDialogProps) {
    const [newName, setNewName] = useState('');
    const [newColor, setNewColor] = useState<string | null>(SERVER_GROUP_COLORS[0]);
    const [busy, setBusy] = useState(false);
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [editName, setEditName] = useState('');
    const [editColor, setEditColor] = useState<string | null>(null);
    const [servers, setServers] = useState<ServerOption[]>([]);
    const [serversLoading, setServersLoading] = useState(false);
    const [serverSearch, setServerSearch] = useState('');
    const [members, setMembers] = useState<string[]>([]);

    const selected = useMemo(() => groups.find((group) => group.id === selectedId) ?? null, [groups, selectedId]);

    useEffect(() => {
        if (!open) return;
        setServersLoading(true);
        serversApi
            .getServers(false, 1, 1000)
            .then((response) =>
                setServers(
                    (Array.isArray(response.servers) ? response.servers : []).map((server) => ({
                        uuidShort: server.uuidShort,
                        name: server.name,
                    })),
                ),
            )
            .catch((error) => toast.error(getApiErrorMessage(error, t, 'servers.groups.loadServersFailed')))
            .finally(() => setServersLoading(false));
    }, [open, t]);

    useEffect(() => {
        if (open && selectedId === null && groups.length > 0) {
            setSelectedId(groups[0].id);
        }
        if (selectedId !== null && !groups.some((group) => group.id === selectedId)) {
            setSelectedId(groups[0]?.id ?? null);
        }
    }, [open, groups, selectedId]);

    useEffect(() => {
        setMembers(selected ? selected.server_uuids : []);
        setServerSearch('');
    }, [selected]);

    const dirty = useMemo(() => {
        if (!selected) return false;
        const current = [...selected.server_uuids].sort().join(',');
        return current !== [...members].sort().join(',');
    }, [selected, members]);

    const visibleServers = useMemo(() => {
        const query = serverSearch.trim().toLowerCase();
        return query === ''
            ? servers
            : servers.filter(
                  (server) =>
                      server.name.toLowerCase().includes(query) || server.uuidShort.toLowerCase().includes(query),
              );
    }, [servers, serverSearch]);

    const run = async (action: () => Promise<ServerGroup[]>, success: string, failure: string) => {
        setBusy(true);
        try {
            const next = await action();
            onGroupsChange(next);
            toast.success(t(success));
            return next;
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, failure));
            return null;
        } finally {
            setBusy(false);
        }
    };

    const create = async () => {
        const name = newName.trim();
        if (name === '') return;
        const next = await run(
            () => serverGroupsApi.create(name, newColor),
            'servers.groups.created',
            'servers.groups.createFailed',
        );
        if (next) {
            setNewName('');
            const created = next.reduce<ServerGroup | null>(
                (latest, group) => (latest === null || group.id > latest.id ? group : latest),
                null,
            );
            if (created) setSelectedId(created.id);
        }
    };

    const startEdit = (group: ServerGroup) => {
        setEditingId(group.id);
        setEditName(group.name);
        setEditColor(group.color);
    };

    const saveEdit = async () => {
        if (editingId === null || editName.trim() === '') return;
        const id = editingId;
        const next = await run(
            () => serverGroupsApi.update(id, { name: editName.trim(), color: editColor }),
            'servers.groups.updated',
            'servers.groups.updateFailed',
        );
        if (next) setEditingId(null);
    };

    const remove = async (group: ServerGroup) => {
        if (!confirm(t('servers.groups.deleteConfirm', { name: group.name }))) return;
        await run(() => serverGroupsApi.remove(group.id), 'servers.groups.deleted', 'servers.groups.deleteFailed');
    };

    const saveMembers = async () => {
        if (!selected) return;
        const id = selected.id;
        await run(
            () => serverGroupsApi.setServers(id, members),
            'servers.groups.serversSaved',
            'servers.groups.serversSaveFailed',
        );
    };

    const toggleMember = (uuidShort: string) =>
        setMembers((prev) => (prev.includes(uuidShort) ? prev.filter((u) => u !== uuidShort) : [...prev, uuidShort]));

    return (
        <Dialog open={open} onClose={() => !busy && onClose()} className='max-w-4xl'>
            <div className='space-y-5 p-2' data-testid='server-groups-dialog'>
                <DialogHeader>
                    <div className='flex items-start gap-4'>
                        <div className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                            <Layers className='h-4 w-4' />
                        </div>
                        <div className='min-w-0 flex-1 space-y-0.5'>
                            <DialogTitle>{t('servers.groups.manageTitle')}</DialogTitle>
                            <DialogDescription>{t('servers.groups.manageDescription')}</DialogDescription>
                        </div>
                        <button
                            type='button'
                            onClick={() => !busy && onClose()}
                            aria-label={t('common.close')}
                            title={t('common.close')}
                            className='text-muted-foreground hover:text-foreground hover:bg-muted focus-visible:ring-ring/60 -mt-1 -mr-2 flex h-10 w-10 shrink-0 items-center justify-center rounded-lg outline-none focus-visible:ring-2'
                            data-testid='server-groups-close'
                        >
                            <X className='h-5 w-5' />
                        </button>
                    </div>
                </DialogHeader>

                <div className='grid gap-4 md:grid-cols-[minmax(0,18rem)_minmax(0,1fr)]'>
                    <div className='space-y-3'>
                        <div className='border-border/60 space-y-3 rounded-lg border p-3'>
                            <Input
                                value={newName}
                                onChange={(e) => setNewName(e.target.value)}
                                maxLength={100}
                                placeholder={t('servers.groups.namePlaceholder')}
                                aria-label={t('servers.groups.name')}
                                data-testid='server-group-new-name'
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        void create();
                                    }
                                }}
                            />
                            <ColorPicker value={newColor} onChange={setNewColor} t={t} />
                            <Button
                                size='sm'
                                className='w-full'
                                onClick={() => void create()}
                                disabled={busy || newName.trim() === ''}
                                data-testid='server-group-create'
                            >
                                <Plus className='mr-1.5 h-4 w-4' />
                                {t('servers.groups.create')}
                            </Button>
                        </div>

                        <div className='max-h-80 space-y-1 overflow-y-auto pr-1'>
                            {groups.length === 0 && (
                                <p className='text-muted-foreground px-1 py-4 text-center text-sm'>
                                    {t('servers.groups.noGroups')}
                                </p>
                            )}
                            {groups.map((group) =>
                                editingId === group.id ? (
                                    <div key={group.id} className='border-primary/40 space-y-2 rounded-lg border p-2'>
                                        <Input
                                            value={editName}
                                            onChange={(e) => setEditName(e.target.value)}
                                            maxLength={100}
                                            aria-label={t('servers.groups.name')}
                                            data-testid='server-group-edit-name'
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    void saveEdit();
                                                }
                                                if (e.key === 'Escape') setEditingId(null);
                                            }}
                                        />
                                        <ColorPicker value={editColor} onChange={setEditColor} t={t} />
                                        <div className='flex gap-2'>
                                            <Button
                                                size='sm'
                                                className='flex-1'
                                                onClick={() => void saveEdit()}
                                                disabled={busy || editName.trim() === ''}
                                                data-testid='server-group-edit-save'
                                            >
                                                <Check className='mr-1 h-4 w-4' />
                                                {t('common.save')}
                                            </Button>
                                            <Button size='sm' variant='ghost' onClick={() => setEditingId(null)}>
                                                {t('common.cancel')}
                                            </Button>
                                        </div>
                                    </div>
                                ) : (
                                    <div
                                        key={group.id}
                                        className={cn(
                                            'flex items-center gap-2 rounded-lg border px-2 py-1.5 transition-colors',
                                            selectedId === group.id
                                                ? 'border-primary/40 bg-primary/5'
                                                : 'hover:bg-muted border-transparent',
                                        )}
                                    >
                                        <button
                                            type='button'
                                            className='flex min-w-0 flex-1 items-center gap-2 py-1 text-left text-sm'
                                            onClick={() => setSelectedId(group.id)}
                                            data-testid={`server-group-row-${group.id}`}
                                        >
                                            <span
                                                className='border-border h-3 w-3 shrink-0 rounded-full border'
                                                style={{ backgroundColor: group.color ?? 'transparent' }}
                                                aria-hidden
                                            />
                                            <span className='truncate font-medium'>{group.name}</span>
                                            <span className='text-muted-foreground ml-auto text-xs tabular-nums'>
                                                {group.server_uuids.length}
                                            </span>
                                        </button>
                                        <button
                                            type='button'
                                            className='text-muted-foreground hover:text-foreground hover:bg-muted rounded-lg p-1.5'
                                            onClick={() => startEdit(group)}
                                            aria-label={t('servers.groups.rename')}
                                            title={t('servers.groups.rename')}
                                        >
                                            <Pencil className='h-3.5 w-3.5' />
                                        </button>
                                        <button
                                            type='button'
                                            className='text-destructive hover:bg-destructive/10 rounded-lg p-1.5'
                                            onClick={() => void remove(group)}
                                            aria-label={t('common.delete')}
                                            title={t('common.delete')}
                                            disabled={busy}
                                        >
                                            <Trash2 className='h-3.5 w-3.5' />
                                        </button>
                                    </div>
                                ),
                            )}
                        </div>
                    </div>

                    <div className='border-border/60 flex min-h-[20rem] flex-col rounded-lg border'>
                        {selected ? (
                            <>
                                <div className='border-border/60 space-y-3 border-b p-3'>
                                    <p className='text-sm font-semibold'>
                                        {t('servers.groups.serversIn', { name: selected.name })}
                                    </p>
                                    <Input
                                        value={serverSearch}
                                        onChange={(e) => setServerSearch(e.target.value)}
                                        placeholder={t('servers.groups.searchServers')}
                                        icon={<Search className='h-4 w-4' />}
                                    />
                                </div>
                                <div className='max-h-72 flex-1 space-y-1 overflow-y-auto p-2'>
                                    {serversLoading ? (
                                        <div className='flex justify-center py-8'>
                                            <Loader2 className='text-muted-foreground h-5 w-5 animate-spin' />
                                        </div>
                                    ) : visibleServers.length === 0 ? (
                                        <p className='text-muted-foreground py-8 text-center text-sm'>
                                            {t('servers.groups.noServers')}
                                        </p>
                                    ) : (
                                        visibleServers.map((server) => (
                                            <button
                                                key={server.uuidShort}
                                                type='button'
                                                role='checkbox'
                                                aria-checked={members.includes(server.uuidShort)}
                                                onClick={() => toggleMember(server.uuidShort)}
                                                className='hover:bg-muted focus-visible:ring-ring/60 flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left text-sm outline-none focus-visible:ring-2'
                                                data-testid={`server-group-member-${server.uuidShort}`}
                                            >
                                                <span
                                                    className={cn(
                                                        'flex h-5 w-5 shrink-0 items-center justify-center rounded-md border transition-colors',
                                                        members.includes(server.uuidShort)
                                                            ? 'bg-primary border-primary text-primary-foreground'
                                                            : 'border-border/70 bg-background',
                                                    )}
                                                    aria-hidden
                                                >
                                                    {members.includes(server.uuidShort) && (
                                                        <Check className='h-3.5 w-3.5' strokeWidth={4} />
                                                    )}
                                                </span>
                                                <span className='min-w-0 flex-1 truncate font-medium'>
                                                    {server.name}
                                                </span>
                                                <span className='text-muted-foreground font-mono text-xs'>
                                                    {server.uuidShort}
                                                </span>
                                            </button>
                                        ))
                                    )}
                                </div>
                                <div className='border-border/60 flex items-center justify-between gap-3 border-t p-3'>
                                    <span className='text-muted-foreground text-xs'>
                                        {t('servers.groups.selectedCount', { count: String(members.length) })}
                                    </span>
                                    <Button
                                        size='sm'
                                        onClick={() => void saveMembers()}
                                        disabled={busy || !dirty}
                                        data-testid='server-group-save-servers'
                                    >
                                        {busy ? <Loader2 className='mr-1.5 h-4 w-4 animate-spin' /> : null}
                                        {t('servers.groups.saveServers')}
                                    </Button>
                                </div>
                            </>
                        ) : (
                            <div className='text-muted-foreground flex flex-1 items-center justify-center p-6 text-center text-sm'>
                                {t('servers.groups.pickGroup')}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </Dialog>
    );
}
