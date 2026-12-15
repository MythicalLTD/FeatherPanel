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

import { PageHeader } from '@/components/featherui/PageHeader';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { DataTable, RowActionsMenu, StatusDot, TableIdentity } from '@/components/featherui/DataTable';
import { useState, useEffect, useCallback } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import { useSettings } from '@/contexts/SettingsContext';
import { Dialog, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { copyToClipboard, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { getApiErrorMessage } from '@/lib/api-errors';
import Permissions from '@/lib/permissions';
import {
    Key,
    Plus,
    Trash2,
    Eye,
    Pencil,
    RefreshCw,
    Copy,
    Info,
    BookOpen,
    Search,
    ShieldCheck,
    ShieldOff,
    TriangleAlert,
    Layers,
} from 'lucide-react';
import { toast } from 'sonner';
import axios from 'axios';
import { useRouter } from 'next/navigation';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { Sensitive } from '@/components/common/Sensitive';
import { ApiKeyEditorDialog, type ApiKeyEditorPayload } from '@/components/account/ApiKeyEditorDialog';
import {
    API_KEY_AREA_LABELS,
    expiryState,
    hasIpAllowlist,
    isScopedKey,
    parseServerUtc,
    type ApiClient,
    type GrantablePermissions,
} from '@/lib/api-keys';
import { formatApiDate } from '@/lib/dateUtils';

interface ApiKeysTabProps {
    slug?: string;
}

const BADGE = 'rounded-md border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap';
const BADGE_PRIMARY = BADGE + ' border-border text-foreground/85';
const BADGE_MUTED = BADGE + ' border-border/70 bg-muted/40 text-muted-foreground';

// Keys created before v1.6.0 may still sign in with their public key (deprecated).
function usesLegacyPublicKeyAuth(client: { public_key_auth?: unknown } | null | undefined): boolean {
    if (!client) return false;
    const v = client.public_key_auth;
    return v === true || v === 1 || v === '1';
}

function formatDateTime(value?: string | null): string | null {
    const date = parseServerUtc(value);
    return date ? date.toLocaleString() : null;
}

function ApiKeyModeBadge({ client }: { client: ApiClient }) {
    const { t } = useTranslation();
    if (!isScopedKey(client)) {
        return <span className={BADGE_MUTED}>{t('account.apiKeys.v2.badgeFull')}</span>;
    }
    const count = client.permission_count ?? client.panel_permissions?.length ?? 0;
    return <span className={BADGE_PRIMARY}>{t('account.apiKeys.v2.badgeScoped', { count: String(count) })}</span>;
}

function ApiKeyStatus({ client }: { client: ApiClient }) {
    const { t } = useTranslation();
    const state = expiryState(client.expires_at);
    return (
        <div className='flex flex-wrap items-center gap-2'>
            {state === 'expired' ? (
                <StatusDot tone='danger'>{t('account.apiKeys.v2.statusExpired')}</StatusDot>
            ) : (
                <StatusDot tone='success'>{t('account.apiKeys.statuses.active')}</StatusDot>
            )}
            {state === 'expiring' ? (
                <StatusDot tone='warning'>{t('account.apiKeys.v2.statusExpiring')}</StatusDot>
            ) : null}
            {hasIpAllowlist(client) ? (
                <span className={BADGE_MUTED}>{t('account.apiKeys.badges.ipLocked')}</span>
            ) : null}
            {usesLegacyPublicKeyAuth(client) ? (
                <StatusDot tone='warning'>{t('account.apiKeys.badges.publicKeyAuth')}</StatusDot>
            ) : null}
        </div>
    );
}

function LastUsed({ client }: { client: ApiClient }) {
    const { t } = useTranslation();
    const when = formatDateTime(client.last_used_at);
    if (!when) return <span className='text-muted-foreground text-xs'>{t('account.apiKeys.v2.neverUsed')}</span>;
    return (
        <div className='text-xs'>
            <div className='text-foreground whitespace-nowrap'>{when}</div>
            {client.last_used_ip ? (
                <div className='text-muted-foreground font-mono'>
                    <Sensitive>{client.last_used_ip}</Sensitive>
                </div>
            ) : null}
        </div>
    );
}

export default function ApiKeysTab({ slug = 'account-api-keys' }: ApiKeysTabProps) {
    const router = useRouter();
    const { t } = useTranslation();
    const { fetchWidgets, getWidgets } = usePluginWidgets(slug);
    const { hasPermission } = useSession();
    const { settings } = useSettings();
    const [clients, setClients] = useState<ApiClient[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [editorMode, setEditorMode] = useState<'create' | 'edit' | null>(null);
    const [viewModal, setViewModal] = useState(false);
    const [deleteModal, setDeleteModal] = useState(false);
    const [regenerateModal, setRegenerateModal] = useState(false);
    const [selectedClient, setSelectedClient] = useState<ApiClient | null>(null);
    const [searchQuery, setSearchQuery] = useState('');
    const [grantable, setGrantable] = useState<GrantablePermissions | null>(null);
    const [loadingGrantable, setLoadingGrantable] = useState(false);

    // Settings arrive as 'true' / 'false' strings, so a plain truthy check never hid the button.
    // Creation is on unless disabled panel-wide; roles with user.api_keys.create can still create keys.
    const canCreateApiKeys =
        isEnabledUnlessExplicitlyFalse(settings?.user_allow_api_keys_create) ||
        hasPermission(Permissions.USER_API_KEYS_CREATE);

    const fetchClients = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('/api/user/api-clients');
            if (data.success) {
                setClients(data.data.api_clients || []);
                setLoadError(null);
            }
        } catch (error) {
            console.error('Error fetching API clients:', error);
            setLoadError(t('account.apiKeys.loadClientsFailed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    const fetchGrantable = useCallback(async () => {
        if (grantable || loadingGrantable) return;
        setLoadingGrantable(true);
        try {
            const { data } = await axios.get('/api/user/api-clients/permissions');
            if (data.success) {
                setGrantable(data.data);
            }
        } catch (error) {
            console.error('Error loading grantable permissions:', error);
            toast.error(t('account.apiKeys.v2.loadPermissionsFailed'));
        } finally {
            setLoadingGrantable(false);
        }
    }, [grantable, loadingGrantable, t]);

    useEffect(() => {
        fetchClients();
        fetchWidgets();
    }, [fetchWidgets, fetchClients]);

    const filteredClients = clients.filter(
        (client) =>
            client.name.toLowerCase().includes(searchQuery.toLowerCase()) ||
            (client.public_key_preview ?? '').toLowerCase().includes(searchQuery.toLowerCase()),
    );

    const openCreate = () => {
        setSelectedClient(null);
        setEditorMode('create');
        fetchGrantable();
    };

    const closeEditor = () => {
        setEditorMode(null);
    };

    const handleEditorSubmit = async (payload: ApiKeyEditorPayload) => {
        try {
            if (editorMode === 'edit' && selectedClient) {
                const { data } = await axios.patch(`/api/user/api-clients/${selectedClient.id}`, payload);
                if (data.success) {
                    toast.success(t('account.apiKeys.keyUpdated'));
                    setEditorMode(null);
                    setSelectedClient(null);
                    await fetchClients();
                }
                return;
            }
            const createPayload: Record<string, unknown> = { ...payload };
            if (createPayload.allowed_ips === null) delete createPayload.allowed_ips;
            if (createPayload.description === null) delete createPayload.description;
            const { data } = await axios.post('/api/user/api-clients', createPayload);
            if (data.success) {
                toast.success(t('account.apiKeys.keyCreated'));
                setEditorMode(null);
                setSelectedClient(data.data);
                setViewModal(true);
                await fetchClients();
            }
        } catch (error) {
            console.error('Error saving API client:', error);
            toast.error(
                getApiErrorMessage(
                    error,
                    t,
                    editorMode === 'edit' ? 'account.apiKeys.updateClientFailed' : 'account.apiKeys.createFailed',
                ),
            );
        }
    };

    const loadClient = async (client: ApiClient): Promise<ApiClient | null> => {
        try {
            const { data } = await axios.get(`/api/user/api-clients/${client.id}`);
            return data.success ? (data.data as ApiClient) : null;
        } catch (error) {
            console.error('Error loading API client:', error);
            toast.error(t('account.apiKeys.loadClientFailed'));
            return null;
        }
    };

    const viewClient = async (client: ApiClient) => {
        const full = await loadClient(client);
        if (full) {
            setSelectedClient(full);
            setViewModal(true);
        }
    };

    const editClient = async (client: ApiClient) => {
        const full = await loadClient(client);
        if (full) {
            setSelectedClient(full);
            setEditorMode('edit');
            fetchGrantable();
        }
    };

    const copyPublicKey = async (client: ApiClient) => {
        const full = await loadClient(client);
        if (full?.public_key) {
            copyToClipboard(full.public_key);
        }
    };

    const deleteClient = async () => {
        if (!selectedClient) return;
        try {
            const { data } = await axios.delete(`/api/user/api-clients/${selectedClient.id}`);
            if (data.success) {
                toast.success(t('account.apiKeys.keyDeleted'));
                setDeleteModal(false);
                setSelectedClient(null);
                await fetchClients();
            }
        } catch (error) {
            console.error('Error deleting API client:', error);
            toast.error(t('account.apiKeys.deleteFailed'));
        }
    };

    const disablePublicKeyAuth = async (client: ApiClient) => {
        try {
            const { data } = await axios.put(`/api/user/api-clients/${client.id}`, { public_key_auth: false });
            if (data.success) {
                toast.success(t('account.apiKeys.publicKeyAuth.disabled'));
                await fetchClients();
            }
        } catch (error) {
            console.error('Error updating API client:', error);
            toast.error(t('account.apiKeys.updateClientFailed'));
        }
    };

    const legacyClients = clients.filter((client) => usesLegacyPublicKeyAuth(client));

    const regenerateKeys = async () => {
        if (!selectedClient) return;
        try {
            const { data } = await axios.post(`/api/user/api-clients/${selectedClient.id}/regenerate`);
            if (data.success) {
                toast.success(t('account.apiKeys.keysRegenerated'));
                setRegenerateModal(false);

                setSelectedClient(data.data);
                setViewModal(true);
                await fetchClients();
            }
        } catch (error) {
            console.error('Error regenerating API keys:', error);
            toast.error(t('account.apiKeys.regenerateFailed'));
        }
    };

    const permissionLabel = (value: string) => {
        const key = API_KEY_AREA_LABELS[value];
        return key ? t(key) : value;
    };

    if (loading) {
        return (
            <div className='flex items-center justify-center py-12'>
                <div className='flex items-center gap-3'>
                    <div className='border-primary h-6 w-6 animate-spin rounded-full border-2 border-t-transparent'></div>
                    <span className='text-muted-foreground'>{t('account.apiKeys.loading')}</span>
                </div>
            </div>
        );
    }

    const identity = (client: ApiClient) => (
        <TableIdentity
            title={client.name}
            subtitle={
                <span className='font-mono'>{client.public_key_preview ? client.public_key_preview + '…' : ''}</span>
            }
            icon={isScopedKey(client) ? Layers : Key}
        />
    );

    const inAccount = slug === 'account-api-keys';
    const headerActions = (
        <>
            <Button
                onClick={() => window.open('/icanhasfeatherpanel/api/index.html', '_blank')}
                variant='outline'
                size='sm'
            >
                <BookOpen className='mr-2 h-4 w-4' />
                {t('account.apiKeys.apiDocs')}
            </Button>
            <Button onClick={fetchClients} variant='outline' size='sm'>
                <RefreshCw className='mr-2 h-4 w-4' />
                {t('account.apiKeys.refresh')}
            </Button>
            {canCreateApiKeys && (
                <Button onClick={() => router.push('/dashboard/account/oauth2/api/new')} variant='outline' size='sm'>
                    <ShieldCheck className='mr-2 h-4 w-4' />
                    {t('account.apiKeys.oauth2.consentButton')}
                </Button>
            )}
            {canCreateApiKeys && (
                <Button onClick={openCreate} size='sm' data-testid='api-key-add'>
                    <Plus className='mr-2 h-4 w-4' />
                    {t('account.apiKeys.addKey')}
                </Button>
            )}
        </>
    );

    return (
        <div className='space-y-5'>
            <WidgetRenderer widgets={getWidgets(slug, 'top-of-page')} />
            {inAccount ? (
                <div className='border-border flex flex-col gap-3 border-b pb-4 sm:flex-row sm:items-center sm:justify-between'>
                    <div className='min-w-0 flex-1'>
                        <h3 className='text-foreground text-base font-semibold'>{t('account.apiKeys.title')}</h3>
                        <p className='text-muted-foreground mt-1 text-sm'>{t('account.apiKeys.description')}</p>
                    </div>
                    <div className='flex flex-wrap gap-2 sm:shrink-0 sm:justify-end'>{headerActions}</div>
                </div>
            ) : (
                <PageHeader
                    title={t('account.apiKeys.title')}
                    description={t('account.apiKeys.description')}
                    icon={Key}
                    actions={headerActions}
                />
            )}

            <WidgetRenderer widgets={getWidgets(slug, 'after-header')} />

            <div className='flex flex-col gap-3 sm:flex-row sm:items-center'>
                <div className='relative min-w-0 flex-1'>
                    <Search className='text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                    <Input
                        type='text'
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        placeholder={t('account.apiKeys.searchPlaceholder')}
                        className='pl-9'
                    />
                </div>
                <span className='text-muted-foreground shrink-0 px-1 text-sm'>
                    {t('account.apiKeys.totalKeys', { count: String(filteredClients.length) })}
                </span>
            </div>

            {legacyClients.length > 0 && (
                <div className='fp-surface-inset rounded-lg border p-4'>
                    <div className='flex items-start gap-3'>
                        <TriangleAlert className='mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400' />
                        <div className='min-w-0 space-y-1 text-sm'>
                            <p className='text-foreground font-medium'>
                                {t('account.apiKeys.publicKeyAuth.noticeTitle')}
                            </p>
                            <p className='text-muted-foreground'>
                                {t('account.apiKeys.publicKeyAuth.noticeBody', {
                                    count: String(legacyClients.length),
                                })}
                            </p>
                        </div>
                    </div>
                </div>
            )}

            {loadError && clients.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void fetchClients()} />
            ) : filteredClients.length === 0 ? (
                <ListEmptyState
                    icon={Key}
                    title={t('account.apiKeys.noKeys')}
                    description={t('account.apiKeys.createFirst')}
                    filtered={Boolean(searchQuery.trim())}
                    onClearFilters={() => setSearchQuery('')}
                    action={
                        canCreateApiKeys ? (
                            <Button onClick={openCreate}>
                                <Plus className='mr-2 h-4 w-4' />
                                {t('account.apiKeys.addKey')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <DataTable
                    rows={filteredClients}
                    rowKey={(client) => client.id}
                    onRowClick={(client) => viewClient(client)}
                    columns={[
                        {
                            key: 'name',
                            header: t('account.apiKeys.clientName'),
                            className: 'w-[28%]',
                            cell: (client) => identity(client),
                        },
                        {
                            key: 'access',
                            header: t('account.apiKeys.v2.accessColumn'),
                            cell: (client) => <ApiKeyModeBadge client={client} />,
                        },
                        {
                            key: 'status',
                            header: t('account.apiKeys.table.status'),
                            cell: (client) => <ApiKeyStatus client={client} />,
                        },
                        {
                            key: 'lastUsed',
                            header: t('account.apiKeys.v2.lastUsedColumn'),
                            cell: (client) => <LastUsed client={client} />,
                        },
                        {
                            key: 'created',
                            header: t('account.apiKeys.createdAt'),
                            className: 'text-muted-foreground text-xs whitespace-nowrap',
                            cell: (client) => formatApiDate(client.created_at),
                        },
                    ]}
                    mobileCard={(client) => (
                        <div className='space-y-2.5'>
                            {identity(client)}
                            <div className='flex flex-wrap items-center gap-2'>
                                <ApiKeyModeBadge client={client} />
                                <ApiKeyStatus client={client} />
                            </div>
                            <LastUsed client={client} />
                        </div>
                    )}
                    actions={(client) => (
                        <RowActionsMenu
                            items={[
                                {
                                    label: t('account.apiKeys.viewDetails'),
                                    icon: Eye,
                                    onClick: () => viewClient(client),
                                },
                                { label: t('account.apiKeys.edit'), icon: Pencil, onClick: () => editClient(client) },
                                {
                                    label: t('account.apiKeys.v2.copyPublicKey'),
                                    icon: Copy,
                                    onClick: () => copyPublicKey(client),
                                },
                                ...(usesLegacyPublicKeyAuth(client)
                                    ? [
                                          {
                                              label: t('account.apiKeys.publicKeyAuth.disable'),
                                              icon: ShieldOff,
                                              onClick: () => disablePublicKeyAuth(client),
                                          },
                                      ]
                                    : []),
                                {
                                    label: t('account.apiKeys.regenerateKeys'),
                                    icon: RefreshCw,
                                    onClick: () => {
                                        setSelectedClient(client);
                                        setRegenerateModal(true);
                                    },
                                },
                                {
                                    label: t('account.apiKeys.delete'),
                                    icon: Trash2,
                                    destructive: true,
                                    separated: true,
                                    onClick: () => {
                                        setSelectedClient(client);
                                        setDeleteModal(true);
                                    },
                                },
                            ]}
                        />
                    )}
                />
            )}

            <TipGrid className='md:grid-cols-2 xl:grid-cols-2'>
                <TipCard icon={Info} title={t('account.apiKeys.tips.keys_title')}>
                    <p>{t('account.apiKeys.importantInfo.persistent')}</p>
                    <p>{t('account.apiKeys.v2.tipScoped')}</p>
                </TipCard>
                <TipCard icon={ShieldCheck} title={t('account.apiKeys.tips.security_title')}>
                    <p>{t('account.apiKeys.importantInfo.security')}</p>
                    <p>{t('account.apiKeys.importantInfo.ipRestriction')}</p>
                </TipCard>
            </TipGrid>

            <ApiKeyEditorDialog
                open={editorMode !== null}
                mode={editorMode ?? 'create'}
                initial={editorMode === 'edit' ? selectedClient : null}
                grantable={grantable}
                loadingGrantable={loadingGrantable}
                onClose={closeEditor}
                onSubmit={handleEditorSubmit}
            />

            <Dialog open={viewModal} onClose={() => setViewModal(false)} className='max-w-2xl'>
                <DialogHeader>
                    <DialogTitle>{selectedClient?.name}</DialogTitle>
                    {selectedClient?.description ? (
                        <DialogDescription>{selectedClient.description}</DialogDescription>
                    ) : null}
                </DialogHeader>
                {selectedClient && (
                    <div className='custom-scrollbar max-h-[70vh] space-y-4 overflow-y-auto pr-1'>
                        <div className='grid gap-3 sm:grid-cols-3'>
                            <div className='fp-surface rounded-lg border p-3'>
                                <p className='text-muted-foreground text-xs font-medium'>
                                    {t('account.apiKeys.v2.accessColumn')}
                                </p>
                                <div className='mt-1.5'>
                                    <ApiKeyModeBadge client={selectedClient} />
                                </div>
                            </div>
                            <div className='fp-surface rounded-lg border p-3'>
                                <p className='text-muted-foreground text-xs font-medium'>
                                    {t('account.apiKeys.v2.expiryLabel')}
                                </p>
                                <p className='text-foreground mt-1.5 text-sm'>
                                    {formatDateTime(selectedClient.expires_at) ??
                                        t('account.apiKeys.v2.expiryPresets.never')}
                                </p>
                            </div>
                            <div className='fp-surface rounded-lg border p-3'>
                                <p className='text-muted-foreground text-xs font-medium'>
                                    {t('account.apiKeys.v2.lastUsedColumn')}
                                </p>
                                <div className='mt-1.5'>
                                    <LastUsed client={selectedClient} />
                                </div>
                            </div>
                        </div>
                        {isScopedKey(selectedClient) && (selectedClient.panel_permissions?.length ?? 0) > 0 && (
                            <div>
                                <span className='text-muted-foreground text-sm font-medium'>
                                    {t('account.apiKeys.v2.grantedPermissions')}:
                                </span>
                                <div className='mt-2 flex flex-wrap gap-1.5'>
                                    {selectedClient.panel_permissions?.map((perm) => (
                                        <span key={perm} className={BADGE_MUTED} title={perm}>
                                            {permissionLabel(perm) === perm ? (
                                                <code>{perm}</code>
                                            ) : (
                                                permissionLabel(perm)
                                            )}
                                        </span>
                                    ))}
                                </div>
                            </div>
                        )}
                        {hasIpAllowlist(selectedClient) && (
                            <div>
                                <span className='text-muted-foreground text-sm font-medium'>
                                    {t('account.apiKeys.allowedIpsLabel')}:
                                </span>
                                <pre className='bg-muted custom-scrollbar mt-2 max-h-40 overflow-auto rounded-md p-3 font-mono text-xs break-all whitespace-pre-wrap'>
                                    {selectedClient.allowed_ips}
                                </pre>
                                {selectedClient.notify_foreign_ip === 'true' && (
                                    <p className='text-muted-foreground mt-2 text-xs'>
                                        {t('account.apiKeys.notifyEnabledHint')}
                                    </p>
                                )}
                            </div>
                        )}
                        {usesLegacyPublicKeyAuth(selectedClient) && (
                            <div className='fp-surface-inset rounded-md border p-3 text-xs'>
                                <p className='text-foreground font-medium'>
                                    {t('account.apiKeys.badges.publicKeyAuth')}
                                </p>
                                <p className='text-muted-foreground mt-1'>
                                    {t('account.apiKeys.publicKeyAuth.detail')}
                                </p>
                                <p className='text-muted-foreground mt-1'>
                                    {t('account.apiKeys.publicKeyAuth.lastUsed', {
                                        date: selectedClient.public_key_auth_last_used_at
                                            ? new Date(
                                                  selectedClient.public_key_auth_last_used_at.replace(' ', 'T') + 'Z',
                                              ).toLocaleString()
                                            : t('account.apiKeys.publicKeyAuth.never'),
                                    })}
                                </p>
                            </div>
                        )}
                        <div>
                            <span className='text-muted-foreground text-sm font-medium'>
                                {t('account.apiKeys.publicKey')}:
                            </span>
                            <div className='bg-muted mt-2 rounded-md p-3'>
                                <pre className='font-mono text-xs break-all whitespace-pre-wrap'>
                                    <Sensitive>{selectedClient.public_key}</Sensitive>
                                </pre>
                                <Button
                                    variant='outline'
                                    size='sm'
                                    className='mt-2'
                                    onClick={() => copyToClipboard(selectedClient.public_key || '')}
                                >
                                    <Copy className='mr-1 h-4 w-4' />
                                    {t('account.apiKeys.copyKey')}
                                </Button>
                            </div>
                        </div>
                        {selectedClient.private_key && (
                            <div>
                                <span className='text-muted-foreground text-sm font-medium'>
                                    {t('account.apiKeys.privateKey')}:
                                </span>
                                <div className='bg-muted mt-2 rounded-md p-3'>
                                    <pre
                                        className='custom-scrollbar max-h-64 overflow-auto font-mono text-xs break-all whitespace-pre-wrap'
                                        data-testid='api-key-private-key'
                                    >
                                        <Sensitive>{selectedClient.private_key}</Sensitive>
                                    </pre>
                                    <Button
                                        variant='outline'
                                        size='sm'
                                        className='mt-2'
                                        onClick={() => copyToClipboard(selectedClient.private_key || '')}
                                    >
                                        <Copy className='mr-1 h-4 w-4' />
                                        {t('account.apiKeys.copyKey')}
                                    </Button>
                                    <p className='mt-2 text-xs text-amber-600'>
                                        {t('account.apiKeys.privateKeyWarning')}
                                    </p>
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </Dialog>

            <Dialog open={deleteModal} onClose={() => setDeleteModal(false)}>
                <DialogHeader>
                    <DialogTitle>{t('account.apiKeys.confirmDelete')}</DialogTitle>
                    <DialogDescription>{t('account.apiKeys.deleteWarning')}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button
                        onClick={deleteClient}
                        variant='destructive'
                        className='flex-1'
                        data-testid='api-key-confirm-delete'
                    >
                        {t('account.apiKeys.confirmDelete')}
                    </Button>
                    <Button onClick={() => setDeleteModal(false)} variant='outline' className='flex-1'>
                        {t('common.cancel')}
                    </Button>
                </DialogFooter>
            </Dialog>

            <Dialog open={regenerateModal} onClose={() => setRegenerateModal(false)}>
                <DialogHeader>
                    <DialogTitle>{t('account.apiKeys.confirmRegenerate')}</DialogTitle>
                    <DialogDescription>{t('account.apiKeys.regenerateWarning')}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button onClick={regenerateKeys} className='flex-1'>
                        {t('account.apiKeys.confirmRegenerate')}
                    </Button>
                    <Button onClick={() => setRegenerateModal(false)} variant='outline' className='flex-1'>
                        {t('common.cancel')}
                    </Button>
                </DialogFooter>
            </Dialog>
            <WidgetRenderer widgets={getWidgets(slug, 'bottom-of-page')} />
        </div>
    );
}
