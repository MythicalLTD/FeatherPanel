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

import { useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { Shield, RefreshCw, Save } from 'lucide-react';
import { toast } from 'sonner';
import { useSession } from '@/contexts/SessionContext';
import { useTranslation } from '@/contexts/TranslationContext';
import Permissions from '@/lib/permissions';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Switch } from '@/components/ui/switch';
import { CheckboxField } from '@/components/ui/checkbox';

type NodeKind = 'wings' | 'vm' | 'web';

interface NodeOption {
    id: number;
    name: string;
    fqdn: string;
    location_id: number;
}

interface NodePolicyState {
    enabled: boolean;
    nodeIds: number[];
    nodes: NodeOption[];
    search: string;
    loading: boolean;
    loadFailed: boolean;
    saving: boolean;
    dirty: boolean;
}

interface NodeVisibilityEditorProps {
    subjectType: 'user' | 'role';
    subjectId: string | number;
}

const NODE_KINDS: Array<{ id: NodeKind; titleKey: string; descriptionKey: string }> = [
    {
        id: 'wings',
        titleKey: 'admin.node_visibility.kinds.wings.title',
        descriptionKey: 'admin.node_visibility.kinds.wings.description',
    },
    {
        id: 'vm',
        titleKey: 'admin.node_visibility.kinds.vm.title',
        descriptionKey: 'admin.node_visibility.kinds.vm.description',
    },
    {
        id: 'web',
        titleKey: 'admin.node_visibility.kinds.web.title',
        descriptionKey: 'admin.node_visibility.kinds.web.description',
    },
];

const emptyState = (): NodePolicyState => ({
    enabled: false,
    nodeIds: [],
    nodes: [],
    search: '',
    loading: true,
    loadFailed: false,
    saving: false,
    dirty: false,
});

export function NodeVisibilityEditor({ subjectType, subjectId }: NodeVisibilityEditorProps) {
    const { hasPermission } = useSession();
    const { t } = useTranslation();
    const canManageWings = hasPermission(Permissions.ADMIN_NODES_RESTRICT);
    const canManageVm = hasPermission(Permissions.ADMIN_VM_NODES_RESTRICT);
    const canManageWeb = hasPermission(Permissions.ADMIN_WEB_NODES_RESTRICT);
    const availableKinds = useMemo(
        () =>
            NODE_KINDS.filter((kind) =>
                kind.id === 'wings' ? canManageWings : kind.id === 'vm' ? canManageVm : canManageWeb,
            ),
        [canManageWings, canManageVm, canManageWeb],
    );
    const [policies, setPolicies] = useState<Record<NodeKind, NodePolicyState>>({
        wings: emptyState(),
        vm: emptyState(),
        web: emptyState(),
    });
    const mountedRef = useRef(false);
    // Read t through a ref so a locale change doesn't refetch policies and drop unsaved edits.
    const tRef = useRef(t);
    tRef.current = t;

    useEffect(() => {
        mountedRef.current = true;
        return () => {
            mountedRef.current = false;
        };
    }, []);

    useEffect(() => {
        let cancelled = false;
        const load = async () => {
            if (availableKinds.length === 0) return;
            setPolicies((previous) => {
                const next = { ...previous };
                for (const kind of availableKinds)
                    next[kind.id] = { ...next[kind.id], loading: true, loadFailed: false };
                return next;
            });

            await Promise.all(
                availableKinds.map(async (kind) => {
                    const url =
                        '/api/admin/node-visibility/' +
                        kind.id +
                        '/' +
                        subjectType +
                        '/' +
                        encodeURIComponent(String(subjectId));
                    try {
                        const { data } = await axios.get(url);
                        if (cancelled) return;
                        const policy = data?.data?.policy;
                        const nodes = Array.isArray(data?.data?.nodes) ? data.data.nodes : [];
                        setPolicies((previous) => ({
                            ...previous,
                            [kind.id]: {
                                ...previous[kind.id],
                                enabled: policy?.enabled === true,
                                nodeIds: Array.isArray(policy?.node_ids)
                                    ? policy.node_ids.map((id: number) => Number(id))
                                    : [],
                                nodes,
                                loading: false,
                                loadFailed: false,
                                dirty: false,
                            },
                        }));
                    } catch {
                        if (cancelled) return;
                        setPolicies((previous) => ({
                            ...previous,
                            [kind.id]: { ...previous[kind.id], loading: false, loadFailed: true },
                        }));
                        const tr = tRef.current;
                        toast.error(
                            tr('admin.node_visibility.load_failed', { nodeType: tr(kind.titleKey).toLowerCase() }),
                        );
                    }
                }),
            );
        };

        void load();
        return () => {
            cancelled = true;
        };
    }, [availableKinds, subjectType, subjectId]);

    const retryKind = async (kind: NodeKind) => {
        if (!mountedRef.current) return;
        setPolicies((previous) => ({
            ...previous,
            [kind]: { ...previous[kind], loading: true, loadFailed: false },
        }));
        const url =
            '/api/admin/node-visibility/' + kind + '/' + subjectType + '/' + encodeURIComponent(String(subjectId));
        try {
            const { data } = await axios.get(url);
            if (!mountedRef.current) return;
            const policy = data?.data?.policy;
            const nodes = Array.isArray(data?.data?.nodes) ? data.data.nodes : [];
            setPolicies((previous) => ({
                ...previous,
                [kind]: {
                    ...previous[kind],
                    enabled: policy?.enabled === true,
                    nodeIds: Array.isArray(policy?.node_ids) ? policy.node_ids.map((id: number) => Number(id)) : [],
                    nodes,
                    loading: false,
                    loadFailed: false,
                    dirty: false,
                },
            }));
        } catch {
            if (!mountedRef.current) return;
            setPolicies((previous) => ({
                ...previous,
                [kind]: { ...previous[kind], loading: false, loadFailed: true },
            }));
            const kindConfig = NODE_KINDS.find((entry) => entry.id === kind);
            if (kindConfig) {
                toast.error(t('admin.node_visibility.load_failed', { nodeType: t(kindConfig.titleKey).toLowerCase() }));
            }
        }
    };

    const updatePolicy = (kind: NodeKind, patch: Partial<NodePolicyState>) => {
        setPolicies((previous) => ({
            ...previous,
            [kind]: { ...previous[kind], ...patch, dirty: true },
        }));
    };

    const toggleNode = (kind: NodeKind, nodeId: number, checked: boolean) => {
        const current = policies[kind].nodeIds;
        updatePolicy(kind, {
            nodeIds: checked ? [...current, nodeId] : current.filter((id) => id !== nodeId),
        });
    };

    const savePolicy = async (kind: NodeKind) => {
        const current = policies[kind];
        setPolicies((previous) => ({
            ...previous,
            [kind]: { ...previous[kind], saving: true },
        }));
        try {
            const url =
                '/api/admin/node-visibility/' + kind + '/' + subjectType + '/' + encodeURIComponent(String(subjectId));
            const { data } = await axios.put(url, {
                enabled: current.enabled,
                node_ids: current.enabled ? current.nodeIds : [],
            });
            const saved = data?.data?.policy;
            setPolicies((previous) => ({
                ...previous,
                [kind]: {
                    ...previous[kind],
                    enabled: saved?.enabled === true,
                    nodeIds: Array.isArray(saved?.node_ids) ? saved.node_ids.map((id: number) => Number(id)) : [],
                    saving: false,
                    dirty: false,
                },
            }));
            toast.success(t('admin.node_visibility.save_succeeded'));
        } catch {
            setPolicies((previous) => ({
                ...previous,
                [kind]: { ...previous[kind], saving: false },
            }));
            toast.error(t('admin.node_visibility.save_failed'));
        }
    };

    if (availableKinds.length === 0) return null;

    return (
        <PageCard title={t('admin.node_visibility.title')} icon={Shield}>
            <div className='space-y-5'>
                <p className='text-muted-foreground text-sm'>{t('admin.node_visibility.description')}</p>
                {availableKinds.map((kind) => {
                    const state = policies[kind.id];
                    const normalizedSearch = state.search.trim().toLowerCase();
                    const filteredNodes = state.nodes.filter((node) =>
                        (node.name + ' ' + node.fqdn).toLowerCase().includes(normalizedSearch),
                    );
                    return (
                        <section
                            key={kind.id}
                            className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-4'
                        >
                            <div className='flex flex-wrap items-start justify-between gap-3'>
                                <div className='min-w-0 flex-1'>
                                    <h3 className='font-semibold'>{t(kind.titleKey)}</h3>
                                    <p className='text-muted-foreground mt-1 text-xs'>{t(kind.descriptionKey)}</p>
                                </div>
                                <div className='flex items-center gap-2'>
                                    <span className='text-muted-foreground text-xs'>
                                        {state.enabled
                                            ? t('admin.node_visibility.restricted')
                                            : subjectType === 'user'
                                              ? t('admin.node_visibility.inherits_role_policy')
                                              : t('admin.node_visibility.no_role_level_limit')}
                                    </span>
                                    <Switch
                                        checked={state.enabled}
                                        disabled={state.loading || state.saving || state.loadFailed}
                                        onCheckedChange={(enabled) => updatePolicy(kind.id, { enabled })}
                                    />
                                </div>
                            </div>

                            {state.loadFailed && !state.loading && (
                                <div className='border-destructive/30 flex items-center justify-between gap-3 rounded-lg border p-3 text-sm'>
                                    <span className='text-muted-foreground'>
                                        {t('admin.node_visibility.load_failed', {
                                            nodeType: t(kind.titleKey).toLowerCase(),
                                        })}
                                    </span>
                                    <Button
                                        type='button'
                                        size='sm'
                                        variant='outline'
                                        onClick={() => void retryKind(kind.id)}
                                    >
                                        <RefreshCw className='mr-2 h-4 w-4' />
                                        {t('common.retry')}
                                    </Button>
                                </div>
                            )}
                            {state.loading ? (
                                <div className='text-muted-foreground flex items-center gap-2 py-3 text-sm'>
                                    <RefreshCw className='h-4 w-4 animate-spin' />
                                    {t('admin.node_visibility.loading_nodes')}
                                </div>
                            ) : (
                                <>
                                    <Input
                                        value={state.search}
                                        onChange={(event) =>
                                            setPolicies((previous) => ({
                                                ...previous,
                                                [kind.id]: { ...previous[kind.id], search: event.target.value },
                                            }))
                                        }
                                        placeholder={t('admin.node_visibility.search_placeholder')}
                                        disabled={state.loadFailed}
                                        className='h-9'
                                    />
                                    <div className='max-h-64 space-y-3 overflow-y-auto rounded-lg border border-[var(--fp-surface-border)] p-3'>
                                        {filteredNodes.length === 0 ? (
                                            <p className='text-muted-foreground py-3 text-center text-sm'>
                                                {state.nodes.length === 0
                                                    ? t('admin.node_visibility.no_nodes_configured')
                                                    : t('admin.node_visibility.no_search_results')}
                                            </p>
                                        ) : (
                                            filteredNodes.map((node) => (
                                                <CheckboxField
                                                    key={node.id}
                                                    checked={state.nodeIds.includes(node.id)}
                                                    disabled={!state.enabled || state.saving || state.loadFailed}
                                                    onCheckedChange={(checked) => toggleNode(kind.id, node.id, checked)}
                                                    label={<span>{node.name}</span>}
                                                    description={node.fqdn}
                                                />
                                            ))
                                        )}
                                    </div>
                                    {state.enabled && state.nodeIds.length === 0 && (
                                        <p className='text-xs text-amber-600'>
                                            {t('admin.node_visibility.empty_policy_warning')}
                                        </p>
                                    )}
                                    <div className='flex items-center justify-between gap-3'>
                                        <span className='text-muted-foreground text-xs'>
                                            {state.enabled
                                                ? t('admin.node_visibility.allowed_node_count', {
                                                      count: String(state.nodeIds.length),
                                                  })
                                                : subjectType === 'user'
                                                  ? t('admin.node_visibility.no_user_override')
                                                  : t('admin.node_visibility.role_user_narrow')}
                                        </span>
                                        <Button
                                            type='button'
                                            size='sm'
                                            disabled={!state.dirty || state.saving || state.loadFailed}
                                            onClick={() => void savePolicy(kind.id)}
                                        >
                                            {state.saving ? (
                                                <RefreshCw className='mr-2 h-4 w-4 animate-spin' />
                                            ) : (
                                                <Save className='mr-2 h-4 w-4' />
                                            )}
                                            {t('admin.node_visibility.save_policy')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </section>
                    );
                })}
            </div>
        </PageCard>
    );
}
