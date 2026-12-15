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

import { HardDrive, Cpu, Database, ArrowUp, Activity, Globe, ExternalLink, Server } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { OverflowText } from '@/components/featherui/OverflowText';
import { cn, formatFileSize } from '@/lib/utils';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { buildWebSpaceAccessUrls, type WebSpaceAccessUrls } from '@/lib/webspace-urls';

export type WebSpaceUtilization = {
    cpu_percent?: number | null;
    memory_used_bytes?: number | null;
    memory_limit_bytes?: number | null;
    disk_used_bytes?: number | null;
    disk_limit_bytes?: number | null;
    network_rx_bytes?: number | null;
    network_tx_bytes?: number | null;
    bandwidth_used_bytes?: number | null;
    bandwidth_limit_bytes?: number | null;
    bandwidth_over_quota?: boolean | null;
    state?: string | null;
};

export function parseWebSpaceUtilization(data: unknown): WebSpaceUtilization | null {
    if (!data || typeof data !== 'object') return null;
    const root = data as Record<string, unknown>;
    const inner = (root.utilization ?? root) as Record<string, unknown>;
    if (!inner || typeof inner !== 'object') return null;
    return inner as WebSpaceUtilization;
}

interface WebSpaceInfoCardsProps {
    status?: string | null;
    state?: string | null;
    webplateName?: string | null;
    nodeName?: string | null;
    domains?: string[];
    ssl?: boolean;
    backendPort?: number | null;
    nodeFqdn?: string | null;
    access?: WebSpaceAccessUrls | null;
    util?: WebSpaceUtilization | null;
    className?: string;
}

function usagePercent(used?: number | null, limit?: number | null) {
    if (used == null || !limit || limit <= 0) return 0;
    return Math.min(100, (used / limit) * 100);
}

function VisitButton({ href, title }: { href: string; title: string }) {
    return (
        <a
            href={href}
            target='_blank'
            rel='noopener noreferrer'
            title={title}
            className='hover:bg-muted text-muted-foreground hover:text-foreground inline-flex shrink-0 items-center justify-center rounded-md p-1.5 transition-colors'
        >
            <ExternalLink className='h-3.5 w-3.5' />
        </a>
    );
}

/**
 * Console overview of a WebSpace: a band with CPU, memory, disk and bandwidth (or live network),
 * then one row with the public address, SSL and where the site runs. Replaces the old card column.
 */
export function WebSpaceInfoCards({
    status,
    state,
    webplateName,
    nodeName,
    domains = [],
    ssl,
    backendPort,
    nodeFqdn,
    access,
    util,
    className,
}: WebSpaceInfoCardsProps) {
    const { t } = useTranslation();
    const na = t('common.not_available');
    const diskUsed = util?.disk_used_bytes ?? null;
    const diskLimit = util?.disk_limit_bytes ?? null;
    const memUsed = util?.memory_used_bytes ?? null;
    const memLimit = util?.memory_limit_bytes ?? null;
    const bwUsed = util?.bandwidth_used_bytes ?? null;
    const bwLimit = util?.bandwidth_limit_bytes ?? null;
    const runtimeState = util?.state ?? state ?? null;
    const lifecycleActive = !!status && ['installing', 'reinstalling', 'failed', 'transferring'].includes(status);
    const urls = access ?? buildWebSpaceAccessUrls({ domains, ssl, backendPort, nodeFqdn });
    const primaryPublic = urls.public[0] ?? null;
    const ofLimit = (limit: number | null) =>
        limit != null && limit > 0 ? t('servers.console.stats.of_limit', { limit: formatFileSize(limit) }) : undefined;

    const items: StatBandItem[] = [
        {
            key: 'cpu',
            label: t('webSpaces.overview.cpu'),
            icon: Cpu,
            value: util?.cpu_percent != null ? `${util.cpu_percent.toFixed(1)}%` : na,
            meter: util?.cpu_percent != null ? Math.min(100, util.cpu_percent) : null,
        },
        {
            key: 'memory',
            label: t('webSpaces.overview.memory'),
            icon: Database,
            value: memUsed != null ? formatFileSize(memUsed) : na,
            sub: ofLimit(memLimit),
            meter: memUsed != null && memLimit ? usagePercent(memUsed, memLimit) : null,
        },
        {
            key: 'disk',
            label: t('webSpaces.overview.disk'),
            icon: HardDrive,
            value: diskUsed != null ? formatFileSize(diskUsed) : na,
            sub: ofLimit(diskLimit),
            meter: diskUsed != null && diskLimit ? usagePercent(diskUsed, diskLimit) : null,
        },
        bwLimit != null && bwLimit > 0
            ? {
                  key: 'bandwidth',
                  label: t('webSpaces.overview.bandwidth'),
                  icon: ArrowUp,
                  value: bwUsed != null ? formatFileSize(bwUsed) : na,
                  sub: util?.bandwidth_over_quota ? t('webSpaces.overview.bandwidthOverQuota') : ofLimit(bwLimit),
                  meter: bwUsed != null ? usagePercent(bwUsed, bwLimit) : null,
                  tone: util?.bandwidth_over_quota ? 'danger' : 'default',
              }
            : {
                  key: 'network',
                  label: t('servers.console.info_cards.network_title'),
                  icon: Activity,
                  value:
                      util?.network_rx_bytes != null || util?.network_tx_bytes != null
                          ? `${formatFileSize((util?.network_rx_bytes ?? 0) + (util?.network_tx_bytes ?? 0))}/s`
                          : na,
                  sub:
                      util?.network_rx_bytes != null || util?.network_tx_bytes != null
                          ? `↓ ${formatFileSize(util?.network_rx_bytes ?? 0)}/s · ↑ ${formatFileSize(util?.network_tx_bytes ?? 0)}/s`
                          : undefined,
              },
    ];

    return (
        <div className={cn('space-y-3', className)}>
            <StatBand items={items} />
            <div className='fp-surface flex min-w-0 flex-wrap items-center gap-x-6 gap-y-2 rounded-lg border px-4 py-2.5 text-sm'>
                <span className='flex min-w-0 items-center gap-2'>
                    <Globe className='text-muted-foreground h-4 w-4 shrink-0' aria-hidden />
                    <span className='sr-only'>{t('webSpaces.access.publicDomain')}</span>
                    {primaryPublic ? (
                        <a
                            href={primaryPublic.url}
                            target='_blank'
                            rel='noopener noreferrer'
                            className='hover:text-primary min-w-0 truncate font-mono text-[13px] font-medium'
                        >
                            {primaryPublic.url}
                        </a>
                    ) : (
                        <span className='text-muted-foreground'>{na}</span>
                    )}
                    {primaryPublic ? (
                        <VisitButton href={primaryPublic.url} title={t('webSpaces.access.visit')} />
                    ) : null}
                </span>
                <span className='flex items-center gap-1.5'>
                    <span
                        className={cn('h-1.5 w-1.5 rounded-full', ssl ? 'bg-emerald-500' : 'bg-muted-foreground/50')}
                        aria-hidden
                    />
                    <span className='text-muted-foreground'>{t('webSpaces.ssl')}</span>
                    <span className='font-medium'>
                        {ssl ? t('webSpaces.overview.sslEnabled') : t('webSpaces.overview.sslDisabled')}
                    </span>
                </span>
                {urls.internal_url ? (
                    <span className='flex min-w-0 items-center gap-1.5'>
                        <span className='text-muted-foreground shrink-0'>{t('webSpaces.access.directBackend')}</span>
                        <code className='min-w-0 truncate font-mono text-xs'>{urls.internal_url}</code>
                        <VisitButton href={urls.internal_url} title={t('webSpaces.access.open')} />
                    </span>
                ) : null}
                <span className='text-muted-foreground ml-auto flex min-w-0 items-center gap-1.5 text-xs'>
                    <Server className='h-3.5 w-3.5 shrink-0' aria-hidden />
                    <OverflowText>
                        {[lifecycleActive ? status : runtimeState, webplateName, nodeName].filter(Boolean).join(' · ')}
                    </OverflowText>
                </span>
            </div>
        </div>
    );
}
