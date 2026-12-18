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

import React, { useId } from 'react';
import { Cpu, MemoryStick, HardDrive, Network, ArrowDown, ArrowUp, type LucideIcon } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn, formatCpu, formatFileSize, formatMib } from '@/lib/utils';
import { AnimatedNumber } from '@/components/ui/animated-number';
import { getUsagePercentage } from '@/lib/server-utils';
import { NETWORK_RX_COLOR, NETWORK_TX_COLOR } from '@/lib/network-chart-colors';

type Point = {
    timestamp: number;
    value: number;
    /** Optional per-direction values; when every point has them the sparkline draws one line each. */
    rx?: number;
    tx?: number;
};

const SPARK_WIDTH = 100;
const SPARK_HEIGHT = 28;

function sparkPath(values: number[], peak: number): string {
    const step = SPARK_WIDTH / (values.length - 1);
    const points = values.map((v, i) => {
        const x = i * step;
        const y = SPARK_HEIGHT - 1 - (Math.min(v, peak) / peak) * (SPARK_HEIGHT - 3);
        return `${x.toFixed(2)},${y.toFixed(2)}`;
    });
    return `M${points.join(' L')}`;
}

/** True when the series carries download/upload values on every point. */
function hasDirectionalData(data: Point[]): boolean {
    return data.length > 0 && data.every((p) => p.rx !== undefined && p.tx !== undefined);
}

/** Tiny area sparkline drawn with plain SVG so the cards stay cheap to re-render every stats tick. */
function Sparkline({ data, max, className }: { data: Point[]; max?: number; className?: string }) {
    const gradientId = useId();
    const width = SPARK_WIDTH;
    const height = SPARK_HEIGHT;
    if (data.length < 2) {
        return (
            <svg viewBox={`0 0 ${width} ${height}`} preserveAspectRatio='none' className={className} aria-hidden>
                <line x1='0' y1={height - 1} x2={width} y2={height - 1} stroke='currentColor' strokeOpacity='0.35' />
            </svg>
        );
    }
    const floor = max && max > 0 ? max : 0;

    if (hasDirectionalData(data)) {
        const rxValues = data.map((p) => p.rx ?? 0);
        const txValues = data.map((p) => p.tx ?? 0);
        const peak = Math.max(floor, ...rxValues, ...txValues, 1e-9);
        return (
            <svg viewBox={`0 0 ${width} ${height}`} preserveAspectRatio='none' className={className} aria-hidden>
                {[
                    { key: 'rx', values: rxValues, color: NETWORK_RX_COLOR },
                    { key: 'tx', values: txValues, color: NETWORK_TX_COLOR },
                ].map((series) => (
                    <path
                        key={series.key}
                        data-series={series.key}
                        d={sparkPath(series.values, peak)}
                        fill='none'
                        stroke={series.color}
                        strokeWidth='1.5'
                        vectorEffect='non-scaling-stroke'
                        strokeLinejoin='round'
                    />
                ))}
            </svg>
        );
    }

    const peak = Math.max(floor, ...data.map((p) => p.value), 1e-9);
    const line = sparkPath(
        data.map((p) => p.value),
        peak,
    );
    const area = `${line} L${width},${height} L0,${height} Z`;
    return (
        <svg viewBox={`0 0 ${width} ${height}`} preserveAspectRatio='none' className={className} aria-hidden>
            <defs>
                <linearGradient id={gradientId} x1='0' y1='0' x2='0' y2='1'>
                    <stop offset='0%' stopColor='currentColor' stopOpacity='0.28' />
                    <stop offset='100%' stopColor='currentColor' stopOpacity='0' />
                </linearGradient>
            </defs>
            <path d={area} fill={`url(#${gradientId})`} />
            <path
                d={line}
                fill='none'
                stroke='currentColor'
                strokeWidth='1.5'
                vectorEffect='non-scaling-stroke'
                strokeLinejoin='round'
            />
        </svg>
    );
}

/** Percent used with a short meter, shown at the top right of a cell. */
function UsageMeter({ percent, warn }: { percent: number | null; warn?: boolean }) {
    if (percent === null) return null;
    const clamped = Math.max(0, Math.min(100, percent));
    const tone = warn || clamped >= 90 ? 'bg-rose-500' : clamped >= 75 ? 'bg-amber-500' : 'bg-emerald-500';
    return (
        <span className='flex shrink-0 items-center gap-2'>
            <span className='bg-muted hidden h-1 w-10 overflow-hidden rounded-full sm:block' aria-hidden>
                <span
                    className={cn('block h-full rounded-full transition-[width] duration-500', tone)}
                    style={{ width: `${clamped}%` }}
                />
            </span>
            <span
                className={cn('text-xs font-medium tabular-nums', warn ? 'text-destructive' : 'text-muted-foreground')}
            >
                {Math.round(clamped)}%
            </span>
        </span>
    );
}

interface StatCellProps {
    icon: LucideIcon;
    label: string;
    value: React.ReactNode;
    sub: React.ReactNode;
    percent: number | null;
    warn?: boolean;
    data: Point[];
    max?: number;
    ready: boolean;
    /** Settled empty state (not loading): show this instead of the pulse skeleton. */
    unavailable?: React.ReactNode;
    className?: string;
}

function StatCell({
    icon: Icon,
    label,
    value,
    sub,
    percent,
    warn,
    data,
    max,
    ready,
    unavailable,
    className,
}: StatCellProps) {
    return (
        <div className={cn('flex min-w-0 flex-col border-[var(--fp-surface-border)] pt-3.5', className)}>
            <div className='flex min-w-0 items-center justify-between gap-2 px-4'>
                <span className='text-muted-foreground flex min-w-0 items-center gap-1.5 text-xs font-medium'>
                    <Icon className='h-3.5 w-3.5 shrink-0' aria-hidden />
                    <span className='truncate'>{label}</span>
                </span>
                {ready && <UsageMeter percent={percent} warn={warn} />}
            </div>
            <div className='mt-1.5 px-4'>
                {ready ? (
                    <p className={cn('truncate text-2xl font-semibold tracking-tight', warn && 'text-destructive')}>
                        {value}
                    </p>
                ) : unavailable ? (
                    <p className='truncate text-2xl font-semibold tracking-tight'>{unavailable}</p>
                ) : (
                    <span className='bg-muted/50 my-1 block h-6 w-20 animate-pulse rounded-md' aria-busy='true' />
                )}
                <div className='text-muted-foreground mt-0.5 truncate text-xs'>{sub}</div>
            </div>
            <Sparkline
                data={ready ? data : []}
                max={max}
                className={cn('mt-auto h-9 w-full pt-2', warn ? 'text-destructive' : 'text-primary')}
            />
        </div>
    );
}

/**
 * Divider classes for cell `i` of `n` in the 2 column (phone) / n column (desktop) band.
 * `column` stacks the cells in one column from `xl` up, for the layout with stats next to the console.
 */
function cellBorders(i: number, n: number, column: boolean): string {
    const out: string[] = [];
    if (i % 2 === 1) out.push('border-l');
    if (i >= 2) out.push('border-t lg:border-t-0');
    if (i > 0) out.push('lg:border-l');
    // An odd last cell spans the phone row and needs no left divider there.
    if (n % 2 === 1 && i === n - 1) out.push('col-span-2 lg:col-span-1');
    if (column && i > 0) out.push('xl:border-l-0 xl:border-t');
    return out.join(' ');
}

export interface ServerConsoleStatsProps {
    statsReady: boolean;
    diskReady?: boolean;
    /**
     * When live stats exist but guest filesystem usage is unknown (typical QEMU
     * without qemu-guest-agent), show allocated size instead of an endless skeleton.
     */
    diskUnavailableHint?: string;
    cpuUsage: number;
    memoryUsage: number;
    diskUsage: number;
    cpuLimit: number;
    memoryLimit: number;
    diskLimit: number;
    networkRx: number;
    networkTx: number;
    networkRxTotal: number;
    networkTxTotal: number;
    cpuData: Point[];
    memoryData: Point[];
    diskData: Point[];
    networkData: Point[];
    /** Block I/O throughput (bytes/s); the card is only shown once the daemon reports disk_io. */
    diskIo?: { read: number; write: number; readTotal: number; writeTotal: number; data: Point[] } | null;
    /** `band`: one row above the console. `column`: one column next to the console from `xl` up, cells sharing its height. */
    orientation?: 'band' | 'column';
    className?: string;
}

/** CPU / memory / disk / network as one band of cells above the console, or a column beside it (2 columns on phones). */
export default React.memo(function ServerConsoleStats({
    statsReady,
    diskReady,
    diskUnavailableHint,
    cpuUsage,
    memoryUsage,
    diskUsage,
    cpuLimit,
    memoryLimit,
    diskLimit,
    networkRx,
    networkTx,
    networkRxTotal,
    networkTxTotal,
    cpuData,
    memoryData,
    diskData,
    networkData,
    diskIo,
    orientation = 'band',
    className,
}: ServerConsoleStatsProps) {
    const { t } = useTranslation();
    const unlimited = t('servers.console.info_cards.unlimited');
    const ofLimit = (limit: string) => t('servers.console.stats.of_limit', { limit });
    const diskShown = diskReady ?? statsReady;
    const diskSettledUnavailable = Boolean(diskUnavailableHint) && statsReady && !diskShown;
    const diskLimitLabel = diskLimit > 0 ? formatMib(diskLimit) : unlimited;
    // When the series carries download/upload, the arrows double as the legend for the two lines.
    const networkSplit = hasDirectionalData(networkData);
    const column = orientation === 'column';
    const cellCount = diskIo ? 5 : 4;
    const borders = (i: number) => cellBorders(i, cellCount, column);

    return (
        <section
            className={cn(
                'fp-surface grid grid-cols-2 overflow-hidden rounded-lg border',
                diskIo ? 'lg:grid-cols-5' : 'lg:grid-cols-4',
                column && 'xl:auto-rows-fr xl:grid-cols-1',
                className,
            )}
        >
            <StatCell
                className={borders(0)}
                icon={Cpu}
                label={t('servers.cpu')}
                value={<AnimatedNumber value={cpuUsage} duration={450} format={(v) => `${v.toFixed(1)}%`} />}
                sub={ofLimit(cpuLimit > 0 ? formatCpu(cpuLimit) : unlimited)}
                percent={cpuLimit > 0 ? getUsagePercentage(cpuUsage, cpuLimit) : null}
                warn={cpuLimit > 0 && cpuUsage > cpuLimit}
                data={cpuData}
                max={cpuLimit > 0 ? cpuLimit : undefined}
                ready={statsReady}
            />
            <StatCell
                className={borders(1)}
                icon={MemoryStick}
                label={t('servers.memory')}
                value={<AnimatedNumber value={memoryUsage} duration={450} format={formatMib} />}
                sub={ofLimit(memoryLimit > 0 ? formatMib(memoryLimit) : unlimited)}
                percent={memoryLimit > 0 ? getUsagePercentage(memoryUsage, memoryLimit) : null}
                warn={memoryLimit > 0 && memoryUsage > memoryLimit}
                data={memoryData}
                max={memoryLimit > 0 ? memoryLimit : undefined}
                ready={statsReady}
            />
            <StatCell
                className={borders(2)}
                icon={HardDrive}
                label={t('servers.disk')}
                value={<AnimatedNumber value={diskUsage} duration={450} format={formatMib} />}
                sub={diskSettledUnavailable ? diskUnavailableHint : ofLimit(diskLimitLabel)}
                percent={
                    diskSettledUnavailable ? null : diskLimit > 0 ? getUsagePercentage(diskUsage, diskLimit) : null
                }
                warn={!diskSettledUnavailable && diskLimit > 0 && diskUsage > diskLimit}
                data={diskData}
                max={diskLimit > 0 ? diskLimit : undefined}
                ready={diskShown}
                unavailable={diskSettledUnavailable ? diskLimitLabel : undefined}
            />
            <StatCell
                className={borders(3)}
                icon={Network}
                label={t('servers.console.info_cards.network_title')}
                value={
                    <AnimatedNumber
                        value={networkRx + networkTx}
                        duration={450}
                        format={(v) => `${formatFileSize(Math.round(v))}/s`}
                    />
                }
                sub={
                    <span className='flex flex-wrap items-center gap-x-2'>
                        <span
                            className='inline-flex items-center gap-0.5'
                            title={t('servers.console.info_cards.network_rx')}
                        >
                            <ArrowDown
                                className='h-3 w-3'
                                style={networkSplit ? { color: NETWORK_RX_COLOR } : undefined}
                            />
                            {formatFileSize(networkRx)}/s
                        </span>
                        <span
                            className='inline-flex items-center gap-0.5'
                            title={t('servers.console.info_cards.network_tx')}
                        >
                            <ArrowUp
                                className='h-3 w-3'
                                style={networkSplit ? { color: NETWORK_TX_COLOR } : undefined}
                            />
                            {formatFileSize(networkTx)}/s
                        </span>
                        <span className='hidden sm:inline'>
                            {t('servers.console.stats.total_traffic', {
                                down: formatFileSize(networkRxTotal),
                                up: formatFileSize(networkTxTotal),
                            })}
                        </span>
                    </span>
                }
                percent={null}
                data={networkData}
                ready={statsReady}
            />
            {diskIo ? (
                <StatCell
                    className={borders(4)}
                    icon={HardDrive}
                    label={t('servers.console.info_cards.disk_io_title')}
                    value={
                        <AnimatedNumber
                            value={diskIo.read + diskIo.write}
                            duration={450}
                            format={(v) => `${formatFileSize(Math.round(v))}/s`}
                        />
                    }
                    sub={
                        <span className='flex flex-wrap items-center gap-x-2'>
                            <span
                                className='inline-flex items-center gap-0.5'
                                title={t('servers.console.info_cards.disk_io_read')}
                            >
                                <ArrowDown className='h-3 w-3' />
                                {formatFileSize(diskIo.read)}/s
                            </span>
                            <span
                                className='inline-flex items-center gap-0.5'
                                title={t('servers.console.info_cards.disk_io_write')}
                            >
                                <ArrowUp className='h-3 w-3' />
                                {formatFileSize(diskIo.write)}/s
                            </span>
                        </span>
                    }
                    percent={null}
                    data={diskIo.data}
                    ready={statsReady}
                />
            ) : null}
        </section>
    );
});
