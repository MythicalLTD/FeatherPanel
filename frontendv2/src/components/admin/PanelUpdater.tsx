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

import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertTriangle, CheckCircle2, Download, GitBranch, Loader2, RotateCcw, XCircle } from 'lucide-react';
import { toast } from 'sonner';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Select } from '@/components/ui/select-native';
import { Switch } from '@/components/ui/switch';
import { Progress } from '@/components/ui/progress';
import { useTranslation } from '@/contexts/TranslationContext';
import {
    adminSettingsApi,
    type DockerUpdateJob,
    type DockerUpdateOptions,
    type DockerUpdaterStatus,
} from '@/lib/admin-settings-api';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { cn } from '@/lib/utils';
import axios from 'axios';

const POLL_MS = 2000;
/** The panel itself is recreated mid-update; keep polling through the downtime for this long. */
const RECONNECT_GIVE_UP_MS = 15 * 60 * 1000;

function errorCode(error: unknown): string | undefined {
    if (axios.isAxiosError(error)) {
        const data = error.response?.data as { error_code?: string; code?: string } | undefined;
        return data?.error_code ?? data?.code;
    }
    return undefined;
}

interface PanelUpdateDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Called with the job once an asynchronous update has started. */
    onStarted: (job: DockerUpdateJob | null) => void;
}

/** Channel / branch / commit picker for an in-panel update through the host updater. */
export function PanelUpdateDialog({ open, onOpenChange, onStarted }: PanelUpdateDialogProps) {
    const { t } = useTranslation();
    const [status, setStatus] = useState<DockerUpdaterStatus | null>(null);
    const [legacy, setLegacy] = useState(false);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [branches, setBranches] = useState<string[]>([]);
    const [branchesLoading, setBranchesLoading] = useState(false);
    const [channel, setChannel] = useState<'stable' | 'dev'>('stable');
    const [branch, setBranch] = useState('develop');
    const [sha, setSha] = useState('');
    const [backup, setBackup] = useState(true);
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        if (!open) return;
        setStatusError(null);
        setLegacy(false);
        adminSettingsApi
            .getDockerUpdaterStatus()
            .then((res) => {
                if (!res.success || !res.data) return;
                setStatus(res.data);
                setChannel(res.data.channel);
                if (res.data.branch) setBranch(res.data.branch);
                setBackup(res.data.backup_before_update);
            })
            .catch((error) => {
                if (errorCode(error) === 'DOCKER_UPDATER_OUTDATED') setLegacy(true);
                else setStatusError(getApiErrorMessage(error, t, 'admin_updates.updater.status_failed'));
            });
    }, [open, t]);

    useEffect(() => {
        if (!open || channel !== 'dev' || legacy || branches.length > 0) return;
        setBranchesLoading(true);
        adminSettingsApi
            .getDockerUpdaterBranches()
            .then((res) => setBranches((res.data ?? []).map((b) => b.name)))
            .catch(() => setBranches([]))
            .finally(() => setBranchesLoading(false));
    }, [open, channel, legacy, branches.length]);

    const shaValid = sha.trim() === '' || /^[0-9a-fA-F]{7,40}$/.test(sha.trim());

    const submit = async () => {
        setSubmitting(true);
        const options: DockerUpdateOptions = legacy
            ? {}
            : {
                  channel,
                  backup,
                  ...(channel === 'dev' ? { branch, ...(sha.trim() ? { sha: sha.trim() } : {}) } : {}),
              };
        try {
            const res = await adminSettingsApi.triggerDockerUpdate(options);
            if (!res.success) {
                toast.error(getApiErrorMessageFromPayload(res, t, 'admin_updates.messages.update_failed'));
                return;
            }
            toast.success(t('admin_updates.messages.update_started'));
            onOpenChange(false);
            onStarted(res.data?.async ? ((res.data.updater as DockerUpdateJob | null | undefined) ?? null) : null);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin_updates.messages.update_failed'));
        } finally {
            setSubmitting(false);
        }
    };

    const switching =
        status && (status.channel !== channel || (channel === 'dev' && (status.branch ?? 'develop') !== branch));

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t('admin_updates.updater.dialog_title')}
            description={t('admin_updates.updater.dialog_description')}
            icon={Download}
            submitLabel={switching ? t('admin_updates.updater.switch_and_update') : t('admin_updates.panel.update_now')}
            onSubmit={submit}
            submitting={submitting}
            submitDisabled={!shaValid || (channel === 'dev' && !branch)}
        >
            {statusError ? (
                <p className='flex gap-2 rounded-md border border-amber-500/30 px-3 py-2.5 text-sm'>
                    <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-500' />
                    {statusError}
                </p>
            ) : null}
            {legacy ? (
                <p className='flex gap-2 rounded-md border border-amber-500/30 px-3 py-2.5 text-sm'>
                    <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-500' />
                    {t('admin_updates.updater.legacy_notice')}
                </p>
            ) : null}
            {status?.rollback_pinned ? (
                <p className='flex gap-2 rounded-md border border-amber-500/30 px-3 py-2.5 text-sm'>
                    <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-500' />
                    {t('admin_updates.updater.rollback_pinned')}
                </p>
            ) : null}

            <FormField label={t('admin_updates.updater.channel')}>
                <div className='grid gap-2 sm:grid-cols-2' role='radiogroup'>
                    {(['stable', 'dev'] as const).map((value) => (
                        <button
                            key={value}
                            type='button'
                            role='radio'
                            aria-checked={channel === value}
                            disabled={legacy}
                            onClick={() => setChannel(value)}
                            className={cn(
                                'rounded-lg border p-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-50',
                                channel === value
                                    ? 'border-primary bg-primary/[0.04] ring-primary/20 ring-2'
                                    : 'hover:border-foreground/20 border-[var(--fp-surface-border)]',
                            )}
                        >
                            <span className='block text-sm font-medium'>
                                {t(`admin_updates.updater.channel_${value}`)}
                                {status?.channel === value ? (
                                    <span className='text-muted-foreground ml-1.5 text-xs font-normal'>
                                        {t('admin_updates.updater.current')}
                                    </span>
                                ) : null}
                            </span>
                            <span className='text-muted-foreground mt-0.5 block text-xs'>
                                {t(`admin_updates.updater.channel_${value}_hint`)}
                            </span>
                        </button>
                    ))}
                </div>
            </FormField>

            {channel === 'dev' && !legacy ? (
                <>
                    <FormField label={t('admin_updates.updater.branch')} hint={t('admin_updates.updater.branch_hint')}>
                        <div className='relative'>
                            <Select
                                value={branch}
                                onChange={(e) => setBranch(e.target.value)}
                                disabled={branchesLoading}
                            >
                                {[...new Set([branch, ...branches])].map((name) => (
                                    <option key={name} value={name}>
                                        {name}
                                    </option>
                                ))}
                            </Select>
                            {branchesLoading ? (
                                <Loader2 className='text-muted-foreground absolute top-2.5 right-9 h-4 w-4 animate-spin' />
                            ) : null}
                        </div>
                    </FormField>
                    <FormField label={t('admin_updates.updater.commit')} hint={t('admin_updates.updater.commit_hint')}>
                        <Input
                            value={sha}
                            onChange={(e) => setSha(e.target.value)}
                            placeholder='a1b2c3d'
                            maxLength={40}
                            className='font-mono'
                            aria-invalid={!shaValid}
                        />
                    </FormField>
                    <p className='flex gap-2 text-xs text-amber-600 dark:text-amber-400'>
                        <AlertTriangle className='mt-0.5 h-3.5 w-3.5 shrink-0' />
                        {t('admin_updates.updater.dev_warning')}
                    </p>
                </>
            ) : null}

            {!legacy ? (
                <label className='flex items-start justify-between gap-4 rounded-lg border border-[var(--fp-surface-border)] p-3'>
                    <span>
                        <span className='block text-sm font-medium'>{t('admin_updates.updater.backup')}</span>
                        <span className='text-muted-foreground block text-xs'>
                            {t('admin_updates.updater.backup_hint')}
                        </span>
                    </span>
                    <Switch checked={backup} onCheckedChange={setBackup} />
                </label>
            ) : null}

            {status ? (
                <p className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                    <GitBranch className='h-3.5 w-3.5' />
                    {t('admin_updates.updater.running_now', {
                        channel: status.channel,
                        image: status.images['featherpanel-backend'] ?? '?',
                    })}
                </p>
            ) : null}
        </FormDialog>
    );
}

interface PanelUpdateProgressProps {
    /** A job just started from the dialog; the component also finds a running job by itself. */
    startedJob: DockerUpdateJob | null;
    startedAt: number;
}

/** Live progress of the latest host update job. Survives the panel restarting mid-update. */
export function PanelUpdateProgress({ startedJob, startedAt }: PanelUpdateProgressProps) {
    const { t } = useTranslation();
    const [job, setJob] = useState<DockerUpdateJob | null>(startedJob);
    const [jobObservedAt, setJobObservedAt] = useState(0);
    const [log, setLog] = useState<string[]>([]);
    const [reconnecting, setReconnecting] = useState(false);
    const [unsupported, setUnsupported] = useState(false);
    const nextRef = useRef(0);
    const idRef = useRef<string | undefined>(startedJob?.id);
    const lostSinceRef = useRef<number | null>(null);
    const logBoxRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (startedJob) {
            idRef.current = startedJob.id;
            nextRef.current = 0;
            setLog([]);
            setJob(startedJob);
        }
    }, [startedJob, startedAt]);

    const poll = useCallback(async () => {
        try {
            const res = await adminSettingsApi.getDockerUpdateJob(nextRef.current, idRef.current);
            lostSinceRef.current = null;
            setReconnecting(false);
            if (!res.success || !res.data) return;
            const data = res.data;
            if (idRef.current && data.id !== idRef.current) return;
            idRef.current = data.id;
            setJob(data);
            setJobObservedAt(Date.now());
            if (data.log.length > 0) setLog((prev) => [...prev, ...data.log].slice(-500));
            nextRef.current = data.log_next;
        } catch (error) {
            const code = errorCode(error);
            if (code === 'DOCKER_UPDATER_OUTDATED' || code === 'DOCKER_DEPLOYMENT_REQUIRED') {
                setUnsupported(true);
                return;
            }
            if (axios.isAxiosError(error) && error.response?.status === 404 && !idRef.current) return;
            // Backend container is being recreated: keep trying.
            lostSinceRef.current ??= Date.now();
            setReconnecting(true);
        }
    }, []);

    const running = job?.state === 'running';

    useEffect(() => {
        void poll();
    }, [poll, startedAt]);

    useEffect(() => {
        if (!running && !reconnecting) return;
        const timer = window.setInterval(() => {
            if (lostSinceRef.current && Date.now() - lostSinceRef.current > RECONNECT_GIVE_UP_MS) return;
            void poll();
        }, POLL_MS);
        return () => window.clearInterval(timer);
    }, [running, reconnecting, poll]);

    useEffect(() => {
        logBoxRef.current?.scrollTo({ top: logBoxRef.current.scrollHeight });
    }, [log.length]);

    if (unsupported || !job) return null;
    // Only show finished jobs for a while after they ended.
    const finishedLongAgo =
        !running && job.finished_at && jobObservedAt - Date.parse(job.finished_at) > 6 * 60 * 60 * 1000;
    if (finishedLongAgo && !startedJob) return null;

    const percent = job.steps
        ? Math.round((((job.step ?? 0) - (running ? 1 : 0)) / job.steps) * 100)
        : running
          ? 5
          : 100;
    const target =
        job.channel === 'dev'
            ? `dev · ${job.branch ?? 'develop'}${job.sha ? ` @ ${job.sha.slice(0, 7)}` : ''}`
            : 'stable';

    const tone = running
        ? { icon: <Loader2 className='h-5 w-5 animate-spin' />, cls: 'fp-icon-tile' }
        : job.state === 'succeeded'
          ? { icon: <CheckCircle2 className='h-5 w-5' />, cls: 'fp-icon-tile !text-emerald-500' }
          : { icon: <XCircle className='h-5 w-5' />, cls: 'fp-icon-tile !text-red-500' };

    return (
        <section className='fp-surface space-y-4 rounded-lg border p-5' aria-live='polite'>
            <div className='flex flex-wrap items-start justify-between gap-3'>
                <div className='flex min-w-0 gap-3'>
                    <span className={cn('flex h-10 w-10 shrink-0 items-center justify-center rounded-lg', tone.cls)}>
                        {tone.icon}
                    </span>
                    <div className='min-w-0'>
                        <h3 className='text-[15px] font-semibold'>
                            {running
                                ? t('admin_updates.updater.job_running')
                                : t(`admin_updates.updater.job_${job.state}`)}
                        </h3>
                        <p className='text-muted-foreground text-sm'>
                            {reconnecting
                                ? t('admin_updates.updater.reconnecting')
                                : running && job.step_title
                                  ? t('admin_updates.updater.step', {
                                        step: String(job.step ?? 0),
                                        steps: String(job.steps ?? 0),
                                        title: job.step_title,
                                    })
                                  : t('admin_updates.updater.target', { target })}
                        </p>
                    </div>
                </div>
                {!running && job.state === 'succeeded' ? (
                    <Button size='sm' onClick={() => window.location.reload()}>
                        <RotateCcw className='mr-2 h-4 w-4' />
                        {t('admin_updates.updater.reload')}
                    </Button>
                ) : null}
            </div>

            {running ? <Progress value={percent} /> : null}
            {job.state === 'failed' ? <p className='text-sm'>{t('admin_updates.updater.failed_hint')}</p> : null}

            {log.length > 0 ? (
                <div
                    ref={logBoxRef}
                    className='custom-scrollbar bg-foreground/[0.03] max-h-64 overflow-y-auto rounded-md border border-[var(--fp-surface-border)] p-3 font-mono text-xs leading-relaxed'
                >
                    {log.map((line, i) => (
                        <div key={i} className='break-all whitespace-pre-wrap'>
                            {line}
                        </div>
                    ))}
                </div>
            ) : null}
        </section>
    );
}
