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

import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { ShieldCheck, RefreshCw, FlaskConical, Play } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Select } from '@/components/ui/select-native';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { cn } from '@/lib/utils';

import { type NodeForm } from './page';

export interface AllocationFirewallFamily {
    family: 'ipv4' | 'ipv6';
    available: boolean;
    reason?: string;
    chain: string;
    chain_present: boolean;
    jump_count: number;
    applied_rules: number;
    desired_rules: number;
    in_sync: boolean;
    add?: string[];
    remove?: string[];
    actions?: string[];
}

export interface AllocationFirewallPlan {
    dry_run: boolean;
    enabled: boolean;
    backend: string;
    effective_backend?: string;
    reason?: string;
    frontends: string[];
    notes: string[];
    desired_rules: number;
    families: AllocationFirewallFamily[];
    in_sync: boolean;
    changed: boolean;
    error?: string;
    last_reconcile_at?: string;
    last_change_at?: string;
    last_error?: string;
}

interface AllocationFirewallCardProps {
    nodeId: string;
    form: NodeForm;
    setForm: React.Dispatch<React.SetStateAction<NodeForm>>;
}

type Tone = 'ok' | 'warn' | 'muted' | 'error';

const toneClass: Record<Tone, string> = {
    ok: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
    warn: 'border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-400',
    error: 'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-400',
    muted: 'border-[var(--fp-surface-border)] bg-muted/40 text-muted-foreground',
};

function Pill({ tone, children }: { tone: Tone; children: React.ReactNode }) {
    return (
        <span
            className={cn(
                'inline-flex items-center rounded-md border px-2 py-0.5 text-xs font-medium whitespace-nowrap',
                toneClass[tone],
            )}
        >
            {children}
        </span>
    );
}

function formatTime(value?: string): string | null {
    if (!value) return null;
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? null : date.toLocaleString();
}

export function AllocationFirewallCard({ nodeId, form, setForm }: AllocationFirewallCardProps) {
    const { t } = useTranslation();
    const [status, setStatus] = useState<AllocationFirewallPlan | null>(null);
    const [plan, setPlan] = useState<AllocationFirewallPlan | null>(null);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const [running, setRunning] = useState<'dry' | 'sync' | null>(null);

    const enabled = form.allocation_firewall_enabled === 'true';

    const fetchStatus = useCallback(async () => {
        if (!nodeId) return;
        setLoading(true);
        try {
            const { data } = await axios.get(`/api/admin/nodes/${nodeId}/allocation-firewall`);
            setStatus((data?.data?.status as AllocationFirewallPlan) ?? null);
            setStatusError(null);
        } catch (error) {
            setStatus(null);
            setStatusError(getApiErrorMessage(error, t, 'admin.node.allocation_firewall.status_failed'));
        } finally {
            setLoading(false);
        }
    }, [nodeId, t]);

    useEffect(() => {
        fetchStatus();
    }, [fetchStatus]);

    const runReconcile = async (dryRun: boolean) => {
        setRunning(dryRun ? 'dry' : 'sync');
        try {
            const { data } = await axios.post(
                `/api/admin/nodes/${nodeId}/allocation-firewall/reconcile${dryRun ? '?dry_run=1' : ''}`,
            );
            const result = (data?.data?.plan as AllocationFirewallPlan) ?? null;
            if (dryRun) {
                setPlan(result);
                toast.success(t('admin.node.allocation_firewall.dry_run_done'));
            } else {
                setPlan(null);
                const settingsSync = data?.data?.settings_sync as
                    { applied: boolean; code?: string; error?: string } | undefined;
                if (settingsSync && !settingsSync.applied) {
                    toast.warning(
                        t('admin.node.allocation_firewall.push_failed_sync', {
                            error: getApiErrorMessageFromPayload(
                                { message: settingsSync.error, error_code: settingsSync.code },
                                t,
                                'common.error',
                            ),
                        }),
                    );
                }
                toast.success(
                    result?.changed
                        ? t('admin.node.allocation_firewall.sync_changed')
                        : t('admin.node.allocation_firewall.sync_unchanged'),
                );
                await fetchStatus();
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.node.allocation_firewall.sync_failed'));
        } finally {
            setRunning(null);
        }
    };

    const pendingSave =
        status !== null &&
        (status.enabled !== enabled || (enabled && status.backend !== form.allocation_firewall_backend));

    const familyTone = (f: AllocationFirewallFamily): Tone => {
        if (!f.available) return f.desired_rules > 0 ? 'warn' : 'muted';
        return f.in_sync ? 'ok' : 'warn';
    };
    const familyLabel = (f: AllocationFirewallFamily): string => {
        if (!f.available) return t('admin.node.allocation_firewall.unavailable');
        return f.in_sync
            ? t('admin.node.allocation_firewall.in_sync')
            : t('admin.node.allocation_firewall.out_of_sync');
    };

    const lastRun = formatTime(status?.last_reconcile_at);
    const lastChange = formatTime(status?.last_change_at);

    return (
        <PageCard
            title={t('admin.node.allocation_firewall.title')}
            description={t('admin.node.allocation_firewall.description')}
            icon={ShieldCheck}
        >
            <div className='space-y-6'>
                <div className='grid grid-cols-1 gap-6 md:grid-cols-2'>
                    <div className='flex items-start justify-between gap-4 rounded-xl border border-[var(--fp-surface-border)] p-4'>
                        <div className='space-y-1'>
                            <Label htmlFor='allocation-firewall-enabled' className='text-sm font-semibold'>
                                {t('admin.node.allocation_firewall.enabled')}
                            </Label>
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.node.allocation_firewall.enabled_help')}
                            </p>
                        </div>
                        <Switch
                            id='allocation-firewall-enabled'
                            checked={enabled}
                            onCheckedChange={(checked: boolean) =>
                                setForm((prev) => ({
                                    ...prev,
                                    allocation_firewall_enabled: checked ? 'true' : 'false',
                                }))
                            }
                        />
                    </div>
                    <div className='space-y-2'>
                        <Label className='text-sm font-semibold'>{t('admin.node.allocation_firewall.backend')}</Label>
                        <Select
                            value={form.allocation_firewall_backend}
                            onChange={(e: React.ChangeEvent<HTMLSelectElement>) =>
                                setForm((prev) => ({ ...prev, allocation_firewall_backend: e.target.value }))
                            }
                        >
                            <option value='auto'>{t('admin.node.allocation_firewall.backend_auto')}</option>
                            <option value='iptables'>{t('admin.node.allocation_firewall.backend_iptables')}</option>
                        </Select>
                        <p className='text-muted-foreground/70 text-xs italic'>
                            {t('admin.node.allocation_firewall.backend_help')}
                        </p>
                    </div>
                </div>

                {pendingSave ? <Pill tone='warn'>{t('admin.node.allocation_firewall.save_to_apply')}</Pill> : null}

                <div className='space-y-4 border-t border-[var(--fp-surface-border)] pt-6'>
                    <div className='flex flex-wrap items-center justify-between gap-3'>
                        <h4 className='text-sm font-semibold'>{t('admin.node.allocation_firewall.status_title')}</h4>
                        <div className='flex flex-wrap gap-2'>
                            <Button
                                type='button'
                                variant='outline'
                                size='sm'
                                onClick={fetchStatus}
                                loading={loading}
                                disabled={running !== null}
                            >
                                <RefreshCw className='mr-2 h-4 w-4' />
                                {t('admin.node.allocation_firewall.refresh')}
                            </Button>
                            <Button
                                type='button'
                                variant='outline'
                                size='sm'
                                onClick={() => runReconcile(true)}
                                loading={running === 'dry'}
                                disabled={running !== null || statusError !== null}
                            >
                                <FlaskConical className='mr-2 h-4 w-4' />
                                {t('admin.node.allocation_firewall.dry_run')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                onClick={() => runReconcile(false)}
                                loading={running === 'sync'}
                                disabled={running !== null || statusError !== null}
                            >
                                <Play className='mr-2 h-4 w-4' />
                                {t('admin.node.allocation_firewall.sync_now')}
                            </Button>
                        </div>
                    </div>

                    {statusError ? (
                        <p className='text-sm text-red-600 dark:text-red-400'>{statusError}</p>
                    ) : status === null ? (
                        <p className='text-muted-foreground text-sm'>{t('admin.node.allocation_firewall.loading')}</p>
                    ) : (
                        <div className='space-y-4'>
                            <div className='flex flex-wrap items-center gap-2 text-sm'>
                                <Pill tone={status.enabled ? 'ok' : 'muted'}>
                                    {status.enabled
                                        ? t('admin.node.allocation_firewall.state_on')
                                        : t('admin.node.allocation_firewall.state_off')}
                                </Pill>
                                {status.enabled ? (
                                    <Pill tone={status.effective_backend ? 'muted' : 'error'}>
                                        {t('admin.node.allocation_firewall.backend_value', {
                                            backend: status.effective_backend || status.backend,
                                        })}
                                    </Pill>
                                ) : null}
                                {status.enabled ? (
                                    <Pill tone='muted'>
                                        {t('admin.node.allocation_firewall.desired_count', {
                                            count: String(status.desired_rules),
                                        })}
                                    </Pill>
                                ) : null}
                                {status.frontends.map((f) => (
                                    <Pill key={f} tone='warn'>
                                        {t('admin.node.allocation_firewall.frontend_detected', { name: f })}
                                    </Pill>
                                ))}
                            </div>

                            {status.reason ? (
                                <p className='text-sm text-amber-700 dark:text-amber-400'>{status.reason}</p>
                            ) : null}

                            {status.enabled && status.families.length > 0 ? (
                                <div className='grid grid-cols-1 gap-3 sm:grid-cols-2'>
                                    {status.families.map((f) => (
                                        <div
                                            key={f.family}
                                            className='space-y-2 rounded-xl border border-[var(--fp-surface-border)] p-4'
                                        >
                                            <div className='flex items-center justify-between gap-2'>
                                                <span className='font-mono text-sm font-semibold'>{f.chain}</span>
                                                <Pill tone={familyTone(f)}>{familyLabel(f)}</Pill>
                                            </div>
                                            <p className='text-muted-foreground text-xs'>
                                                {t('admin.node.allocation_firewall.family_counts', {
                                                    family: f.family === 'ipv6' ? 'IPv6' : 'IPv4',
                                                    applied: String(f.applied_rules),
                                                    desired: String(f.desired_rules),
                                                })}
                                            </p>
                                            {f.reason ? (
                                                <p className='text-xs text-amber-700 dark:text-amber-400'>{f.reason}</p>
                                            ) : null}
                                        </div>
                                    ))}
                                </div>
                            ) : null}

                            {status.notes.length > 0 ? (
                                <ul className='text-muted-foreground list-disc space-y-1 pl-5 text-xs'>
                                    {status.notes.map((n) => (
                                        <li key={n}>{n}</li>
                                    ))}
                                </ul>
                            ) : null}

                            <div className='text-muted-foreground flex flex-wrap gap-x-6 gap-y-1 text-xs'>
                                <span>
                                    {t('admin.node.allocation_firewall.last_reconcile', {
                                        time: lastRun ?? t('admin.node.allocation_firewall.never'),
                                    })}
                                </span>
                                <span>
                                    {t('admin.node.allocation_firewall.last_change', {
                                        time: lastChange ?? t('admin.node.allocation_firewall.never'),
                                    })}
                                </span>
                            </div>
                            {status.last_error ? (
                                <p className='text-xs text-red-600 dark:text-red-400'>
                                    {t('admin.node.allocation_firewall.last_error', { error: status.last_error })}
                                </p>
                            ) : null}
                        </div>
                    )}

                    {plan ? (
                        <div className='space-y-3 rounded-xl border border-[var(--fp-surface-border)] p-4'>
                            <div className='flex items-center justify-between gap-2'>
                                <h5 className='text-sm font-semibold'>
                                    {t('admin.node.allocation_firewall.plan_title')}
                                </h5>
                                <Pill tone={plan.in_sync ? 'ok' : 'warn'}>
                                    {plan.in_sync
                                        ? t('admin.node.allocation_firewall.plan_nothing')
                                        : t('admin.node.allocation_firewall.plan_changes')}
                                </Pill>
                            </div>
                            {plan.families
                                .filter((f) => (f.actions?.length ?? 0) > 0)
                                .map((f) => (
                                    <div key={f.family} className='space-y-1 text-xs'>
                                        <p className='font-mono font-semibold'>{f.chain}</p>
                                        <ul className='text-muted-foreground list-disc space-y-0.5 pl-5'>
                                            {(f.actions ?? []).map((a) => (
                                                <li key={a}>{a}</li>
                                            ))}
                                        </ul>
                                        {(f.add?.length ?? 0) > 0 ? (
                                            <p className='font-mono break-words text-emerald-700 dark:text-emerald-400'>
                                                + {(f.add ?? []).join(', ')}
                                            </p>
                                        ) : null}
                                        {(f.remove?.length ?? 0) > 0 ? (
                                            <p className='font-mono break-words text-red-700 dark:text-red-400'>
                                                − {(f.remove ?? []).join(', ')}
                                            </p>
                                        ) : null}
                                    </div>
                                ))}
                        </div>
                    ) : null}
                </div>
            </div>
        </PageCard>
    );
}
