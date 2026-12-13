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
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { AlertTriangle, ChevronDown, Database, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { Input } from '@/components/featherui/Input';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { cn } from '@/lib/utils';
import type { DatabaseHost } from '@/types/server';

const ENGINE_LABELS: Record<string, string> = {
    mariadb: 'MariaDB',
    mysql: 'MySQL',
    postgresql: 'PostgreSQL',
    redis: 'Redis',
    mongodb: 'MongoDB',
};

interface DatabaseCreateDialogProps {
    uuidShort: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Why a new database can't be made right now (limit reached, databases off), shown instead of creating. */
    blockedReason?: string | null;
    onCreated: () => void;
}

const EMPTY_FORM = { database_host_id: '', database_name: '', remote: '%', max_connections: 0, engine: '' };

/** Create a database from the list (was its own page). Hosts load when the dialog opens. */
export function DatabaseCreateDialog({
    uuidShort,
    open,
    onOpenChange,
    blockedReason,
    onCreated,
}: DatabaseCreateDialogProps) {
    const { t } = useTranslation();
    const router = useRouter();
    const { getWidgets, fetchWidgets } = usePluginWidgets('server-databases-new');
    const [hosts, setHosts] = React.useState<DatabaseHost[]>([]);
    const [loadingHosts, setLoadingHosts] = React.useState(false);
    const [saving, setSaving] = React.useState(false);
    const [showAdvanced, setShowAdvanced] = React.useState(false);
    const [form, setForm] = React.useState(EMPTY_FORM);

    React.useEffect(() => {
        if (!open) return;
        fetchWidgets();
        setShowAdvanced(false);
        setForm(EMPTY_FORM);
        let cancelled = false;
        setLoadingHosts(true);
        axios
            .get<{ success: boolean; data: DatabaseHost[] }>(`/api/user/servers/${uuidShort}/databases/hosts`)
            .then(({ data }) => {
                if (cancelled || !data?.success) return;
                const list = data.data || [];
                setHosts(list);
                if (list.length === 1) setForm((prev) => ({ ...prev, database_host_id: String(list[0].id) }));
            })
            .catch((error) => {
                if (!cancelled) toast.error(getApiErrorMessage(error, t, 'serverDatabases.failedToFetch'));
            })
            .finally(() => {
                if (!cancelled) setLoadingHosts(false);
            });
        return () => {
            cancelled = true;
        };
    }, [open, uuidShort, t, fetchWidgets]);

    const selectedHost = hosts.find((h) => String(h.id) === form.database_host_id);
    const nestEngines = selectedHost?.feathernest?.engines ?? [];
    const isNestHost = nestEngines.length > 0;
    const engine = isNestHost && nestEngines.includes(form.engine as never) ? form.engine : (nestEngines[0] ?? '');
    const blocked = Boolean(blockedReason);
    const disabled = saving || blocked;

    const handleCreate = async () => {
        if (blocked) {
            toast.error(blockedReason);
            return;
        }
        if (!form.database_host_id) {
            toast.error(t('serverDatabases.noHostSelected'));
            return;
        }
        if (!form.database_name.trim()) {
            toast.error(t('serverDatabases.databaseNameRequired'));
            return;
        }
        setSaving(true);
        try {
            const { data } = await axios.post(
                `/api/user/servers/${uuidShort}/databases`,
                isNestHost
                    ? {
                          database_host_id: Number(form.database_host_id),
                          database_name: form.database_name.trim(),
                          engine,
                      }
                    : {
                          database_host_id: Number(form.database_host_id),
                          database_name: form.database_name.trim(),
                          remote: form.remote.trim() || '%',
                          max_connections: Number(form.max_connections) || 0,
                      },
            );
            if (data?.success) {
                toast.success(t('serverDatabases.createSuccess'));
                onOpenChange(false);
                if (isNestHost && data.data?.id) {
                    router.push(`/server/${uuidShort}/databases/${data.data.id}/instance`);
                } else {
                    onCreated();
                }
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverDatabases.createFailed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.createFailed'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Database}
            title={t('serverDatabases.createDatabase')}
            description={t('serverDatabases.createDatabaseDescription')}
            submitLabel={t('serverDatabases.create')}
            onSubmit={handleCreate}
            submitting={saving}
            submitDisabled={blocked || loadingHosts || hosts.length === 0}
        >
            <WidgetRenderer widgets={getWidgets('server-databases-new', 'top-of-page')} />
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
                        label={t('serverDatabases.databaseName')}
                        required
                        htmlFor='db-name'
                        hint={t('serverDatabases.databaseNameHelp')}
                    >
                        <Input
                            id='db-name'
                            autoFocus
                            value={form.database_name}
                            onChange={(e) => setForm({ ...form, database_name: e.target.value })}
                            placeholder={t('serverDatabases.databaseNamePlaceholder')}
                            disabled={disabled}
                        />
                    </FormField>

                    <FormField
                        label={t('serverDatabases.databaseHost')}
                        required
                        hint={hosts.length === 0 ? t('serverDatabases.noDatabaseHostsDescription') : undefined}
                    >
                        <HeadlessSelect
                            value={form.database_host_id}
                            onChange={(val) => setForm({ ...form, database_host_id: String(val) })}
                            options={hosts.map((h) => ({
                                id: String(h.id),
                                name: h.feathernest
                                    ? `${h.name} (${t('serverDatabases.instance.dedicatedHost')})`
                                    : `${h.name} (${h.database_type}) - ${h.database_subdomain || h.database_host}:${h.database_port}`,
                            }))}
                            placeholder={
                                hosts.length === 0
                                    ? t('serverDatabases.noDatabaseHosts')
                                    : t('serverDatabases.selectDatabaseHost')
                            }
                            disabled={disabled || hosts.length === 0}
                            buttonClassName='h-10 rounded-lg text-sm'
                        />
                    </FormField>

                    {isNestHost ? (
                        <FormField
                            label={t('serverDatabases.instance.engine')}
                            required
                            hint={
                                selectedHost?.feathernest?.exposure === 'private'
                                    ? t('serverDatabases.instance.engineHelpPrivate')
                                    : t('serverDatabases.instance.engineHelp')
                            }
                        >
                            <HeadlessSelect
                                value={engine}
                                onChange={(val) => setForm({ ...form, engine: String(val) })}
                                options={nestEngines.map((e) => ({ id: e, name: ENGINE_LABELS[e] ?? e }))}
                                disabled={disabled}
                                buttonClassName='h-10 rounded-lg text-sm'
                            />
                        </FormField>
                    ) : (
                        <div className='space-y-3'>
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
                                        htmlFor='db-remote'
                                    >
                                        <Input
                                            id='db-remote'
                                            value={form.remote}
                                            onChange={(e) => setForm({ ...form, remote: e.target.value })}
                                            placeholder='%'
                                            disabled={disabled}
                                        />
                                    </FormField>
                                    <FormField
                                        label={t('serverDatabases.maxConnections')}
                                        hint={t('serverDatabases.maxConnectionsHelp')}
                                        htmlFor='db-max-conn'
                                    >
                                        <Input
                                            id='db-max-conn'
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
                        </div>
                    )}
                </>
            )}
            <div className={cn(!getWidgets('server-databases-new', 'bottom-of-page').length && 'hidden')}>
                <WidgetRenderer widgets={getWidgets('server-databases-new', 'bottom-of-page')} />
            </div>
        </FormDialog>
    );
}
