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

import MailHtmlFrame from '@/components/common/MailHtmlFrame';
import { useState, useEffect, useRef, use } from 'react';
import { useRouter } from 'next/navigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import axios from 'axios';
import {
    User,
    Users,
    Mail,
    Server as ServerIcon,
    Activity,
    Ban,
    Trash2,
    ArrowLeft,
    Eye,
    Edit,
    RefreshCw,
    RotateCcw,
    ExternalLink,
    AlertTriangle,
    CheckCircle2,
    MonitorSmartphone,
    Globe,
} from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageCard } from '@/components/featherui/PageCard';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/featherui/Textarea';
import { Select } from '@/components/ui/select-native';
import { Badge } from '@/components/ui/badge';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { toast } from 'sonner';
import { useSession } from '@/contexts/SessionContext';
import Permissions from '@/lib/permissions';
import { Tabs, TabsContent, TabsTrigger } from '@/components/ui/tabs';
import { ScrollableTabsList } from '@/components/ui/scrollable-tabs-list';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import {
    ModerationReasonFields,
    ModerationReasonValue,
    isModerationReasonValid,
    EMPTY_MODERATION_REASON,
    moderationPayload,
} from '@/components/admin/ModerationReasonFields';
import {
    AbuseIPDBBanReportFields,
    AbuseIPDBReportValue,
    isAbuseIPDBReportValid,
} from '@/components/admin/AbuseIPDBBanReportFields';
import { UserDiskQuotaCard } from '@/components/admin/inactive-cleanup/UserDiskQuotaCard';
import { AdminUserSessionsPanel } from '@/components/admin/AdminUserSessionsPanel';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { useSettings } from '@/contexts/SettingsContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { RoleBadge } from '@/components/RoleBadge';
import { UnsavedChangesBar } from '@/components/featherui/UnsavedChangesBar';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { Sensitive } from '@/components/common/Sensitive';
import { NodeVisibilityEditor } from '@/components/admin/NodeVisibilityEditor';
import { UserIdentityCard } from '@/components/admin/users/UserIdentityCard';
import { UserOverviewTiles, type UserTabTarget } from '@/components/admin/users/UserOverviewTiles';
import { UserAccountDetails } from '@/components/admin/users/UserAccountDetails';
import { UserLinkedAccounts } from '@/components/admin/users/UserLinkedAccounts';
import type { ApiUser, UserRole } from '@/components/admin/users/types';

interface EditForm {
    username: string;
    first_name: string;
    last_name: string;
    email: string;
    role_id: string;
    external_id?: string | null;
    password?: string;
    webspace_limit?: string;
}

interface Server {
    id: number;
    name: string;
    description?: string;
    status?: string;
    uuidShort: string;
    created_at: string;
}

interface VmInstance {
    id: number;
    hostname?: string;
    status?: string;
    vmid: number;
    vm_type?: 'qemu' | 'lxc';
    ip_address?: string | null;
    pve_node?: string | null;
    node_name?: string | null;
    suspended?: number;
    created_at?: string;
}

interface WebSpaceRow {
    uuid: string;
    name: string;
    status?: string;
    domains?: string[];
    web_node_name?: string | null;
    created_at?: string;
}

interface PotentialAlt {
    uuid: string;
    username: string;
    email?: string;
    avatar: string;
    banned?: string;
    last_seen?: string;
    first_ip?: string;
    last_ip?: string;
    role?: UserRole;
    shared_ips: string[];
    shared_devices: string[];
    match_reasons: string[];
    match_count: number;
    confidence?: 'high' | 'medium' | 'low';
}

interface AvailableRole {
    id: string;
    name: string;
    display_name: string;
    color: string;
}

function FieldLabel({ htmlFor, label, hint }: { htmlFor: string; label: string; hint?: string }) {
    return (
        <div className='flex min-h-5 items-baseline justify-between gap-2'>
            <Label htmlFor={htmlFor} className='text-xs'>
                {label}
            </Label>
            {hint ? <span className='text-muted-foreground text-xs'>{hint}</span> : null}
        </div>
    );
}

function CountBadge({ value }: { value: number }) {
    if (value <= 0) return null;
    return (
        <Badge variant='secondary' className='ml-1 h-5 min-w-5 px-1.5'>
            {value}
        </Badge>
    );
}

export default function UserEditPage({ params }: { params: Promise<{ uuid: string }> }) {
    const { t } = useTranslation();
    const router = useRouter();
    const resolvedParams = use(params);
    const { settings } = useSettings();
    const dateOpts = useDateFormatOptions();

    const [loading, setLoading] = useState(true);
    const [submitting, setSubmitting] = useState(false);
    const { user: currentUser, hasPermission } = useSession();
    const [impersonating, setImpersonating] = useState(false);
    const [user, setUser] = useState<ApiUser | null>(null);
    const [availableRoles, setAvailableRoles] = useState<AvailableRole[]>([]);
    const [ownedServers, setOwnedServers] = useState<Server[]>([]);
    const [ownedVms, setOwnedVms] = useState<VmInstance[]>([]);
    const [ownedWebSpaces, setOwnedWebSpaces] = useState<WebSpaceRow[]>([]);
    const [webSpacesState, setWebSpacesState] = useState<'idle' | 'ok' | 'failed' | 'forbidden'>('idle');
    const [activeTab, setActiveTab] = useState<UserTabTarget>('servers');
    const tabsAnchorRef = useRef<HTMLDivElement>(null);
    const [verifyingEmail, setVerifyingEmail] = useState(false);
    const [potentialAlts, setPotentialAlts] = useState<PotentialAlt[]>([]);
    const [altSourceIps, setAltSourceIps] = useState<string[]>([]);
    const [altSourceDevices, setAltSourceDevices] = useState<string[]>([]);
    const [clearingDevices, setClearingDevices] = useState(false);
    const [ssoGenerating, setSsoGenerating] = useState(false);
    const [ssoLink, setSsoLink] = useState<string | null>(null);
    const [mailPreview, setMailPreview] = useState<{
        id: number;
        subject: string;
        body?: string;
        status: string;
        created_at: string;
    } | null>(null);
    const [mailPreviewOpen, setMailPreviewOpen] = useState(false);
    const [sendEmailOpen, setSendEmailOpen] = useState(false);
    const [sendingEmail, setSendingEmail] = useState(false);
    const [sendEmailData, setSendEmailData] = useState({ subject: '', body: '' });
    const [resendingMailId, setResendingMailId] = useState<number | null>(null);
    const [banDialogOpen, setBanDialogOpen] = useState(false);
    const [banSubmitting, setBanSubmitting] = useState(false);
    const [banReason, setBanReason] = useState<ModerationReasonValue>(EMPTY_MODERATION_REASON);
    const [abuseipdbReport, setAbuseipdbReport] = useState<AbuseIPDBReportValue>({
        report_to_abuseipdb: false,
        abuseipdb_categories: [],
    });
    const [ipBanDialogOpen, setIpBanDialogOpen] = useState(false);
    const [ipBanTarget, setIpBanTarget] = useState('');
    const [ipBanDuration, setIpBanDuration] = useState('');
    const [ipBanReason, setIpBanReason] = useState('');
    const [ipBanSubmitting, setIpBanSubmitting] = useState(false);

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-users-edit');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const [editForm, setEditForm] = useState<EditForm>({
        username: '',
        first_name: '',
        last_name: '',
        email: '',
        role_id: '',
        external_id: undefined,
        password: '',
        webspace_limit: '0',
    });
    const { dirty: unsaved, commit: commitForm, restore: restoreForm } = useFormBaseline(editForm);

    const loadWebSpaces = async (ownerId: number | undefined) => {
        if (typeof ownerId !== 'number') {
            setOwnedWebSpaces([]);
            setWebSpacesState('ok');
            return;
        }
        try {
            const { data } = await axios.get('/api/admin/webspaces', { params: { owner_id: ownerId, limit: 50 } });
            setOwnedWebSpaces(data?.data?.webspaces || []);
            setWebSpacesState('ok');
        } catch (error) {
            setOwnedWebSpaces([]);
            setWebSpacesState(axios.isAxiosError(error) && error.response?.status === 403 ? 'forbidden' : 'failed');
        }
    };

    const fetchUser = async (keepDraft = false) => {
        setLoading(true);
        try {
            const { data } = await axios.get(`/api/admin/users/${resolvedParams.uuid}`);
            const apiUser: ApiUser = data.data.user;
            setUser(apiUser);

            try {
                const rolesRes = await axios.get('/api/admin/roles');
                if (rolesRes.data?.data?.roles) {
                    const rolesObj = rolesRes.data.data.roles;

                    const rolesList = Array.isArray(rolesObj) ? rolesObj : Object.values(rolesObj);

                    setAvailableRoles(
                        rolesList.map(
                            (r: { id: string | number; name: string; display_name: string; color: string }) => ({
                                id: String(r.id),
                                name: r.name,
                                display_name: r.display_name,
                                color: r.color,
                            }),
                        ),
                    );
                }
            } catch (e) {
                console.error('Failed to fetch roles', e);
            }

            const loadedForm: EditForm = {
                username: apiUser.username || '',
                first_name: apiUser.first_name || '',
                last_name: apiUser.last_name || '',
                email: apiUser.email || '',
                role_id: apiUser.role_id != null ? String(apiUser.role_id) : '',
                external_id:
                    apiUser.external_id !== null && apiUser.external_id !== undefined
                        ? String(apiUser.external_id)
                        : undefined,
                password: '',
                webspace_limit: String(apiUser.webspace_limit ?? 0),
            };
            if (!keepDraft) {
                setEditForm(loadedForm);
                commitForm(loadedForm);
            }

            try {
                const serversRes = await axios.get(`/api/admin/users/${resolvedParams.uuid}/servers`, {
                    params: { limit: 50 },
                });
                setOwnedServers(serversRes.data?.data?.servers || []);
            } catch {
                setOwnedServers([]);
            }

            try {
                const vmsRes = await axios.get(`/api/admin/users/${resolvedParams.uuid}/vm-instances`, {
                    params: { limit: 50 },
                });
                setOwnedVms(vmsRes.data?.data?.instances || []);
            } catch {
                setOwnedVms([]);
            }

            await loadWebSpaces(apiUser.id);

            try {
                const altsRes = await axios.get(`/api/admin/users/${resolvedParams.uuid}/potential-alts`);
                setPotentialAlts(altsRes.data?.data?.potential_alts || []);
                setAltSourceIps(altsRes.data?.data?.source_ips || []);
                setAltSourceDevices(altsRes.data?.data?.source_devices || []);
            } catch {
                setPotentialAlts([]);
                setAltSourceIps([]);
                setAltSourceDevices([]);
            }
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.users.edit.error'));
            setUser(null);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchUser();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [resolvedParams.uuid]);

    const clearUserDevices = async () => {
        if (!user) return;
        if (
            !confirm(
                t('admin.users.edit.potential_alts.clear_user_confirm', {
                    username: user.username,
                }),
            )
        ) {
            return;
        }

        setClearingDevices(true);
        try {
            const { data } = await axios.delete(`/api/admin/users/${user.uuid}/devices`);
            if (data?.success) {
                toast.success(t('admin.users.edit.potential_alts.clear_user_success'));
                setPotentialAlts([]);
                setAltSourceDevices([]);
                await fetchUser(true);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.edit.potential_alts.clear_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.edit.potential_alts.clear_failed'));
        } finally {
            setClearingDevices(false);
        }
    };

    const handleSubmit = async (e?: React.FormEvent) => {
        e?.preventDefault();
        if (!user) return;

        setSubmitting(true);
        try {
            const patchData: Record<string, unknown> = { ...editForm };

            if (!patchData.password || String(patchData.password).trim() === '') {
                delete patchData.password;
            }

            // Only send external_id when it changed (it is a root-only field); empty clears it.
            const newExternalId = String(patchData.external_id ?? '').trim();
            const oldExternalId =
                user.external_id === null || user.external_id === undefined ? '' : String(user.external_id);
            if (newExternalId === oldExternalId) {
                delete patchData.external_id;
            } else {
                patchData.external_id = newExternalId === '' ? null : newExternalId;
            }

            if (patchData.webspace_limit !== undefined) {
                patchData.webspace_limit = Math.max(0, Number(patchData.webspace_limit) || 0);
            }

            const { data } = await axios.patch(`/api/admin/users/${user.uuid}`, patchData);
            if (data?.success) {
                toast.success(t('admin.users.messages.updated'));
                await fetchUser();
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.update_failed'));
            }
        } catch (error: unknown) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'admin.users.messages.update_failed'));
        } finally {
            setSubmitting(false);
        }
    };

    const toggleBanUser = async () => {
        if (!user) return;

        const currentlyBanned = user.banned === 'true';
        if (currentlyBanned) {
            if (!confirm(t('admin.users.messages.unban_confirm'))) return;
            setBanSubmitting(true);
            try {
                const { data } = await axios.patch(`/api/admin/users/${user.uuid}`, {
                    banned: 'false',
                });
                if (data?.success) {
                    toast.success(t('admin.users.messages.unbanned'));
                    await fetchUser(true);
                } else {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.ban_failed'));
                }
            } catch (error: unknown) {
                toast.error(getApiErrorMessage(error, t, 'admin.users.messages.ban_failed'));
            } finally {
                setBanSubmitting(false);
            }
            return;
        }

        setBanReason(EMPTY_MODERATION_REASON);
        setAbuseipdbReport({ report_to_abuseipdb: false, abuseipdb_categories: [] });
        setBanDialogOpen(true);
    };

    const confirmBanUser = async () => {
        if (!user || !isModerationReasonValid(banReason)) {
            toast.error(t('admin.moderation.reason_required'));
            return;
        }
        if (!isAbuseIPDBReportValid(abuseipdbReport)) {
            toast.error(t('admin.abuseipdb.ban.category_required'));
            return;
        }

        setBanSubmitting(true);
        try {
            const payload: Record<string, unknown> = {
                banned: 'true',
                ...moderationPayload(banReason),
            };
            if (abuseipdbReport.report_to_abuseipdb) {
                payload.report_to_abuseipdb = true;
                payload.abuseipdb_categories = abuseipdbReport.abuseipdb_categories;
            }

            const { data } = await axios.patch(`/api/admin/users/${user.uuid}`, payload);
            if (data?.success) {
                toast.success(t('admin.users.messages.banned'));
                const reportResults = data?.data?.abuseipdb?.reported as
                    Array<{ ip: string; success: boolean; error?: string }> | undefined;
                if (Array.isArray(reportResults) && reportResults.length > 0) {
                    const failed = reportResults.filter((r) => !r.success);
                    const succeeded = reportResults.filter((r) => r.success);
                    if (succeeded.length > 0) {
                        toast.success(
                            t('admin.abuseipdb.ban.report_success', {
                                count: String(succeeded.length),
                            }),
                        );
                    }
                    if (failed.length > 0) {
                        toast.error(failed[0]?.error || t('admin.abuseipdb.ban.report_failed'));
                    }
                }
                setBanDialogOpen(false);
                await fetchUser(true);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.ban_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.messages.ban_failed'));
        } finally {
            setBanSubmitting(false);
        }
    };

    const confirmIpBan = async () => {
        const ip = ipBanTarget.trim();
        if (!ip) {
            return;
        }
        setIpBanSubmitting(true);
        try {
            const { data } = await axios.put('/api/admin/blocked-ips', {
                ip,
                duration: ipBanDuration.trim() || 'permanent',
                reason: ipBanReason.trim() || undefined,
            });
            if (data?.success) {
                toast.success(t('admin.blocked_ips.messages.added'));
                setIpBanDialogOpen(false);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.blocked_ips.messages.add_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.blocked_ips.messages.add_failed'));
        } finally {
            setIpBanSubmitting(false);
        }
    };

    const disable2FA = async () => {
        if (!user) return;
        try {
            const { data } = await axios.patch(`/api/admin/users/${user.uuid}`, {
                two_fa_enabled: 'false',
                two_fa_key: null,
            });
            if (data?.success) {
                toast.success(t('admin.users.messages.2fa_disabled'));
                await fetchUser(true);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.2fa_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.messages.2fa_failed'));
        }
    };

    const unlinkDiscord = async () => {
        if (!user) return;
        if (!confirm(t('admin.users.messages.discord_confirm'))) {
            return;
        }
        try {
            const { data } = await axios.patch(`/api/admin/users/${user.uuid}`, {
                discord_oauth2_linked: 'false',
                discord_oauth2_id: null,
                discord_oauth2_access_token: null,
                discord_oauth2_username: null,
                discord_oauth2_name: null,
            });
            if (data?.success) {
                toast.success(t('admin.users.messages.discord_unlinked'));
                await fetchUser(true);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.discord_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.messages.discord_failed'));
        }
    };

    const generateSsoLoginLink = async () => {
        if (!user) return;

        setSsoGenerating(true);
        try {
            const { data } = await axios.post(`/api/admin/users/${user.uuid}/sso-token`);
            if (data?.success && data.data?.token) {
                const origin = window.location.origin;
                const configuredRedirectPath = String(settings?.app_sso_redirect_path || '/').trim();
                const normalizedRedirectPath =
                    configuredRedirectPath.length > 0
                        ? configuredRedirectPath.startsWith('/')
                            ? configuredRedirectPath
                            : `/${configuredRedirectPath}`
                        : '/';

                setSsoLink(
                    `${origin}/auth/login?sso_token=${encodeURIComponent(data.data.token)}&redirect=${encodeURIComponent(normalizedRedirectPath)}`,
                );
                toast.success(t('admin.users.messages.sso_generated'));
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.sso_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.messages.sso_failed'));
        } finally {
            setSsoGenerating(false);
        }
    };

    const verifyEmail = async () => {
        if (!user) return;
        if (!confirm(t('admin.users.messages.force_verify_email_confirm', { username: user.username }))) return;

        setVerifyingEmail(true);
        try {
            const { data } = await axios.post(`/api/admin/users/${user.uuid}/verify-email`);
            if (data?.success) {
                toast.success(t('admin.users.messages.force_verify_email_success'));
                await fetchUser(true);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.force_verify_email_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.messages.force_verify_email_failed'));
        } finally {
            setVerifyingEmail(false);
        }
    };

    const openTab = (tab: UserTabTarget) => {
        setActiveTab(tab);
        tabsAnchorRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const openIpBan = (ip: string) => {
        setIpBanTarget(ip);
        setIpBanDuration('');
        setIpBanReason('');
        setIpBanDialogOpen(true);
    };

    const showMailPreview = async (mail: { id: number; subject: string; status: string; created_at: string }) => {
        setMailPreview({ ...mail, body: undefined });
        setMailPreviewOpen(true);
        if (!user) return;
        try {
            const { data } = await axios.get(`/api/admin/users/${user.uuid}/mails/${mail.id}`);
            if (data?.success && data.data?.mail) {
                setMailPreview((current) =>
                    current && current.id === mail.id ? { ...current, body: data.data.mail.body ?? '' } : current,
                );
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'common.error'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'common.error'));
        }
    };

    const handleResendMail = async (mail: { id: number; subject: string; status: string }) => {
        if (!user) return;

        setResendingMailId(mail.id);
        try {
            const { data } = await axios.post(`/api/admin/users/${user.uuid}/mails/${mail.id}/resend`);
            if (data?.success) {
                toast.success(t('admin.users.edit.mails.resend_success'));
                await fetchUser(true);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.edit.mails.resend_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.edit.mails.resend_failed'));
        } finally {
            setResendingMailId(null);
        }
    };

    const handleSendEmail = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!user) return;

        const subject = sendEmailData.subject.trim();
        const body = sendEmailData.body.trim();

        if (!subject || !body) {
            toast.error(t('admin.users.messages.send_email_required'));
            return;
        }

        setSendingEmail(true);
        try {
            const { data } = await axios.post(`/api/admin/users/${user.uuid}/send-email`, {
                subject,
                body,
            });

            if (data?.success) {
                toast.success(t('admin.users.messages.email_sent'));
                setSendEmailOpen(false);
                setSendEmailData({ subject: '', body: '' });
                await fetchUser(true);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.users.messages.email_send_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.users.messages.email_send_failed'));
        } finally {
            setSendingEmail(false);
        }
    };

    if (loading) {
        return (
            <div className='flex min-h-[50vh] items-center justify-center'>
                <div className='flex items-center gap-3'>
                    <div className='border-primary h-6 w-6 animate-spin rounded-full border-2 border-t-transparent'></div>
                    <span className='text-muted-foreground'>{t('admin.users.edit.loading')}</span>
                </div>
            </div>
        );
    }

    if (!user) {
        return (
            <div className='flex min-h-[50vh] flex-col items-center justify-center space-y-4'>
                <AlertTriangle className='text-destructive h-12 w-12' />
                <p className='text-xl font-semibold'>{t('admin.users.edit.error')}</p>
                <Button variant='outline' onClick={() => router.push('/admin/users')}>
                    <ArrowLeft className='mr-2 h-4 w-4' />
                    {t('admin.users.back_to_list')}
                </Button>
            </div>
        );
    }

    const widgetContext = {
        id: user.uuid,
        ...(user.id != null && user.id !== undefined ? { userId: user.id } : {}),
    };

    const startImpersonation = async () => {
        if (!user || !window.confirm(t('impersonation.confirm', { username: user.username }))) return;
        setImpersonating(true);
        try {
            await axios.post(`/api/admin/users/${user.uuid}/impersonate`);
            // Full reload so the session, navigation and permissions switch to the user.
            window.location.href = window.location.origin + '/dashboard';
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'impersonation.startFailed'));
            setImpersonating(false);
        }
    };

    return (
        <div className='space-y-4'>
            <WidgetRenderer widgets={getWidgets('admin-users-edit', 'top-of-page')} context={widgetContext} />

            <PageHeader
                title={t('admin.users.edit.title', { username: user.username })}
                description={t('admin.users.edit.description')}
                icon={User}
                actions={
                    <div className='flex flex-wrap gap-2'>
                        {hasPermission(Permissions.ADMIN_USERS_IMPERSONATE) && user.uuid !== currentUser?.uuid && (
                            <Button variant='outline' onClick={startImpersonation} disabled={impersonating}>
                                <Eye className='mr-2 h-4 w-4' />
                                {t('impersonation.viewAsUser')}
                            </Button>
                        )}
                        <Button variant='outline' onClick={() => router.push('/admin/users')}>
                            <ArrowLeft className='mr-2 h-4 w-4' />
                            {t('admin.users.back_to_list')}
                        </Button>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-users-edit', 'after-header')} context={widgetContext} />

            <UserIdentityCard
                user={user}
                banSubmitting={banSubmitting}
                onToggleBan={toggleBanUser}
                onCompose={() => setSendEmailOpen(true)}
                ssoGenerating={ssoGenerating}
                ssoLink={ssoLink}
                onGenerateSso={generateSsoLoginLink}
            />

            <UserOverviewTiles overview={user.overview} onOpenTab={openTab} />

            <div className='grid grid-cols-1 gap-4 lg:grid-cols-3'>
                <div className='min-w-0 space-y-4 lg:col-span-2'>
                    <PageCard compact title={t('admin.users.edit.form.title')} icon={User}>
                        <form onSubmit={handleSubmit} className='space-y-4' data-fp-save-shortcut>
                            <div className='grid grid-cols-1 gap-x-4 gap-y-3 sm:grid-cols-2'>
                                <div>
                                    <FieldLabel htmlFor='edit-username' label={t('admin.users.edit.form.username')} />
                                    <Input
                                        id='edit-username'
                                        value={editForm.username}
                                        onChange={(e) => setEditForm({ ...editForm, username: e.target.value })}
                                        placeholder={t('admin.users.create.form.username_placeholder')}
                                        required
                                        className='mt-1.5 py-2'
                                    />
                                </div>
                                <div>
                                    <FieldLabel htmlFor='edit-email' label={t('admin.users.edit.form.email')} />
                                    <Input
                                        id='edit-email'
                                        type='email'
                                        data-fp-sensitive=''
                                        value={editForm.email}
                                        onChange={(e) => setEditForm({ ...editForm, email: e.target.value })}
                                        placeholder={t('admin.users.create.form.email_placeholder')}
                                        required
                                        className='mt-1.5 py-2'
                                    />
                                </div>
                                <div>
                                    <FieldLabel
                                        htmlFor='edit-firstname'
                                        label={t('admin.users.edit.form.first_name')}
                                    />
                                    <Input
                                        id='edit-firstname'
                                        value={editForm.first_name}
                                        onChange={(e) => setEditForm({ ...editForm, first_name: e.target.value })}
                                        placeholder={t('admin.users.create.form.first_name_placeholder')}
                                        className='mt-1.5 py-2'
                                    />
                                </div>
                                <div>
                                    <FieldLabel htmlFor='edit-lastname' label={t('admin.users.edit.form.last_name')} />
                                    <Input
                                        id='edit-lastname'
                                        value={editForm.last_name}
                                        onChange={(e) => setEditForm({ ...editForm, last_name: e.target.value })}
                                        placeholder={t('admin.users.create.form.last_name_placeholder')}
                                        className='mt-1.5 py-2'
                                    />
                                </div>
                                <div>
                                    <FieldLabel htmlFor='edit-role' label={t('admin.users.edit.form.role')} />
                                    <Select
                                        id='edit-role'
                                        value={editForm.role_id}
                                        onChange={(e) => setEditForm({ ...editForm, role_id: e.target.value })}
                                        required
                                        className='mt-1.5 h-10 w-full rounded-lg py-2'
                                    >
                                        <option value=''>{t('admin.users.create.form.select_role')}</option>
                                        {availableRoles.map((role) => (
                                            <option key={role.id} value={role.id}>
                                                {role.display_name}
                                            </option>
                                        ))}
                                    </Select>
                                </div>
                                <div>
                                    <FieldLabel
                                        htmlFor='edit-webspace-limit'
                                        label={t('ui.admin.users.edit.webSpaceLimit')}
                                        hint={t('admin.users.edit.form.webspace_limit_hint')}
                                    />
                                    <Input
                                        id='edit-webspace-limit'
                                        type='number'
                                        min={0}
                                        value={editForm.webspace_limit ?? '0'}
                                        onChange={(e) => setEditForm({ ...editForm, webspace_limit: e.target.value })}
                                        className='mt-1.5 py-2'
                                    />
                                </div>
                                <div>
                                    <FieldLabel
                                        htmlFor='edit-externalid'
                                        label={t('admin.users.edit.form.external_id')}
                                        hint={t('admin.users.edit.form.optional')}
                                    />
                                    <Input
                                        id='edit-externalid'
                                        type='text'
                                        maxLength={191}
                                        value={editForm.external_id ?? ''}
                                        onChange={(e) =>
                                            setEditForm({
                                                ...editForm,
                                                external_id: e.target.value,
                                            })
                                        }
                                        placeholder={t('admin.users.edit.form.external_id_placeholder')}
                                        title={t('admin.users.edit.form.external_id_help')}
                                        className='mt-1.5 py-2'
                                    />
                                </div>
                                <div className='sm:col-span-2'>
                                    <FieldLabel
                                        htmlFor='edit-password'
                                        label={t('admin.users.edit.form.password')}
                                        hint={t('admin.users.edit.form.password_help')}
                                    />
                                    <Input
                                        id='edit-password'
                                        type='password'
                                        autoComplete='new-password'
                                        value={editForm.password}
                                        onChange={(e) => setEditForm({ ...editForm, password: e.target.value })}
                                        placeholder={t('admin.users.edit.form.password_placeholder')}
                                        className='mt-1.5 py-2'
                                    />
                                </div>
                            </div>
                            <div className='flex justify-end border-t border-[var(--fp-surface-border)] pt-3'>
                                <Button type='submit' size='sm' disabled={submitting}>
                                    {submitting ? (
                                        <>
                                            <RefreshCw className='mr-2 h-4 w-4 animate-spin' />
                                            {t('admin.users.messages.updating')}
                                        </>
                                    ) : (
                                        <>
                                            <CheckCircle2 className='mr-2 h-4 w-4' />
                                            {t('admin.users.edit.form.save')}
                                        </>
                                    )}
                                </Button>
                            </div>
                        </form>
                    </PageCard>

                    <UserLinkedAccounts
                        user={user}
                        onDisable2fa={disable2FA}
                        onUnlinkDiscord={unlinkDiscord}
                        onVerifyEmail={verifyEmail}
                        verifyingEmail={verifyingEmail}
                    />
                </div>

                <div className='min-w-0 space-y-4'>
                    <UserAccountDetails user={user} onBanIp={openIpBan} />
                    {typeof user.id === 'number' && <UserDiskQuotaCard userId={user.id} />}
                </div>
            </div>

            <div ref={tabsAnchorRef} className='scroll-mt-20' />
            <Tabs value={activeTab} onValueChange={(v) => setActiveTab(v as UserTabTarget)} className='w-full'>
                <div className='mb-3 flex min-w-0'>
                    <ScrollableTabsList wrapperClassName='max-w-full'>
                        <TabsTrigger value='servers' className='gap-2'>
                            <ServerIcon className='h-4 w-4' />
                            {t('admin.users.edit.tabs.servers')}
                            <CountBadge value={user.overview?.counts?.servers_owned ?? 0} />
                        </TabsTrigger>
                        <TabsTrigger value='vds' className='gap-2'>
                            <ServerIcon className='h-4 w-4' />
                            {t('admin.users.edit.tabs.vds')}
                            <CountBadge value={user.overview?.counts?.vds_owned ?? 0} />
                        </TabsTrigger>
                        <TabsTrigger value='webspaces' className='gap-2'>
                            <Globe className='h-4 w-4' />
                            {t('admin.users.edit.tabs.webspaces')}
                            <CountBadge value={user.overview?.counts?.webspaces_owned ?? 0} />
                        </TabsTrigger>
                        <TabsTrigger value='activities' className='gap-2'>
                            <Activity className='h-4 w-4' />
                            {t('admin.users.edit.tabs.activities')}
                        </TabsTrigger>
                        <TabsTrigger value='potential-alts' className='gap-2'>
                            <Users className='h-4 w-4' />
                            {t('admin.users.edit.tabs.potential_alts')}
                            <CountBadge value={potentialAlts.length} />
                        </TabsTrigger>
                        <TabsTrigger value='sessions' className='gap-2'>
                            <MonitorSmartphone className='h-4 w-4' />
                            {t('admin.users.edit.tabs.sessions')}
                            <CountBadge value={user.overview?.counts?.sessions ?? 0} />
                        </TabsTrigger>
                        <TabsTrigger value='mails' className='gap-2'>
                            <Mail className='h-4 w-4' />
                            {t('admin.users.edit.tabs.mails')}
                            <CountBadge value={user.overview?.counts?.mails ?? 0} />
                        </TabsTrigger>
                    </ScrollableTabsList>
                </div>

                <TabsContent value='servers'>
                    <PageCard
                        compact
                        title={t('admin.users.edit.servers.title')}
                        icon={ServerIcon}
                        action={
                            <Button
                                variant='outline'
                                size='sm'
                                onClick={() => router.push(`/admin/users/${resolvedParams.uuid}/servers`)}
                            >
                                {t('admin.users.edit.servers.viewAll', { defaultValue: 'View all servers' })}
                            </Button>
                        }
                    >
                        <div className='overflow-x-auto'>
                            <table className='w-full text-sm'>
                                <thead>
                                    <tr className='border-b border-[var(--fp-surface-border)] text-left'>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.servers.name')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.servers.status')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.servers.created')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 text-right font-medium'>
                                            {t('admin.users.edit.servers.actions')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {ownedServers.length === 0 ? (
                                        <tr>
                                            <td colSpan={4} className='text-muted-foreground p-6 text-center'>
                                                {t('admin.users.edit.servers.no_servers')}
                                            </td>
                                        </tr>
                                    ) : (
                                        ownedServers.map((server) => (
                                            <tr
                                                key={server.id}
                                                className='hover:bg-foreground/[0.04] border-b border-[var(--fp-surface-border)] transition-colors last:border-0'
                                            >
                                                <td className='px-3 py-2'>
                                                    <div className='font-medium'>{server.name}</div>
                                                    <div className='text-muted-foreground text-xs'>
                                                        {server.uuidShort}
                                                    </div>
                                                </td>
                                                <td className='px-3 py-2'>
                                                    <Badge
                                                        variant={
                                                            server.status === 'Online' ? 'secondary' : 'destructive'
                                                        }
                                                    >
                                                        {server.status || t('admin.users.edit.servers.offline')}
                                                    </Badge>
                                                </td>
                                                <td className='text-muted-foreground px-3 py-2'>
                                                    {formatDateTimeInTz(server.created_at, dateOpts)}
                                                </td>
                                                <td className='px-3 py-2 text-right'>
                                                    <div className='flex justify-end gap-2'>
                                                        <Button
                                                            aria-label={t('common.open')}
                                                            size='sm'
                                                            variant='ghost'
                                                            onClick={() => router.push(`/server/${server.uuidShort}`)}
                                                        >
                                                            <ExternalLink className='h-4 w-4' />
                                                        </Button>
                                                        <Button
                                                            aria-label={t('common.edit')}
                                                            size='sm'
                                                            variant='ghost'
                                                            onClick={() =>
                                                                router.push(`/admin/servers/${server.id}/edit`)
                                                            }
                                                        >
                                                            <Edit className='h-4 w-4' />
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='activities'>
                    <PageCard compact title={t('admin.users.edit.activities.title')} icon={Activity}>
                        <div className='overflow-x-auto'>
                            <table className='w-full text-sm'>
                                <thead>
                                    <tr className='border-b border-[var(--fp-surface-border)] text-left'>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.activities.name')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.activities.context')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.activities.ip')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.activities.created')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {!user.activities || user.activities.length === 0 ? (
                                        <tr>
                                            <td colSpan={4} className='text-muted-foreground p-6 text-center'>
                                                {t('admin.users.edit.activities.no_activities')}
                                            </td>
                                        </tr>
                                    ) : (
                                        user.activities.map((activity, index) => (
                                            <tr
                                                key={index}
                                                className='hover:bg-foreground/[0.04] border-b border-[var(--fp-surface-border)] transition-colors last:border-0'
                                            >
                                                <td className='px-3 py-2 font-medium'>{activity.name}</td>
                                                <td className='text-muted-foreground px-3 py-2'>{activity.context}</td>
                                                <td className='px-3 py-2 font-mono text-xs'>
                                                    <Sensitive>{activity.ip_address}</Sensitive>
                                                </td>
                                                <td className='text-muted-foreground px-3 py-2'>
                                                    {formatDateTimeInTz(activity.created_at, dateOpts)}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='potential-alts'>
                    <PageCard
                        compact
                        title={t('admin.users.edit.potential_alts.title')}
                        icon={Users}
                        action={
                            <Button
                                variant='outline'
                                size='sm'
                                onClick={clearUserDevices}
                                loading={clearingDevices}
                                disabled={altSourceDevices.length === 0 && potentialAlts.length === 0}
                            >
                                <Trash2 className='mr-2 h-4 w-4' />
                                {t('admin.users.edit.potential_alts.clear_user')}
                            </Button>
                        }
                    >
                        <p className='text-muted-foreground mb-4 text-sm'>
                            {t('admin.users.edit.potential_alts.description')}
                        </p>
                        {altSourceIps.length > 0 && (
                            <div className='fp-surface-inset mb-3 rounded-lg border p-3'>
                                <p className='text-muted-foreground mb-2 text-xs font-medium'>
                                    {t('admin.users.edit.potential_alts.source_ips')}
                                </p>
                                <div className='flex flex-wrap gap-2'>
                                    {altSourceIps.map((ip) => (
                                        <Badge key={ip} variant='outline' className='font-mono text-xs'>
                                            {ip}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        )}
                        {altSourceDevices.length > 0 && (
                            <div className='fp-surface-inset mb-3 rounded-lg border p-3'>
                                <p className='text-muted-foreground mb-2 text-xs font-medium'>
                                    {t('admin.users.edit.potential_alts.source_devices')}
                                </p>
                                <div className='flex flex-wrap gap-2'>
                                    {altSourceDevices.map((device) => (
                                        <Badge key={device} variant='outline' className='font-mono text-xs'>
                                            {device.slice(0, 12)}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        )}
                        <div className='overflow-x-auto'>
                            <table className='w-full text-sm'>
                                <thead>
                                    <tr className='border-b border-[var(--fp-surface-border)] text-left'>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.potential_alts.user')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.potential_alts.role')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.potential_alts.signals')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.potential_alts.confidence')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.potential_alts.last_seen')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 text-right font-medium'>
                                            {t('admin.users.edit.potential_alts.actions')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {potentialAlts.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className='text-muted-foreground p-6 text-center'>
                                                {t('admin.users.edit.potential_alts.empty')}
                                            </td>
                                        </tr>
                                    ) : (
                                        potentialAlts.map((alt) => (
                                            <tr
                                                key={alt.uuid}
                                                className='hover:bg-foreground/[0.04] border-b border-[var(--fp-surface-border)] transition-colors last:border-0'
                                            >
                                                <td className='px-3 py-2'>
                                                    <div className='flex items-center gap-3'>
                                                        <Avatar className='h-8 w-8'>
                                                            <AvatarFallback name={alt.username} />
                                                            <AvatarImage src={alt.avatar} alt={alt.username} />
                                                        </Avatar>
                                                        <div>
                                                            <div className='font-medium'>{alt.username}</div>
                                                            <div className='text-muted-foreground text-xs'>
                                                                <Sensitive>{alt.email}</Sensitive>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className='px-3 py-2'>
                                                    <div className='flex flex-wrap gap-1'>
                                                        {alt.role ? (
                                                            <RoleBadge role={alt.role} variant='solid' size='sm' />
                                                        ) : (
                                                            <Badge variant='secondary'>-</Badge>
                                                        )}
                                                        {alt.banned === 'true' && (
                                                            <Badge variant='destructive'>
                                                                {t('admin.users.badges.banned')}
                                                            </Badge>
                                                        )}
                                                    </div>
                                                </td>
                                                <td className='px-3 py-2'>
                                                    <div className='space-y-2'>
                                                        {alt.shared_ips.length > 0 && (
                                                            <div className='flex max-w-xs flex-wrap gap-1'>
                                                                {alt.shared_ips.map((ip) => (
                                                                    <Badge
                                                                        key={`ip-${ip}`}
                                                                        variant='outline'
                                                                        className='font-mono text-xs'
                                                                        title={t(
                                                                            'admin.users.edit.potential_alts.match_ip',
                                                                        )}
                                                                    >
                                                                        {ip}
                                                                    </Badge>
                                                                ))}
                                                            </div>
                                                        )}
                                                        {alt.shared_devices.length > 0 && (
                                                            <div className='flex max-w-xs flex-wrap gap-1'>
                                                                {alt.shared_devices.map((device) => (
                                                                    <Badge
                                                                        key={`dev-${device}`}
                                                                        variant='secondary'
                                                                        className='font-mono text-xs'
                                                                        title={t(
                                                                            'admin.users.edit.potential_alts.match_device',
                                                                        )}
                                                                    >
                                                                        {device}
                                                                    </Badge>
                                                                ))}
                                                            </div>
                                                        )}
                                                        {alt.match_reasons.length > 0 && (
                                                            <div className='text-muted-foreground text-xs'>
                                                                {alt.match_reasons
                                                                    .map((reason) =>
                                                                        t(
                                                                            `admin.users.edit.potential_alts.reasons.${reason}`,
                                                                            { defaultValue: reason },
                                                                        ),
                                                                    )
                                                                    .join(' · ')}
                                                            </div>
                                                        )}
                                                    </div>
                                                </td>
                                                <td className='px-3 py-2'>
                                                    <Badge
                                                        variant={
                                                            alt.confidence === 'high'
                                                                ? 'destructive'
                                                                : alt.confidence === 'medium'
                                                                  ? 'secondary'
                                                                  : 'outline'
                                                        }
                                                    >
                                                        {t(
                                                            `admin.users.edit.potential_alts.confidence_${alt.confidence || 'low'}`,
                                                            { defaultValue: alt.confidence || 'low' },
                                                        )}
                                                    </Badge>
                                                    <div className='text-muted-foreground mt-1 text-xs'>
                                                        {alt.match_count}{' '}
                                                        {t('admin.users.edit.potential_alts.match_total')}
                                                    </div>
                                                </td>
                                                <td className='text-muted-foreground px-3 py-2'>
                                                    <span
                                                        title={
                                                            alt.last_seen
                                                                ? formatDateTimeInTz(alt.last_seen, dateOpts)
                                                                : undefined
                                                        }
                                                    >
                                                        {alt.last_seen
                                                            ? formatRelativeTime(alt.last_seen, dateOpts)
                                                            : '-'}
                                                    </span>
                                                </td>
                                                <td className='px-3 py-2 text-right'>
                                                    <Button
                                                        aria-label={t('common.open')}
                                                        size='sm'
                                                        variant='ghost'
                                                        onClick={() => router.push(`/admin/users/${alt.uuid}/edit`)}
                                                    >
                                                        <ExternalLink className='h-4 w-4' />
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='sessions'>
                    <AdminUserSessionsPanel userUuid={resolvedParams.uuid} />
                </TabsContent>

                <TabsContent value='vds'>
                    <PageCard
                        compact
                        title={t('admin.users.edit.vds.title', { defaultValue: 'Owned VDS' })}
                        icon={ServerIcon}
                        action={
                            <Button variant='outline' size='sm' onClick={() => router.push('/admin/vm-instances')}>
                                {t('admin.users.edit.vds.viewAll', { defaultValue: 'View all VDS' })}
                            </Button>
                        }
                    >
                        <div className='overflow-x-auto'>
                            <table className='w-full text-sm'>
                                <thead>
                                    <tr className='border-b border-[var(--fp-surface-border)] text-left'>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.vds.hostname', { defaultValue: 'Hostname' })}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.vds.status', { defaultValue: 'Status' })}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.vds.ip', { defaultValue: 'IP' })}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.vds.node', { defaultValue: 'Node' })}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 text-right font-medium'>
                                            {t('admin.users.edit.vds.actions', { defaultValue: 'Actions' })}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {ownedVms.length === 0 ? (
                                        <tr>
                                            <td colSpan={5} className='text-muted-foreground p-6 text-center'>
                                                {t('admin.users.edit.vds.empty', {
                                                    defaultValue: 'This user does not own any VDS.',
                                                })}
                                            </td>
                                        </tr>
                                    ) : (
                                        ownedVms.map((vm) => (
                                            <tr
                                                key={vm.id}
                                                className='hover:bg-foreground/[0.04] border-b border-[var(--fp-surface-border)] transition-colors last:border-0'
                                            >
                                                <td className='px-3 py-2'>
                                                    <div className='font-medium'>{vm.hostname || `VM #${vm.id}`}</div>
                                                    <div className='text-muted-foreground text-xs'>
                                                        {vm.vm_type?.toUpperCase() || 'QEMU'} • VMID {vm.vmid}
                                                    </div>
                                                </td>
                                                <td className='px-3 py-2'>
                                                    <Badge
                                                        variant={
                                                            vm.suspended === 1 || vm.status === 'suspended'
                                                                ? 'destructive'
                                                                : vm.status === 'running'
                                                                  ? 'secondary'
                                                                  : 'outline'
                                                        }
                                                    >
                                                        {vm.suspended === 1 || vm.status === 'suspended'
                                                            ? t('vds.console.status.suspended', {
                                                                  defaultValue: 'Suspended',
                                                              })
                                                            : vm.status || t('vds.console.status.unknown')}
                                                    </Badge>
                                                </td>
                                                <td className='px-3 py-2 font-mono text-xs'>
                                                    {vm.ip_address ? <Sensitive>{vm.ip_address}</Sensitive> : '-'}
                                                </td>
                                                <td className='text-muted-foreground px-3 py-2'>
                                                    {vm.node_name || vm.pve_node || '-'}
                                                </td>
                                                <td className='px-3 py-2 text-right'>
                                                    <div className='flex justify-end gap-2'>
                                                        <Button
                                                            aria-label={t('common.open')}
                                                            size='sm'
                                                            variant='ghost'
                                                            onClick={() => router.push(`/vds/${vm.id}`)}
                                                        >
                                                            <ExternalLink className='h-4 w-4' />
                                                        </Button>
                                                        <Button
                                                            aria-label={t('common.edit')}
                                                            size='sm'
                                                            variant='ghost'
                                                            onClick={() =>
                                                                router.push(`/admin/vm-instances/${vm.id}/edit`)
                                                            }
                                                        >
                                                            <Edit className='h-4 w-4' />
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='webspaces'>
                    <PageCard
                        compact
                        title={t('admin.users.edit.webspaces.title')}
                        icon={Globe}
                        action={
                            <Button variant='outline' size='sm' onClick={() => router.push('/admin/webspaces')}>
                                {t('admin.users.edit.webspaces.viewAll')}
                            </Button>
                        }
                    >
                        <div className='overflow-x-auto'>
                            <table className='w-full text-sm'>
                                <thead>
                                    <tr className='border-b border-[var(--fp-surface-border)] text-left'>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.webspaces.name')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.webspaces.domains')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.webspaces.status')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 text-right font-medium'>
                                            {t('admin.users.edit.webspaces.actions')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {ownedWebSpaces.length === 0 ? (
                                        <tr>
                                            <td colSpan={4} className='text-muted-foreground p-6 text-center'>
                                                {webSpacesState === 'forbidden' ? (
                                                    t('admin.users.edit.webspaces.no_access')
                                                ) : webSpacesState === 'failed' ? (
                                                    <div className='flex flex-col items-center gap-2'>
                                                        <span>{t('admin.users.edit.webspaces.load_failed')}</span>
                                                        <Button
                                                            size='sm'
                                                            variant='outline'
                                                            onClick={() => loadWebSpaces(user?.id)}
                                                        >
                                                            {t('admin.users.edit.webspaces.retry')}
                                                        </Button>
                                                    </div>
                                                ) : webSpacesState === 'ok' ? (
                                                    t('admin.users.edit.webspaces.empty')
                                                ) : null}
                                            </td>
                                        </tr>
                                    ) : (
                                        ownedWebSpaces.map((space) => (
                                            <tr
                                                key={space.uuid}
                                                className='border-b border-[var(--fp-surface-border)] last:border-0'
                                            >
                                                <td className='px-3 py-2'>
                                                    <div className='font-medium'>{space.name}</div>
                                                    {space.web_node_name && (
                                                        <div className='text-muted-foreground text-xs'>
                                                            {space.web_node_name}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className='text-muted-foreground px-3 py-2 text-xs'>
                                                    {space.domains && space.domains.length > 0
                                                        ? space.domains.slice(0, 2).join(', ') +
                                                          (space.domains.length > 2
                                                              ? ` +${space.domains.length - 2}`
                                                              : '')
                                                        : '-'}
                                                </td>
                                                <td className='px-3 py-2'>
                                                    <Badge variant='secondary'>{space.status || '-'}</Badge>
                                                </td>
                                                <td className='px-3 py-2 text-right'>
                                                    <Button
                                                        size='sm'
                                                        variant='ghost'
                                                        aria-label={t('admin.users.edit.webspaces.edit', {
                                                            name: space.name,
                                                        })}
                                                        onClick={() =>
                                                            router.push(`/admin/webspaces/${space.uuid}/edit`)
                                                        }
                                                    >
                                                        <Edit className='h-4 w-4' />
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='mails'>
                    <PageCard compact title={t('admin.users.edit.mails.title')} icon={Mail}>
                        <div className='overflow-x-auto'>
                            <table className='w-full text-sm'>
                                <thead>
                                    <tr className='border-b border-[var(--fp-surface-border)] text-left'>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.mails.subject')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.mails.status')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 font-medium'>
                                            {t('admin.users.edit.mails.created')}
                                        </th>
                                        <th className='text-muted-foreground px-3 py-2 text-right font-medium'>
                                            {t('admin.users.edit.mails.actions')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {!user.mails || user.mails.length === 0 ? (
                                        <tr>
                                            <td colSpan={4} className='text-muted-foreground p-6 text-center'>
                                                {t('admin.users.edit.mails.no_mails')}
                                            </td>
                                        </tr>
                                    ) : (
                                        user.mails.map((mail) => (
                                            <tr
                                                key={mail.id}
                                                className='hover:bg-foreground/[0.04] border-b border-[var(--fp-surface-border)] transition-colors last:border-0'
                                            >
                                                <td className='px-3 py-2 font-medium'>{mail.subject}</td>
                                                <td className='px-3 py-2'>
                                                    <Badge
                                                        variant={
                                                            mail.status === 'sent'
                                                                ? 'secondary'
                                                                : mail.status === 'failed'
                                                                  ? 'destructive'
                                                                  : 'outline'
                                                        }
                                                    >
                                                        {mail.status}
                                                    </Badge>
                                                </td>
                                                <td className='text-muted-foreground px-3 py-2'>
                                                    {formatDateTimeInTz(mail.created_at, dateOpts)}
                                                </td>
                                                <td className='px-3 py-2 text-right'>
                                                    <div className='flex justify-end gap-2'>
                                                        <Button
                                                            size='sm'
                                                            variant='outline'
                                                            onClick={() => showMailPreview(mail)}
                                                        >
                                                            {t('admin.users.edit.mails.preview')}
                                                        </Button>
                                                        {mail.status === 'failed' && (
                                                            <Button
                                                                size='sm'
                                                                variant='outline'
                                                                disabled={resendingMailId === mail.id}
                                                                onClick={() => handleResendMail(mail)}
                                                            >
                                                                <RotateCcw
                                                                    className={`mr-1 h-4 w-4 ${resendingMailId === mail.id ? 'animate-spin' : ''}`}
                                                                />
                                                                {t('admin.users.edit.mails.resend')}
                                                            </Button>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </PageCard>
                </TabsContent>
            </Tabs>

            <Dialog open={mailPreviewOpen} onOpenChange={setMailPreviewOpen}>
                <DialogContent className='max-w-2xl'>
                    <DialogHeader>
                        <DialogTitle>{mailPreview?.subject}</DialogTitle>
                        <DialogDescription>
                            {mailPreview?.created_at ? formatDateTimeInTz(mailPreview.created_at, dateOpts) : '-'} |{' '}
                            {mailPreview?.status}
                        </DialogDescription>
                    </DialogHeader>
                    <div className='mt-4 h-[60vh] overflow-hidden rounded-lg border'>
                        <MailHtmlFrame
                            html={mailPreview?.body || ''}
                            title={mailPreview?.subject || ''}
                            className='h-full'
                        />
                    </div>
                </DialogContent>
            </Dialog>

            <Dialog open={sendEmailOpen} onOpenChange={setSendEmailOpen}>
                <DialogContent className='max-w-2xl'>
                    <DialogHeader>
                        <DialogTitle>
                            {t('admin.users.edit.actions.email.title', { defaultValue: 'Direct Email' })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('admin.users.edit.actions.email.description', {
                                defaultValue: 'Send an email directly to this user. HTML is supported in the body.',
                            })}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSendEmail} className='mt-2 space-y-4' data-fp-save-shortcut>
                        <div>
                            <Label htmlFor='send-email-recipient'>
                                {t('admin.users.edit.actions.email.to', { defaultValue: 'To' })}
                            </Label>
                            <Input
                                id='send-email-recipient'
                                data-fp-sensitive=''
                                value={user.email || ''}
                                readOnly
                                className='mt-2'
                            />
                        </div>

                        <div>
                            <Label htmlFor='send-email-subject'>
                                {t('admin.users.edit.actions.email.subject', { defaultValue: 'Subject' })}
                            </Label>
                            <Input
                                id='send-email-subject'
                                value={sendEmailData.subject}
                                onChange={(e) => setSendEmailData((v) => ({ ...v, subject: e.target.value }))}
                                placeholder={t('admin.users.edit.actions.email.subject_placeholder', {
                                    defaultValue: 'Enter subject',
                                })}
                                maxLength={255}
                                className='mt-2'
                                required
                            />
                        </div>

                        <div>
                            <Label htmlFor='send-email-body'>
                                {t('admin.users.edit.actions.email.body', { defaultValue: 'HTML Body' })}
                            </Label>
                            <Textarea
                                id='send-email-body'
                                value={sendEmailData.body}
                                onChange={(e) => setSendEmailData((v) => ({ ...v, body: e.target.value }))}
                                placeholder={t('admin.users.edit.actions.email.body_placeholder', {
                                    defaultValue: '<h1>Hello</h1><p>Your message here</p>',
                                })}
                                rows={10}
                                className='mt-2 font-mono text-sm'
                                required
                            />
                        </div>

                        <div className='flex justify-end gap-2'>
                            <Button type='button' variant='outline' onClick={() => setSendEmailOpen(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button type='submit' disabled={sendingEmail}>
                                {sendingEmail ? (
                                    <>
                                        <RefreshCw className='mr-2 h-4 w-4 animate-spin' />
                                        {t('admin.users.messages.sending_email', { defaultValue: 'Sending...' })}
                                    </>
                                ) : (
                                    <>
                                        <Mail className='mr-2 h-4 w-4' />
                                        {t('admin.users.edit.actions.email.send', { defaultValue: 'Send Email' })}
                                    </>
                                )}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <AlertDialog open={banDialogOpen} onOpenChange={setBanDialogOpen}>
                <AlertDialogContent className='max-w-lg'>
                    <AlertDialogHeader>
                        <AlertDialogTitle className='flex items-center gap-2'>
                            <AlertTriangle className='h-5 w-5 text-red-500' />
                            {t('admin.users.edit.ban_confirm_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('admin.users.edit.ban_confirm_description', { username: user.username })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <ModerationReasonFields value={banReason} onChange={setBanReason} disabled={banSubmitting} />
                    <AbuseIPDBBanReportFields
                        value={abuseipdbReport}
                        onChange={setAbuseipdbReport}
                        disabled={banSubmitting}
                    />
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={banSubmitting}>{t('common.cancel')}</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={(e) => {
                                e.preventDefault();
                                void confirmBanUser();
                            }}
                            className='bg-red-600 hover:bg-red-700'
                            disabled={
                                banSubmitting ||
                                !isModerationReasonValid(banReason) ||
                                !isAbuseIPDBReportValid(abuseipdbReport)
                            }
                        >
                            {banSubmitting ? t('common.loading') : t('admin.users.edit.ban_user')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog open={ipBanDialogOpen} onOpenChange={setIpBanDialogOpen}>
                <AlertDialogContent className='max-w-lg'>
                    <AlertDialogHeader>
                        <AlertDialogTitle className='flex items-center gap-2'>
                            <Ban className='h-5 w-5 text-red-500' />
                            {t('admin.blocked_ips.quick_ban_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('admin.blocked_ips.quick_ban_description', { ip: ipBanTarget })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <div className='space-y-4 py-2'>
                        <div className='space-y-2'>
                            <Label htmlFor='ip-ban-duration'>{t('admin.blocked_ips.duration_label')}</Label>
                            <Input
                                id='ip-ban-duration'
                                autoComplete='off'
                                disabled={ipBanSubmitting}
                                placeholder={t('admin.blocked_ips.duration_placeholder')}
                                value={ipBanDuration}
                                onChange={(e) => setIpBanDuration(e.target.value)}
                            />
                            <p className='text-muted-foreground text-xs'>{t('admin.blocked_ips.duration_help')}</p>
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='ip-ban-reason'>{t('admin.blocked_ips.reason_label')}</Label>
                            <Textarea
                                id='ip-ban-reason'
                                rows={2}
                                disabled={ipBanSubmitting}
                                placeholder={t('admin.blocked_ips.reason_placeholder')}
                                value={ipBanReason}
                                onChange={(e) => setIpBanReason(e.target.value)}
                            />
                        </div>
                    </div>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={ipBanSubmitting}>{t('common.cancel')}</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={(e) => {
                                e.preventDefault();
                                void confirmIpBan();
                            }}
                            className='bg-red-600 hover:bg-red-700'
                            disabled={ipBanSubmitting || !ipBanTarget.trim()}
                        >
                            {ipBanSubmitting ? t('common.loading') : t('admin.blocked_ips.quick_ban_submit')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            {user && (
                <div className='mt-6'>
                    <NodeVisibilityEditor subjectType='user' subjectId={user.uuid} />
                </div>
            )}

            <WidgetRenderer widgets={getWidgets('admin-users-edit', 'bottom-of-page')} context={widgetContext} />

            <UnsavedChangesBar
                dirty={unsaved}
                saving={submitting}
                onSave={() => void handleSubmit()}
                onDiscard={() => {
                    const saved = restoreForm();
                    if (saved) setEditForm(saved);
                }}
            />
        </div>
    );
}
