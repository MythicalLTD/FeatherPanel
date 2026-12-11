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
import { CheckCircle2, XCircle, MinusCircle, RefreshCw, ChevronRight, History } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Sheet, SheetHeader, SheetTitle, SheetDescription } from '@/components/ui/sheet';
import { Button } from '@/components/featherui/Button';
import { cn } from '@/lib/utils';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateTimeInTz } from '@/lib/dateUtils';
import { useUserTimezone } from '@/contexts/PreferencesContext';
import type { ScheduleRun, ScheduleRunStep } from './schedule-steps';

interface ScheduleRunsSheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    uuidShort: string;
    scheduleId: string | number;
    scheduleName?: string;
}

const STATUS_STYLES: Record<string, string> = {
    completed: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border-emerald-500/20',
    partial: 'bg-amber-500/10 text-amber-600 dark:text-amber-400 border-amber-500/20',
    failed: 'bg-red-500/10 text-red-600 dark:text-red-400 border-red-500/20',
    skipped: 'bg-muted/60 text-muted-foreground border-border/60',
    cancelled: 'bg-muted/60 text-muted-foreground border-border/60',
    running: 'bg-blue-500/10 text-blue-600 dark:text-blue-400 border-blue-500/20',
    waiting: 'bg-blue-500/10 text-blue-600 dark:text-blue-400 border-blue-500/20',
};

function formatDuration(ms: number | null | undefined): string {
    if (ms === null || ms === undefined) return '-';
    if (ms < 1000) return ms + ' ms';
    if (ms < 60000) return (ms / 1000).toFixed(1) + ' s';
    return Math.floor(ms / 60000) + 'm ' + Math.round((ms % 60000) / 1000) + 's';
}

function StepIcon({ status }: { status: ScheduleRunStep['status'] }) {
    if (status === 'success') return <CheckCircle2 className='h-4 w-4 shrink-0 text-emerald-500' />;
    if (status === 'failed') return <XCircle className='h-4 w-4 shrink-0 text-red-500' />;
    return <MinusCircle className='text-muted-foreground h-4 w-4 shrink-0' />;
}

function TraceStep({ step }: { step: ScheduleRunStep }) {
    const { t } = useTranslation();
    const [open, setOpen] = React.useState(false);
    const hasDetails = !!step.details && Object.keys(step.details).length > 0;
    const actionKey = 'serverTasks.steps.actions.' + step.action + '.name';
    const actionLabel = t(actionKey);
    return (
        <li className='border-border/60 rounded-lg border' data-testid='trace-step'>
            <button
                type='button'
                className={cn(
                    'flex w-full items-start gap-2 p-2.5 text-left',
                    hasDetails ? 'hover:bg-muted/40 cursor-pointer' : 'cursor-default',
                )}
                onClick={() => hasDetails && setOpen((o) => !o)}
                aria-expanded={hasDetails ? open : undefined}
            >
                <StepIcon status={step.status} />
                <div className='min-w-0 flex-1'>
                    <div className='flex flex-wrap items-center gap-2 text-sm'>
                        <span className='text-muted-foreground font-mono text-xs'>#{step.sequence_id}</span>
                        <span className='font-semibold'>{actionLabel === actionKey ? step.action : actionLabel}</span>
                        {step.branch && (
                            <span className='border-border/60 bg-muted/40 text-muted-foreground rounded border px-1.5 py-0.5 text-[10px] font-medium'>
                                {t(`serverSchedules.runs.branch.${step.branch}`)}
                            </span>
                        )}
                        <span className='text-muted-foreground ml-auto text-xs'>
                            {formatDuration(step.duration_ms)}
                        </span>
                    </div>
                    {step.message && <p className='text-muted-foreground mt-0.5 text-xs break-words'>{step.message}</p>}
                </div>
                {hasDetails && (
                    <ChevronRight
                        className={cn(
                            'text-muted-foreground mt-0.5 h-4 w-4 shrink-0 transition-transform',
                            open && 'rotate-90',
                        )}
                    />
                )}
            </button>
            {open && hasDetails && (
                <pre className='border-border/60 bg-muted/30 max-h-64 overflow-auto border-t p-2.5 font-mono text-[11px] whitespace-pre-wrap'>
                    {JSON.stringify(step.details, null, 2)}
                </pre>
            )}
        </li>
    );
}

function RunItem({ run, defaultOpen }: { run: ScheduleRun; defaultOpen: boolean }) {
    const { t } = useTranslation();
    const timeZone = useUserTimezone();
    const [open, setOpen] = React.useState(defaultOpen);
    const variables = Object.entries(run.variables ?? {});
    const reasonLabel = (reason: string) => {
        const key = 'serverSchedules.runs.reasons.' + reason;
        const label = t(key);
        return label === key ? reason : label;
    };
    return (
        <div className='border-border/60 bg-card/40 rounded-xl border' data-testid='schedule-run'>
            <button
                type='button'
                className='hover:bg-muted/30 flex w-full items-center gap-3 rounded-xl p-3 text-left'
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
            >
                <ChevronRight
                    className={cn('text-muted-foreground h-4 w-4 shrink-0 transition-transform', open && 'rotate-90')}
                />
                <span
                    className={cn(
                        'rounded-md border px-2 py-0.5 text-xs font-semibold',
                        STATUS_STYLES[run.status] ?? STATUS_STYLES.skipped,
                    )}
                >
                    {t(`serverSchedules.runs.status.${run.status}`)}
                </span>
                <span className='min-w-0 flex-1 truncate text-sm'>
                    {formatDateTimeInTz(run.started_at, { timeZone })}
                </span>
                <span className='text-muted-foreground shrink-0 text-xs'>
                    {t('serverSchedules.runs.stepCounts', {
                        ok: String(run.steps_ok),
                        failed: String(run.steps_failed),
                        skipped: String(run.steps_skipped),
                    })}
                </span>
                <span className='text-muted-foreground w-16 shrink-0 text-right text-xs'>
                    {formatDuration(run.duration_ms)}
                </span>
            </button>
            {open && (
                <div className='border-border/60 space-y-3 border-t p-3'>
                    {run.reason && (
                        <p className='text-muted-foreground text-xs'>
                            {t('serverSchedules.runs.reason')}: {reasonLabel(run.reason)}
                        </p>
                    )}
                    {run.trace.length === 0 ? (
                        <p className='text-muted-foreground text-xs'>{t('serverSchedules.runs.noSteps')}</p>
                    ) : (
                        <ol className='space-y-1.5'>
                            {run.trace.map((step, i) => (
                                <TraceStep key={i} step={step} />
                            ))}
                        </ol>
                    )}
                    {variables.length > 0 && (
                        <div className='space-y-1.5'>
                            <p className='text-muted-foreground text-[10px] font-bold tracking-widest uppercase'>
                                {t('serverSchedules.runs.variables')}
                            </p>
                            <div className='border-border/60 overflow-hidden rounded-lg border'>
                                <table className='w-full text-xs'>
                                    <tbody>
                                        {variables.map(([name, value]) => (
                                            <tr key={name} className='border-border/60 border-b last:border-b-0'>
                                                <td className='bg-muted/30 w-1/3 px-2.5 py-1.5 font-mono'>{name}</td>
                                                <td className='px-2.5 py-1.5 font-mono break-all'>{String(value)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

/** Drawer with the latest runs of a schedule and the step-by-step trace of each one. */
export function ScheduleRunsSheet({ open, onOpenChange, uuidShort, scheduleId, scheduleName }: ScheduleRunsSheetProps) {
    const { t } = useTranslation();
    const [runs, setRuns] = React.useState<ScheduleRun[]>([]);
    const [loading, setLoading] = React.useState(false);
    const [error, setError] = React.useState<string | null>(null);

    const load = React.useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const { data } = await axios.get<{ success: boolean; data: { runs: ScheduleRun[] } }>(
                '/api/user/servers/' + uuidShort + '/schedules/' + scheduleId + '/runs',
                { params: { limit: 25 } },
            );
            setRuns(data?.data?.runs ?? []);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'serverSchedules.runs.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, scheduleId, t]);

    React.useEffect(() => {
        if (open) void load();
    }, [open, load]);

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetHeader>
                <SheetTitle className='flex items-center gap-2'>
                    <History className='h-5 w-5' />
                    {t('serverSchedules.runs.title')}
                </SheetTitle>
                <SheetDescription>
                    {scheduleName
                        ? t('serverSchedules.runs.descriptionFor', { name: scheduleName })
                        : t('serverSchedules.runs.description')}
                </SheetDescription>
            </SheetHeader>
            <div className='mb-4 flex justify-end'>
                <Button
                    type='button'
                    size='sm'
                    variant='glass'
                    onClick={() => void load()}
                    disabled={loading}
                    loading={loading}
                >
                    {!loading && <RefreshCw className='mr-1.5 h-3.5 w-3.5' />}
                    {t('serverSchedules.runs.refresh')}
                </Button>
            </div>
            {error ? (
                <p className='text-sm text-red-600 dark:text-red-400'>{error}</p>
            ) : !loading && runs.length === 0 ? (
                <p className='text-muted-foreground text-sm' data-testid='runs-empty'>
                    {t('serverSchedules.runs.empty')}
                </p>
            ) : (
                <div className='space-y-2 pb-8'>
                    {runs.map((run, i) => (
                        <RunItem key={run.id} run={run} defaultOpen={i === 0} />
                    ))}
                </div>
            )}
        </Sheet>
    );
}
