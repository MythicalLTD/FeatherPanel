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

import { BlockedState } from '@/components/featherui/BlockedState';
import * as React from 'react';
import { useParams, usePathname, useRouter } from 'next/navigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { Button } from '@/components/featherui/Button';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { Dialog, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { Info, Shield, RefreshCw, Plus, Pencil, Trash2, Loader2 } from 'lucide-react';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { cn, isEnabled } from '@/lib/utils';
import axios from 'axios';
import { toast } from 'sonner';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { useHideServerIps } from '@/contexts/PreferencesContext';
import { maskEndpointKeepPort } from '@/lib/ip-mask';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import type {
    FirewallRule,
    CreateFirewallRuleRequest,
    FirewallRulesResponse,
    AllocationItem,
    AllocationsResponse,
} from '@/types/server';
import { safeBack } from '@/lib/safe-back';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { PageLoading } from '@/components/featherui/PageLoading';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { formatApiDate } from '@/lib/dateUtils';

export default function ServerFirewallPage() {
    const params = useParams();
    const pathname = usePathname();
    const router = useRouter();
    const uuidShort = params.uuidShort as string;
    const { t } = useTranslation();
    const { settings, loading: settingsLoading } = useSettings();
    const hideIps = useHideServerIps();

    const { hasPermission, loading: permissionsLoading, server } = useServerPermissions(uuidShort);
    const canRead = hasPermission('allocation.read') || hasPermission('firewall.read');
    const canManage = hasPermission('allocation.update') || hasPermission('firewall.manage');

    const [rules, setRules] = React.useState<FirewallRule[]>([]);
    const [loading, setLoading] = React.useState(true);
    const [allocations, setAllocations] = React.useState<AllocationItem[]>([]);

    const [isModalOpen, setIsModalOpen] = React.useState(false);
    const [isEditing, setIsEditing] = React.useState(false);
    const [currentRule, setCurrentRule] = React.useState<FirewallRule | null>(null);

    const [formData, setFormData] = React.useState<CreateFirewallRuleRequest>({
        remote_ip: '',
        server_port: 0,
        priority: 1,
        type: 'allow',
        protocol: 'tcp',
    });
    const [selectedAllocationId, setSelectedAllocationId] = React.useState<string>('');
    const [saving, setSaving] = React.useState(false);

    const [deleteDialogOpen, setDeleteDialogOpen] = React.useState(false);
    const [ruleToDelete, setRuleToDelete] = React.useState<FirewallRule | null>(null);
    const [deleting, setDeleting] = React.useState(false);

    const firewallEnabled =
        isEnabled(settings?.server_allow_user_made_firewall) &&
        supportsDaemonFeature(server?.node?.capabilities, 'firewall', server?.node?.daemon_type);

    const { getWidgets, fetchWidgets } = usePluginWidgets('server-firewall');

    const fetchAllocations = React.useCallback(async () => {
        if (!uuidShort) return;
        try {
            const { data } = await axios.get<AllocationsResponse>(`/api/user/servers/${uuidShort}/allocations`);
            if (data.success) {
                setAllocations(data.data.allocations || []);
            }
        } catch (error) {
            console.error('Failed to fetch allocations:', error);
            toast.error(getApiErrorMessage(error, t, 'serverAllocations.failedToFetch'));
        }
    }, [uuidShort, t]);

    const [loadError, setLoadError] = React.useState<string | null>(null);

    const fetchRules = React.useCallback(async () => {
        if (!uuidShort || !firewallEnabled) return;

        setLoading(true);
        try {
            const { data } = await axios.get<FirewallRulesResponse>(`/api/user/servers/${uuidShort}/firewall`);
            setLoadError(null);
            if (data.success) {
                setRules(data.data.data || []);
            }
        } catch (error) {
            console.error('Failed to fetch firewall rules:', error);
            setLoadError(getApiErrorMessage(error, t, 'serverFirewall.fetchError'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, firewallEnabled, t]);

    React.useEffect(() => {
        if (!settingsLoading && !permissionsLoading) {
            if (firewallEnabled && canRead) {
                fetchRules();
                fetchAllocations();
            } else {
                setLoading(false);
            }
        }
    }, [settingsLoading, permissionsLoading, firewallEnabled, canRead, fetchRules, fetchAllocations]);

    React.useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const sortedRules = React.useMemo(() => {
        return [...rules].sort((a, b) => {
            if (a.priority !== b.priority) return a.priority - b.priority;
            return b.id - a.id;
        });
    }, [rules]);

    const openCreateModal = () => {
        setIsEditing(false);
        setCurrentRule(null);

        let defaultPort = 0;
        let defaultAllocId = '';

        if (allocations.length > 0) {
            const primary = allocations.find((a) => a.is_primary);
            if (primary) {
                defaultPort = primary.port;
                defaultAllocId = primary.id.toString();
            } else {
                defaultPort = allocations[0].port;
                defaultAllocId = allocations[0].id.toString();
            }
        }

        setFormData({
            remote_ip: '',
            server_port: defaultPort,
            priority: 1,
            type: 'allow',
            protocol: 'tcp',
        });
        setSelectedAllocationId(defaultAllocId);
        setIsModalOpen(true);
    };

    const openEditModal = (rule: FirewallRule) => {
        setIsEditing(true);
        setCurrentRule(rule);
        setFormData({
            remote_ip: rule.remote_ip,
            server_port: rule.server_port,
            priority: rule.priority,
            type: rule.type,
            protocol: rule.protocol,
        });

        const matchingAlloc = allocations.find((a) => a.port === rule.server_port);
        setSelectedAllocationId(matchingAlloc ? matchingAlloc.id.toString() : '');

        setIsModalOpen(true);
    };

    const handleAllocationChange = (value: string | number) => {
        const valString = value.toString();
        setSelectedAllocationId(valString);
        const alloc = allocations.find((a) => a.id.toString() === valString);
        if (alloc) {
            setFormData((prev) => ({ ...prev, server_port: alloc.port }));
        }
    };

    const handleSave = async () => {
        if (!formData.remote_ip) {
            toast.error(t('serverFirewall.validation.remoteIpRequired'));
            return;
        }

        setSaving(true);
        try {
            if (isEditing && currentRule) {
                const { data } = await axios.put<{ success: boolean; data: { data: FirewallRule }; message?: string }>(
                    `/api/user/servers/${uuidShort}/firewall/${currentRule.id}`,
                    formData,
                );
                if (data.success) {
                    toast.success(t('serverFirewall.updateSuccess'));
                    setRules((prev) => prev.map((r) => (r.id === currentRule.id ? data.data.data : r)));
                    setIsModalOpen(false);
                } else {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'serverFirewall.unknownError'));
                }
            } else {
                const { data } = await axios.post<{ success: boolean; data: { data: FirewallRule }; message?: string }>(
                    `/api/user/servers/${uuidShort}/firewall`,
                    formData,
                );
                if (data.success) {
                    toast.success(t('serverFirewall.createSuccess'));
                    setRules((prev) => [...prev, data.data.data]);
                    setIsModalOpen(false);
                } else {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'serverFirewall.unknownError'));
                }
            }
        } catch (error) {
            console.error('Failed to save rule:', error);
            toast.error(getApiErrorMessage(error, t, 'serverFirewall.unknownError'));
        } finally {
            setSaving(false);
        }
    };

    const promptDelete = (rule: FirewallRule) => {
        setRuleToDelete(rule);
        setDeleteDialogOpen(true);
    };

    const handleDelete = async () => {
        if (!ruleToDelete || deleting) return;

        setDeleting(true);
        const deletingRuleId = ruleToDelete.id;
        try {
            const { data, status } = await axios.delete(`/api/user/servers/${uuidShort}/firewall/${deletingRuleId}`);

            // 2xx with missing/empty body still counts as success (legacy 204 responses).
            if (status >= 200 && status < 300 && data?.success !== false) {
                toast.success(t('serverFirewall.deleteSuccess'));
                setRules((prev) => prev.filter((r) => r.id !== deletingRuleId));
                setDeleteDialogOpen(false);
                setRuleToDelete(null);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverFirewall.unknownError'));
            }
        } catch (error) {
            console.error('Failed to delete rule:', error);
            const axiosError = error as {
                response?: {
                    data?: {
                        message?: string;
                        error_message?: string;
                        error_code?: string;
                        errors?: Array<{ detail?: string }>;
                    };
                };
            };

            const detailMessage =
                axiosError.response?.data?.errors?.[0]?.detail ||
                axiosError.response?.data?.error_message ||
                axiosError.response?.data?.message ||
                '';
            const detailMessageLower = detailMessage.toLowerCase();
            const isAlreadyDeleted = detailMessageLower.includes('not found');

            // Wings can occasionally race and return "rule not found" for a rule
            // that was already removed; treat that case as a successful delete.
            if (isAlreadyDeleted) {
                setRules((prev) => prev.filter((r) => r.id !== deletingRuleId));
                setDeleteDialogOpen(false);
                setRuleToDelete(null);
                toast.success(t('serverFirewall.deleteSuccess'));
                return;
            }

            toast.error(getApiErrorMessage(error, t, 'serverFirewall.unknownError'));
        } finally {
            setDeleting(false);
        }
    };

    const allocationOptions = React.useMemo(
        () =>
            allocations.map((a) => ({
                id: a.id.toString(),
                name: `${maskEndpointKeepPort(a.ip, a.port, hideIps)} ${a.is_primary ? `(${t('serverAllocations.primary')})` : ''}`,
            })),
        [allocations, t, hideIps],
    );

    const typeOptions = [
        { id: 'allow', name: t('serverFirewall.allow') },
        { id: 'block', name: t('serverFirewall.block') },
    ];

    const protocolOptions = [
        { id: 'tcp', name: 'TCP' },
        { id: 'udp', name: 'UDP' },
    ];

    if (permissionsLoading || settingsLoading) {
        return <PageLoading />;
    }

    if (!canRead) {
        return (
            <BlockedState
                icon={Shield}
                title={t('common.accessDenied')}
                description={t('common.noPermission')}
                actionLabel={t('common.goBack')}
                onAction={() => safeBack(router)}
            />
        );
    }

    if (!firewallEnabled) {
        return (
            <div className='space-y-6'>
                <ServerPageHeader title={t('serverFirewall.title')} description={t('serverFirewall.description')} />
                <EmptyState
                    icon={Shield}
                    title={t('serverFirewall.featureDisabled')}
                    description={t('serverFirewall.featureDisabledDescription')}
                    action={
                        <Button variant='outline' size='default' onClick={() => safeBack(router)}>
                            {t('common.goBack')}
                        </Button>
                    }
                />
            </div>
        );
    }

    if (loading && rules.length === 0) {
        return (
            <div className='flex flex-col items-center justify-center py-24'>
                <div className='relative'>
                    <div className='bg-primary/10 relative rounded-full p-4'>
                        <Loader2 className='text-primary h-8 w-8 animate-spin' />
                    </div>
                </div>
                <span className='text-muted-foreground mt-4 animate-pulse'>{t('common.loading')}...</span>
            </div>
        );
    }
    const showHeaderCreateAction = canManage && firewallEnabled && rules.length > 0;

    return (
        <div key={pathname} className='space-y-6 pb-12'>
            <WidgetRenderer widgets={getWidgets('server-firewall', 'top-of-page')} />
            <ServerPageHeader
                title={t('serverFirewall.title')}
                description={t('serverFirewall.description')}
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        {showHeaderCreateAction && (
                            <Button
                                size='default'
                                onClick={openCreateModal}
                                disabled={loading || allocations.length === 0}
                                className='order-1 min-w-0 flex-1 sm:order-2 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverFirewall.createRule')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={fetchRules}
                            disabled={loading}
                            className='order-2 sm:order-1'
                            aria-label={t('serverFirewall.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('serverFirewall.refresh')}</span>
                        </Button>
                    </div>
                }
            />
            <WidgetRenderer widgets={getWidgets('server-firewall', 'after-header')} />

            <div className='rounded-lg border border-sky-500/30 px-3.5 py-3 text-sm'>
                <div className='flex items-start gap-3'>
                    <div className='mt-0.5 shrink-0'>
                        <Info className='h-4 w-4 text-sky-500' />
                    </div>
                    <div className='space-y-1'>
                        <h3 className='text-foreground font-medium'>{t('serverFirewall.rulesInfoTitle')}</h3>
                        <p className='text-muted-foreground'>{t('serverFirewall.rulesInfoDescription')}</p>
                    </div>
                </div>
            </div>

            <WidgetRenderer widgets={getWidgets('server-firewall', 'before-rules-list')} />

            {loadError && rules.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => fetchRules()} />
            ) : rules.length === 0 ? (
                <EmptyState
                    icon={Shield}
                    title={t('serverFirewall.noRulesTitle')}
                    description={t('serverFirewall.noRulesDescription')}
                    action={
                        canManage ? (
                            <Button size='default' onClick={openCreateModal}>
                                <Plus className='mr-2 h-6 w-6' />
                                {t('serverFirewall.createRule')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <ResourceTable>
                    {sortedRules.map((rule) => (
                        <ResourceCard
                            key={rule.id}
                            icon={Shield}
                            iconWrapperClassName={
                                rule.type === 'allow'
                                    ? 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400'
                                    : 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400'
                            }
                            title={`${rule.remote_ip} → ${rule.server_port}`}
                            badges={[
                                {
                                    label:
                                        rule.type === 'allow' ? t('serverFirewall.allow') : t('serverFirewall.block'),
                                    className:
                                        rule.type === 'allow'
                                            ? 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400'
                                            : 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400',
                                },
                                {
                                    label: rule.protocol.toUpperCase(),
                                    className: 'bg-secondary text-secondary-foreground border-border',
                                },
                            ]}
                            description={
                                <div className='flex flex-wrap items-center gap-x-6 gap-y-2'>
                                    <div className='text-muted-foreground flex items-center gap-2'>
                                        <span className='text-muted-foreground bg-secondary border-border/50 rounded-md border px-2 py-0.5 text-xs font-medium'>
                                            {t('serverFirewall.priority')} {rule.priority}
                                        </span>
                                    </div>
                                    <div className='text-muted-foreground ml-auto flex items-center gap-2 opacity-60 sm:ml-0'>
                                        <span className='text-xs font-semibold'>
                                            {formatApiDate(rule.created_at, 'datetime')}
                                        </span>
                                    </div>
                                </div>
                            }
                            actions={
                                canManage && (
                                    <div className='flex items-center gap-1 sm:self-center'>
                                        <Button
                                            variant='ghost'
                                            size='sm'
                                            className='h-8 w-8 p-0'
                                            onClick={() => openEditModal(rule)}
                                            aria-label={t('common.edit')}
                                            title={t('common.edit')}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                        <Button
                                            variant='ghost'
                                            size='sm'
                                            className='hover:bg-destructive/10 hover:text-destructive h-8 w-8 p-0'
                                            onClick={() => promptDelete(rule)}
                                            aria-label={t('common.delete')}
                                            title={t('common.delete')}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    </div>
                                )
                            }
                        />
                    ))}
                </ResourceTable>
            )}

            <WidgetRenderer widgets={getWidgets('server-firewall', 'after-rules-list')} />

            <Dialog
                open={isModalOpen}
                onClose={() => setIsModalOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsModalOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>
                        {isEditing ? t('serverFirewall.editRule') : t('serverFirewall.createRule')}
                    </DialogTitle>
                    <DialogDescription>{t('serverFirewall.drawerDescription')}</DialogDescription>
                </DialogHeader>
                <div className='space-y-6'>
                    <div className='space-y-2'>
                        <Label>{t('serverFirewall.allocation')}</Label>
                        <HeadlessSelect
                            value={selectedAllocationId}
                            onChange={handleAllocationChange}
                            options={allocationOptions}
                            placeholder={t('serverFirewall.allocationPlaceholder')}
                            disabled={saving || allocations.length === 0}
                        />
                        <p className='text-muted-foreground text-xs'>{t('serverFirewall.allocationHelp')}</p>
                    </div>

                    <div className='space-y-2'>
                        <Label>{t('serverFirewall.remoteIp')}</Label>
                        <Input
                            value={formData.remote_ip}
                            onChange={(e) => setFormData((prev) => ({ ...prev, remote_ip: e.target.value }))}
                            placeholder={t('serverFirewall.remoteIpPlaceholder')}
                            disabled={saving}
                        />
                    </div>

                    <div className='space-y-2'>
                        <Label>{t('serverFirewall.protocol')}</Label>
                        <HeadlessSelect
                            value={formData.protocol || 'tcp'}
                            onChange={(val) => setFormData((prev) => ({ ...prev, protocol: val as 'tcp' | 'udp' }))}
                            options={protocolOptions}
                            disabled={saving}
                        />
                    </div>

                    <div className='grid grid-cols-2 gap-4'>
                        <div className='space-y-2'>
                            <Label>{t('serverFirewall.priority')}</Label>
                            <Input
                                type='number'
                                value={formData.priority}
                                onChange={(e) =>
                                    setFormData((prev) => ({ ...prev, priority: parseInt(e.target.value) || 0 }))
                                }
                                min={1}
                                max={10000}
                                disabled={saving}
                            />
                            <p className='text-muted-foreground text-xs'>{t('serverFirewall.priorityHelp')}</p>
                        </div>

                        <div className='space-y-2'>
                            <Label>{t('serverFirewall.type')}</Label>
                            <HeadlessSelect
                                value={formData.type || 'allow'}
                                onChange={(val) => setFormData((prev) => ({ ...prev, type: val as 'allow' | 'block' }))}
                                options={typeOptions}
                                disabled={saving}
                            />
                        </div>
                    </div>

                    <div className='mt-4 flex justify-end gap-2'>
                        <Button variant='outline' onClick={() => setIsModalOpen(false)} disabled={saving} type='button'>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={handleSave} disabled={saving} type='button' data-fp-save-shortcut>
                            {saving && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('common.save')}
                        </Button>
                    </div>
                </div>
            </Dialog>

            <Dialog
                open={deleteDialogOpen}
                onClose={() => setDeleteDialogOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleteDialogOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('serverFirewall.confirmDeleteTitle')}</DialogTitle>
                    <DialogDescription>{t('serverFirewall.confirmDeleteDescription')}</DialogDescription>
                </DialogHeader>
                <div className='mt-4 flex justify-end gap-2'>
                    <Button variant='outline' onClick={() => setDeleteDialogOpen(false)} disabled={deleting}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant='destructive' onClick={handleDelete} disabled={deleting}>
                        {deleting && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                        {t('serverFirewall.confirmDelete')}
                    </Button>
                </div>
            </Dialog>
            <WidgetRenderer widgets={getWidgets('server-firewall', 'bottom-of-page')} />
        </div>
    );
}
