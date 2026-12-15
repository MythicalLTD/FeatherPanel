/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studio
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
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import { useVmInstance } from '@/contexts/VmInstanceContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { ErrorState } from '@/components/featherui/ErrorState';
import { VdsPageHeader } from '@/components/vds/VdsPageHeader';
import { VdsPageLoading } from '@/components/vds/VdsPageLoading';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { toast } from 'sonner';
import { Globe, Loader2, Network, RefreshCw, Server, ShieldCheck } from 'lucide-react';
import { cn } from '@/lib/utils';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { getApiErrorMessage } from '@/lib/api-errors';
import { Sensitive } from '@/components/common/Sensitive';
import { VdsBandwidthCard } from '@/components/vds/VdsBandwidthCard';

interface AssignedIp {
    id: number;
    vm_ip_id: number;
    network_key: string;
    bridge: string | null;
    interface_name: string | null;
    is_primary: number | boolean;
    sort_order: number;
    ip: string;
    cidr: number | null;
    gateway: string | null;
}

interface NetworkingResponse {
    assigned_ips: AssignedIp[];
    nameserver: string | null;
    searchdomain: string | null;
    vm_type: 'qemu' | 'lxc';
    primary_ip: string | null;
}

export default function VdsNetworkingPage() {
    const { id } = useParams() as { id: string };
    const router = useRouter();
    const { t } = useTranslation();
    const { instance, loading: instanceLoading, hasPermission, refreshInstance } = useVmInstance();
    const { fetchWidgets, getWidgets } = usePluginWidgets('vds-network');

    const [networking, setNetworking] = React.useState<NetworkingResponse | null>(null);
    const [loading, setLoading] = React.useState(false);
    const [saving, setSaving] = React.useState(false);
    const [loadError, setLoadError] = React.useState<string | null>(null);
    const [dnsNameserver, setDnsNameserver] = React.useState('');
    const [dnsSearchDomain, setDnsSearchDomain] = React.useState('');

    const canSettings = hasPermission('settings');

    const fetchNetworking = React.useCallback(async () => {
        if (!id) return;
        setLoading(true);
        try {
            const { data } = await axios.get(`/api/user/vm-instances/${id}/networking`);
            if (data?.success) {
                const payload = data.data as NetworkingResponse;
                setNetworking(payload);
                setDnsNameserver(payload.nameserver ?? '');
                setDnsSearchDomain(payload.searchdomain ?? '');
                setLoadError(null);
            }
        } catch (err) {
            // Shown in place of the cards, so an empty DNS form can't be applied over real settings.
            setLoadError(getApiErrorMessage(err, t, 'common.error'));
        } finally {
            setLoading(false);
        }
    }, [id, t]);

    React.useEffect(() => {
        if (!instanceLoading && instance) {
            void fetchNetworking();
        }
    }, [instanceLoading, instance, fetchNetworking]);

    React.useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const handleApplyDns = async () => {
        if (!canSettings) return;
        setSaving(true);
        try {
            await axios.patch(`/api/user/vm-instances/${id}/network-dns`, {
                nameserver: dnsNameserver.trim() || undefined,
                searchdomain: networking?.vm_type === 'lxc' ? dnsSearchDomain.trim() || undefined : undefined,
            });
            toast.success(t('vds.networking.dns.apply_success'));
            await refreshInstance();
            await fetchNetworking();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'vds.networking.dns.apply_failed'));
        } finally {
            setSaving(false);
        }
    };

    if (instanceLoading) {
        return <VdsPageLoading label={t('vds.networking.loading')} />;
    }

    if (!instance) {
        return (
            <BlockedState
                title={t('vds.console.not_found_title')}
                description={t('vds.console.not_found_description')}
                actionLabel={t('common.goBack')}
                onAction={() => router.push('/dashboard')}
            />
        );
    }

    return (
        <div className='space-y-8 pb-12'>
            <WidgetRenderer widgets={getWidgets('vds-network', 'top-of-page')} />

            <VdsPageHeader
                title={t('vds.networking.title')}
                description={t('vds.networking.description')}
                actions={
                    <div className='flex w-full sm:w-auto sm:justify-end'>
                        <Button
                            variant='outline'
                            size='sm'
                            onClick={fetchNetworking}
                            disabled={loading}
                            aria-label={t('navigation.items.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-1.5', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('navigation.items.refresh')}</span>
                        </Button>
                    </div>
                }
            />

            {instance && <VdsBandwidthCard id={instance.id} />}

            {loadError && !networking ? (
                <ErrorState message={loadError} onRetry={() => void fetchNetworking()} />
            ) : (
                <div className='grid grid-cols-1 gap-6 xl:grid-cols-3'>
                    <Card className='xl:col-span-2'>
                        <CardHeader>
                            <CardTitle className='flex items-center gap-2 text-sm font-semibold'>
                                <Network className='text-muted-foreground h-4 w-4' />
                                {t('vds.networking.assigned_ips.title')}
                            </CardTitle>
                            <CardDescription className='text-muted-foreground'>
                                {t('vds.networking.assigned_ips.description')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className='space-y-4'>
                            {loading && !networking ? (
                                <div className='text-muted-foreground flex items-center gap-2'>
                                    <Loader2 className='h-4 w-4 animate-spin' />
                                    {t('vds.networking.loading')}
                                </div>
                            ) : networking?.assigned_ips?.length ? (
                                networking.assigned_ips.map((ip) => (
                                    <div
                                        key={`${ip.network_key}-${ip.vm_ip_id}`}
                                        className='fp-surface-inset space-y-3 rounded-lg border p-4'
                                    >
                                        <div className='flex flex-wrap items-center justify-between gap-2'>
                                            <div className='flex items-center gap-2'>
                                                <span className='text-primary/80 text-sm font-semibold'>
                                                    {ip.network_key}
                                                </span>
                                                {Boolean(ip.is_primary) && (
                                                    <span className='border-border text-foreground/80 inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-xs font-medium'>
                                                        <ShieldCheck className='h-3 w-3 text-emerald-600 dark:text-emerald-400' />
                                                        {t('vds.networking.assigned_ips.primary_badge')}
                                                    </span>
                                                )}
                                            </div>
                                            <span className='text-muted-foreground font-mono text-xs'>
                                                {ip.interface_name ??
                                                    (networking.vm_type === 'lxc' ? 'eth0' : 'virtio')}
                                            </span>
                                        </div>
                                        <div className='font-mono text-xl font-semibold break-all'>
                                            <Sensitive>{ip.ip}</Sensitive>
                                        </div>
                                        <div className='grid grid-cols-1 gap-3 text-sm sm:grid-cols-3'>
                                            <div className='border-border/20 bg-background/30 rounded-lg border px-3 py-2'>
                                                <div className='text-muted-foreground/60 text-xs font-medium'>
                                                    {t('vds.networking.assigned_ips.cidr')}
                                                </div>
                                                <div className='mt-1 font-mono'>{ip.cidr ?? '-'}</div>
                                            </div>
                                            <div className='border-border/20 bg-background/30 rounded-lg border px-3 py-2'>
                                                <div className='text-muted-foreground/60 text-xs font-medium'>
                                                    {t('vds.networking.assigned_ips.gateway')}
                                                </div>
                                                <div className='mt-1 font-mono'>
                                                    <Sensitive>{ip.gateway || '-'}</Sensitive>
                                                </div>
                                            </div>
                                            <div className='border-border/20 bg-background/30 rounded-lg border px-3 py-2'>
                                                <div className='text-muted-foreground/60 text-xs font-medium'>
                                                    {t('vds.networking.assigned_ips.bridge')}
                                                </div>
                                                <div className='mt-1 font-mono'>{ip.bridge || 'vmbr0'}</div>
                                            </div>
                                        </div>
                                    </div>
                                ))
                            ) : (
                                <div className='fp-surface-inset text-muted-foreground rounded-lg border border-dashed p-6 text-sm'>
                                    {t('vds.networking.assigned_ips.empty')}
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className='flex items-center gap-2 text-sm font-semibold'>
                                <Globe className='text-muted-foreground h-4 w-4' />
                                {t('vds.networking.dns.title')}
                            </CardTitle>
                            <CardDescription className='text-muted-foreground'>
                                {t('vds.networking.dns.description')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className='space-y-4'>
                            <div className='space-y-2'>
                                <div className='text-muted-foreground text-xs font-semibold'>
                                    {t('vds.networking.dns.nameserver_label')}
                                </div>
                                <Input
                                    value={dnsNameserver}
                                    onChange={(e) => setDnsNameserver(e.target.value)}
                                    disabled={!canSettings}
                                    placeholder={t('vds.networking.dns.nameserver_placeholder')}
                                    className='bg-muted/30'
                                />
                            </div>

                            {networking?.vm_type === 'lxc' && (
                                <div className='space-y-2'>
                                    <div className='text-muted-foreground text-xs font-semibold'>
                                        {t('vds.networking.dns.searchdomain_label')}
                                    </div>
                                    <Input
                                        value={dnsSearchDomain}
                                        onChange={(e) => setDnsSearchDomain(e.target.value)}
                                        disabled={!canSettings}
                                        placeholder={t('vds.networking.dns.searchdomain_placeholder')}
                                        className='bg-muted/30'
                                    />
                                </div>
                            )}

                            <div className='fp-surface-inset space-y-2 rounded-lg border px-4 py-3'>
                                <div className='text-muted-foreground/60 text-xs font-medium'>
                                    {t('vds.networking.primary_ip_label')}
                                </div>
                                <div className='font-mono text-sm'>{networking?.primary_ip ?? '-'}</div>
                            </div>

                            {canSettings ? (
                                <div className='flex justify-end pt-2'>
                                    <Button variant='default' disabled={saving} onClick={handleApplyDns}>
                                        {saving && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                                        {t('vds.networking.dns.apply_button')}
                                    </Button>
                                </div>
                            ) : (
                                <div className='fp-surface-inset text-muted-foreground rounded-lg border px-4 py-3 text-sm'>
                                    {t('vds.networking.dns.readonly_notice')}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            )}

            <Card>
                <CardHeader>
                    <CardTitle className='flex items-center gap-2 text-sm font-semibold'>
                        <Server className='text-muted-foreground h-4 w-4' />
                        {t('vds.networking.notes.title')}
                    </CardTitle>
                </CardHeader>
                <CardContent className='text-muted-foreground grid grid-cols-1 gap-4 text-sm md:grid-cols-2'>
                    <div className='fp-surface-inset rounded-lg border p-4'>
                        <div className='text-foreground mb-1 font-semibold'>QEMU / KVM</div>
                        <p>{t('vds.networking.notes.qemu')}</p>
                    </div>
                    <div className='fp-surface-inset rounded-lg border p-4'>
                        <div className='text-foreground mb-1 font-semibold'>LXC</div>
                        <p>{t('vds.networking.notes.lxc')}</p>
                    </div>
                </CardContent>
            </Card>

            <WidgetRenderer widgets={getWidgets('vds-network', 'bottom-of-page')} />
        </div>
    );
}
