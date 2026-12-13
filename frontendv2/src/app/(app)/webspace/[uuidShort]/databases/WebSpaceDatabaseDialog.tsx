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
import { AlertTriangle, ChevronDown, Database, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { Input } from '@/components/featherui/Input';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { WebSpacePageWidgets } from '@/components/webspace/WebSpacePageWidgets';
import { getApiErrorMessage } from '@/lib/api-errors';
import { useIpMask } from '@/hooks/useIpMask';
import { cn } from '@/lib/utils';

interface DatabaseHost {
    id: number;
    name: string;
    database_type: string;
    database_host?: string;
    database_port?: number;
}

interface WebSpaceDatabaseDialogProps {
    uuidShort: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Why no database can be made right now (limit reached, databases off), shown instead of creating. */
    blockedReason?: string | null;
    onCreated: () => void;
}

const EMPTY_FORM = { database_host_id: '', database_name: '', remote: '%', max_connections: 0 };

/** Create a webspace database on top of the list (was its own page). */
export function WebSpaceDatabaseDialog({
    uuidShort,
    open,
    onOpenChange,
    blockedReason,
    onCreated,
}: WebSpaceDatabaseDialogProps) {
    const { t } = useTranslation();
    const privacyMask = useIpMask();
    const [hosts, setHosts] = React.useState<DatabaseHost[]>([]);
    const [loadingHosts, setLoadingHosts] = React.useState(false);
    const [saving, setSaving] = React.useState(false);
    const [showAdvanced, setShowAdvanced] = React.useState(false);
    const [form, setForm] = React.useState(EMPTY_FORM);

    React.useEffect(() => {
        if (!open) return;
        setForm(EMPTY_FORM);
        setShowAdvanced(false);
        let cancelled = false;
        setLoadingHosts(true);
        axios
            .get(`/api/user/webspaces/${uuidShort}/databases/hosts`)
            .then(({ data }) => {
                if (cancelled) return;
                const list = (data?.data?.hosts || []) as DatabaseHost[];
                setHosts(list);
                if (list.length === 1) setForm((prev) => ({ ...prev, database_host_id: String(list[0].id) }));
            })
            .catch((error) => {
                if (!cancelled) toast.error(getApiErrorMessage(error, t, 'webSpaces.databases.loadFailed'));
            })
            .finally(() => {
                if (!cancelled) setLoadingHosts(false);
            });
        return () => {
            cancelled = true;
        };
    }, [open, uuidShort, t]);

    const blocked = Boolean(blockedReason);
    const disabled = saving || blocked;

    const handleCreate = async () => {
        if (blocked) {
            toast.error(blockedReason);
            return;
        }
        if (!form.database_host_id || !form.database_name.trim()) {
            toast.error(t('webSpaces.databases.selectHostAndName'));
            return;
        }
        setSaving(true);
        try {
            const { data } = await axios.post(`/api/user/webspaces/${uuidShort}/databases`, {
                database_host_id: Number(form.database_host_id),
                database_name: form.database_name.trim(),
                remote: form.remote.trim() || '%',
                max_connections: Number(form.max_connections) || 0,
            });
            toast.success(t('webSpaces.databases.created'));
            if (data?.data?.password) {
                toast.message(t('webSpaces.databases.passwordToast', { password: String(data.data.password) }), {
                    duration: 10000,
                });
            }
            onOpenChange(false);
            onCreated();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'webSpaces.databases.createFailed'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Database}
            title={t('webSpaces.databases.createDatabase')}
            description={t('webSpaces.databases.createDatabaseDescription')}
            submitLabel={t('webSpaces.databases.create')}
            onSubmit={handleCreate}
            submitting={saving}
            submitDisabled={blocked || loadingHosts || hosts.length === 0}
        >
            <WebSpacePageWidgets pageId='webspace-databases-new'>
                {blockedReason && (
                    <p className='text-foreground flex items-start gap-2 rounded-lg border border-yellow-500/30 bg-yellow-500/[0.04] px-3 py-2 text-sm [&_svg]:text-yellow-500'>
                        <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0' />
                        {blockedReason}
                    </p>
                )}
                {loadingHosts ? (
                    <div className='text-muted-foreground flex items-center gap-2 py-6 text-sm'>
                        <Loader2 className='h-4 w-4 animate-spin' />
                        {t('common.loading')}
                    </div>
                ) : (
                    <>
                        <FormField
                            label={t('webSpaces.databases.databaseName')}
                            required
                            htmlFor='ws-db-name'
                            hint={t('webSpaces.databases.databaseNameHelp')}
                        >
                            <Input
                                id='ws-db-name'
                                autoFocus
                                value={form.database_name}
                                onChange={(e) => setForm({ ...form, database_name: e.target.value })}
                                placeholder={t('webSpaces.databases.namePlaceholder')}
                                disabled={disabled}
                            />
                        </FormField>
                        <FormField
                            label={t('webSpaces.databases.databaseHost')}
                            required
                            hint={hosts.length === 0 ? t('webSpaces.databases.noDatabaseHostsDescription') : undefined}
                        >
                            <HeadlessSelect
                                value={form.database_host_id}
                                onChange={(val) => setForm({ ...form, database_host_id: String(val) })}
                                options={hosts.map((h) => ({
                                    id: String(h.id),
                                    name: `${h.name} (${h.database_type})${
                                        h.database_host
                                            ? ` - ${privacyMask.endpoint(h.database_host, h.database_port ?? '')}`
                                            : ''
                                    }`,
                                }))}
                                placeholder={
                                    hosts.length === 0
                                        ? t('webSpaces.databases.noDatabaseHosts')
                                        : t('webSpaces.databases.selectDatabaseHost')
                                }
                                disabled={disabled || hosts.length === 0}
                                buttonClassName='h-10 rounded-lg text-sm'
                            />
                        </FormField>
                        <button
                            type='button'
                            onClick={() => setShowAdvanced((v) => !v)}
                            className='text-muted-foreground hover:text-foreground flex items-center gap-1 text-sm transition-colors'
                            aria-expanded={showAdvanced}
                        >
                            <ChevronDown
                                className={cn('h-4 w-4 transition-transform', !showAdvanced && '-rotate-90')}
                            />
                            {t('common.advanced')}
                        </button>
                        {showAdvanced && (
                            <div className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                                <FormField
                                    label={t('serverDatabases.remoteAccess')}
                                    hint={t('serverDatabases.remoteAccessHelp')}
                                    htmlFor='ws-db-remote'
                                >
                                    <Input
                                        id='ws-db-remote'
                                        value={form.remote}
                                        onChange={(e) => setForm({ ...form, remote: e.target.value })}
                                        placeholder='%'
                                        disabled={disabled}
                                    />
                                </FormField>
                                <FormField label={t('serverDatabases.maxConnections')} htmlFor='ws-db-max-conn'>
                                    <Input
                                        id='ws-db-max-conn'
                                        type='number'
                                        min={0}
                                        value={form.max_connections}
                                        onChange={(e) =>
                                            setForm({ ...form, max_connections: parseInt(e.target.value, 10) || 0 })
                                        }
                                        disabled={disabled}
                                    />
                                </FormField>
                            </div>
                        )}
                    </>
                )}
            </WebSpacePageWidgets>
        </FormDialog>
    );
}
