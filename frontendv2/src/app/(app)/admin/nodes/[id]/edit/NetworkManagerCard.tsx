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

import { useCallback, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { RefreshCw, Network, ShieldCheck, AlertTriangle, Router } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Badge } from '@/components/ui/badge';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn } from '@/lib/utils';

type Tone = 'ok' | 'warn' | 'muted' | 'error';
const toneClass: Record<Tone, string> = {
    ok: 'border-emerald-500/25 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
    warn: 'border-amber-500/25 bg-amber-500/10 text-amber-700 dark:text-amber-400',
    error: 'border-red-500/25 bg-red-500/10 text-red-700 dark:text-red-400',
    muted: 'border-[var(--fp-surface-border)] bg-muted/40 text-muted-foreground',
};

interface Reservation { name: string; address: string; port: number; protocol: string; owner?: string }
interface PortConflict { server_id?: string; address: string; port: number; protocol: string; protected_port: string }
interface FeatherProxyStatus { enabled: boolean; available: boolean; version?: string; revision?: number; wireguard_mode?: string; node_id?: string; listen_port?: number; error?: string }
interface ManagedEndpoint { id: string; public: { address: string; port: number; protocol: string }; target_address: string; target_port: number }
interface NetworkManagerStatus {
    ready: boolean;
    discovery_read_only: boolean;
    protected_ports: Reservation[];
    allocation_conflicts: PortConflict[];
    warnings: string[];
    contract?: { endpoints?: ManagedEndpoint[] };
    host: {
        hostname?: string;
        captured_at?: string;
        os: string;
        arch: string;
        interfaces: Array<{ name: string; index?: number; mtu?: number; flags?: string[]; link_type?: string; addresses?: string[]; oper_state?: string; master?: string }>;
        listeners: Array<{ address: string; port: number; protocol: string; state?: string }>;
        routes: Array<{ family: string; destination: string; gateway?: string; device?: string; table?: string; protocol?: string; scope?: string; type?: string; metric?: number }>;
        rules: Array<{ family: string; priority?: string; source?: string; destination?: string; table?: string; firewall_mark?: string; input_interface?: string; output_interface?: string }>;
        docker_networks: Array<{ id: string; name: string; driver: string; scope?: string; internal?: boolean; attachable?: boolean; subnets?: string[]; gateways?: string[] }>;
        tools: Array<{ name: string; path?: string }>;
        firewall: { iptables_variant?: string; ipv6_iptables_variant?: string; nftables_available: boolean; ufw_active: boolean; firewalld_active: boolean; docker_available: boolean };
        featherproxy?: FeatherProxyStatus;
    };
}

function StatusPill({ tone, children }: { tone: Tone; children: React.ReactNode }) {
    return <Badge className={cn('inline-flex items-center whitespace-nowrap', toneClass[tone])}>{children}</Badge>;
}

export function NetworkManagerCard({ nodeId }: { nodeId: string }) {
    const { t } = useTranslation();
    const [status, setStatus] = useState<NetworkManagerStatus | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const requestSeqRef = useRef(0);

    const fetchStatus = useCallback(async () => {
        if (!nodeId) return;
        const requestId = ++requestSeqRef.current;
        setLoading(true);
        try {
            const { data } = await axios.get(`/api/admin/nodes/${nodeId}/network-manager`);
            if (requestId !== requestSeqRef.current) return;
            setStatus((data?.data?.status as NetworkManagerStatus) ?? null);
            setError(null);
        } catch (reason) {
            if (requestId !== requestSeqRef.current) return;
            setStatus(null);
            setError(getApiErrorMessage(reason, t, 'admin.node.network_manager.fetch_failed'));
        } finally {
            if (requestId === requestSeqRef.current) setLoading(false);
        }
    }, [nodeId, t]);

    useEffect(() => {
        void fetchStatus();
        return () => { requestSeqRef.current += 1; };
    }, [fetchStatus]);

    const host = status?.host;
    const proxy = host?.featherproxy;
    const listeners = host?.listeners ?? [];
    const routes = host?.routes ?? [];
    const rules = host?.rules ?? [];
    const dockerNetworks = host?.docker_networks ?? [];
    const tools = host?.tools ?? [];
    const endpoints = status?.contract?.endpoints ?? [];

    return (
        <PageCard title={t('admin.node.network_manager.title')} description={t('admin.node.network_manager.description')} icon={Network}>
            <div className='space-y-5'>
                <div className='flex flex-wrap items-center justify-between gap-3'>
                    <div className='flex flex-wrap items-center gap-2'>
                        {status ? <StatusPill tone={status.ready ? 'ok' : 'warn'}>{status.ready ? t('admin.node.network_manager.ready') : t('admin.node.network_manager.not_ready')}</StatusPill> : null}
                        {status?.discovery_read_only ? <StatusPill tone='muted'>{t('admin.node.network_manager.read_only')}</StatusPill> : null}
                        {status ? <StatusPill tone={status.allocation_conflicts.length ? 'error' : 'ok'}>{t('admin.node.network_manager.conflicts', { count: String(status.allocation_conflicts.length) })}</StatusPill> : null}
                    </div>
                    <Button type='button' variant='outline' size='sm' onClick={fetchStatus} loading={loading}>
                        <RefreshCw className='mr-2 h-4 w-4' />{t('admin.node.network_manager.refresh')}
                    </Button>
                </div>
                {error ? <p className='text-sm text-red-600 dark:text-red-400'>{error}</p> : null}
                {!status && !error ? <p className='text-muted-foreground text-sm'>{t('admin.node.network_manager.loading')}</p> : null}
                {status && host ? (
                    <>
                        <div className='grid grid-cols-2 gap-3 md:grid-cols-4'>
                            {[
                                [t('admin.node.network_manager.interfaces'), host.interfaces.length],
                                [t('admin.node.network_manager.listeners'), listeners.length],
                                [t('admin.node.network_manager.routes'), host.routes.length],
                                [t('admin.node.network_manager.docker_networks'), host.docker_networks.length],
                                [t('admin.node.network_manager.protected_ports'), status.protected_ports.length],
                                [t('admin.node.network_manager.routing_rules'), rules.length],
                                [t('admin.node.network_manager.tools'), tools.length],
                            ].map(([label, value]) => (
                                <div key={String(label)} className='rounded-lg border border-[var(--fp-surface-border)] p-3'>
                                    <p className='text-muted-foreground text-xs'>{label}</p>
                                    <p className='mt-1 text-xl font-semibold tabular-nums'>{value}</p>
                                </div>
                            ))}
                        </div>
                        <div className='grid grid-cols-1 gap-4 lg:grid-cols-2'>
                            <section className='space-y-2 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='flex items-center gap-2 text-sm font-semibold'><Network className='h-4 w-4' />{t('admin.node.network_manager.host')}</h4>
                                <p className='text-sm'>{host.hostname ? `${host.hostname} · ` : ''}{host.os} · {host.arch}</p>
                                {host.captured_at ? <p className='text-muted-foreground text-xs'>{t('admin.node.network_manager.captured_at', { time: new Date(host.captured_at).toLocaleString() })}</p> : null}
                                <div className='space-y-2'>
                                    {host.interfaces.map((item) => (
                                        <div key={item.name} className='border-t border-[var(--fp-surface-border)] pt-2 text-xs'>
                                            <div className='flex flex-wrap items-center justify-between gap-2'><span className='font-mono font-semibold'>{item.name}</span><span className='text-muted-foreground'>{item.oper_state || '—'}{item.master ? ` · ${t('admin.node.network_manager.master')}: ${item.master}` : ''}</span></div>
                                            <p className='text-muted-foreground mt-1 break-all'>{(item.addresses ?? []).join(', ') || '—'}</p>
                                            <p className='text-muted-foreground mt-1'>{t('admin.node.network_manager.interface_details', { index: String(item.index ?? '—'), mtu: String(item.mtu ?? '—'), flags: (item.flags ?? []).join(', ') || '—', type: item.link_type || '—' })}</p>
                                        </div>
                                    ))}
                                </div>
                            </section>
                            <section className='space-y-2 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='flex items-center gap-2 text-sm font-semibold'><Network className='h-4 w-4' />{t('admin.node.network_manager.listeners')}</h4>
                                {listeners.length ? listeners.slice(0, 20).map((listener, index) => (
                                    <div key={`${listener.protocol}-${listener.address}-${listener.port}-${index}`} className='flex flex-wrap items-center justify-between gap-2 border-t border-[var(--fp-surface-border)] pt-2 text-xs'>
                                        <code>{listener.address}:{listener.port}/{listener.protocol}</code><span className='text-muted-foreground'>{listener.state || '—'}</span>
                                    </div>
                                )) : <p className='text-muted-foreground text-xs'>—</p>}
                                {listeners.length > 20 ? <p className='text-muted-foreground text-xs'>{t('admin.node.network_manager.listeners_truncated', { count: String(listeners.length - 20) })}</p> : null}
                            </section>
                            <section className='space-y-2 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='flex items-center gap-2 text-sm font-semibold'><ShieldCheck className='h-4 w-4' />{t('admin.node.network_manager.firewall')}</h4>
                                <div className='flex flex-wrap gap-2'>
                                    <StatusPill tone='muted'>{t('admin.node.network_manager.iptables')}: {host.firewall.iptables_variant || '—'}</StatusPill>
                                    {host.firewall.ipv6_iptables_variant ? <StatusPill tone='muted'>{t('admin.node.network_manager.ipv6_iptables')}: {host.firewall.ipv6_iptables_variant}</StatusPill> : null}
                                    <StatusPill tone={host.firewall.nftables_available ? 'ok' : 'muted'}>nftables: {host.firewall.nftables_available ? t('admin.node.network_manager.available') : t('admin.node.network_manager.unavailable')}</StatusPill>
                                    <StatusPill tone={host.firewall.ufw_active ? 'warn' : 'muted'}>UFW: {host.firewall.ufw_active ? t('admin.node.network_manager.active') : t('admin.node.network_manager.inactive')}</StatusPill>
                                    <StatusPill tone={host.firewall.firewalld_active ? 'warn' : 'muted'}>firewalld: {host.firewall.firewalld_active ? t('admin.node.network_manager.active') : t('admin.node.network_manager.inactive')}</StatusPill>
                                    <StatusPill tone={host.firewall.docker_available ? 'ok' : 'muted'}>{t('admin.node.network_manager.docker')}: {host.firewall.docker_available ? t('admin.node.network_manager.available') : t('admin.node.network_manager.unavailable')}</StatusPill>
                                </div>
                                <h5 className='pt-2 text-xs font-semibold'>{t('admin.node.network_manager.protected_ports')}</h5>
                                {status.protected_ports.length ? status.protected_ports.map((port) => (
                                    <div key={port.name} className='flex flex-wrap items-center justify-between gap-2 border-t border-[var(--fp-surface-border)] pt-2 text-xs'>
                                        <span>{port.name}{port.owner ? ` · ${port.owner}` : ''}</span><code>{port.address}:{port.port}/{port.protocol}</code>
                                    </div>
                                )) : <p className='text-muted-foreground text-xs'>—</p>}
                            </section>
                        </div>
                        {routes.length ? (
                            <section className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='text-sm font-semibold'>{t('admin.node.network_manager.routes')}</h4>
                                {routes.map((route, index) => (
                                    <div key={`${route.family}-${route.destination}-${route.device}-${index}`} className='space-y-1 border-t border-[var(--fp-surface-border)] pt-2 text-xs'>
                                        <div className='flex flex-wrap items-center justify-between gap-2'><code>{route.destination}</code><StatusPill tone='muted'>{route.family}</StatusPill></div>
                                        <p className='text-muted-foreground break-all'>{[
                                            route.gateway ? `${t('admin.node.network_manager.gateway')}: ${route.gateway}` : null,
                                            route.device ? `${t('admin.node.network_manager.device')}: ${route.device}` : null,
                                            route.table ? `${t('admin.node.network_manager.table')}: ${route.table}` : null,
                                            route.metric !== undefined ? `${t('admin.node.network_manager.metric')}: ${route.metric}` : null,
                                            route.protocol ? `${t('admin.node.network_manager.protocol')}: ${route.protocol}` : null,
                                            route.scope ? `${t('admin.node.network_manager.scope')}: ${route.scope}` : null,
                                            route.type ? `${t('admin.node.network_manager.type')}: ${route.type}` : null,
                                        ].filter(Boolean).join(' · ') || '—'}</p>
                                    </div>
                                ))}
                            </section>
                        ) : null}
                        {rules.length ? (
                            <section className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='text-sm font-semibold'>{t('admin.node.network_manager.routing_rules')}</h4>
                                {rules.map((rule, index) => (
                                    <div key={`${rule.family}-${rule.priority}-${index}`} className='space-y-1 border-t border-[var(--fp-surface-border)] pt-2 text-xs'>
                                        <div className='flex flex-wrap items-center justify-between gap-2'><span className='font-semibold'>{t('admin.node.network_manager.priority')}: {rule.priority || '—'}</span><StatusPill tone='muted'>{rule.family}</StatusPill></div>
                                        <p className='text-muted-foreground break-all'>{[
                                            rule.source ? `${t('admin.node.network_manager.source')}: ${rule.source}` : null,
                                            rule.destination ? `${t('admin.node.network_manager.destination')}: ${rule.destination}` : null,
                                            rule.table ? `${t('admin.node.network_manager.table')}: ${rule.table}` : null,
                                            rule.firewall_mark ? `${t('admin.node.network_manager.firewall_mark')}: ${rule.firewall_mark}` : null,
                                            rule.input_interface ? `${t('admin.node.network_manager.input_interface')}: ${rule.input_interface}` : null,
                                            rule.output_interface ? `${t('admin.node.network_manager.output_interface')}: ${rule.output_interface}` : null,
                                        ].filter(Boolean).join(' · ') || '—'}</p>
                                    </div>
                                ))}
                            </section>
                        ) : null}
                        {dockerNetworks.length ? (
                            <section className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='text-sm font-semibold'>{t('admin.node.network_manager.docker_networks')}</h4>
                                {dockerNetworks.map((network) => (
                                    <div key={network.id} className='space-y-1 border-t border-[var(--fp-surface-border)] pt-2 text-xs'>
                                        <div className='flex flex-wrap items-center justify-between gap-2'><span className='font-semibold'>{network.name}</span><StatusPill tone='muted'>{network.driver}</StatusPill></div>
                                        <p className='text-muted-foreground break-all'>{[
                                            network.scope ? `${t('admin.node.network_manager.scope')}: ${network.scope}` : null,
                                            (network.subnets ?? []).length ? `${t('admin.node.network_manager.subnets')}: ${network.subnets!.join(', ')}` : null,
                                            (network.gateways ?? []).length ? `${t('admin.node.network_manager.gateways')}: ${network.gateways!.join(', ')}` : null,
                                        ].filter(Boolean).join(' · ') || '—'}</p>
                                        <div className='flex flex-wrap gap-2'>
                                            {network.internal ? <StatusPill tone='muted'>{t('admin.node.network_manager.internal')}</StatusPill> : null}
                                            {network.attachable ? <StatusPill tone='muted'>{t('admin.node.network_manager.attachable')}</StatusPill> : null}
                                        </div>
                                    </div>
                                ))}
                            </section>
                        ) : null}
                        {endpoints.length ? (
                            <section className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='text-sm font-semibold'>{t('admin.node.network_manager.managed_endpoints')}</h4>
                                {endpoints.map((endpoint) => (
                                    <div key={endpoint.id} className='flex flex-wrap items-center justify-between gap-2 border-t border-[var(--fp-surface-border)] pt-2 text-xs'>
                                        <span className='font-semibold'>{endpoint.id}</span>
                                        <code>{endpoint.public.address}:{endpoint.public.port}/{endpoint.public.protocol} → {endpoint.target_address}:{endpoint.target_port}</code>
                                    </div>
                                ))}
                            </section>
                        ) : null}
                        {tools.length ? (
                            <section className='space-y-2 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='text-sm font-semibold'>{t('admin.node.network_manager.available_tools')}</h4>
                                <div className='flex flex-wrap gap-2'>
                                    {tools.map((tool) => <StatusPill key={tool.name} tone='muted'>{tool.name}{tool.path ? ` · ${tool.path}` : ''}</StatusPill>)}
                                </div>
                            </section>
                        ) : null}
                        {proxy?.enabled ? (
                            <section className='space-y-2 rounded-lg border border-[var(--fp-surface-border)] p-4'>
                                <h4 className='flex items-center gap-2 text-sm font-semibold'><Router className='h-4 w-4' />FeatherProxy</h4>
                                <div className='flex flex-wrap gap-2'>
                                    <StatusPill tone={proxy.available ? 'ok' : 'warn'}>{proxy.available ? t('admin.node.network_manager.agent_available') : t('admin.node.network_manager.agent_unavailable')}</StatusPill>
                                    {proxy.version ? <StatusPill tone='muted'>v{proxy.version}</StatusPill> : null}
                                    {proxy.revision !== undefined ? <StatusPill tone='muted'>{t('admin.node.network_manager.revision')} {proxy.revision}</StatusPill> : null}
                                    {proxy.wireguard_mode ? <StatusPill tone='muted'>{proxy.wireguard_mode}</StatusPill> : null}
                                    {proxy.node_id ? <StatusPill tone='muted'>{t('admin.node.network_manager.node')}: {proxy.node_id}</StatusPill> : null}
                                    {proxy.listen_port ? <StatusPill tone='muted'>{t('admin.node.network_manager.listen_port')}: {proxy.listen_port}</StatusPill> : null}
                                </div>
                                {proxy.error ? <p className='text-xs text-amber-700 dark:text-amber-400'>{proxy.error}</p> : null}
                            </section>
                        ) : null}
                        {status.allocation_conflicts.length ? (
                            <section className='space-y-2 rounded-lg border border-red-500/25 p-4'>
                                <h4 className='flex items-center gap-2 text-sm font-semibold text-red-700 dark:text-red-400'><AlertTriangle className='h-4 w-4' />{t('admin.node.network_manager.conflict_title')}</h4>
                                {status.allocation_conflicts.map((conflict, index) => (
                                    <p key={`${conflict.server_id}-${conflict.port}-${index}`} className='text-xs'>
                                        {conflict.server_id || t('admin.node.network_manager.server')} · {conflict.address}:{conflict.port}/{conflict.protocol} → {conflict.protected_port}
                                    </p>
                                ))}
                            </section>
                        ) : null}
                        {status.warnings.length ? <ul className='text-muted-foreground list-disc space-y-1 pl-5 text-xs'>{status.warnings.map((warning) => <li key={warning}>{warning}</li>)}</ul> : null}
                    </>
                ) : null}
            </div>
        </PageCard>
    );
}
