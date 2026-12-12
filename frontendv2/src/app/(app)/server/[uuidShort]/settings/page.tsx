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
import { useParams, useRouter, usePathname } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { formatBackupLimitLabel } from '@/lib/server-utils';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { ServerPageTips } from '@/components/server/ServerPageTips';
import { PageCard } from '@/components/featherui/PageCard';
import { CrashAutoRestartSetting } from '@/components/server/ServerCrashCard';
import { ServerDevicesCard } from '@/components/server/ServerDevicesCard';
import { ServerPrivateNetworksCard } from '@/components/server/ServerPrivateNetworksCard';
import { HideIpsToggle } from '@/components/preferences/HideIpsToggle';
import { Switch } from '@/components/ui/switch';
import {
    Save,
    Server as ServerIcon,
    RotateCcw,
    FolderOpen,
    Copy,
    ExternalLink,
    Hash,
    User,
    KeyRound,
    Info,
    Settings,
    Archive,
    AlertTriangle,
    Loader2,
    Lock,
    EyeOff,
    Link as LinkIcon,
    OctagonX,
    Power,
} from 'lucide-react';
import { copyToClipboard } from '@/lib/utils';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Checkbox, CheckboxField } from '@/components/ui/checkbox';
import { KeepBackupsNotice, nothingToKeep, useKeepBackupsInfo } from '@/components/server/backup/KeepBackupsNotice';
import { Label } from '@/components/ui/label';
import { getApiErrorMessage } from '@/lib/api-errors';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { toast } from 'sonner';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { useSettings } from '@/contexts/SettingsContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import type { Server } from '@/types/server';
import { isEnabled } from '@/lib/utils';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { filesApi } from '@/lib/files-api';
import { PageLoading } from '@/components/featherui/PageLoading';
import { UnsavedChangesBar } from '@/components/featherui/UnsavedChangesBar';
import { Sensitive } from '@/components/common/Sensitive';
import { ServiceExpiryChip } from '@/components/common/ServiceExpiryChip';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatExpiryAbsolute } from '@/lib/service-expiry';

interface SftpDetails {
    host: string;
    port: number;
    username: string;
    url: string;
}

interface ServerWithSftp extends Server {
    sftp: SftpDetails;
}

interface ServerResponse {
    success: boolean;
    data: ServerWithSftp;
}

export default function ServerSettingsPage() {
    const { uuidShort } = useParams() as { uuidShort: string };
    const router = useRouter();
    const pathname = usePathname();
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const { loading: settingsLoading, settings } = useSettings();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const { getWidgets } = usePluginWidgets('server-settings');

    const canDeleteServer = isEnabled(settings?.server_allow_user_server_deletion || 'false');

    const canRename = hasPermission('settings.rename');
    const canReinstall = hasPermission('settings.reinstall');
    const canViewSftp = true;

    const [server, setServer] = React.useState<ServerWithSftp | null>(null);
    const [loading, setLoading] = React.useState(true);
    const [saving, setSaving] = React.useState(false);
    const [reinstalling, setReinstalling] = React.useState(false);
    const [abortingInstall, setAbortingInstall] = React.useState(false);
    const [deleting, setDeleting] = React.useState(false);

    const [name, setName] = React.useState('');
    const [description, setDescription] = React.useState('');
    const [backupRetentionMode, setBackupRetentionMode] = React.useState<'inherit' | 'hard_limit' | 'fifo_rolling'>(
        'inherit',
    );
    const [savingBackupPolicy, setSavingBackupPolicy] = React.useState(false);
    const [autoStart, setAutoStart] = React.useState(false);
    const [autoStartDelay, setAutoStartDelay] = React.useState(0);
    const [savingAutoStart, setSavingAutoStart] = React.useState(false);

    const [showReinstallDialog, setShowReinstallDialog] = React.useState(false);
    const [confirmReinstallText, setConfirmReinstallText] = React.useState('');
    const [wipeFilesOnReinstall, setWipeFilesOnReinstall] = React.useState(false);

    const [showDeleteDialog, setShowDeleteDialog] = React.useState(false);
    const [deleteStep, setDeleteStep] = React.useState(1);
    const [confirmIrreversible, setConfirmIrreversible] = React.useState(false);
    const [mathQuestion, setMathQuestion] = React.useState({ num1: 0, num2: 0 });
    const [mathAnswer, setMathAnswer] = React.useState('');
    const [confirmServerName, setConfirmServerName] = React.useState('');
    const [keepBackupsOnDelete, setKeepBackupsOnDelete] = React.useState(false);
    const keepInfo = useKeepBackupsInfo(
        showDeleteDialog && deleteStep === 4 && server && !server.is_subuser
            ? `/api/user/servers/${uuidShort}/keep-backups`
            : null,
    );

    const generateMathQuestion = React.useCallback(() => {
        setMathQuestion({
            num1: Math.floor(Math.random() * 10) + 1,
            num2: Math.floor(Math.random() * 10) + 1,
        });
    }, []);

    const isMathCorrect = React.useMemo(() => {
        return parseInt(mathAnswer) === mathQuestion.num1 + mathQuestion.num2;
    }, [mathAnswer, mathQuestion]);

    const isServerNameCorrect = React.useMemo(() => {
        return confirmServerName === server?.name;
    }, [confirmServerName, server]);

    const fetchData = React.useCallback(async () => {
        if (!uuidShort) return;
        setLoading(true);
        try {
            const { data } = await axios.get<ServerResponse>(`/api/user/servers/${uuidShort}`);
            if (data.success) {
                setServer(data.data);
                setName(data.data.name);
                setDescription(data.data.description || '');
                const br = data.data.backup_retention_mode;
                setBackupRetentionMode(br === 'fifo_rolling' || br === 'hard_limit' ? br : 'inherit');
                setAutoStart(Boolean(data.data.auto_start));
                setAutoStartDelay(Number(data.data.auto_start_delay) || 0);
            }
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.errorTitle'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, t]);

    React.useEffect(() => {
        if (!permissionsLoading && !settingsLoading) {
            fetchData();
        }
    }, [permissionsLoading, settingsLoading, fetchData]);

    const handleSave = async () => {
        if (!canRename) return;
        setSaving(true);
        try {
            const { data } = await axios.put(`/api/user/servers/${uuidShort}`, {
                name,
                description,
            });
            if (data.success) {
                toast.success(t('serverSettings.saveSuccess'));

                if (server) {
                    setServer({ ...server, name, description });
                }
            }
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.saveError'));
        } finally {
            setSaving(false);
        }
    };

    const handleReinstall = async () => {
        if (!canReinstall) return;
        setReinstalling(true);
        try {
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/reinstall`, {
                wipe_files: wipeFilesOnReinstall,
            });
            if (data.success) {
                toast.success(t('serverSettings.reinstallSuccess'));
                setShowReinstallDialog(false);
            }
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.reinstallError'));
        } finally {
            setReinstalling(false);
        }
    };

    const canAbortInstall =
        canReinstall &&
        server?.status === 'installing' &&
        supportsDaemonFeature(server?.node?.capabilities, 'install_abort', server?.node?.daemon_type);

    const handleAbortInstall = async () => {
        if (!canAbortInstall) return;
        setAbortingInstall(true);
        try {
            await filesApi.abortInstall(uuidShort);
            toast.success(t('serverSettings.abortInstallSuccess'));
            await fetchData();
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.abortInstallError'));
        } finally {
            setAbortingInstall(false);
        }
    };

    const handleDelete = async () => {
        setDeleting(true);
        try {
            const keep = keepBackupsOnDelete && !nothingToKeep(keepInfo);
            const { data } = await axios.delete(`/api/user/servers/${uuidShort}`, {
                params: keep ? { keep_backups: 1 } : undefined,
            });
            toast.success(t('serverSettings.serverDeleted'));
            if (keep) {
                toast.info(t('keptBackups.keptAfterDelete', { count: String(Number(data?.data?.kept_backups ?? 0)) }));
            }
            router.push('/dashboard');
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.deleteError'));
            setDeleting(false);
        }
    };

    const hasChanges = Boolean(server) && (server?.name !== name || (server?.description || '') !== description);
    const canEditBackupPolicy =
        Boolean(server && !server.is_subuser) && isEnabled(settings?.server_allow_user_backup_policy_edit ?? 'true');
    const canEditAutoStart = canRename && isEnabled(settings?.server_allow_user_auto_start ?? 'false');
    const hasBackupPolicyChanges =
        server &&
        (server.backup_retention_mode === 'fifo_rolling' || server.backup_retention_mode === 'hard_limit'
            ? server.backup_retention_mode
            : 'inherit') !== backupRetentionMode;
    const hasAutoStartChanges =
        server &&
        (Boolean(server.auto_start) !== autoStart || (Number(server.auto_start_delay) || 0) !== autoStartDelay);

    const handleSaveBackupPolicy = async () => {
        if (!canEditBackupPolicy || !server) return;
        setSavingBackupPolicy(true);
        try {
            const { data } = await axios.put(`/api/user/servers/${uuidShort}`, {
                backup_retention_mode: backupRetentionMode === 'inherit' ? null : backupRetentionMode,
            });
            if (data.success) {
                toast.success(t('serverSettings.backupPolicySaveSuccess'));
                await fetchData();
            }
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.backupPolicySaveError'));
        } finally {
            setSavingBackupPolicy(false);
        }
    };

    const handleSaveAutoStart = async () => {
        if (!canEditAutoStart || !server) return;
        setSavingAutoStart(true);
        try {
            const { data } = await axios.put(`/api/user/servers/${uuidShort}`, {
                auto_start: autoStart,
                auto_start_delay: Math.max(0, Math.min(3600, autoStartDelay)),
            });
            if (data.success) {
                toast.success(t('serverSettings.autoStartSaveSuccess'));
                await fetchData();
            }
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.autoStartSaveError'));
        } finally {
            setSavingAutoStart(false);
        }
    };
    const generalDirty = canRename && hasChanges;
    const backupDirty = canEditBackupPolicy && Boolean(hasBackupPolicyChanges);
    const autoStartDirty = canEditAutoStart && Boolean(hasAutoStartChanges);
    const unsaved = generalDirty || backupDirty || autoStartDirty;
    const savingAny = saving || savingBackupPolicy || savingAutoStart;

    // One request for every pending section: saving them one by one would refetch in between and
    // drop the edits of the sections not saved yet.
    const handleSaveAllPending = async () => {
        if (!server || !unsaved) return;
        const payload: Record<string, unknown> = {};
        if (generalDirty) Object.assign(payload, { name, description });
        if (backupDirty) payload.backup_retention_mode = backupRetentionMode === 'inherit' ? null : backupRetentionMode;
        if (autoStartDirty) {
            Object.assign(payload, {
                auto_start: autoStart,
                auto_start_delay: Math.max(0, Math.min(3600, autoStartDelay)),
            });
        }
        setSaving(true);
        try {
            const { data } = await axios.put(`/api/user/servers/${uuidShort}`, payload);
            if (data.success) {
                toast.success(t('serverSettings.saveSuccess'));
                await fetchData();
            }
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'serverSettings.saveError'));
        } finally {
            setSaving(false);
        }
    };

    const handleDiscardAll = () => {
        if (!server) return;
        setName(server.name);
        setDescription(server.description || '');
        const br = server.backup_retention_mode;
        setBackupRetentionMode(br === 'fifo_rolling' || br === 'hard_limit' ? br : 'inherit');
        setAutoStart(Boolean(server.auto_start));
        setAutoStartDelay(Number(server.auto_start_delay) || 0);
    };

    const resolvedSftpHost = server?.node?.sftp_subdomain || server?.sftp?.host || '';
    const resolvedSftpPort = server?.sftp?.port;
    const resolvedSftpUsername = server?.sftp?.username || '';
    const resolvedSftpUrl =
        resolvedSftpUsername && resolvedSftpHost && resolvedSftpPort
            ? `sftp://${resolvedSftpUsername}@${resolvedSftpHost}:${resolvedSftpPort}`
            : server?.sftp?.url || '';

    if (permissionsLoading || settingsLoading) {
        return <PageLoading />;
    }

    if (loading && !server) {
        return (
            <div className='flex flex-col items-center justify-center py-24'>
                <Loader2 className='text-primary h-12 w-12 animate-spin opacity-50' />
                <p className='text-muted-foreground mt-4 font-medium'>{t('common.loading')}</p>
            </div>
        );
    }

    if (!canRename && !canReinstall && !canViewSftp) {
        return (
            <div className='fp-surface flex flex-col items-center justify-center space-y-8 rounded-xl border py-24 text-center'>
                <div className='relative flex h-32 w-32 items-center justify-center rounded-3xl border-2 border-red-500/20 bg-red-500/10'>
                    <Lock className='h-16 w-16 text-red-500' />
                </div>
                <div className='max-w-md space-y-3 px-4'>
                    <h2 className='text-3xl font-semibold tracking-tight'>{t('serverSettings.accessDenied')}</h2>
                </div>
                <Button
                    variant='outline'
                    size='default'
                    className='mt-8 h-14 rounded-2xl px-10'
                    onClick={() => router.push(`/server/${uuidShort}`)}
                >
                    {t('common.goBack')}
                </Button>
            </div>
        );
    }

    return (
        <div key={pathname} className='space-y-6 pb-12 font-sans'>
            <WidgetRenderer widgets={getWidgets('server-settings', 'top-of-page')} />
            <ServerPageHeader title={t('serverSettings.title')} description={t('serverSettings.description')} />
            <WidgetRenderer widgets={getWidgets('server-settings', 'after-header')} />

            <div className='grid min-w-0 grid-cols-1 gap-8 lg:grid-cols-12'>
                <div className='min-w-0 space-y-8 lg:col-span-8'>
                    <PageCard
                        title={t('serverSettings.serverInformation')}
                        description={t('serverSettings.serverInformationDescription')}
                        icon={ServerIcon}
                    >
                        <div className='space-y-4'>
                            <div className='space-y-2'>
                                <Label className='text-muted-foreground ml-1 text-xs font-bold'>
                                    {t('serverSettings.serverName')}
                                </Label>
                                <Input
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    disabled={!canRename || saving}
                                    className='bg-secondary/50 border-border/10 focus:border-primary/50 h-12 rounded-xl text-base font-medium'
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label className='text-muted-foreground ml-1 text-xs font-bold'>
                                    {t('serverSettings.serverDescription')}
                                </Label>
                                <Input
                                    value={description}
                                    onChange={(e) => setDescription(e.target.value)}
                                    disabled={!canRename || saving}
                                    className='bg-secondary/50 border-border/10 focus:border-primary/50 h-12 rounded-xl text-base font-medium'
                                />
                            </div>

                            {server?.expires_at ? (
                                <div className='space-y-2'>
                                    <Label className='text-muted-foreground ml-1 text-xs font-bold'>
                                        {t('service_expiry.label')}
                                    </Label>
                                    <div className='border-border/10 bg-muted/40 flex min-h-12 flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-2'>
                                        <span className='text-sm font-medium tabular-nums'>
                                            {formatExpiryAbsolute(server.expires_at, dateOpts)}
                                        </span>
                                        <ServiceExpiryChip expiresAt={server.expires_at} compact />
                                    </div>
                                    <p className='text-muted-foreground ml-1 text-xs break-words'>
                                        {t('service_expiry.settings_help')}
                                    </p>
                                </div>
                            ) : null}

                            {canRename && (
                                <div className='flex gap-3 pt-2'>
                                    <Button
                                        onClick={handleSave}
                                        disabled={saving || !hasChanges}
                                        variant='default'
                                        size='sm'
                                        data-fp-save-shortcut
                                    >
                                        {saving ? (
                                            <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                        ) : (
                                            <Save className='mr-2 h-4 w-4' />
                                        )}
                                        {t('serverSettings.saveChanges')}
                                    </Button>
                                    <Button
                                        variant='outline'
                                        onClick={() => {
                                            setName(server?.name || '');
                                            setDescription(server?.description || '');
                                        }}
                                        disabled={saving || !hasChanges}
                                        className='text-muted-foreground hover:text-foreground border-border/60 hover:bg-muted/60 h-10 rounded-xl bg-transparent px-4 transition-all'
                                    >
                                        <RotateCcw className='mr-2 h-4 w-4' />
                                        {t('serverSettings.reset')}
                                    </Button>
                                </div>
                            )}
                        </div>
                    </PageCard>

                    {canEditBackupPolicy && (
                        <PageCard
                            title={t('serverSettings.backupPolicyTitle')}
                            description={t('serverSettings.backupPolicyDescription')}
                            icon={Archive}
                        >
                            <div className='grid min-w-0 grid-cols-1 gap-6 md:grid-cols-2'>
                                <div className='min-w-0 space-y-2'>
                                    <Label className='text-muted-foreground ml-1 text-xs font-bold'>
                                        {t('serverSettings.backupLimitReadOnlyLabel')}
                                    </Label>
                                    <div className='border-border/10 bg-muted/40 flex h-12 items-center rounded-xl border px-4 text-sm font-medium'>
                                        {server?.backup_limit != null
                                            ? formatBackupLimitLabel(server.backup_limit, t('common.disabled'))
                                            : '-'}
                                    </div>
                                    <p className='text-muted-foreground ml-1 text-xs break-words'>
                                        {t('serverSettings.backupLimitReadOnlyHelp')}
                                    </p>
                                </div>
                                <div className='min-w-0 space-y-2'>
                                    <Label className='text-muted-foreground ml-1 text-xs font-bold'>
                                        {t('admin.servers.form.backup_retention_mode')}
                                    </Label>
                                    <select
                                        className='border-border/10 bg-secondary/50 h-12 w-full rounded-xl border px-3 text-sm'
                                        value={backupRetentionMode}
                                        onChange={(e) =>
                                            setBackupRetentionMode(
                                                e.target.value as 'inherit' | 'hard_limit' | 'fifo_rolling',
                                            )
                                        }
                                        disabled={savingBackupPolicy}
                                    >
                                        <option value='inherit'>
                                            {t('admin.servers.form.backup_retention_inherit')}
                                        </option>
                                        <option value='hard_limit'>
                                            {t('admin.servers.form.backup_retention_hard_limit')}
                                        </option>
                                        <option value='fifo_rolling'>
                                            {t('admin.servers.form.backup_retention_fifo')}
                                        </option>
                                    </select>
                                    <p className='text-muted-foreground ml-1 text-xs break-words'>
                                        {t('admin.servers.form.backup_retention_mode_help')}
                                    </p>
                                </div>
                            </div>
                            {server?.fifo_rolling_enabled && server.backup_limit > 0 && (
                                <p className='mt-4 flex min-w-0 items-start gap-2 text-sm break-words text-sky-600 dark:text-sky-400'>
                                    <Info className='mt-0.5 h-4 w-4 shrink-0' />
                                    <span className='min-w-0 flex-1'>
                                        {t('serverBackups.fifoRollingDescription', {
                                            limit: String(server.backup_limit),
                                        })}
                                    </span>
                                </p>
                            )}
                            <div className='flex gap-3 pt-4'>
                                <Button
                                    onClick={handleSaveBackupPolicy}
                                    disabled={savingBackupPolicy || !hasBackupPolicyChanges}
                                    size='sm'
                                    data-fp-save-shortcut
                                >
                                    {savingBackupPolicy ? (
                                        <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                    ) : (
                                        <Save className='mr-2 h-4 w-4' />
                                    )}
                                    {t('serverSettings.backupPolicySave')}
                                </Button>
                            </div>
                        </PageCard>
                    )}

                    {canEditAutoStart && (
                        <PageCard
                            title={t('serverSettings.autoStartTitle')}
                            description={t('serverSettings.autoStartDescription')}
                            icon={Power}
                        >
                            <div className='space-y-6'>
                                <div className='bg-muted/20 border-border/50 flex items-center justify-between rounded-xl border p-4'>
                                    <div className='space-y-0.5 pr-4'>
                                        <Label>{t('serverSettings.autoStartLabel')}</Label>
                                    </div>
                                    <Switch
                                        checked={autoStart}
                                        onCheckedChange={setAutoStart}
                                        disabled={savingAutoStart}
                                    />
                                </div>
                                <div className='space-y-2'>
                                    <Label className='text-muted-foreground ml-1 text-xs font-bold'>
                                        {t('serverSettings.autoStartDelayLabel')}
                                    </Label>
                                    <Input
                                        type='number'
                                        min={0}
                                        max={3600}
                                        value={autoStartDelay}
                                        disabled={!autoStart || savingAutoStart}
                                        onChange={(e) =>
                                            setAutoStartDelay(
                                                Math.max(0, Math.min(3600, parseInt(e.target.value) || 0)),
                                            )
                                        }
                                        className='h-12'
                                    />
                                    <p className='text-muted-foreground ml-1 text-xs'>
                                        {t('serverSettings.autoStartDelayHelp')}
                                    </p>
                                </div>
                                <div className='flex gap-3'>
                                    <Button
                                        onClick={handleSaveAutoStart}
                                        disabled={savingAutoStart || !hasAutoStartChanges}
                                        size='sm'
                                        data-fp-save-shortcut
                                    >
                                        {savingAutoStart ? (
                                            <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                        ) : (
                                            <Save className='mr-2 h-4 w-4' />
                                        )}
                                        {t('serverSettings.autoStartSave')}
                                    </Button>
                                </div>
                            </div>
                        </PageCard>
                    )}

                    {hasPermission('control.console') && (
                        <CrashAutoRestartSetting uuidShort={uuidShort} canToggle={hasPermission('control.restart')} />
                    )}

                    {canReinstall && <ServerDevicesCard uuidShort={uuidShort} />}

                    {canReinstall && <ServerPrivateNetworksCard uuidShort={uuidShort} />}

                    <WidgetRenderer widgets={getWidgets('server-settings', 'after-server-info')} />

                    <PageCard
                        title={t('privacy.serverCardTitle')}
                        description={t('privacy.serverCardDescription')}
                        icon={EyeOff}
                    >
                        <HideIpsToggle />
                    </PageCard>

                    <PageCard
                        title={t('serverSettings.sftpDetails')}
                        description={t('serverSettings.sftpDetailsDescription')}
                        icon={FolderOpen}
                    >
                        <div className='grid grid-cols-1 gap-6 md:grid-cols-2'>
                            <div className='space-y-2'>
                                <Label className='text-muted-foreground ml-1 flex items-center gap-2 text-[10px] font-semibold'>
                                    <ServerIcon className='h-3 w-3' />
                                    {t('serverSettings.sftpHost')}
                                </Label>
                                <div className='bg-secondary/50 border-border/10 group/input flex items-center gap-2 rounded-xl border p-1 pr-1 pl-4 transition-colors hover:border-blue-500/30'>
                                    <code className='text-foreground/80 flex-1 truncate font-mono text-xs'>
                                        {resolvedSftpHost ? (
                                            <Sensitive>{`sftp://${resolvedSftpHost}`}</Sensitive>
                                        ) : (
                                            t('common.nA')
                                        )}
                                    </code>
                                    <Button
                                        variant='ghost'
                                        size='sm'
                                        className='text-muted-foreground hover:bg-muted/70 h-8 w-8 rounded-lg p-0 hover:text-blue-400'
                                        onClick={() =>
                                            copyToClipboard(resolvedSftpHost ? `sftp://${resolvedSftpHost}` : '')
                                        }
                                    >
                                        <Copy className='h-3.5 w-3.5' />
                                    </Button>
                                </div>
                            </div>

                            <div className='space-y-2'>
                                <Label className='text-muted-foreground ml-1 flex items-center gap-2 text-[10px] font-semibold'>
                                    <Hash className='h-3 w-3' />
                                    {t('serverSettings.sftpPort')}
                                </Label>
                                <div className='bg-secondary/50 border-border/10 group/input flex items-center gap-2 rounded-xl border p-1 pr-1 pl-4 transition-colors hover:border-blue-500/30'>
                                    <code className='text-foreground/80 flex-1 truncate font-mono text-xs'>
                                        {server?.sftp?.port ? (
                                            <Sensitive>{server.sftp.port}</Sensitive>
                                        ) : (
                                            t('common.nA')
                                        )}
                                    </code>
                                    <Button
                                        variant='ghost'
                                        size='sm'
                                        className='text-muted-foreground hover:bg-muted/70 h-8 w-8 rounded-lg p-0 hover:text-blue-400'
                                        onClick={() => copyToClipboard(server?.sftp?.port?.toString() || '')}
                                    >
                                        <Copy className='h-3.5 w-3.5' />
                                    </Button>
                                </div>
                            </div>

                            <div className='space-y-2'>
                                <Label className='text-muted-foreground ml-1 flex items-center gap-2 text-[10px] font-semibold'>
                                    <User className='h-3 w-3' />
                                    {t('serverSettings.sftpUsername')}
                                </Label>
                                <div className='bg-secondary/50 border-border/10 group/input flex items-center gap-2 rounded-xl border p-1 pr-1 pl-4 transition-colors hover:border-blue-500/30'>
                                    <code className='text-foreground/80 flex-1 truncate font-mono text-xs'>
                                        {server?.sftp?.username ? (
                                            <Sensitive>{server.sftp.username}</Sensitive>
                                        ) : (
                                            t('common.nA')
                                        )}
                                    </code>
                                    <Button
                                        variant='ghost'
                                        size='sm'
                                        className='text-muted-foreground hover:bg-muted/70 h-8 w-8 rounded-lg p-0 hover:text-blue-400'
                                        onClick={() => copyToClipboard(server?.sftp?.username || '')}
                                    >
                                        <Copy className='h-3.5 w-3.5' />
                                    </Button>
                                </div>
                            </div>

                            <div className='space-y-2'>
                                <Label className='text-muted-foreground ml-1 flex items-center gap-2 text-[10px] font-semibold'>
                                    <KeyRound className='h-3 w-3' />
                                    {t('serverSettings.sftpPassword')}
                                </Label>
                                <div className='bg-secondary/50 border-border/10 flex h-10.5 items-center gap-2 rounded-xl border border-dashed px-4'>
                                    <span className='text-muted-foreground/60 text-xs italic'>
                                        {t('serverSettings.sftpPasswordPlaceholder')}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div className='space-y-2 pt-6'>
                            <Label className='text-muted-foreground ml-1 flex items-center gap-2 text-[10px] font-semibold'>
                                <LinkIcon className='h-3 w-3' />
                                {t('serverSettings.sftpUrl')}
                            </Label>
                            <div className='group/input border-border/50 bg-muted/40 flex items-center gap-2 rounded-xl border p-1 pr-1 pl-4 transition-colors hover:border-blue-500/30'>
                                <code className='text-foreground/80 flex-1 truncate font-mono text-xs'>
                                    {resolvedSftpUrl ? <Sensitive>{resolvedSftpUrl}</Sensitive> : t('common.nA')}
                                </code>
                                <Button
                                    variant='ghost'
                                    size='sm'
                                    className='text-muted-foreground hover:bg-muted/70 h-8 w-8 rounded-lg p-0 hover:text-blue-400'
                                    onClick={() => copyToClipboard(resolvedSftpUrl || '')}
                                >
                                    <Copy className='h-3.5 w-3.5' />
                                </Button>
                                <Button
                                    variant='ghost'
                                    size='sm'
                                    className='text-muted-foreground hover:bg-muted/70 h-8 w-8 rounded-lg p-0 hover:text-blue-400'
                                    onClick={() => {
                                        if (resolvedSftpUrl) {
                                            window.open(resolvedSftpUrl, '_blank');
                                        }
                                    }}
                                >
                                    <ExternalLink className='h-3.5 w-3.5' />
                                </Button>
                            </div>
                        </div>

                        <div className='mt-6 rounded-2xl border border-blue-500/10 bg-blue-500/5 p-4'>
                            <div className='flex items-start gap-3'>
                                <Info className='mt-0.5 h-5 w-5 shrink-0 text-blue-500' />
                                <div className='space-y-2'>
                                    <h4 className='text-sm font-bold text-blue-500'>
                                        {t('serverSettings.sftpInfoTitle')}
                                    </h4>
                                    <p className='text-muted-foreground text-xs leading-relaxed'>
                                        {t('serverSettings.sftpInfoDescription')}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </PageCard>
                    <WidgetRenderer widgets={getWidgets('server-settings', 'after-sftp-details')} />
                </div>

                <div className='min-w-0 space-y-8 lg:col-span-4'>
                    {canAbortInstall && (
                        <PageCard title={t('serverSettings.abortInstall')} icon={OctagonX} variant='warning'>
                            <p className='text-xs leading-relaxed font-medium text-orange-200/60'>
                                {t('serverSettings.abortInstallDescription')}
                            </p>
                            <Button
                                variant='destructive'
                                className='mt-4 h-12 w-full rounded-xl border border-orange-500/20 bg-orange-500/10 text-xs font-semibold text-orange-500 hover:border-orange-500/50 hover:bg-orange-500/20'
                                loading={abortingInstall}
                                onClick={handleAbortInstall}
                            >
                                {!abortingInstall && <OctagonX className='mr-2 h-4 w-4' />}
                                {t('serverSettings.abortInstall')}
                            </Button>
                        </PageCard>
                    )}

                    {canReinstall && (
                        <>
                            <PageCard title={t('serverSettings.reinstallServer')} icon={Settings} variant='warning'>
                                <p className='text-xs leading-relaxed font-medium text-orange-200/60'>
                                    {t('serverSettings.reinstallWarning')}
                                </p>

                                <Button
                                    variant='destructive'
                                    className='mt-4 h-12 w-full rounded-xl border border-orange-500/20 bg-orange-500/10 text-xs font-semibold text-orange-500 hover:border-orange-500/50 hover:bg-orange-500/20'
                                    onClick={() => setShowReinstallDialog(true)}
                                >
                                    {t('serverSettings.reinstallServer')}
                                </Button>
                            </PageCard>
                            <WidgetRenderer widgets={getWidgets('server-settings', 'after-server-actions')} />
                        </>
                    )}

                    {canDeleteServer && (
                        <PageCard title={t('serverSettings.deleteServer')} icon={AlertTriangle} variant='danger'>
                            <p className='text-xs leading-relaxed font-medium text-red-200/60'>
                                {t('serverSettings.deleteServerDescription')}
                            </p>

                            <Button
                                variant='destructive'
                                className='mt-4 h-12 w-full rounded-xl border border-red-500/20 bg-red-500/10 text-xs font-semibold text-red-500 hover:border-red-500/50 hover:bg-red-500/20'
                                onClick={() => {
                                    setShowDeleteDialog(true);
                                    setDeleteStep(1);
                                    setConfirmIrreversible(false);
                                    setMathAnswer('');
                                    setConfirmServerName('');
                                    generateMathQuestion();
                                }}
                            >
                                {t('serverSettings.deleteServer')}
                            </Button>
                        </PageCard>
                    )}
                    <WidgetRenderer widgets={getWidgets('server-settings', 'after-delete-server')} />
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('server-settings', 'bottom-of-page')} />

            <Dialog open={showReinstallDialog} onOpenChange={setShowReinstallDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('serverSettings.confirmReinstall')}</DialogTitle>
                        <DialogDescription>{t('serverSettings.reinstallConfirmation')}</DialogDescription>
                    </DialogHeader>
                    <div className='space-y-4 py-4'>
                        <div className='space-y-2'>
                            <Label>{t('serverSettings.confirmText')}</Label>
                            <Input
                                value={confirmReinstallText}
                                onChange={(e) => setConfirmReinstallText(e.target.value)}
                                placeholder={t('serverSettings.confirmTextPlaceholder')}
                                className='font-mono text-sm uppercase'
                            />
                            <p className='text-muted-foreground text-xs'>
                                {t('serverSettings.typeReinstallToConfirm')}
                            </p>
                        </div>
                        <div className='flex items-center gap-2 rounded-xl border border-orange-500/20 bg-orange-500/5 p-4'>
                            <Checkbox
                                id='wipeFiles'
                                checked={wipeFilesOnReinstall}
                                onCheckedChange={setWipeFilesOnReinstall}
                            />
                            <Label htmlFor='wipeFiles' className='cursor-pointer text-sm text-orange-200'>
                                {t('serverSettings.wipeFiles')}
                            </Label>
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant='ghost' onClick={() => setShowReinstallDialog(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            variant='destructive'
                            disabled={confirmReinstallText !== 'REINSTALL' || reinstalling}
                            onClick={handleReinstall}
                        >
                            {reinstalling && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('serverSettings.reinstallServer')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={showDeleteDialog} onOpenChange={setShowDeleteDialog}>
                <DialogContent className='sm:max-w-md'>
                    <DialogHeader>
                        <DialogTitle className='flex items-center gap-2 text-red-500'>
                            <AlertTriangle className='h-5 w-5' />
                            {t('serverSettings.deleteServer')} {t('ui.server.settings.step')} {deleteStep}/4)
                        </DialogTitle>
                    </DialogHeader>

                    <div className='py-4'>
                        {deleteStep === 1 && (
                            <div className='space-y-4'>
                                <div className='space-y-2 rounded-xl border border-red-500/20 bg-red-500/5 p-4 text-sm text-red-200'>
                                    <p className='font-bold'>{t('serverSettings.deleteServerStep1Title')}</p>
                                    <p>{t('serverSettings.deleteServerStep1Description')}</p>
                                </div>
                            </div>
                        )}

                        {deleteStep === 2 && (
                            <div className='space-y-4'>
                                <p className='text-muted-foreground text-sm'>
                                    {t('serverSettings.deleteServerStep2Description')}
                                </p>
                                <div className='flex items-center gap-2'>
                                    <Checkbox
                                        id='confirmIrreversible'
                                        checked={confirmIrreversible}
                                        onCheckedChange={setConfirmIrreversible}
                                    />
                                    <Label htmlFor='confirmIrreversible' className='cursor-pointer'>
                                        {t('serverSettings.deleteServerStep2Confirm')}
                                    </Label>
                                </div>
                            </div>
                        )}

                        {deleteStep === 3 && (
                            <div className='space-y-4'>
                                <p className='text-muted-foreground text-sm'>
                                    {t('serverSettings.deleteServerStep3Description')}
                                </p>
                                <div className='space-y-2'>
                                    <Label>
                                        {t('serverSettings.deleteServerStep3Question', {
                                            num1: String(mathQuestion.num1),
                                            num2: String(mathQuestion.num2),
                                        })}
                                    </Label>
                                    <Input
                                        type='number'
                                        value={mathAnswer}
                                        onChange={(e) => setMathAnswer(e.target.value)}
                                        placeholder={t('ui.server.settings.answer')}
                                    />
                                </div>
                            </div>
                        )}

                        {deleteStep === 4 && (
                            <div className='space-y-4'>
                                <p className='text-muted-foreground text-sm'>
                                    {t('serverSettings.deleteServerStep4Description')}
                                </p>
                                <div className='space-y-2'>
                                    <p className='border-border/60 bg-muted/40 rounded border p-2 font-mono text-xs'>
                                        {server?.name}
                                    </p>
                                    <Input
                                        value={confirmServerName}
                                        onChange={(e) => setConfirmServerName(e.target.value)}
                                        placeholder={t('serverSettings.deleteServerStep4Placeholder')}
                                    />
                                </div>
                                <CheckboxField
                                    className='border-border/60 bg-muted/30 rounded-lg border p-3'
                                    checked={keepBackupsOnDelete && !nothingToKeep(keepInfo)}
                                    onCheckedChange={setKeepBackupsOnDelete}
                                    disabled={nothingToKeep(keepInfo)}
                                    label={t('serverSettings.keepBackupsOnDelete')}
                                    description={
                                        nothingToKeep(keepInfo)
                                            ? t('keptBackups.nothingToKeep')
                                            : t('serverSettings.keepBackupsOnDeleteHint')
                                    }
                                />
                                <KeepBackupsNotice info={keepInfo} checked={keepBackupsOnDelete} />
                            </div>
                        )}
                    </div>

                    <DialogFooter className='gap-2 sm:gap-0'>
                        <Button variant='ghost' onClick={() => setShowDeleteDialog(false)}>
                            {t('common.cancel')}
                        </Button>
                        <div className='flex-1' />
                        {deleteStep > 1 && (
                            <Button variant='outline' onClick={() => setDeleteStep((prev) => prev - 1)}>
                                {t('serverSettings.deleteServerBack')}
                            </Button>
                        )}
                        {deleteStep < 4 ? (
                            <Button
                                onClick={() => setDeleteStep((prev) => prev + 1)}
                                disabled={
                                    (deleteStep === 2 && !confirmIrreversible) || (deleteStep === 3 && !isMathCorrect)
                                }
                            >
                                {t('serverSettings.deleteServerNext')}
                            </Button>
                        ) : (
                            <Button
                                variant='destructive'
                                onClick={handleDelete}
                                disabled={!isServerNameCorrect || deleting}
                            >
                                {deleting && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                                {t('serverSettings.deleteServerConfirm')}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <UnsavedChangesBar
                dirty={unsaved}
                onSave={() => void handleSaveAllPending()}
                onDiscard={handleDiscardAll}
                saving={savingAny}
            />
            <ServerPageTips page='settings' />
        </div>
    );
}
