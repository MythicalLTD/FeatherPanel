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

import { useState } from 'react';
import Link from 'next/link';
import axios from 'axios';
import { toast } from 'sonner';
import { ExternalLink, Globe, Link2Off, Loader2, MonitorCog, Plus } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Badge } from '@/components/ui/badge';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CheckboxField } from '@/components/ui/checkbox';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { TEAM_PERMISSIONS, teamCan, type TeamBatchResult, type TeamDetail } from '@/lib/teams';

type Kind = 'vds' | 'webspaces';

/** One row of a shared VDS or WebSpace, whichever it is. */
type Row = {
    ref: string;
    name: string;
    detail: string | null;
    status: string | null;
    suspended: boolean;
    owner: string | null;
    node: string | null;
    addedBy: string | null;
    canDetach: boolean;
    href: string;
};

type Available = { ref: string; name: string; description: string | null };

const MAX_BATCH = 50;

/** Literal keys so the translation scanners see them. */
const LABELS = {
    vds: {
        title: 'teams.vds.title',
        description: 'teams.vds.description',
        attach: 'teams.vds.attach',
        attached: 'teams.vds.attached',
        emptyTitle: 'teams.vds.emptyTitle',
        emptyDescription: 'teams.vds.emptyDescription',
        detach: 'teams.vds.detach',
        detached: 'teams.vds.detached',
        attachTitle: 'teams.vds.attachTitle',
        attachDescription: 'teams.vds.attachDescription',
        noneAvailable: 'teams.vds.noneAvailable',
        detachTitle: 'teams.vds.detachTitle',
        detachDescription: 'teams.vds.detachDescription',
    },
    webspaces: {
        title: 'teams.webspaces.title',
        description: 'teams.webspaces.description',
        attach: 'teams.webspaces.attach',
        attached: 'teams.webspaces.attached',
        emptyTitle: 'teams.webspaces.emptyTitle',
        emptyDescription: 'teams.webspaces.emptyDescription',
        detach: 'teams.webspaces.detach',
        detached: 'teams.webspaces.detached',
        attachTitle: 'teams.webspaces.attachTitle',
        attachDescription: 'teams.webspaces.attachDescription',
        noneAvailable: 'teams.webspaces.noneAvailable',
        detachTitle: 'teams.webspaces.detachTitle',
        detachDescription: 'teams.webspaces.detachDescription',
    },
} as const;

function rowsOf(detail: TeamDetail, kind: Kind): Row[] {
    if (kind === 'vds') {
        return (detail.vds ?? []).map((vds) => ({
            ref: String(vds.id),
            name: vds.name,
            detail: vds.ip_address,
            status: vds.status,
            suspended: vds.suspended,
            owner: vds.owner_username,
            node: vds.node_name,
            addedBy: vds.added_by,
            canDetach: vds.can_detach,
            href: `/vds/${vds.id}`,
        }));
    }
    return (detail.webspaces ?? []).map((space) => ({
        ref: space.uuidShort,
        name: space.name,
        detail: null,
        status: space.status,
        suspended: space.suspended,
        owner: space.owner_username,
        node: space.node_name,
        addedBy: space.added_by,
        canDetach: space.can_detach,
        href: `/webspace/${space.uuidShort}`,
    }));
}

/**
 * VDS or WebSpaces shared with a team: list, open, add (owner only) and remove.
 */
export function TeamResourcesSection({
    kind,
    detail,
    reload,
}: {
    kind: Kind;
    detail: TeamDetail;
    reload: () => Promise<void>;
}) {
    const { t } = useTranslation();
    const canManage = teamCan(detail, TEAM_PERMISSIONS.SERVERS_MANAGE);
    const [attachOpen, setAttachOpen] = useState(false);
    const [available, setAvailable] = useState<Available[]>([]);
    const [loadingAvailable, setLoadingAvailable] = useState(false);
    const [selected, setSelected] = useState<string[]>([]);
    const [attaching, setAttaching] = useState(false);
    const [detachTarget, setDetachTarget] = useState<Row | null>(null);
    const [detaching, setDetaching] = useState(false);
    const base = `/api/user/teams/${detail.team.uuid}`;
    const L = LABELS[kind];
    const Icon = kind === 'vds' ? MonitorCog : Globe;
    const rows = rowsOf(detail, kind);

    const openAttach = async () => {
        setAttachOpen(true);
        setSelected([]);
        setLoadingAvailable(true);
        try {
            const { data } = await axios.get(`${base}/servers/available`);
            const list: Array<{ id?: number; uuidShort?: string; name: string; description: string | null }> =
                data?.data?.[kind] ?? [];
            setAvailable(
                list.map((item) => ({
                    ref: kind === 'vds' ? String(item.id) : String(item.uuidShort),
                    name: item.name,
                    description: item.description,
                })),
            );
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.servers.loadAvailableFailed'));
        } finally {
            setLoadingAvailable(false);
        }
    };

    const attach = async () => {
        if (selected.length === 0) return;
        setAttaching(true);
        try {
            const { data } = await axios.post(`${base}/${kind}`, { [kind]: selected });
            const results: TeamBatchResult[] = data?.data?.results ?? [];
            const added = results.filter((result) => result.ok).length;
            if (added > 0) {
                toast.success(t(L.attached, { count: String(added) }));
            }
            for (const result of results.filter((entry) => !entry.ok)) {
                const name = available.find((item) => item.ref === result.resource)?.name ?? result.resource ?? '';
                toast.error(`${name}: ${getApiErrorMessageFromPayload(result, t, 'teams.servers.attachFailed')}`);
            }
            setAttachOpen(false);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.servers.attachFailed'));
        } finally {
            setAttaching(false);
        }
    };

    const detach = async () => {
        if (!detachTarget) return;
        setDetaching(true);
        try {
            await axios.delete(`${base}/${kind}/${detachTarget.ref}`);
            toast.success(t(L.detached));
            setDetachTarget(null);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.servers.detachFailed'));
        } finally {
            setDetaching(false);
        }
    };

    return (
        <div className='space-y-4' data-testid={`team-${kind}-section`}>
            <div className='flex flex-wrap items-center justify-between gap-3'>
                <div>
                    <h3 className='text-base font-semibold'>{t(L.title)}</h3>
                    <p className='text-muted-foreground text-sm'>{t(L.description)}</p>
                </div>
                {canManage && (
                    <Button
                        size='sm'
                        variant='outline'
                        onClick={() => void openAttach()}
                        data-testid={`team-${kind}-attach-open`}
                    >
                        <Plus className='mr-1 h-4 w-4' />
                        {t(L.attach)}
                    </Button>
                )}
            </div>

            {rows.length === 0 ? (
                <EmptyState icon={Icon} title={t(L.emptyTitle)} description={t(L.emptyDescription)} />
            ) : (
                <ResourceTable>
                    {rows.map((row) => (
                        <ResourceCard
                            key={row.ref}
                            icon={Icon}
                            title={row.name}
                            subtitle={t('teams.servers.subtitle', { owner: row.owner ?? '-', node: row.node ?? '-' })}
                            badges={
                                <Badge variant={row.suspended ? 'destructive' : 'secondary'} className='capitalize'>
                                    {row.suspended ? t('teams.resources.suspended') : (row.status ?? '-')}
                                </Badge>
                            }
                            description={
                                <span className='text-muted-foreground flex flex-wrap items-center gap-3 text-xs'>
                                    {row.detail && <span className='font-mono'>{row.detail}</span>}
                                    {row.addedBy && <span>{t('teams.servers.addedBy', { user: row.addedBy })}</span>}
                                </span>
                            }
                            actions={
                                <div className='flex items-center gap-1'>
                                    <Button size='sm' variant='outline' asChild>
                                        <Link href={row.href}>
                                            <ExternalLink className='mr-1 h-4 w-4' />
                                            {t('teams.resources.open')}
                                        </Link>
                                    </Button>
                                    {row.canDetach && (
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => setDetachTarget(row)}
                                            title={t(L.detach)}
                                            aria-label={t(L.detach)}
                                        >
                                            <Link2Off className='h-4 w-4' />
                                        </Button>
                                    )}
                                </div>
                            }
                        />
                    ))}
                </ResourceTable>
            )}

            <Dialog open={attachOpen} onOpenChange={(open) => !attaching && setAttachOpen(open)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t(L.attachTitle)}</DialogTitle>
                        <DialogDescription>{t(L.attachDescription)}</DialogDescription>
                    </DialogHeader>
                    <div className='space-y-3 py-2'>
                        {loadingAvailable ? (
                            <Loader2 className='text-muted-foreground h-5 w-5 animate-spin' />
                        ) : available.length === 0 ? (
                            <p className='text-muted-foreground text-sm'>{t(L.noneAvailable)}</p>
                        ) : (
                            <>
                                <p className='text-muted-foreground text-sm'>
                                    {t('teams.servers.selectedCount', { count: String(selected.length) })}
                                </p>
                                <div
                                    className='max-h-72 space-y-2 overflow-y-auto rounded-md border p-3'
                                    data-testid={`team-${kind}-attach-list`}
                                >
                                    {available.map((item) => (
                                        <CheckboxField
                                            key={item.ref}
                                            checked={selected.includes(item.ref)}
                                            onCheckedChange={(checked) =>
                                                setSelected((current) =>
                                                    checked
                                                        ? [...current, item.ref]
                                                        : current.filter((value) => value !== item.ref),
                                                )
                                            }
                                            label={item.name}
                                            description={item.description ?? undefined}
                                        />
                                    ))}
                                </div>
                                {selected.length > MAX_BATCH && (
                                    <p className='text-sm text-red-600 dark:text-red-400'>
                                        {t('teams.servers.tooMany', { max: String(MAX_BATCH) })}
                                    </p>
                                )}
                            </>
                        )}
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setAttachOpen(false)} disabled={attaching}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            onClick={() => void attach()}
                            disabled={selected.length === 0 || selected.length > MAX_BATCH || attaching}
                            data-testid={`team-${kind}-attach`}
                        >
                            {attaching && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t(L.attach)}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={detachTarget !== null}
                onOpenChange={(open) => !open && setDetachTarget(null)}
                title={t(L.detachTitle)}
                description={t(L.detachDescription, { name: detachTarget?.name ?? '' })}
                confirmLabel={t(L.detach)}
                cancelLabel={t('common.cancel')}
                onConfirm={detach}
                loading={detaching}
            />
        </div>
    );
}
