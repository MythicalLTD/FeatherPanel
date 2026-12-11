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

import { useState, useEffect, useCallback } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { SizeInput } from '@/components/featherui/SizeInput';
import { Label } from '@/components/ui/label';
import { PageCard } from '@/components/featherui/PageCard';
import { StepIndicator } from '@/components/ui/step-indicator';
import { SettingToggleCard } from '@/components/admin/SettingToggleCard';
import { toast } from 'sonner';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { VmTemplatePickerSheet } from '@/components/admin/VmTemplatePickerSheet';
import { VmIpPickerSheet } from '@/components/admin/VmIpPickerSheet';
import { OwnerPickerSheet } from '@/components/admin/OwnerPickerSheet';
import { ChoicePickerSheet, PickerTrigger, type ChoiceOption } from '@/components/admin/ChoicePickerSheet';
import {
    Server,
    Loader2,
    AlertTriangle,
    RefreshCw,
    MapPin,
    Search as SearchIcon,
    UserCircle,
    X,
    ChevronLeft,
    ChevronRight,
    Plus,
    Settings,
    Cpu,
    HardDrive,
    Database,
    ClipboardCheck,
    Network,
} from 'lucide-react';
import { useIpMask } from '@/hooks/useIpMask';

interface VmNode {
    id: number;
    name: string;
    fqdn?: string;
    location_id?: number | null;
}

interface VmClusterNode {
    node: string;
    status?: string;
}

interface FreeIp {
    id: number;
    ip: string;
    cidr: number | null;
    gateway: string | null;
    address_scope?: 'public' | 'private';
    assignment_mode?: 'static' | 'dhcp';
    pve_node?: string | null;
}

interface VmTemplate {
    id: number;
    name: string;
    template_file: string | null;
    guest_type: string;
}

interface OwnerUser {
    id: number;
    uuid: string;
    username: string;
    email: string;
}

interface NetworkRow {
    key: string;
    vm_ip_id: number | null;
}

const totalSteps = 4;
type VmChoiceKind = 'node' | 'pveNode' | 'storage' | 'bridge' | 'retention';

export default function VmInstancesCreatePage() {
    const { t } = useTranslation();
    const privacyMask = useIpMask();
    const router = useRouter();

    const [currentStep, setCurrentStep] = useState(1);

    const [templateId, setTemplateId] = useState<number>(0);
    const [networks, setNetworks] = useState<NetworkRow[]>([{ key: 'net0', vm_ip_id: null }]);
    const [hostname, setHostname] = useState('');
    const [loadingPlans, setLoadingPlans] = useState(true);
    const [loadingMeta, setLoadingMeta] = useState(false);
    const [freeIps, setFreeIps] = useState<FreeIp[]>([]);
    const [templates, setTemplates] = useState<VmTemplate[]>([]);
    const [templatePickerOpen, setTemplatePickerOpen] = useState(false);
    const [choicePicker, setChoicePicker] = useState<VmChoiceKind | null>(null);
    const [ipPickerOpen, setIpPickerOpen] = useState(false);
    const [ipPickerInitialMode, setIpPickerInitialMode] = useState<'browse' | 'create'>('browse');
    const [targetNetworkKey, setTargetNetworkKey] = useState<string>('net0');
    const [submitting, setSubmitting] = useState(false);
    const [creatingMessage, setCreatingMessage] = useState<string | null>(null);

    const [selectedOwner, setSelectedOwner] = useState<OwnerUser | null>(null);
    const [isSystem, setIsSystem] = useState(false);
    const [ownerModalOpen, setOwnerModalOpen] = useState(false);
    const [owners, setOwners] = useState<OwnerUser[]>([]);
    const [ownerSearch, setOwnerSearch] = useState('');
    const [ownerPagination, setOwnerPagination] = useState({
        current_page: 1,
        per_page: 10,
        total_records: 0,
        total_pages: 0,
        has_next: false,
        has_prev: false,
    });

    type InfraGate =
        | { status: 'loading' }
        | { status: 'ready' }
        | { status: 'blocked'; vpsLocations: number; vdsNodes: number }
        | { status: 'error' };
    const [infraGate, setInfraGate] = useState<InfraGate>({ status: 'loading' });

    const wizardSteps = [
        {
            title: t('admin.vmInstances.wizard.step1_title'),
            subtitle: t('admin.vmInstances.wizard.step1_subtitle'),
        },
        {
            title: t('admin.vmInstances.wizard.step2_title'),
            subtitle: t('admin.vmInstances.wizard.step2_subtitle'),
        },
        {
            title: t('admin.vmInstances.wizard.step3_title'),
            subtitle: t('admin.vmInstances.wizard.step3_subtitle'),
        },
        {
            title: t('admin.vmInstances.wizard.step4_title'),
            subtitle: t('admin.vmInstances.wizard.step4_subtitle'),
        },
    ];

    const [nodes, setNodes] = useState<VmNode[]>([]);
    const [nodeId, setNodeId] = useState<number>(0);
    const [recommendedNodeId, setRecommendedNodeId] = useState<number | null>(null);
    const [pveNodes, setPveNodes] = useState<VmClusterNode[]>([]);
    const [pveNode, setPveNode] = useState('');
    const [memory, setMemory] = useState(1024);
    const [sizeValidity, setSizeValidity] = useState({ memory: true, disk: true });
    const [cpus, setCpus] = useState(1);
    const [cores, setCores] = useState(1);
    const [disk, setDisk] = useState(10);
    const [storage, setStorage] = useState('local');
    const [bridge, setBridge] = useState('vmbr0');
    const [onBoot, setOnBoot] = useState(true);
    const [bridges, setBridges] = useState<string[]>([]);
    const [storageList, setStorageList] = useState<string[]>([]);
    const [loadingBridges, setLoadingBridges] = useState(false);
    const [loadingStorage, setLoadingStorage] = useState(false);

    const [ciUser, setCiUser] = useState('root');
    const [ciPassword, setCiPassword] = useState('');
    const [backupLimit, setBackupLimit] = useState(5);
    const [backupRetentionMode, setBackupRetentionMode] = useState<'inherit' | 'hard_limit' | 'fifo_rolling'>(
        'inherit',
    );

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-vm-instances-create');

    const selectedTemplate = templates.find((tpl) => tpl.id === templateId) || null;
    const selectedNode = nodes.find((node) => node.id === nodeId) || null;
    const isLxcTemplate = selectedTemplate?.guest_type === 'lxc';
    const primaryNetwork = networks[0] ?? null;
    const wizardBlockedByInfra = infraGate.status === 'blocked';
    const wizardNavWaitingInfra = infraGate.status === 'loading';

    const refreshInfrastructureCheck = useCallback(async () => {
        setInfraGate({ status: 'loading' });
        try {
            const [locRes, nodeRes] = await Promise.all([
                axios.get('/api/admin/locations', { params: { type: 'vps', page: 1, limit: 1 } }),
                axios.get('/api/admin/vm-nodes', { params: { page: 1, limit: 1 } }),
            ]);
            const vpsLocations = Number(locRes.data?.data?.pagination?.total_records ?? 0);
            const vdsNodes = Number(nodeRes.data?.data?.pagination?.total_records ?? 0);
            if (vpsLocations > 0 && vdsNodes > 0) setInfraGate({ status: 'ready' });
            else setInfraGate({ status: 'blocked', vpsLocations, vdsNodes });
        } catch (e) {
            console.error('VDS infrastructure prerequisite check failed:', e);
            setInfraGate({ status: 'error' });
        }
    }, []);

    useEffect(() => {
        axios
            .get('/api/admin/vm-nodes', { params: { limit: 100 } })
            .then((res) => setNodes(res.data.data?.vm_nodes ?? []))
            .catch((error) => toast.error(getApiErrorMessage(error, t, 'admin.vmInstances.errors.fetch_failed')))
            .finally(() => setLoadingPlans(false));
        // Auto-placement: preselect the node recommended by the capacity overview.
        axios
            .get('/api/admin/vm-capacity')
            .then((res) => {
                const rec = res.data?.data?.recommended_node_id;
                if (typeof rec === 'number') {
                    setRecommendedNodeId(rec);
                    setNodeId((cur) => (cur > 0 ? cur : rec));
                }
            })
            .catch(() => {
                // Without capacity info the admin simply picks a node.
            });
    }, [t]);

    useEffect(() => {
        const timer = setTimeout(() => {
            void refreshInfrastructureCheck();
        }, 0);
        return () => clearTimeout(timer);
    }, [refreshInfrastructureCheck]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const loadNodeMeta = useCallback(
        async (opts?: { preserveSelections?: boolean }) => {
            if (nodeId <= 0) {
                setFreeIps([]);
                setTemplates([]);
                setBridges([]);
                setStorageList([]);
                setPveNodes([]);
                setPveNode('');
                return;
            }
            setLoadingMeta(true);
            try {
                const [ipsRes, tplRes, clusterRes] = await Promise.all([
                    axios.get(`/api/admin/vm-nodes/${nodeId}/free-ips`),
                    axios.get(`/api/admin/vm-nodes/${nodeId}/templates`),
                    axios.get(`/api/admin/vm-nodes/${nodeId}/cluster-nodes`),
                ]);
                const ips = (ipsRes.data.data?.free_ips ?? []) as FreeIp[];
                const tpls = (tplRes.data.data?.templates ?? []) as VmTemplate[];
                setFreeIps(ips); // refined once pveNode is known
                setTemplates(tpls);

                const preserve = opts?.preserveSelections === true;
                setNetworks((prev) => {
                    const head = prev[0];
                    const validHeadSelection = head?.vm_ip_id != null && ips.some((ip) => ip.id === head.vm_ip_id);
                    if (preserve && head && validHeadSelection) {
                        return prev;
                    }
                    return [{ key: 'net0', vm_ip_id: ips[0]?.id ?? null }];
                });

                if (!preserve) {
                    setTemplateId((prev) => (tpls.some((tpl) => tpl.id === prev) ? prev : 0));
                }

                const clusterNodes = clusterRes.data.data?.nodes ?? [];
                const sortedNodes = [...clusterNodes].sort((a, b) => (a.node || '').localeCompare(b.node || ''));
                setPveNodes(sortedNodes);
                setPveNode((prev) => (sortedNodes.some((n) => n.node === prev) ? prev : (sortedNodes[0]?.node ?? '')));
            } catch (error) {
                toast.error(getApiErrorMessage(error, t, 'admin.vmInstances.errors.fetch_failed'));
            } finally {
                setLoadingMeta(false);
            }
        },
        [nodeId, t],
    );

    useEffect(() => {
        if (nodeId > 0) setTemplateId(0);
        void loadNodeMeta();
    }, [nodeId, loadNodeMeta]);

    useEffect(() => {
        if (nodeId <= 0) return;
        let cancelled = false;
        (async () => {
            try {
                const { data } = await axios.get(`/api/admin/vm-nodes/${nodeId}/free-ips`, {
                    params: pveNode ? { pve_node: pveNode } : undefined,
                });
                if (cancelled) return;
                let ips = (data.data?.free_ips ?? []) as FreeIp[];
                if (isLxcTemplate) {
                    ips = ips.filter((ip) => (ip.assignment_mode ?? 'static') !== 'dhcp');
                }
                setFreeIps(ips);
                setNetworks((prev) =>
                    prev.map((row) =>
                        row.vm_ip_id != null && ips.some((ip) => ip.id === row.vm_ip_id)
                            ? row
                            : { ...row, vm_ip_id: null },
                    ),
                );
            } catch {
                if (!cancelled) setFreeIps([]);
            }
        })();
        return () => {
            cancelled = true;
        };
    }, [nodeId, pveNode, isLxcTemplate]);

    useEffect(() => {
        if (nodeId <= 0 || pveNode === '') {
            setBridges([]);
            setStorageList([]);
            return;
        }
        setLoadingBridges(true);
        setLoadingStorage(true);
        axios
            .get(`/api/admin/vm-nodes/${nodeId}/bridges`, { params: { pve_node: pveNode } })
            .then((res) => {
                const list = res.data.data?.bridges ?? [];
                setBridges(list);
                if (list.length > 0) {
                    setBridge((prev) => (list.includes(prev) ? prev : list[0]));
                }
            })
            .catch(() => {
                setBridges([]);
            })
            .finally(() => setLoadingBridges(false));
        axios
            .get(`/api/admin/vm-nodes/${nodeId}/storage`, { params: { pve_node: pveNode } })
            .then((res) => {
                const list = res.data.data?.storage ?? [];
                setStorageList(list);
                if (list.length > 0) {
                    setStorage((prev) => (list.includes(prev) ? prev : list[0]));
                }
            })
            .catch(() => {
                setStorageList([]);
            })
            .finally(() => setLoadingStorage(false));
    }, [nodeId, pveNode]);

    const fetchOwners = useCallback(async () => {
        try {
            const { data } = await axios.get('/api/admin/users', {
                params: {
                    search: ownerSearch,
                    page: ownerPagination.current_page,
                    limit: ownerPagination.per_page,
                },
            });
            setOwners(data.data?.users ?? []);
            if (data.data?.pagination) {
                setOwnerPagination((prev) => ({ ...prev, ...data.data.pagination }));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.vmInstances.errors.fetch_failed'));
        }
    }, [ownerSearch, ownerPagination.current_page, ownerPagination.per_page, t]);

    useEffect(() => {
        if (ownerModalOpen) {
            const timer = setTimeout(() => fetchOwners(), 300);
            return () => clearTimeout(timer);
        }
    }, [ownerModalOpen, ownerSearch, ownerPagination.current_page, fetchOwners]);

    const handlePrevious = () => setCurrentStep((s) => Math.max(1, s - 1));
    const handleNext = () => {
        if (wizardBlockedByInfra || wizardNavWaitingInfra) {
            if (wizardBlockedByInfra) {
                toast.error(t('admin.vmInstances.infrastructure_required_to_continue'));
            }
            return;
        }
        if (currentStep === 1) {
            if (nodeId <= 0) {
                toast.error(t('admin.vmInstances.select_node'));
                return;
            }
            if (!pveNode) {
                toast.error(t('admin.vmInstances.select_proxmox_node'));
                return;
            }
            if (templateId <= 0) {
                toast.error(t('admin.vmInstances.select_template'));
                return;
            }
        }
        if (currentStep === 2) {
            if (Object.values(sizeValidity).some((valid) => !valid)) {
                toast.error(t('common.sizeInput.invalid'));
                return;
            }
            if (primaryNetwork?.vm_ip_id == null) {
                toast.error(t('admin.vmInstances.select_ip'));
                return;
            }
            const selectedIps = networks.map((row) => row.vm_ip_id).filter((id): id is number => id != null);
            if (selectedIps.length !== networks.length || new Set(selectedIps).size !== selectedIps.length) {
                toast.error(t('admin.vmInstances.errors.network_ips_required'));
                return;
            }
            if (memory < 128 || cpus < 1 || cores < 1 || disk < 1) {
                toast.error(t('admin.vmInstances.errors.resources_invalid'));
                return;
            }
        }
        if (currentStep === 3) {
            if (!hostname.trim()) {
                toast.error(t('admin.vmInstances.errors.hostname_required'));
                return;
            }
            if (!isSystem && !selectedOwner) {
                toast.error(t('admin.vmInstances.errors.owner_required'));
                return;
            }
            if (!isLxcTemplate) {
                if (!ciUser.trim()) {
                    toast.error(t('admin.vmInstances.errors.ci_user_required'));
                    return;
                }
                if (!ciPassword.trim()) {
                    toast.error(t('admin.vmInstances.errors.ci_password_required'));
                    return;
                }
            }
        }

        setCurrentStep((s) => Math.min(totalSteps, s + 1));
    };

    const addNetworkRow = () => {
        const nextIndex =
            networks.length > 0
                ? Math.max(...networks.map((row) => parseInt(row.key.replace(/\D/g, ''), 10) || 0)) + 1
                : 0;

        setNetworks((prev) => [...prev, { key: `net${nextIndex}`, vm_ip_id: null }]);
    };

    const removeNetworkRow = (key: string) => {
        setNetworks((prev) => prev.filter((row) => row.key !== key));
    };

    const openIpPickerForRow = (rowKey: string, mode: 'browse' | 'create' = 'browse') => {
        setTargetNetworkKey(rowKey);
        setIpPickerInitialMode(mode);
        setIpPickerOpen(true);
    };

    const openOwnerPicker = () => {
        setOwnerSearch('');
        setOwnerPagination((pagination) => ({ ...pagination, current_page: 1 }));
        setOwnerModalOpen(true);
    };

    const choiceOptions: ChoiceOption[] =
        choicePicker === 'node'
            ? nodes.map((node) => ({
                  id: node.id,
                  name:
                      node.id === recommendedNodeId
                          ? `${node.name} ★ ${t('admin.vdsCapacity.recommended')}`
                          : node.name,
                  description: node.fqdn,
              }))
            : choicePicker === 'pveNode'
              ? pveNodes.map((node) => ({ id: node.node, name: node.node, description: node.status }))
              : choicePicker === 'storage'
                ? storageList.map((name) => ({ id: name, name }))
                : choicePicker === 'bridge'
                  ? bridges.map((name) => ({ id: name, name }))
                  : choicePicker === 'retention'
                    ? [
                          { id: 'inherit', name: t('admin.servers.form.backup_retention_inherit') },
                          { id: 'hard_limit', name: t('admin.servers.form.backup_retention_hard_limit') },
                          { id: 'fifo_rolling', name: t('admin.servers.form.backup_retention_fifo') },
                      ]
                    : [];
    const choiceTitle =
        choicePicker === 'node'
            ? t('admin.vmInstances.select_node')
            : choicePicker === 'pveNode'
              ? t('admin.vmInstances.proxmox_node')
              : choicePicker === 'storage'
                ? t('admin.vmInstances.storage')
                : choicePicker === 'bridge'
                  ? t('admin.vmInstances.bridge')
                  : t('admin.vmInstances.backups.retention_label_create');
    const choiceSelectedId =
        choicePicker === 'node'
            ? nodeId
            : choicePicker === 'pveNode'
              ? pveNode
              : choicePicker === 'storage'
                ? storage
                : choicePicker === 'bridge'
                  ? bridge
                  : backupRetentionMode;
    const selectChoice = (id: string | number) => {
        switch (choicePicker) {
            case 'node':
                setNodeId(Number(id));
                break;
            case 'pveNode':
                setPveNode(String(id));
                break;
            case 'storage':
                setStorage(String(id));
                break;
            case 'bridge':
                setBridge(String(id));
                break;
            case 'retention':
                setBackupRetentionMode(id as 'inherit' | 'hard_limit' | 'fifo_rolling');
                break;
        }
    };

    const canProceedStep1 = nodeId > 0 && pveNode !== '' && templateId > 0;
    const noFreeIpsAvailable = nodeId > 0 && !loadingMeta && freeIps.length === 0;
    const hostnameValid = hostname.trim().length > 0;
    const ownerSelected = isSystem || selectedOwner != null;
    const ciFieldsValid = isLxcTemplate || (ciUser.trim().length > 0 && ciPassword.trim().length > 0);
    const canCreate =
        currentStep === totalSteps &&
        canProceedStep1 &&
        hostnameValid &&
        ownerSelected &&
        ciFieldsValid &&
        primaryNetwork?.vm_ip_id != null &&
        memory >= 128 &&
        cpus >= 1 &&
        cores >= 1 &&
        disk >= 1 &&
        Object.values(sizeValidity).every(Boolean) &&
        networks.every((row) => row.vm_ip_id != null) &&
        new Set(networks.map((row) => row.vm_ip_id)).size === networks.length;
    const reviewGroups = [
        {
            step: 1,
            title: t('admin.vmInstances.wizard.step1_title'),
            icon: Server,
            items: [
                { label: t('admin.vmInstances.node'), value: selectedNode?.name },
                { label: t('admin.vmInstances.proxmox_node'), value: pveNode },
                { label: t('admin.vmInstances.template'), value: selectedTemplate?.name },
            ],
        },
        {
            step: 2,
            title: t('admin.vmInstances.wizard.step2_title'),
            icon: Cpu,
            items: [
                { label: t('admin.vmInstances.memory'), value: `${memory.toLocaleString()} MB` },
                { label: t('admin.vmInstances.cpus'), value: `${cpus} × ${cores} ${t('admin.vmInstances.cores')}` },
                { label: t('admin.vmInstances.disk'), value: `${disk.toLocaleString()} GB` },
                { label: t('admin.vmInstances.storage'), value: storage },
                { label: t('admin.vmInstances.bridge'), value: bridge },
                { label: t('admin.vmInstances.on_boot'), value: t(onBoot ? 'common.yes' : 'common.no') },
                {
                    label: t('admin.vmInstances.network'),
                    value: networks
                        .map((row) => freeIps.find((ip) => ip.id === row.vm_ip_id)?.ip)
                        .filter(Boolean)
                        .join(', '),
                },
                { label: t('admin.vmInstances.backups.limit_label_create'), value: String(backupLimit) },
                {
                    label: t('admin.vmInstances.backups.retention_label_create'),
                    value: t(
                        backupRetentionMode === 'hard_limit'
                            ? 'admin.servers.form.backup_retention_hard_limit'
                            : backupRetentionMode === 'fifo_rolling'
                              ? 'admin.servers.form.backup_retention_fifo'
                              : 'admin.servers.form.backup_retention_inherit',
                    ),
                },
            ],
        },
        {
            step: 3,
            title: t('admin.vmInstances.wizard.step3_title'),
            icon: UserCircle,
            items: [
                { label: t('admin.vmInstances.hostname'), value: hostname.trim() },
                {
                    label: t('admin.vmInstances.owner'),
                    value: isSystem ? t('admin.system_resources.badge') : selectedOwner?.username,
                },
                ...(!isLxcTemplate ? [{ label: t('admin.vmInstances.ci_user_label'), value: ciUser.trim() }] : []),
            ],
        },
    ];

    const handleFormSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        // Never create from form submit (e.g. Enter key). Create only via explicit Create button click.
    };

    const handleCreate = async () => {
        if (wizardBlockedByInfra || wizardNavWaitingInfra) {
            if (wizardBlockedByInfra) {
                toast.error(t('admin.vmInstances.infrastructure_required_to_continue'));
            }
            return;
        }
        if (currentStep !== totalSteps) return;
        if (Object.values(sizeValidity).some((valid) => !valid) || memory < 128 || disk < 1) {
            toast.error(t('common.sizeInput.invalid'));
            return;
        }
        if (!canProceedStep1) {
            toast.error(t('admin.vmInstances.select_node_template'));
            return;
        }
        if (templateId <= 0) {
            toast.error(t('admin.vmInstances.select_template'));
            return;
        }
        if (freeIps.length === 0) {
            toast.error(t('admin.vmInstances.no_free_ips'));
            return;
        }
        if (primaryNetwork?.vm_ip_id == null) {
            toast.error(t('admin.vmInstances.no_free_ips'));
            return;
        }
        if (!hostname.trim()) {
            toast.error(t('admin.vmInstances.errors.hostname_required'));
            return;
        }
        if (!isLxcTemplate) {
            if (!ciUser.trim()) {
                toast.error(t('admin.vmInstances.errors.ci_user_required'));
                return;
            }
            if (!ciPassword.trim()) {
                toast.error(t('admin.vmInstances.errors.ci_password_required'));
                return;
            }
        }
        if (!isSystem && !selectedOwner) {
            toast.error(t('admin.vmInstances.errors.owner_required'));
            return;
        }
        setSubmitting(true);
        setCreatingMessage(null);
        const toastId = toast.loading(t('admin.vmInstances.initiating_creation'));
        try {
            const payload: Record<string, unknown> = {
                vm_node_id: nodeId,
                template_id: templateId,
                memory,
                cpus,
                cores,
                disk,
                storage: storage || 'local',
                bridge: bridge || 'vmbr0',
                on_boot: onBoot,
                hostname: hostname.trim(),
                backup_limit: backupLimit,
                backup_retention_mode: backupRetentionMode === 'inherit' ? null : backupRetentionMode,
                vm_ip_id: primaryNetwork.vm_ip_id,
                pve_node: pveNode || undefined,
                networks: networks
                    .filter((row) => row.vm_ip_id != null)
                    .map((row) => ({ key: row.key, vm_ip_id: row.vm_ip_id })),
            };
            if (!isLxcTemplate) {
                payload.ci_user = ciUser.trim();
                payload.ci_password = ciPassword;
            }
            if (isSystem) {
                payload.is_system = true;
            } else if (selectedOwner?.uuid) {
                payload.user_uuid = selectedOwner.uuid;
            }

            const res = await axios.put('/api/admin/vm-instances', payload);
            const creationId = res.data?.data?.creation_id;

            if (res.status === 202 && creationId) {
                toast.loading(t('admin.vmInstances.creating_clone'), { id: toastId });
                setCreatingMessage(t('admin.vmInstances.creating_clone'));
                await pollCreationStatus(creationId, toastId);
                return;
            }

            toast.success(t('admin.vmInstances.create_success'), { id: toastId });
            router.push('/admin/vm-instances');
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'admin.vmInstances.errors.fetch_failed'), { id: toastId });
            setSubmitting(false);
            setCreatingMessage(null);
        }
    };

    const pollCreationStatus = async (creationId: string, toastId: string | number) => {
        const maxAttempts = 300;
        const intervalMs = 3000;
        for (let i = 0; i < maxAttempts; i++) {
            try {
                const res = await axios.get(`/api/admin/vm-instances/creation-status/${creationId}`);
                const status = res.data?.data?.status;
                const message = res.data?.data?.message;

                if (message) {
                    setCreatingMessage(message);
                    toast.loading(message, { id: toastId });
                }

                if (status === 'active' || status === 'completed') {
                    toast.success(t('admin.vmInstances.create_success'), {
                        id: toastId,
                    });
                    router.push('/admin/vm-instances');
                    return;
                }

                if (status === 'failed') {
                    const statusPayload = res.data?.data;
                    toast.error(
                        getApiErrorMessageFromPayload(
                            {
                                message:
                                    typeof statusPayload?.error === 'string'
                                        ? statusPayload.error
                                        : statusPayload?.message,
                                error_code:
                                    typeof statusPayload?.error_code === 'string' ? statusPayload.error_code : null,
                            },
                            t,
                            'common.error',
                        ),
                        { id: toastId },
                    );
                    setSubmitting(false);
                    setCreatingMessage(null);
                    return;
                }
            } catch (e) {
                console.error('Error polling creation status:', e);
            }
            await new Promise((r) => setTimeout(r, intervalMs));
        }
        toast.error(t('admin.vmInstances.creating_timeout'), { id: toastId });
        setSubmitting(false);
        setCreatingMessage(null);
    };

    return (
        <div className='mx-auto max-w-5xl pb-20'>
            <WidgetRenderer widgets={getWidgets('admin-vm-instances-create', 'top-of-page')} />

            <PageHeader
                title={t('admin.vmInstances.create')}
                description={t('admin.vmInstances.create_desc')}
                icon={Server}
                actions={
                    <Button variant='outline' onClick={() => router.push('/admin/vm-instances')}>
                        <X className='mr-2 h-4 w-4' />
                        {t('admin.servers.form.cancel') ?? t('common.cancel')}
                    </Button>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-vm-instances-create', 'after-header')} />

            {infraGate.status === 'blocked' && (
                <div className='fp-surface mt-6 rounded-xl border'>
                    <div className='flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between sm:gap-6'>
                        <div className='flex min-w-0 flex-1 gap-3'>
                            <div className='bg-primary/12 text-primary ring-primary/20 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ring-1'>
                                <AlertTriangle className='h-5 w-5' aria-hidden />
                            </div>
                            <div className='min-w-0 space-y-1'>
                                <p className='text-sm leading-snug font-semibold'>
                                    {t('admin.vmInstances.infrastructure_required')}
                                </p>
                                <p className='text-muted-foreground text-sm leading-relaxed'>
                                    {infraGate.vpsLocations === 0
                                        ? t('admin.vmInstances.create_vps_location_first')
                                        : t('admin.vmInstances.create_vds_node_first')}
                                </p>
                                <p className='text-muted-foreground/80 text-xs'>
                                    {t('admin.vmInstances.infrastructure_counts', {
                                        locations: infraGate.vpsLocations.toString(),
                                        nodes: infraGate.vdsNodes.toString(),
                                    })}
                                </p>
                            </div>
                        </div>
                        <div className='flex shrink-0 items-center justify-end gap-2 sm:justify-start'>
                            <Button
                                type='button'
                                variant='ghost'
                                size='icon'
                                className='text-muted-foreground hover:text-foreground h-10 w-10 rounded-xl'
                                title={t('admin.vmInstances.recheck_infrastructure')}
                                onClick={() => void refreshInfrastructureCheck()}
                            >
                                <RefreshCw className='h-4 w-4' />
                            </Button>
                            <Button asChild className='h-10 min-w-[8.5rem] rounded-xl px-5'>
                                <Link
                                    href={infraGate.vpsLocations === 0 ? '/admin/locations' : '/admin/vds-nodes/create'}
                                    className='inline-flex items-center justify-center gap-2'
                                >
                                    {infraGate.vpsLocations === 0 ? (
                                        <>
                                            <MapPin className='h-4 w-4 shrink-0' />
                                            {t('ui.admin.vmInstances.create.addVPSLocation')}
                                        </>
                                    ) : (
                                        <>
                                            <Server className='h-4 w-4 shrink-0' />
                                            {t('ui.admin.vmInstances.create.createNode')}
                                        </>
                                    )}
                                </Link>
                            </Button>
                        </div>
                    </div>
                </div>
            )}

            <div className='fp-surface mt-8 mb-12 rounded-xl border p-6'>
                <StepIndicator steps={wizardSteps} currentStep={currentStep} onStepClick={setCurrentStep} />
                {loadingPlans && (
                    <p className='text-muted-foreground mt-4 flex items-center gap-2 text-sm'>
                        <Loader2 className='h-4 w-4 animate-spin' />
                        {t('common.loading')}
                    </p>
                )}
            </div>

            <form onSubmit={handleFormSubmit} className='min-h-[400px]' data-fp-save-shortcut>
                {currentStep === 1 && (
                    <div className='space-y-8'>
                        <PageCard
                            title={t('admin.vmInstances.wizard.step1_title')}
                            icon={Settings}
                            className='animate-in fade-in-0 slide-in-from-right-4 duration-300'
                        >
                            <div className='space-y-6'>
                                <div className='space-y-3'>
                                    <Label className='flex items-center gap-1.5'>
                                        {t('admin.vmInstances.node')}
                                        <span className='font-bold text-red-500'>*</span>
                                    </Label>
                                    <PickerTrigger
                                        value={selectedNode?.name}
                                        detail={privacyMask.text(selectedNode?.fqdn)}
                                        placeholder={t('admin.vmInstances.select_node')}
                                        disabled={loadingPlans || nodes.length === 0}
                                        onClick={() => setChoicePicker('node')}
                                    />
                                    <p className='text-muted-foreground text-xs'>{t('admin.vmInstances.node_help')}</p>
                                </div>

                                {loadingMeta && (
                                    <p className='text-muted-foreground flex items-center gap-2 text-sm'>
                                        <Loader2 className='h-4 w-4 animate-spin' /> {t('common.loading')}
                                    </p>
                                )}

                                {nodeId > 0 && !loadingMeta && (
                                    <>
                                        <div className='space-y-3'>
                                            <Label className='flex items-center gap-1.5'>
                                                {t('admin.vmInstances.proxmox_node')}
                                                <span className='font-bold text-red-500'>*</span>
                                            </Label>
                                            <PickerTrigger
                                                value={pveNode}
                                                detail={pveNodes.find((node) => node.node === pveNode)?.status}
                                                placeholder={t('admin.vmInstances.proxmox_node')}
                                                disabled={pveNodes.length === 0}
                                                onClick={() => setChoicePicker('pveNode')}
                                            />
                                            <p className='text-muted-foreground text-xs'>
                                                {t('admin.vmInstances.proxmox_node_help')}
                                            </p>
                                        </div>
                                        <div className='space-y-3'>
                                            <Label className='flex items-center gap-1.5'>
                                                {t('admin.vmInstances.template')}
                                                <span className='font-bold text-red-500'>*</span>
                                            </Label>
                                            <div className='flex gap-2'>
                                                <div
                                                    role='button'
                                                    tabIndex={0}
                                                    onClick={() => setTemplatePickerOpen(true)}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter' || e.key === ' ') {
                                                            e.preventDefault();
                                                            setTemplatePickerOpen(true);
                                                        }
                                                    }}
                                                    className='bg-muted/30 border-border/50 focus-visible:ring-ring flex h-11 flex-1 cursor-pointer items-center rounded-xl border px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-offset-2'
                                                >
                                                    {selectedTemplate ? (
                                                        <div className='min-w-0'>
                                                            <div className='truncate font-medium'>
                                                                {selectedTemplate.name}
                                                            </div>
                                                            <div className='text-muted-foreground truncate font-mono text-xs'>
                                                                {t('ui.admin.vmInstances.create.vMID')}{' '}
                                                                {selectedTemplate.template_file ?? '-'} ·{' '}
                                                                {selectedTemplate.guest_type === 'lxc'
                                                                    ? 'LXC'
                                                                    : 'QEMU/KVM'}
                                                            </div>
                                                        </div>
                                                    ) : (
                                                        <span className='text-muted-foreground'>
                                                            {t('admin.vmInstances.select_template')}
                                                        </span>
                                                    )}
                                                </div>
                                                <Button
                                                    type='button'
                                                    size='icon'
                                                    onClick={() => setTemplatePickerOpen(true)}
                                                    className='h-11 w-11'
                                                >
                                                    <SearchIcon className='h-4 w-4' />
                                                </Button>
                                            </div>
                                            {templates.length === 0 && (
                                                <p className='text-muted-foreground text-xs'>
                                                    {t('admin.vmInstances.no_templates_qemu')}
                                                </p>
                                            )}
                                        </div>
                                        {noFreeIpsAvailable && (
                                            <div className='rounded-xl border border-amber-500/25 bg-amber-500/[0.06] p-4'>
                                                <p className='text-sm font-medium text-amber-700 dark:text-amber-300'>
                                                    {t('admin.vmInstances.no_free_ips')}
                                                </p>
                                                <p className='mt-1 text-xs text-amber-700/90 dark:text-amber-300/90'>
                                                    {t('admin.vmInstances.ip_pool_required')}
                                                </p>
                                                <Button
                                                    type='button'
                                                    variant='outline'
                                                    size='sm'
                                                    className='mt-3'
                                                    onClick={() => openIpPickerForRow('net0', 'create')}
                                                >
                                                    <Plus className='mr-2 h-4 w-4' />
                                                    {t('admin.vmInstances.create_ip_and_assign')}
                                                </Button>
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        </PageCard>
                    </div>
                )}

                {currentStep === 2 && (
                    <div className='space-y-8'>
                        <PageCard
                            title={t('admin.vmInstances.wizard.step2_title')}
                            icon={Database}
                            className='animate-in fade-in-0 slide-in-from-right-4 duration-300'
                        >
                            <p className='text-muted-foreground mb-6 text-sm'>
                                {t('admin.vmInstances.wizard.step2_subtitle')}
                            </p>
                            <div className='grid grid-cols-1 gap-6 sm:grid-cols-2'>
                                <div className='space-y-3'>
                                    <Label className='flex items-center gap-1.5'>
                                        <Database className='h-4 w-4' />
                                        {t('admin.vmInstances.memory')}
                                    </Label>
                                    <SizeInput
                                        value={memory}
                                        onValueChange={(value) => setMemory(Number(value))}
                                        unit='MB'
                                        ariaLabel={t('admin.vmInstances.memory')}
                                        min={128}
                                        onValidityChange={(valid) =>
                                            setSizeValidity((prev) => ({ ...prev, memory: valid }))
                                        }
                                    />
                                </div>
                                <div className='space-y-3'>
                                    <Label className='flex items-center gap-1.5'>
                                        <Cpu className='h-4 w-4' />
                                        {t('admin.vmInstances.cpus')}
                                    </Label>
                                    <Input
                                        type='number'
                                        min={1}
                                        value={cpus}
                                        onChange={(e) => setCpus(parseInt(e.target.value, 10) || 1)}
                                        className='bg-muted/30 h-11'
                                    />
                                </div>
                                <div className='space-y-3'>
                                    <Label>{t('admin.vmInstances.cores')}</Label>
                                    <Input
                                        type='number'
                                        min={1}
                                        value={cores}
                                        onChange={(e) => setCores(parseInt(e.target.value, 10) || 1)}
                                        className='bg-muted/30 h-11'
                                    />
                                </div>
                                <div className='space-y-3'>
                                    <Label className='flex items-center gap-1.5'>
                                        <HardDrive className='h-4 w-4' />
                                        {t('admin.vmInstances.disk')}
                                    </Label>
                                    <SizeInput
                                        value={disk}
                                        onValueChange={(value) => setDisk(Number(value))}
                                        unit='GB'
                                        ariaLabel={t('admin.vmInstances.disk')}
                                        min={1}
                                        onValidityChange={(valid) =>
                                            setSizeValidity((prev) => ({ ...prev, disk: valid }))
                                        }
                                    />
                                </div>
                                <div className='space-y-3'>
                                    <Label>{t('admin.vmInstances.storage')}</Label>
                                    {loadingStorage ? (
                                        <p className='text-muted-foreground flex items-center gap-2 py-2 text-sm'>
                                            <Loader2 className='h-4 w-4 animate-spin' /> {t('common.loading')}
                                        </p>
                                    ) : storageList.length > 0 ? (
                                        <PickerTrigger
                                            value={storage}
                                            placeholder={t('admin.vmInstances.storage')}
                                            onClick={() => setChoicePicker('storage')}
                                        />
                                    ) : (
                                        <Input
                                            value={storage}
                                            onChange={(e) => setStorage(e.target.value)}
                                            placeholder='local'
                                            className='bg-muted/30 h-11'
                                        />
                                    )}
                                </div>
                                <div className='space-y-3'>
                                    <Label>{t('admin.vmInstances.bridge')}</Label>
                                    {loadingBridges ? (
                                        <p className='text-muted-foreground flex items-center gap-2 py-2 text-sm'>
                                            <Loader2 className='h-4 w-4 animate-spin' /> {t('common.loading')}
                                        </p>
                                    ) : bridges.length > 0 ? (
                                        <PickerTrigger
                                            value={bridge}
                                            placeholder={t('admin.vmInstances.bridge')}
                                            onClick={() => setChoicePicker('bridge')}
                                        />
                                    ) : (
                                        <Input
                                            value={bridge}
                                            onChange={(e) => setBridge(e.target.value)}
                                            placeholder='vmbr0'
                                            className='bg-muted/30 h-11'
                                        />
                                    )}
                                </div>
                                <div className='space-y-3 sm:col-span-2'>
                                    <Label className='flex items-center gap-1.5'>
                                        <Network className='h-4 w-4' />
                                        {t('admin.vmInstances.network')}
                                    </Label>
                                    <p className='text-muted-foreground text-xs'>
                                        {isLxcTemplate
                                            ? t('admin.vmInstances.network_multi_hint')
                                            : t('admin.vmInstances.network_multi_qemu_hint')}
                                    </p>
                                    <div className='space-y-3'>
                                        {networks.map((row, index) => (
                                            <div
                                                key={row.key}
                                                className='border-border/50 bg-muted/20 flex flex-col gap-3 rounded-xl border p-4 sm:flex-row sm:items-center'
                                            >
                                                <div className='min-w-24'>
                                                    <div className='font-mono text-sm font-semibold'>{row.key}</div>
                                                    <div className='text-muted-foreground text-xs'>
                                                        {index === 0
                                                            ? t('admin.vmInstances.primary_ip')
                                                            : t('admin.vmInstances.secondary_ip')}
                                                    </div>
                                                </div>
                                                <div
                                                    role='button'
                                                    tabIndex={0}
                                                    onClick={() => openIpPickerForRow(row.key, 'browse')}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter' || e.key === ' ') {
                                                            e.preventDefault();
                                                            openIpPickerForRow(row.key, 'browse');
                                                        }
                                                    }}
                                                    className='bg-muted/30 border-border/50 focus-visible:ring-ring flex h-11 flex-1 cursor-pointer items-center rounded-xl border px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-offset-2'
                                                >
                                                    {row.vm_ip_id != null ? (
                                                        <div className='min-w-0'>
                                                            <div className='flex flex-wrap items-center gap-2'>
                                                                <span className='truncate font-mono font-medium'>
                                                                    {freeIps.find((ip) => ip.id === row.vm_ip_id)?.ip ||
                                                                        t('admin.vmInstances.select_ip')}
                                                                </span>
                                                                {(() => {
                                                                    const selected = freeIps.find(
                                                                        (ip) => ip.id === row.vm_ip_id,
                                                                    );
                                                                    if (!selected) return null;
                                                                    return (
                                                                        <>
                                                                            <span className='text-muted-foreground text-[10px] uppercase'>
                                                                                {(selected.address_scope ??
                                                                                    'public') === 'private'
                                                                                    ? t(
                                                                                          'admin.vdsNodes.ips.scope_private',
                                                                                      )
                                                                                    : t(
                                                                                          'admin.vdsNodes.ips.scope_public',
                                                                                      )}
                                                                            </span>
                                                                            <span className='text-muted-foreground text-[10px] uppercase'>
                                                                                {(selected.assignment_mode ??
                                                                                    'static') === 'dhcp'
                                                                                    ? t('admin.vdsNodes.ips.mode_dhcp')
                                                                                    : t(
                                                                                          'admin.vdsNodes.ips.mode_static',
                                                                                      )}
                                                                            </span>
                                                                        </>
                                                                    );
                                                                })()}
                                                            </div>
                                                            <div className='text-muted-foreground font-mono text-xs'>
                                                                {(() => {
                                                                    const selected = freeIps.find(
                                                                        (ip) => ip.id === row.vm_ip_id,
                                                                    );
                                                                    if (!selected) return '';
                                                                    return `${selected.cidr !== null ? `/${selected.cidr}` : t('ui.admin.vmInstances.create.noCIDR')} · ${selected.gateway || t('ui.admin.vmInstances.create.noGateway')}`;
                                                                })()}
                                                            </div>
                                                        </div>
                                                    ) : (
                                                        <span className='text-muted-foreground'>
                                                            {t('admin.vmInstances.select_ip')}
                                                        </span>
                                                    )}
                                                </div>
                                                <Button
                                                    type='button'
                                                    variant='ghost'
                                                    size='icon'
                                                    onClick={() => openIpPickerForRow(row.key, 'create')}
                                                    title={t('admin.vmInstances.create_ip_and_assign')}
                                                    className='self-end sm:self-auto'
                                                >
                                                    <Plus className='h-4 w-4' />
                                                </Button>
                                                <Button
                                                    type='button'
                                                    variant='ghost'
                                                    size='icon'
                                                    onClick={() => openIpPickerForRow(row.key, 'browse')}
                                                    title={t('admin.vmInstances.select_ip')}
                                                    className='self-end sm:self-auto'
                                                >
                                                    <SearchIcon className='h-4 w-4' />
                                                </Button>
                                                <Button
                                                    type='button'
                                                    variant='ghost'
                                                    size='icon'
                                                    disabled={index === 0}
                                                    onClick={() => removeNetworkRow(row.key)}
                                                    className='self-end sm:self-auto'
                                                >
                                                    <X className='h-4 w-4' />
                                                </Button>
                                            </div>
                                        ))}
                                    </div>
                                    <div className='flex items-center justify-between gap-3'>
                                        <p className='text-muted-foreground text-xs'>
                                            {t('admin.vmInstances.ip_help')}
                                        </p>
                                        <div className='flex items-center gap-2'>
                                            <Button
                                                type='button'
                                                variant='outline'
                                                size='sm'
                                                onClick={() => openIpPickerForRow(networks[0]?.key || 'net0', 'create')}
                                            >
                                                <Plus className='mr-2 h-4 w-4' />
                                                {t('ui.admin.vmInstances.create.createIP')}
                                            </Button>
                                            <Button type='button' variant='outline' size='sm' onClick={addNetworkRow}>
                                                <Plus className='mr-2 h-4 w-4' />
                                                {t('admin.vmInstances.add_ip')}
                                            </Button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <SettingToggleCard
                                className='mt-6'
                                title={t('admin.vmInstances.on_boot')}
                                checked={onBoot}
                                onCheckedChange={setOnBoot}
                            />
                            <div className='mt-6 grid grid-cols-1 gap-6 sm:grid-cols-2'>
                                <div className='space-y-3'>
                                    <Label className='flex items-center gap-1.5'>
                                        <Database className='h-4 w-4' />
                                        {t('admin.vmInstances.backups.limit_label_create')}
                                    </Label>
                                    <Input
                                        type='number'
                                        min={0}
                                        max={100}
                                        value={backupLimit}
                                        onChange={(e) =>
                                            setBackupLimit(
                                                Math.max(0, Math.min(100, parseInt(e.target.value, 10) || 0)),
                                            )
                                        }
                                        className='bg-muted/30 h-11'
                                    />
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.vmInstances.backups.limit_help')}
                                    </p>
                                </div>
                                <div className='space-y-3'>
                                    <Label>{t('admin.vmInstances.backups.retention_label_create')}</Label>
                                    <PickerTrigger
                                        value={t(
                                            backupRetentionMode === 'hard_limit'
                                                ? 'admin.servers.form.backup_retention_hard_limit'
                                                : backupRetentionMode === 'fifo_rolling'
                                                  ? 'admin.servers.form.backup_retention_fifo'
                                                  : 'admin.servers.form.backup_retention_inherit',
                                        )}
                                        placeholder={t('admin.vmInstances.backups.retention_label_create')}
                                        onClick={() => setChoicePicker('retention')}
                                    />
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.vmInstances.backups.retention_help_create')}
                                    </p>
                                </div>
                            </div>
                        </PageCard>
                    </div>
                )}

                {currentStep === 3 && (
                    <div className='space-y-8'>
                        <PageCard
                            title={t('admin.vmInstances.wizard.step3_title')}
                            icon={UserCircle}
                            className='animate-in fade-in-0 slide-in-from-right-4 duration-300'
                        >
                            <p className='text-muted-foreground mb-6 text-sm'>
                                {t('admin.vmInstances.wizard.step3_subtitle')}
                            </p>
                            <div className='space-y-6'>
                                <div className='space-y-3'>
                                    <Label className='flex items-center gap-1.5'>
                                        {t('admin.vmInstances.hostname')}
                                        <span className='font-bold text-red-500'>*</span>
                                    </Label>
                                    <Input
                                        value={hostname}
                                        onChange={(e) => setHostname(e.target.value)}
                                        placeholder='e.g. my-vm or web-01'
                                        className='bg-muted/30 h-11'
                                    />
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.vmInstances.hostname_help')}
                                    </p>
                                </div>

                                {!isLxcTemplate && (
                                    <div className='grid grid-cols-1 gap-6 sm:grid-cols-2'>
                                        <div className='space-y-3'>
                                            <Label className='flex items-center gap-1.5'>
                                                {t('admin.vmInstances.ci_user_label')}
                                                <span className='font-bold text-red-500'>*</span>
                                            </Label>
                                            <Input
                                                value={ciUser}
                                                onChange={(e) => setCiUser(e.target.value)}
                                                placeholder='root'
                                                className='bg-muted/30 h-11'
                                            />
                                            <p className='text-muted-foreground text-xs'>
                                                {t('admin.vmInstances.ci_user_help')}
                                            </p>
                                        </div>
                                        <div className='space-y-3'>
                                            <Label className='flex items-center gap-1.5'>
                                                {t('admin.vmInstances.ci_password_label')}
                                                <span className='font-bold text-red-500'>*</span>
                                            </Label>
                                            <Input
                                                type='password'
                                                value={ciPassword}
                                                onChange={(e) => setCiPassword(e.target.value)}
                                                placeholder={t('ui.admin.vmInstances.create.strongPasswordForVMLogin')}
                                                className='bg-muted/30 h-11'
                                            />
                                            <p className='text-muted-foreground text-xs'>
                                                {t('admin.vmInstances.ci_password_help')}
                                            </p>
                                        </div>
                                    </div>
                                )}

                                <SettingToggleCard
                                    title={t('admin.system_resources.vm_toggle')}
                                    description={t('admin.system_resources.vm_toggle_help')}
                                    checked={isSystem}
                                    onCheckedChange={setIsSystem}
                                />

                                {!isSystem && (
                                    <div className='space-y-3'>
                                        <Label className='flex items-center gap-1.5'>
                                            {t('admin.vmInstances.owner')}
                                            <span className='font-bold text-red-500'>*</span>
                                        </Label>
                                        <div className='flex gap-2'>
                                            <PickerTrigger
                                                value={selectedOwner?.username}
                                                detail={privacyMask.text(selectedOwner?.email)}
                                                placeholder={t('admin.vmInstances.select_owner')}
                                                onClick={openOwnerPicker}
                                            />
                                            {selectedOwner && (
                                                <Button
                                                    type='button'
                                                    size='icon'
                                                    variant='ghost'
                                                    onClick={() => setSelectedOwner(null)}
                                                    className='h-11 w-11'
                                                    title={t('admin.vmInstances.clear_owner')}
                                                >
                                                    ×
                                                </Button>
                                            )}
                                        </div>
                                        <p className='text-muted-foreground text-xs'>
                                            {t('admin.vmInstances.owner_help')}
                                        </p>
                                    </div>
                                )}
                            </div>
                        </PageCard>
                    </div>
                )}

                {currentStep === 4 && (
                    <PageCard
                        title={t('admin.vmInstances.wizard.step4_title')}
                        icon={ClipboardCheck}
                        className='animate-in fade-in-0 slide-in-from-right-4 duration-300'
                    >
                        <div className='space-y-6'>
                            {reviewGroups.map((group) => {
                                const Icon = group.icon;
                                return (
                                    <section
                                        key={group.step}
                                        className='border-border/50 bg-muted/15 rounded-xl border p-5'
                                    >
                                        <div className='mb-4 flex items-center justify-between gap-3'>
                                            <h3 className='flex items-center gap-2 text-base font-semibold'>
                                                <Icon className='text-primary h-5 w-5' />
                                                {group.title}
                                            </h3>
                                            <Button
                                                type='button'
                                                variant='ghost'
                                                size='sm'
                                                onClick={() => setCurrentStep(group.step)}
                                            >
                                                {t('common.edit')}
                                            </Button>
                                        </div>
                                        <dl className='grid gap-4 sm:grid-cols-2'>
                                            {group.items.map((item) => (
                                                <div key={item.label} className='min-w-0'>
                                                    <dt className='text-muted-foreground text-xs font-medium'>
                                                        {item.label}
                                                    </dt>
                                                    <dd
                                                        className='mt-1 truncate text-sm font-semibold'
                                                        title={item.value || undefined}
                                                    >
                                                        {item.value || '-'}
                                                    </dd>
                                                </div>
                                            ))}
                                        </dl>
                                    </section>
                                );
                            })}
                        </div>
                    </PageCard>
                )}

                {(creatingMessage ?? null) && (
                    <p className='text-muted-foreground mt-4 flex items-center gap-2 text-sm'>
                        <Loader2 className='h-4 w-4 animate-spin' /> {creatingMessage}
                    </p>
                )}

                <div className='fp-surface mt-8 flex items-center justify-between rounded-xl border p-6'>
                    <Button
                        type='button'
                        variant='outline'
                        onClick={handlePrevious}
                        disabled={currentStep === 1}
                        className='gap-2'
                    >
                        <ChevronLeft className='h-4 w-4' />
                        {t('admin.servers.form.wizard.previous') ?? t('common.previous')}
                    </Button>

                    <span className='text-muted-foreground text-sm'>
                        {t('admin.servers.form.wizard.step', {
                            current: String(currentStep),
                            total: String(totalSteps),
                        }) ?? `Step ${currentStep} of ${totalSteps}`}
                    </span>

                    {currentStep < totalSteps ? (
                        <Button
                            type='button'
                            onClick={handleNext}
                            disabled={wizardBlockedByInfra || wizardNavWaitingInfra}
                            className='gap-2'
                        >
                            {t('admin.servers.form.wizard.next') ?? t('common.next')}
                            <ChevronRight className='h-4 w-4' />
                        </Button>
                    ) : (
                        <Button
                            type='button'
                            onClick={handleCreate}
                            disabled={!canCreate || submitting || wizardBlockedByInfra || wizardNavWaitingInfra}
                            loading={submitting}
                            className='gap-2'
                            data-fp-save-shortcut
                        >
                            {submitting ? (
                                <>{t('admin.vmInstances.creating_clone')}</>
                            ) : (
                                <>
                                    <Plus className='h-4 w-4' />
                                    {t('admin.vmInstances.create')}
                                </>
                            )}
                        </Button>
                    )}
                </div>
            </form>

            {nodeId > 0 && (
                <VmTemplatePickerSheet
                    open={templatePickerOpen}
                    onOpenChange={setTemplatePickerOpen}
                    nodeId={nodeId}
                    templates={templates}
                    selectedTemplateId={templateId}
                    onSelectTemplate={setTemplateId}
                    onTemplateCreated={(created) => {
                        setTemplates((prev) => [created, ...prev.filter((t) => t.id !== created.id)]);
                        setTemplateId(created.id);
                        setTemplatePickerOpen(false);
                    }}
                />
            )}

            {nodeId > 0 && (
                <VmIpPickerSheet
                    open={ipPickerOpen}
                    onOpenChange={setIpPickerOpen}
                    nodeId={nodeId}
                    ips={freeIps}
                    selectedIpId={networks.find((r) => r.key === targetNetworkKey)?.vm_ip_id ?? null}
                    initialMode={ipPickerInitialMode}
                    onSelectIp={(ipId) =>
                        setNetworks((prev) => {
                            if (prev.length === 0) return [{ key: 'net0', vm_ip_id: ipId }];
                            return prev.map((row) => (row.key === targetNetworkKey ? { ...row, vm_ip_id: ipId } : row));
                        })
                    }
                    onIpCreated={(created) => {
                        setFreeIps((prev) => {
                            if (prev.some((i) => i.id === created.id)) return prev;
                            return [created, ...prev];
                        });
                        setNetworks((prev) => {
                            if (prev.length === 0) return [{ key: 'net0', vm_ip_id: created.id }];
                            return prev.map((row) =>
                                row.key === targetNetworkKey ? { ...row, vm_ip_id: created.id } : row,
                            );
                        });
                        setIpPickerOpen(false);
                    }}
                    onIpsCreated={(createdList) => {
                        if (createdList.length === 0) return;
                        setFreeIps((prev) => {
                            const map = new Map(prev.map((i) => [i.id, i]));
                            createdList.forEach((c) => map.set(c.id, c));
                            return Array.from(map.values());
                        });
                        const first = createdList[0];
                        setNetworks((prev) => {
                            if (prev.length === 0) return [{ key: 'net0', vm_ip_id: first.id }];
                            return prev.map((row) =>
                                row.key === targetNetworkKey ? { ...row, vm_ip_id: first.id } : row,
                            );
                        });
                        setIpPickerOpen(false);
                    }}
                />
            )}

            <ChoicePickerSheet
                open={choicePicker !== null}
                onOpenChange={(open) => {
                    if (!open) setChoicePicker(null);
                }}
                title={choiceTitle}
                options={choiceOptions}
                selectedId={choiceSelectedId}
                onSelect={selectChoice}
            />

            <OwnerPickerSheet
                open={ownerModalOpen}
                onOpenChange={setOwnerModalOpen}
                owners={owners}
                ownerSearch={ownerSearch}
                setOwnerSearch={(value) => {
                    setOwnerSearch(value);
                    setOwnerPagination((pagination) => ({ ...pagination, current_page: 1 }));
                }}
                ownerPagination={ownerPagination}
                setOwnerPagination={setOwnerPagination}
                fetchOwners={fetchOwners}
                onSelectOwner={(owner) => {
                    setSelectedOwner(owner);
                    setOwnerModalOpen(false);
                }}
            />

            <WidgetRenderer widgets={getWidgets('admin-vm-instances-create', 'bottom-of-page')} />
        </div>
    );
}
