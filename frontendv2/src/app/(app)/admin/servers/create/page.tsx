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

import { useState, useEffect, useCallback, useRef } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription } from '@/components/ui/sheet';
import { StepIndicator } from '@/components/ui/step-indicator';
import { toast } from 'sonner';
import {
    Server,
    X,
    ChevronRight,
    ChevronLeft,
    Plus,
    Search as SearchIcon,
    Loader2,
    AlertTriangle,
    RefreshCw,
    MapPin,
    Sparkles,
    FastForward,
    ArchiveRestore,
} from 'lucide-react';
import {
    ServerFormData,
    SelectedEntities,
    Spell,
    SpellVariable,
    User,
    Location,
    Node,
    Allocation,
    Realm,
    WizardStep,
} from './types';
import { resolveSpellDefaultDockerImage } from '@/lib/spellDockerImages';
import { SERVER_RESOURCE_LIMITS, validateServerResourceLimits } from '@/lib/server-utils';
import { Step1CoreDetails } from './Step1CoreDetails';
import { Step2Allocation } from './Step2Allocation';
import { Step3Application } from './Step3Application';
import { Step4Resources } from './Step4Resources';
import { Step5FeatureLimits } from './Step5FeatureLimits';
import { Step6Review } from './Step6Review';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { AllocationPickerSheet } from '@/components/admin/AllocationPickerSheet';
import { RealmPickerSheet } from '@/components/admin/RealmPickerSheet';
import { SpellPickerSheet } from '@/components/admin/SpellPickerSheet';
import { OwnerPickerSheet } from '@/components/admin/OwnerPickerSheet';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { useUnsavedChangesGuard } from '@/hooks/useUnsavedChangesGuard';
import { Sensitive } from '@/components/common/Sensitive';
import { ListPagination } from '@/components/featherui/ListPagination';
import { CheckboxField } from '@/components/ui/checkbox';
import {
    type BackupPrefill,
    type FromBackupInfo,
    applyBackupPrefill,
    backupWarningLabel,
} from '@/components/admin/server-backups/fromBackup';

const initialFormData: ServerFormData = {
    name: '',
    description: '',
    ownerId: null,
    isSystem: false,
    skipScripts: false,
    showOnStatus: true,
    autoStart: false,
    autoStartDelay: 0,
    locationId: null,
    autoNode: false,
    nodeId: null,
    allocationId: null,
    realmId: null,
    spellId: null,
    dockerImage: '',
    startup: '',
    memory: 1024,
    swap: 0,
    disk: 5120,
    cpu: 0,
    io: 500,
    oomKiller: true,
    threads: '',
    memoryUnlimited: false,
    swapType: 'disabled',
    diskUnlimited: false,
    cpuUnlimited: true,
    databaseLimit: 0,
    allocationLimit: 1,
    backupLimit: 0,
    spellVariables: {},
};

type AutoFillKey = 'location' | 'node' | 'allocation' | 'realm' | 'spell';
const AUTO_FILL_STEP: Record<AutoFillKey, number> = { location: 2, node: 2, allocation: 2, realm: 3, spell: 3 };

const initialSelectedEntities: SelectedEntities = {
    owner: null,
    location: null,
    node: null,
    allocation: null,
    realm: null,
    spell: null,
};

export default function CreateServerPage() {
    const { t } = useTranslation();
    const router = useRouter();

    const [currentStep, setCurrentStep] = useState(1);
    const [autoNodeEnabled, setAutoNodeEnabled] = useState(true);
    const totalSteps = 6;

    const [formData, setFormData] = useState<ServerFormData>(initialFormData);
    const [sizeValidity, setSizeValidity] = useState({ memory: true, swap: true, disk: true });
    // Choices filled in automatically (only option / first free allocation), shown as a note on the step.
    const [autoFilled, setAutoFilled] = useState<AutoFillKey[]>([]);
    const markAutoFilled = useCallback(
        (key: AutoFillKey) => setAutoFilled((prev) => (prev.includes(key) ? prev : [...prev, key])),
        [],
    );
    const [selectedEntities, setSelectedEntities] = useState<SelectedEntities>(initialSelectedEntities);

    const [spellDetails, setSpellDetails] = useState<Spell | null>(null);
    const [spellVariablesData, setSpellVariablesData] = useState<SpellVariable[]>([]);

    // Creating the server from a backup (?from_backup=<uuid>): settings are prefilled from the
    // backup and its files are restored once the node set the server up.
    const [fromBackup, setFromBackup] = useState<FromBackupInfo | null>(null);
    const [fromBackupLoading, setFromBackupLoading] = useState(false);
    const [restoreStartOnCompletion, setRestoreStartOnCompletion] = useState(true);
    // Startup, image and variables of the backup, applied once the spell details are loaded.
    const pendingSpellPrefill = useRef<BackupPrefill | null>(null);

    const [ownerModalOpen, setOwnerModalOpen] = useState(false);
    const [locationModalOpen, setLocationModalOpen] = useState(false);
    const [nodeModalOpen, setNodeModalOpen] = useState(false);
    const [allocationModalOpen, setAllocationModalOpen] = useState(false);
    const [realmModalOpen, setRealmModalOpen] = useState(false);
    const [spellModalOpen, setSpellModalOpen] = useState(false);

    const [owners, setOwners] = useState<User[]>([]);
    const [locations, setLocations] = useState<Location[]>([]);
    const [nodes, setNodes] = useState<Node[]>([]);
    const [allocations, setAllocations] = useState<Allocation[]>([]);
    const [realms, setRealms] = useState<Realm[]>([]);
    const [spells, setSpells] = useState<Spell[]>([]);

    const [ownerSearch, setOwnerSearch] = useState('');
    const [locationSearch, setLocationSearch] = useState('');
    const [nodeSearch, setNodeSearch] = useState('');
    const [allocationSearch, setAllocationSearch] = useState('');
    const [realmSearch, setRealmSearch] = useState('');
    const [spellSearch, setSpellSearch] = useState('');

    const [debouncedOwnerSearch, setDebouncedOwnerSearch] = useState('');
    const [debouncedLocationSearch, setDebouncedLocationSearch] = useState('');
    const [debouncedNodeSearch, setDebouncedNodeSearch] = useState('');
    const [debouncedAllocationSearch, setDebouncedAllocationSearch] = useState('');
    const [debouncedRealmSearch, setDebouncedRealmSearch] = useState('');
    const [debouncedSpellSearch, setDebouncedSpellSearch] = useState('');

    const [ownerPagination, setOwnerPagination] = useState({
        current_page: 1,
        per_page: 10,
        total_records: 0,
        total_pages: 0,
        has_next: false,
        has_prev: false,
    });
    const [locationPagination, setLocationPagination] = useState({
        current_page: 1,
        per_page: 10,
        total_records: 0,
        total_pages: 0,
        has_next: false,
        has_prev: false,
    });
    const [nodePagination, setNodePagination] = useState({
        current_page: 1,
        per_page: 10,
        total_records: 0,
        total_pages: 0,
        has_next: false,
        has_prev: false,
    });
    const [allocationPagination, setAllocationPagination] = useState({
        current_page: 1,
        per_page: 20,
        total_records: 0,
        total_pages: 0,
        has_next: false,
        has_prev: false,
    });
    const [realmPagination, setRealmPagination] = useState({
        current_page: 1,
        per_page: 10,
        total_records: 0,
        total_pages: 0,
        has_next: false,
        has_prev: false,
    });
    const [spellPagination, setSpellPagination] = useState({
        current_page: 1,
        per_page: 10,
        total_records: 0,
        total_pages: 0,
        has_next: false,
        has_prev: false,
    });

    const [submitting, setSubmitting] = useState(false);
    // Multi-step wizard: no save bar (creating needs the last step), only the leave-page warning.
    // showOnStatus is ignored because it is filled from the panel settings on load.
    const { dirty: unsaved } = useFormBaseline({ ...formData, showOnStatus: undefined }, { trackFromStart: true });
    useUnsavedChangesGuard(unsaved && !submitting, t('common.unsavedChanges.leaveConfirm'));

    type InfraGate =
        | { status: 'loading' }
        | { status: 'ready' }
        | { status: 'blocked'; gameLocations: number; nodes: number }
        | { status: 'error' };

    const [infraGate, setInfraGate] = useState<InfraGate>({ status: 'loading' });

    const refreshInfrastructureCheck = useCallback(async () => {
        setInfraGate({ status: 'loading' });
        try {
            const [locRes, nodeRes] = await Promise.all([
                axios.get('/api/admin/locations', { params: { type: 'game', page: 1, limit: 1 } }),
                axios.get('/api/admin/nodes', { params: { page: 1, limit: 1 } }),
            ]);
            const gameLocations = Number(locRes.data?.data?.pagination?.total_records ?? 0);
            const nodes = Number(nodeRes.data?.data?.pagination?.total_records ?? 0);
            if (gameLocations > 0 && nodes > 0) {
                setInfraGate({ status: 'ready' });
            } else {
                setInfraGate({ status: 'blocked', gameLocations, nodes });
            }
        } catch (e) {
            console.error('Infrastructure prerequisite check failed:', e);
            setInfraGate({ status: 'error' });
        }
    }, []);

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-servers-create');

    useEffect(() => {
        void refreshInfrastructureCheck();
    }, [refreshInfrastructureCheck]);

    useEffect(() => {
        let cancelled = false;
        (async () => {
            try {
                const { data } = await axios.get('/api/admin/settings');
                const settings = data?.data?.settings;
                const readSetting = (key: string): unknown => settings?.[key]?.value ?? settings?.[key];
                const value = readSetting('status_page_servers_visible_by_default');
                if (!cancelled && value !== undefined && value !== null) {
                    setFormData((prev) => ({
                        ...prev,
                        showOnStatus: String(value) === 'true' || value === true || value === 1,
                    }));
                }
                // Automatic node selection defaults to on in the panel settings (and can be made the default).
                const autoEnabled = String(readSetting('server_auto_node_enabled') ?? 'true') === 'true';
                const autoDefault = String(readSetting('server_auto_node_default') ?? 'false') === 'true';
                if (!cancelled) {
                    setAutoNodeEnabled(autoEnabled);
                    if (autoEnabled && autoDefault) {
                        setFormData((prev) => (prev.nodeId ? prev : { ...prev, autoNode: true }));
                    } else if (!autoEnabled) {
                        // Turned off in settings: drop an automatic choice made before the settings arrived.
                        setFormData((prev) => (prev.autoNode ? { ...prev, autoNode: false } : prev));
                    }
                }
            } catch {
                // Keep the form default (true) if settings cannot be loaded
            }
        })();
        return () => {
            cancelled = true;
        };
    }, []);

    useEffect(() => {
        const uuid = new URLSearchParams(window.location.search).get('from_backup');
        if (!uuid) return;
        let cancelled = false;
        setFromBackupLoading(true);
        (async () => {
            try {
                const { data } = await axios.get(`/api/admin/server-backups/${encodeURIComponent(uuid)}`);
                if (cancelled) return;
                const info: FromBackupInfo = {
                    backup: data.data.backup,
                    allowedNodes: data.data.allowed_nodes ?? null,
                    owner: data.data.owner ?? null,
                    source: data.data.settings?.source ?? 'none',
                    warnings: data.data.settings?.warnings ?? [],
                    prefill: data.data.settings?.prefill ?? null,
                };
                setFromBackup(info);
                const prefill = info.prefill;
                if (prefill?.spell_id) {
                    pendingSpellPrefill.current = prefill;
                }
                setFormData((prev) => applyBackupPrefill(prev, info));
                if (info.owner) {
                    setSelectedEntities((prev) => ({ ...prev, owner: info.owner }));
                }

                // Names for the prefilled realm, spell and (single allowed) node.
                const [realmRes, spellRes, nodeRes] = await Promise.all([
                    prefill?.realms_id ? axios.get(`/api/admin/realms/${prefill.realms_id}`).catch(() => null) : null,
                    prefill?.spell_id ? axios.get(`/api/admin/spells/${prefill.spell_id}`).catch(() => null) : null,
                    info.allowedNodes?.length === 1
                        ? axios.get(`/api/admin/nodes/${info.allowedNodes[0].id}`).catch(() => null)
                        : null,
                ]);
                if (cancelled) return;
                const realm: Realm | null = realmRes?.data?.data?.realm ?? null;
                const spell: Spell | null = spellRes?.data?.data?.spell ?? null;
                const node = nodeRes?.data?.data?.node ?? null;
                setSelectedEntities((prev) => ({
                    ...prev,
                    realm: realm ? { id: realm.id, name: realm.name } : prev.realm,
                    spell: spell ?? prev.spell,
                    node: node ? { id: node.id, name: node.name, fqdn: node.fqdn } : prev.node,
                }));
                if (node?.location_id) {
                    const locationRes = await axios.get(`/api/admin/locations/${node.location_id}`).catch(() => null);
                    const location: Location | null = locationRes?.data?.data?.location ?? null;
                    if (cancelled) return;
                    setSelectedEntities((prev) => ({
                        ...prev,
                        location: location ? { id: location.id, name: location.name } : prev.location,
                    }));
                    setFormData((prev) => ({
                        ...prev,
                        locationId: Number(node.location_id),
                        nodeId: Number(node.id),
                        allocationId: null,
                        autoNode: false,
                    }));
                }
            } catch (error) {
                if (!cancelled) {
                    toast.error(getApiErrorMessage(error, t, 'admin.serverBackups.loadFailed'));
                }
            } finally {
                if (!cancelled) setFromBackupLoading(false);
            }
        })();
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const wizardBlockedByInfra = infraGate.status === 'blocked';
    const wizardNavWaitingInfra = infraGate.status === 'loading';

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const wizardSteps: WizardStep[] = [
        { title: t('admin.servers.form.wizard.step1_title'), subtitle: t('admin.servers.form.wizard.step1_subtitle') },
        { title: t('admin.servers.form.wizard.step2_title'), subtitle: t('admin.servers.form.wizard.step2_subtitle') },
        { title: t('admin.servers.form.wizard.step3_title'), subtitle: t('admin.servers.form.wizard.step3_subtitle') },
        { title: t('admin.servers.form.wizard.step4_title'), subtitle: t('admin.servers.form.wizard.step4_subtitle') },
        { title: t('admin.servers.form.wizard.step5_title'), subtitle: t('admin.servers.form.wizard.step5_subtitle') },
        { title: t('admin.servers.form.wizard.step6_title'), subtitle: t('admin.servers.form.wizard.step6_subtitle') },
    ];

    useEffect(() => {
        if (!formData.spellId) {
            setSpellDetails(null);
            setSpellVariablesData([]);
            setFormData((prev) => ({ ...prev, startup: '', dockerImage: '', spellVariables: {} }));
            return;
        }

        const fetchSpellDetails = async () => {
            try {
                const [spellRes, variablesRes] = await Promise.all([
                    axios.get(`/api/admin/spells/${formData.spellId}`),
                    axios.get(`/api/admin/spells/${formData.spellId}/variables`),
                ]);

                if (spellRes.data?.success) {
                    const spell: Spell = spellRes.data.data.spell;
                    setSpellDetails(spell);

                    if (spell.docker_images || spell.default_docker_image) {
                        const defaultImage = resolveSpellDefaultDockerImage(spell);
                        if (defaultImage) {
                            setFormData((prev) => (prev.dockerImage ? prev : { ...prev, dockerImage: defaultImage }));
                        }
                    }

                    if (spell.startup) {
                        setFormData((prev) => ({ ...prev, startup: spell.startup }));
                    }
                }

                if (variablesRes.data?.success) {
                    const variables: SpellVariable[] = variablesRes.data.data.variables || [];
                    setSpellVariablesData(variables);
                    const initialVars: Record<string, string> = {};
                    variables.forEach((v) => {
                        initialVars[v.env_variable] = v.default_value ?? '';
                    });
                    setFormData((prev) => ({ ...prev, spellVariables: initialVars }));
                }

                const pending = pendingSpellPrefill.current;
                if (pending && pending.spell_id === formData.spellId) {
                    pendingSpellPrefill.current = null;
                    setFormData((prev) => ({
                        ...prev,
                        startup: pending.startup || prev.startup,
                        dockerImage: pending.image || prev.dockerImage,
                        spellVariables: Object.fromEntries(
                            Object.entries(prev.spellVariables).map(([key, value]) => [
                                key,
                                typeof pending.variables?.[key] === 'string' ? pending.variables[key] : value,
                            ]),
                        ),
                    }));
                }
            } catch (error) {
                console.error('Error fetching spell details:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.servers.form.messages.spell_details_failed'));
            }
        };

        fetchSpellDetails();
    }, [formData.spellId, t]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedOwnerSearch(ownerSearch);
            setOwnerPagination((prev) => ({ ...prev, current_page: 1 }));
        }, 500);
        return () => clearTimeout(timer);
    }, [ownerSearch]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedLocationSearch(locationSearch);
            setLocationPagination((prev) => ({ ...prev, current_page: 1 }));
        }, 500);
        return () => clearTimeout(timer);
    }, [locationSearch]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedNodeSearch(nodeSearch);
            setNodePagination((prev) => ({ ...prev, current_page: 1 }));
        }, 500);
        return () => clearTimeout(timer);
    }, [nodeSearch]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedAllocationSearch(allocationSearch);
            setAllocationPagination((prev) => ({ ...prev, current_page: 1 }));
        }, 500);
        return () => clearTimeout(timer);
    }, [allocationSearch]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedRealmSearch(realmSearch);
            setRealmPagination((prev) => ({ ...prev, current_page: 1 }));
        }, 500);
        return () => clearTimeout(timer);
    }, [realmSearch]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSpellSearch(spellSearch);
            setSpellPagination((prev) => ({ ...prev, current_page: 1 }));
        }, 500);
        return () => clearTimeout(timer);
    }, [spellSearch]);

    const fetchOwners = useCallback(async () => {
        try {
            const { data } = await axios.get('/api/admin/users', {
                params: {
                    search: debouncedOwnerSearch,
                    page: ownerPagination.current_page,
                    limit: ownerPagination.per_page,
                },
            });
            setOwners(data.data.users || []);
            if (data.data.pagination) {
                setOwnerPagination((prev) => ({
                    ...prev,
                    ...data.data.pagination,
                }));
            }
        } catch (error) {
            console.error('Error fetching users:', error);
        }
    }, [debouncedOwnerSearch, ownerPagination.current_page, ownerPagination.per_page]);

    const fetchLocations = useCallback(async () => {
        try {
            const { data } = await axios.get('/api/admin/locations', {
                params: {
                    search: debouncedLocationSearch,
                    page: locationPagination.current_page,
                    limit: locationPagination.per_page,
                    type: 'game',
                },
            });
            setLocations(data.data.locations || []);
            if (data.data.pagination) {
                setLocationPagination((prev) => ({
                    ...prev,
                    ...data.data.pagination,
                }));
            }
        } catch (error) {
            console.error('Error fetching locations:', error);
        }
    }, [debouncedLocationSearch, locationPagination.current_page, locationPagination.per_page]);

    const fetchNodes = useCallback(async () => {
        if (!formData.locationId) return;
        try {
            const { data } = await axios.get('/api/admin/nodes', {
                params: {
                    location_id: formData.locationId,
                    search: debouncedNodeSearch,
                    page: nodePagination.current_page,
                    limit: nodePagination.per_page,
                },
            });
            setNodes(data.data.nodes || []);
            if (data.data.pagination) {
                setNodePagination((prev) => ({
                    ...prev,
                    ...data.data.pagination,
                }));
            }
        } catch (error) {
            console.error('Error fetching nodes:', error);
        }
    }, [formData.locationId, debouncedNodeSearch, nodePagination.current_page, nodePagination.per_page]);

    const fetchAllocations = useCallback(async () => {
        if (!formData.nodeId) return;
        try {
            const { data } = await axios.get('/api/admin/allocations', {
                params: {
                    node_id: formData.nodeId,
                    not_used: true,
                    search: debouncedAllocationSearch || undefined,
                    page: allocationPagination.current_page,
                    limit: allocationPagination.per_page,
                },
            });
            setAllocations(data.data.allocations || []);
            if (data.data.pagination) {
                setAllocationPagination((prev) => ({
                    ...prev,
                    ...data.data.pagination,
                }));
            }
        } catch (error) {
            console.error('Error fetching allocations:', error);
        }
    }, [formData.nodeId, debouncedAllocationSearch, allocationPagination.current_page, allocationPagination.per_page]);

    const fetchRealms = useCallback(async () => {
        try {
            const { data } = await axios.get('/api/admin/realms', {
                params: {
                    search: debouncedRealmSearch,
                    page: realmPagination.current_page,
                    limit: realmPagination.per_page,
                },
            });
            setRealms(data.data.realms || []);
            if (data.data.pagination) {
                setRealmPagination((prev) => ({
                    ...prev,
                    ...data.data.pagination,
                }));
            }
        } catch (error) {
            console.error('Error fetching realms:', error);
        }
    }, [debouncedRealmSearch, realmPagination.current_page, realmPagination.per_page]);

    const fetchSpells = useCallback(async () => {
        if (!formData.realmId) return;
        try {
            const { data } = await axios.get('/api/admin/spells', {
                params: {
                    realm_id: formData.realmId,
                    search: debouncedSpellSearch,
                    page: spellPagination.current_page,
                    limit: spellPagination.per_page,
                },
            });
            setSpells(data.data.spells || []);
            if (data.data.pagination) {
                setSpellPagination((prev) => ({
                    ...prev,
                    ...data.data.pagination,
                }));
            }
        } catch (error) {
            console.error('Error fetching spells:', error);
        }
    }, [formData.realmId, debouncedSpellSearch, spellPagination.current_page, spellPagination.per_page]);

    useEffect(() => {
        if (ownerModalOpen) {
            fetchOwners();
        }
    }, [ownerModalOpen, fetchOwners]);

    useEffect(() => {
        if (locationModalOpen) {
            fetchLocations();
        }
    }, [locationModalOpen, fetchLocations]);

    useEffect(() => {
        if (nodeModalOpen) {
            fetchNodes();
        }
    }, [nodeModalOpen, fetchNodes]);

    useEffect(() => {
        if (allocationModalOpen && formData.nodeId) {
            fetchAllocations();
        }
    }, [allocationModalOpen, formData.nodeId, fetchAllocations]);

    useEffect(() => {
        if (realmModalOpen) {
            fetchRealms();
        }
    }, [realmModalOpen, fetchRealms]);

    useEffect(() => {
        if (spellModalOpen) {
            fetchSpells();
        }
    }, [spellModalOpen, fetchSpells]);

    const getSizeInputError = () => {
        if (Object.values(sizeValidity).some((valid) => !valid)) return t('common.sizeInput.invalid');
        if (!formData.memoryUnlimited && formData.memory < SERVER_RESOURCE_LIMITS.memory.min) {
            return t('admin.servers.form.wizard.validation.memory_limit');
        }
        if (formData.swapType === 'limited' && formData.swap < SERVER_RESOURCE_LIMITS.swap.min) {
            return t('admin.servers.form.wizard.validation.swap_limit');
        }
        if (!formData.diskUnlimited && formData.disk < SERVER_RESOURCE_LIMITS.disk.min) {
            return t('admin.servers.form.wizard.validation.disk_limit');
        }
        return null;
    };

    // "Auto" only counts while the panel setting allows it.
    const usingAutoNode = autoNodeEnabled && formData.autoNode;

    const validateFormForSubmit = () => {
        if (!formData.name.trim()) {
            toast.error(t('admin.servers.form.wizard.validation.name_required'));
            return false;
        }
        if (!formData.isSystem && !formData.ownerId) {
            toast.error(t('admin.servers.form.wizard.validation.owner_required'));
            return false;
        }
        if (!formData.locationId) {
            toast.error(t('admin.servers.form.wizard.validation.location_required'));
            return false;
        }
        if (!usingAutoNode && !formData.nodeId) {
            toast.error(t('admin.servers.form.wizard.validation.node_required'));
            return false;
        }
        if (!usingAutoNode && !formData.allocationId) {
            toast.error(t('admin.servers.form.wizard.validation.allocation_required'));
            return false;
        }
        if (!formData.realmId) {
            toast.error(t('admin.servers.form.wizard.validation.realm_required'));
            return false;
        }
        if (!formData.spellId) {
            toast.error(t('admin.servers.form.wizard.validation.spell_required'));
            return false;
        }
        if (!formData.dockerImage?.trim()) {
            toast.error(t('admin.servers.form.wizard.validation.docker_image_required'));
            return false;
        }
        if (!formData.startup?.trim()) {
            toast.error(t('admin.servers.form.wizard.validation.startup_required'));
            return false;
        }

        const sizeError = getSizeInputError();
        if (sizeError) {
            toast.error(sizeError);
            return false;
        }

        const resourceErrors = validateServerResourceLimits(
            {
                memory: formData.memory,
                swap: formData.swap,
                disk: formData.disk,
                cpu: formData.cpu,
                io: formData.io,
            },
            {
                memory: t('admin.servers.form.wizard.validation.memory_limit'),
                swap: t('admin.servers.form.wizard.validation.swap_limit'),
                disk: t('admin.servers.form.wizard.validation.disk_limit'),
                cpu: t('admin.servers.form.wizard.validation.cpu_limit'),
                io: t('admin.servers.form.wizard.validation.io_limit'),
            },
        );
        const firstResourceError = Object.values(resourceErrors)[0];
        if (firstResourceError) {
            toast.error(firstResourceError);
            return false;
        }

        return true;
    };

    const validateCurrentStep = () => {
        switch (currentStep) {
            case 1:
                if (!formData.name.trim()) {
                    toast.error(t('admin.servers.form.wizard.validation.name_required'));
                    return false;
                }
                if (!formData.isSystem && !formData.ownerId) {
                    toast.error(t('admin.servers.form.wizard.validation.owner_required'));
                    return false;
                }
                return true;
            case 2:
                if (!formData.locationId) {
                    toast.error(t('admin.servers.form.wizard.validation.location_required'));
                    return false;
                }
                if (!usingAutoNode && !formData.nodeId) {
                    toast.error(t('admin.servers.form.wizard.validation.node_required'));
                    return false;
                }
                if (!usingAutoNode && !formData.allocationId) {
                    toast.error(t('admin.servers.form.wizard.validation.allocation_required'));
                    return false;
                }
                return true;
            case 3:
                if (!formData.realmId) {
                    toast.error(t('admin.servers.form.wizard.validation.realm_required'));
                    return false;
                }
                if (!formData.spellId) {
                    toast.error(t('admin.servers.form.wizard.validation.spell_required'));
                    return false;
                }
                if (!formData.dockerImage) {
                    toast.error(t('admin.servers.form.wizard.validation.docker_image_required'));
                    return false;
                }
                return true;
            case 4: {
                const sizeError = getSizeInputError();
                if (sizeError) {
                    toast.error(sizeError);
                    return false;
                }
                return true;
            }
            default:
                return true;
        }
    };

    const handleNext = () => {
        if (wizardBlockedByInfra || wizardNavWaitingInfra) {
            if (wizardBlockedByInfra) {
                toast.error(t('admin.servers.form.infra_prerequisite_toast'));
            }
            return;
        }
        if (validateCurrentStep()) {
            setCurrentStep((prev) => Math.min(prev + 1, totalSteps));
        }
    };

    const handlePrevious = () => {
        setCurrentStep((prev) => Math.max(prev - 1, 1));
    };

    // Resources and feature limits have working defaults; let admins go straight to the review.
    const handleSkipToReview = () => {
        if (wizardBlockedByInfra || wizardNavWaitingInfra) return;
        if (!validateCurrentStep()) return;
        const sizeError = getSizeInputError();
        if (sizeError) {
            toast.error(sizeError);
            setCurrentStep(4);
            return;
        }
        setCurrentStep(totalSteps);
    };

    const handleSubmit = async () => {
        if (wizardBlockedByInfra || wizardNavWaitingInfra) {
            if (wizardBlockedByInfra) {
                toast.error(t('admin.servers.form.infra_prerequisite_toast'));
            }
            return;
        }
        if (!validateFormForSubmit()) return;
        setSubmitting(true);

        try {
            const payload = {
                node_id: usingAutoNode ? 'auto' : formData.nodeId,
                location_id: usingAutoNode ? formData.locationId : undefined,
                name: formData.name,
                description: formData.description?.trim() || null,
                owner_id: formData.isSystem ? null : formData.ownerId,
                is_system: formData.isSystem,
                memory: formData.memoryUnlimited ? 0 : formData.memory,
                swap: formData.swapType === 'disabled' ? 0 : formData.swapType === 'unlimited' ? -1 : formData.swap,
                disk: formData.diskUnlimited ? 0 : formData.disk,
                io: formData.io,
                cpu: formData.cpuUnlimited ? 0 : formData.cpu,
                allocation_id: usingAutoNode ? undefined : formData.allocationId,
                realms_id: formData.realmId,
                spell_id: formData.spellId,
                startup: formData.startup,
                image: formData.dockerImage,
                database_limit: formData.databaseLimit,
                allocation_limit: formData.allocationLimit,
                backup_limit: formData.backupLimit,
                skip_scripts: formData.skipScripts,
                show_on_status: formData.showOnStatus,
                auto_start: formData.autoStart,
                auto_start_delay: Math.max(0, Math.min(3600, Number(formData.autoStartDelay) || 0)),
                variables: formData.spellVariables,
                oom_killer: formData.oomKiller,
                threads: formData.threads?.trim() || null,
                ...(fromBackup
                    ? {
                          restore_backup_uuid: fromBackup.backup.uuid,
                          restore_start_on_completion: restoreStartOnCompletion,
                          skip_scripts: true,
                      }
                    : {}),
            };

            const { data } = await axios.put('/api/admin/servers', payload);

            if (data.success) {
                const placedOn: string | undefined = usingAutoNode ? data.data?.placement?.node?.name : undefined;
                toast.success(
                    placedOn
                        ? t('admin.servers.form.messages.created_on_node', { node: placedOn })
                        : t(
                              fromBackup
                                  ? 'admin.serverBackups.createdFromBackup'
                                  : 'admin.servers.form.messages.created',
                          ),
                );
                router.push('/admin/servers');
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.servers.form.messages.create_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.servers.form.messages.create_failed'));
        } finally {
            setSubmitting(false);
        }
    };

    // Smart defaults: when there is only one location, node, realm or spell, pick it; preselect the
    // first free allocation. Saves several picker round-trips on small panels; everything stays editable.
    useEffect(() => {
        if (currentStep !== 2 || formData.locationId) return;
        let cancelled = false;
        axios
            .get('/api/admin/locations', { params: { type: 'game', page: 1, limit: 2 } })
            .then(({ data }) => {
                const list: Location[] = data?.data?.locations || [];
                if (cancelled || list.length !== 1) return;
                setSelectedEntities((prev) => ({ ...prev, location: list[0], node: null, allocation: null }));
                setFormData((prev) =>
                    prev.locationId ? prev : { ...prev, locationId: list[0].id, nodeId: null, allocationId: null },
                );
                markAutoFilled('location');
            })
            .catch(() => {});
        return () => {
            cancelled = true;
        };
    }, [currentStep, formData.locationId, markAutoFilled]);

    useEffect(() => {
        if (currentStep !== 2 || usingAutoNode || !formData.locationId || formData.nodeId) return;
        let cancelled = false;
        const locationId = formData.locationId;
        axios
            .get('/api/admin/nodes', { params: { location_id: locationId, page: 1, limit: 2 } })
            .then(({ data }) => {
                const list: Node[] = data?.data?.nodes || [];
                if (cancelled || list.length !== 1) return;
                setSelectedEntities((prev) => ({ ...prev, node: list[0], allocation: null }));
                setFormData((prev) =>
                    prev.locationId !== locationId || prev.nodeId
                        ? prev
                        : { ...prev, nodeId: list[0].id, allocationId: null },
                );
                markAutoFilled('node');
            })
            .catch(() => {});
        return () => {
            cancelled = true;
        };
    }, [currentStep, usingAutoNode, formData.locationId, formData.nodeId, markAutoFilled]);

    useEffect(() => {
        if (currentStep !== 2 || usingAutoNode || !formData.nodeId || formData.allocationId) return;
        let cancelled = false;
        const nodeId = formData.nodeId;
        axios
            .get('/api/admin/allocations', { params: { node_id: nodeId, not_used: true, page: 1, limit: 1 } })
            .then(({ data }) => {
                const first: Allocation | undefined = data?.data?.allocations?.[0];
                if (cancelled || !first) return;
                setSelectedEntities((prev) => ({ ...prev, allocation: first }));
                setFormData((prev) =>
                    prev.nodeId !== nodeId || prev.allocationId ? prev : { ...prev, allocationId: first.id },
                );
                markAutoFilled('allocation');
            })
            .catch(() => {});
        return () => {
            cancelled = true;
        };
    }, [currentStep, usingAutoNode, formData.nodeId, formData.allocationId, markAutoFilled]);

    useEffect(() => {
        if (currentStep !== 3 || formData.realmId) return;
        let cancelled = false;
        axios
            .get('/api/admin/realms', { params: { page: 1, limit: 2 } })
            .then(({ data }) => {
                const list: Realm[] = data?.data?.realms || [];
                if (cancelled || list.length !== 1) return;
                setSelectedEntities((prev) => ({ ...prev, realm: list[0], spell: null }));
                setFormData((prev) =>
                    prev.realmId ? prev : { ...prev, realmId: list[0].id, spellId: null, dockerImage: '', startup: '' },
                );
                markAutoFilled('realm');
            })
            .catch(() => {});
        return () => {
            cancelled = true;
        };
    }, [currentStep, formData.realmId, markAutoFilled]);

    useEffect(() => {
        if (currentStep !== 3 || !formData.realmId || formData.spellId) return;
        let cancelled = false;
        const realmId = formData.realmId;
        axios
            .get('/api/admin/spells', { params: { realm_id: realmId, page: 1, limit: 2 } })
            .then(({ data }) => {
                const list: Spell[] = data?.data?.spells || [];
                if (cancelled || list.length !== 1) return;
                setSelectedEntities((prev) => ({ ...prev, spell: list[0] }));
                setFormData((prev) =>
                    prev.realmId !== realmId || prev.spellId ? prev : { ...prev, spellId: list[0].id },
                );
                markAutoFilled('spell');
            })
            .catch(() => {});
        return () => {
            cancelled = true;
        };
    }, [currentStep, formData.realmId, formData.spellId, markAutoFilled]);

    const autoFilledOnStep = autoFilled.filter((key) => AUTO_FILL_STEP[key] === currentStep);

    const handleSelectOwner = (owner: User) => {
        setSelectedEntities((prev) => ({ ...prev, owner }));
        setFormData((prev) => ({ ...prev, ownerId: owner.id }));
        setOwnerModalOpen(false);
    };

    const handleSelectLocation = (location: Location) => {
        setSelectedEntities((prev) => ({ ...prev, location, node: null, allocation: null }));
        setFormData((prev) => ({ ...prev, locationId: location.id, nodeId: null, allocationId: null }));
        setLocationModalOpen(false);
        setAutoFilled((prev) =>
            prev.filter((key) => !(['location', 'node', 'allocation'] as AutoFillKey[]).includes(key)),
        );
    };

    const handleSelectNode = (node: Node) => {
        if (fromBackup?.allowedNodes && !fromBackup.allowedNodes.some((allowed) => allowed.id === node.id)) {
            toast.error(t('admin.serverBackups.nodeNotAllowed'));
            return;
        }
        setSelectedEntities((prev) => ({ ...prev, node, allocation: null }));
        setFormData((prev) => ({ ...prev, nodeId: node.id, allocationId: null }));
        setNodeModalOpen(false);
        setAutoFilled((prev) => prev.filter((key) => !(['node', 'allocation'] as AutoFillKey[]).includes(key)));
    };

    const handleAutoNodeChange = (auto: boolean) => {
        setSelectedEntities((prev) => ({ ...prev, node: null, allocation: null }));
        setFormData((prev) => ({ ...prev, autoNode: auto, nodeId: null, allocationId: null }));
        setAutoFilled((prev) => prev.filter((key) => !(['node', 'allocation'] as AutoFillKey[]).includes(key)));
    };

    const handleSelectAllocation = (allocation: Allocation) => {
        setSelectedEntities((prev) => ({ ...prev, allocation }));
        setFormData((prev) => ({ ...prev, allocationId: allocation.id }));
        setAllocationModalOpen(false);
        setAutoFilled((prev) => prev.filter((key) => !(['allocation'] as AutoFillKey[]).includes(key)));
    };

    const handleSelectRealm = (realm: Realm) => {
        setSelectedEntities((prev) => ({ ...prev, realm, spell: null }));
        setFormData((prev) => ({ ...prev, realmId: realm.id, spellId: null, dockerImage: '', startup: '' }));
        setRealmModalOpen(false);
        setAutoFilled((prev) => prev.filter((key) => !(['realm', 'spell'] as AutoFillKey[]).includes(key)));
    };

    const handleSelectSpell = (spell: Spell) => {
        setSelectedEntities((prev) => ({ ...prev, spell }));
        setFormData((prev) => ({ ...prev, spellId: spell.id }));
        setSpellModalOpen(false);
        setAutoFilled((prev) => prev.filter((key) => !(['spell'] as AutoFillKey[]).includes(key)));
    };

    const stepProps = {
        formData,
        setFormData,
        selectedEntities,
        setSelectedEntities,
        spellDetails,
        spellVariablesData,
    };

    const navDisabled = wizardBlockedByInfra || wizardNavWaitingInfra;

    return (
        <div className='mx-auto max-w-5xl pb-20'>
            <WidgetRenderer widgets={getWidgets('admin-servers-create', 'top-of-page')} />

            <PageHeader
                title={t('admin.servers.form.create_title')}
                description={t('admin.servers.form.create_subtitle')}
                icon={Server}
                actions={
                    <Button variant='outline' onClick={() => router.push('/admin/servers')}>
                        <X className='mr-2 h-4 w-4' />
                        {t('admin.servers.form.cancel')}
                    </Button>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-servers-create', 'after-header')} />

            {(fromBackup || fromBackupLoading) && (
                <div className='fp-surface mt-6 rounded-2xl border p-4'>
                    {fromBackupLoading || !fromBackup ? (
                        <div className='text-muted-foreground flex items-center gap-2 text-sm'>
                            <Loader2 className='h-4 w-4 animate-spin' />
                            {t('admin.serverBackups.loadingBackup')}
                        </div>
                    ) : (
                        <div className='flex gap-3'>
                            <div className='bg-primary/12 text-primary ring-primary/20 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ring-1'>
                                <ArchiveRestore className='h-5 w-5' aria-hidden />
                            </div>
                            <div className='min-w-0 flex-1 space-y-2'>
                                <p className='text-sm leading-snug font-semibold'>
                                    {t('admin.serverBackups.wizardTitle', {
                                        backup: fromBackup.backup.name,
                                        server: String(
                                            fromBackup.backup.source_server?.name ??
                                                fromBackup.backup.source_server?.uuid ??
                                                '-',
                                        ),
                                    })}
                                </p>
                                <p className='text-muted-foreground text-sm leading-relaxed'>
                                    {t('admin.serverBackups.wizardDescription')}
                                </p>
                                <p className='text-muted-foreground text-xs'>
                                    {fromBackup.source === 'backup'
                                        ? t('admin.serverBackups.prefillFromBackup')
                                        : fromBackup.source === 'server'
                                          ? t('admin.serverBackups.prefillFromServer')
                                          : t('admin.serverBackups.prefillNone')}
                                </p>
                                {fromBackup.allowedNodes && (
                                    <p className='text-muted-foreground text-xs'>
                                        {fromBackup.allowedNodes.length > 0
                                            ? t('admin.serverBackups.sameNodeOnly', {
                                                  node: fromBackup.allowedNodes.map((n) => n.name).join(', '),
                                              })
                                            : t('admin.serverBackups.noNodeAvailable')}
                                    </p>
                                )}
                                {fromBackup.warnings.length > 0 && (
                                    <ul className='list-inside list-disc space-y-0.5 text-xs text-amber-600 dark:text-amber-300'>
                                        {fromBackup.warnings.map((warning) => (
                                            <li key={warning}>{backupWarningLabel(warning, t)}</li>
                                        ))}
                                    </ul>
                                )}
                                <CheckboxField
                                    className='pt-1'
                                    checked={restoreStartOnCompletion}
                                    onCheckedChange={setRestoreStartOnCompletion}
                                    label={t('admin.serverBackups.startAfterRestore')}
                                />
                            </div>
                        </div>
                    )}
                </div>
            )}

            {infraGate.status === 'blocked' && (
                <div className='fp-surface mt-6 rounded-2xl border'>
                    <div className='flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between sm:gap-6'>
                        <div className='flex min-w-0 flex-1 gap-3'>
                            <div className='bg-primary/12 text-primary ring-primary/20 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ring-1'>
                                <AlertTriangle className='h-5 w-5' aria-hidden />
                            </div>
                            <div className='min-w-0 space-y-1'>
                                <p className='text-sm leading-snug font-semibold'>
                                    {t('admin.servers.form.infra_prerequisite_title')}
                                </p>
                                <p className='text-muted-foreground text-sm leading-relaxed'>
                                    {infraGate.gameLocations === 0
                                        ? t('admin.servers.form.infra_short_locations')
                                        : t('admin.servers.form.infra_short_nodes')}
                                </p>
                                <p className='text-muted-foreground/80 text-xs'>
                                    {t('admin.servers.form.infra_counts_hint', {
                                        locations: String(infraGate.gameLocations),
                                        nodes: String(infraGate.nodes),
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
                                title={t('admin.servers.form.infra_refresh_check')}
                                onClick={() => void refreshInfrastructureCheck()}
                            >
                                <RefreshCw className='h-4 w-4' />
                            </Button>
                            <Button asChild className='h-10 min-w-34 rounded-xl px-5'>
                                <Link
                                    href={infraGate.gameLocations === 0 ? '/admin/locations' : '/admin/nodes/create'}
                                    className='inline-flex items-center justify-center gap-2'
                                >
                                    {infraGate.gameLocations === 0 ? (
                                        <>
                                            <MapPin className='h-4 w-4 shrink-0' />
                                            {t('admin.servers.form.infra_cta_locations')}
                                        </>
                                    ) : (
                                        <>
                                            <Server className='h-4 w-4 shrink-0' />
                                            {t('admin.servers.form.infra_cta_nodes')}
                                        </>
                                    )}
                                </Link>
                            </Button>
                        </div>
                    </div>
                </div>
            )}

            <div className='bg-card border-border mt-6 mb-8 rounded-xl border p-4 sm:p-6'>
                <StepIndicator steps={wizardSteps} currentStep={currentStep} onStepClick={setCurrentStep} />
            </div>

            {autoFilledOnStep.length > 0 ? (
                <div className='border-primary/30 bg-primary/5 mb-6 flex items-start gap-3 rounded-xl border p-4 text-sm'>
                    <Sparkles className='text-primary mt-0.5 h-4 w-4 shrink-0' aria-hidden />
                    <p>
                        {t('admin.servers.form.wizard.autofill.note', {
                            items: autoFilledOnStep
                                .map((key) => t(`admin.servers.form.wizard.autofill.${key}`))
                                .join(', '),
                        })}
                    </p>
                </div>
            ) : null}

            <div className='min-h-[400px]'>
                {currentStep === 1 && (
                    <Step1CoreDetails
                        {...stepProps}
                        owners={owners}
                        ownerSearch={ownerSearch}
                        setOwnerSearch={setOwnerSearch}
                        ownerModalOpen={ownerModalOpen}
                        setOwnerModalOpen={setOwnerModalOpen}
                        fetchOwners={fetchOwners}
                    />
                )}
                {currentStep === 2 && (
                    <Step2Allocation
                        {...stepProps}
                        locations={locations}
                        nodes={nodes}
                        allocations={allocations}
                        locationModalOpen={locationModalOpen}
                        setLocationModalOpen={setLocationModalOpen}
                        nodeModalOpen={nodeModalOpen}
                        setNodeModalOpen={setNodeModalOpen}
                        allocationModalOpen={allocationModalOpen}
                        setAllocationModalOpen={setAllocationModalOpen}
                        fetchLocations={fetchLocations}
                        fetchNodes={fetchNodes}
                        fetchAllocations={fetchAllocations}
                        autoNodeEnabled={autoNodeEnabled}
                        onAutoNodeChange={handleAutoNodeChange}
                    />
                )}
                {currentStep === 3 && (
                    <Step3Application
                        {...stepProps}
                        realms={realms}
                        spells={spells}
                        realmModalOpen={realmModalOpen}
                        setRealmModalOpen={setRealmModalOpen}
                        spellModalOpen={spellModalOpen}
                        setSpellModalOpen={setSpellModalOpen}
                        fetchRealms={fetchRealms}
                        fetchSpells={fetchSpells}
                    />
                )}
                {currentStep === 4 && (
                    <Step4Resources
                        {...stepProps}
                        onSizeValidityChange={(field, valid) =>
                            setSizeValidity((prev) => (prev[field] === valid ? prev : { ...prev, [field]: valid }))
                        }
                    />
                )}
                {currentStep === 5 && <Step5FeatureLimits {...stepProps} />}
                {currentStep === 6 && <Step6Review {...stepProps} />}
            </div>

            <div className='bg-card border-border mt-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4 sm:p-6'>
                <Button variant='outline' onClick={handlePrevious} disabled={currentStep === 1} className='gap-2'>
                    <ChevronLeft className='h-4 w-4' />
                    {t('admin.servers.form.wizard.previous')}
                </Button>

                <span className='text-muted-foreground text-sm'>
                    {t('admin.servers.form.wizard.step', { current: String(currentStep), total: String(totalSteps) })}
                </span>

                {currentStep < totalSteps ? (
                    <div className='flex flex-wrap items-center justify-end gap-2'>
                        {currentStep >= 3 && currentStep < totalSteps - 1 ? (
                            <Button
                                variant='ghost'
                                onClick={handleSkipToReview}
                                disabled={navDisabled}
                                className='gap-2'
                                title={t('admin.servers.form.wizard.skip_to_review_hint')}
                            >
                                <FastForward className='h-4 w-4' />
                                {t('admin.servers.form.wizard.skip_to_review')}
                            </Button>
                        ) : null}
                        <Button onClick={handleNext} disabled={navDisabled} className='gap-2'>
                            {t('admin.servers.form.wizard.next')}
                            <ChevronRight className='h-4 w-4' />
                        </Button>
                    </div>
                ) : (
                    <Button
                        onClick={handleSubmit}
                        disabled={submitting || navDisabled}
                        className='gap-2'
                        data-fp-save-shortcut
                    >
                        {submitting ? (
                            <>
                                <Loader2 className='h-4 w-4 animate-spin' />
                                {t('admin.servers.form.wizard.submitting')}
                            </>
                        ) : (
                            <>
                                <Plus className='h-4 w-4' />
                                {t('admin.servers.form.create_server')}
                            </>
                        )}
                    </Button>
                )}
            </div>

            <OwnerPickerSheet
                open={ownerModalOpen}
                onOpenChange={setOwnerModalOpen}
                owners={owners}
                ownerSearch={ownerSearch}
                setOwnerSearch={setOwnerSearch}
                ownerPagination={ownerPagination}
                setOwnerPagination={setOwnerPagination}
                fetchOwners={fetchOwners}
                onSelectOwner={handleSelectOwner}
            />

            <SelectionSheet
                open={locationModalOpen}
                onOpenChange={setLocationModalOpen}
                title={t('admin.servers.form.select_location')}
                items={locations}
                onSelect={handleSelectLocation}
                search={locationSearch}
                onSearchChange={setLocationSearch}
                pagination={locationPagination}
                onPaginationChange={setLocationPagination}
                renderItem={(location) => <span className='font-semibold'>{location.name}</span>}
            />

            <SelectionSheet
                open={nodeModalOpen}
                onOpenChange={setNodeModalOpen}
                title={t('admin.servers.form.select_node')}
                items={nodes}
                onSelect={handleSelectNode}
                search={nodeSearch}
                onSearchChange={setNodeSearch}
                pagination={nodePagination}
                onPaginationChange={setNodePagination}
                renderItem={(node) => (
                    <div className='flex flex-col'>
                        <span className='font-semibold'>{node.name}</span>
                        <span className='text-muted-foreground text-xs'>
                            <Sensitive>{node.fqdn}</Sensitive>
                        </span>
                    </div>
                )}
            />

            {formData.nodeId != null && (
                <AllocationPickerSheet
                    open={allocationModalOpen}
                    onOpenChange={setAllocationModalOpen}
                    nodeId={formData.nodeId}
                    allocations={allocations}
                    allocationSearch={allocationSearch}
                    setAllocationSearch={setAllocationSearch}
                    allocationPagination={allocationPagination}
                    setAllocationPagination={setAllocationPagination}
                    fetchAllocations={fetchAllocations}
                    onSelectAllocation={handleSelectAllocation}
                />
            )}

            <RealmPickerSheet
                open={realmModalOpen}
                onOpenChange={setRealmModalOpen}
                realms={realms}
                realmSearch={realmSearch}
                setRealmSearch={setRealmSearch}
                realmPagination={realmPagination}
                setRealmPagination={setRealmPagination}
                fetchRealms={fetchRealms}
                onSelectRealm={handleSelectRealm}
            />

            {formData.realmId != null && (
                <SpellPickerSheet
                    open={spellModalOpen}
                    onOpenChange={setSpellModalOpen}
                    realmId={formData.realmId}
                    spells={spells}
                    spellSearch={spellSearch}
                    setSpellSearch={setSpellSearch}
                    spellPagination={spellPagination}
                    setSpellPagination={setSpellPagination}
                    fetchSpells={fetchSpells}
                    onSelectSpell={handleSelectSpell}
                />
            )}

            <WidgetRenderer widgets={getWidgets('admin-servers-create', 'bottom-of-page')} />
        </div>
    );
}

interface PaginationState {
    current_page: number;
    per_page: number;
    total_records: number;
    total_pages: number;
    has_next: boolean;
    has_prev: boolean;
}

interface SelectionSheetProps<T> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    items: T[];
    onSelect: (item: T) => void;
    search: string;
    onSearchChange: (val: string) => void;
    pagination: PaginationState | null;
    onPaginationChange: (pagination: PaginationState) => void;
    renderItem: (item: T) => React.ReactNode;
}

function SelectionSheet<T extends { id: number | string }>({
    open,
    onOpenChange,
    title,
    items,
    onSelect,
    search,
    onSearchChange,
    pagination,
    onPaginationChange,
    renderItem,
}: SelectionSheetProps<T>) {
    const { t } = useTranslation();
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className='sm:max-w-2xl'>
                <SheetHeader>
                    <SheetTitle>{title}</SheetTitle>
                    <SheetDescription>
                        {pagination
                            ? t('common.showing', {
                                  from: String((pagination.current_page - 1) * pagination.per_page + 1),
                                  to: String(
                                      Math.min(pagination.current_page * pagination.per_page, pagination.total_records),
                                  ),
                                  total: String(pagination.total_records),
                              })
                            : t('common.select_an_option')}
                    </SheetDescription>
                </SheetHeader>

                <div className='mt-6 space-y-4'>
                    <div className='group relative'>
                        <SearchIcon className='text-muted-foreground group-focus-within:text-primary absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transform transition-colors' />
                        <Input
                            placeholder={t('common.search')}
                            value={search}
                            onChange={(e) => onSearchChange(e.target.value)}
                            className='pl-10'
                        />
                    </div>

                    {pagination && pagination.total_pages > 1 && (
                        <ListPagination
                            page={pagination.current_page}
                            totalPages={pagination.total_pages}
                            onPageChange={(nextPage) => onPaginationChange({ ...pagination, current_page: nextPage })}
                        />
                    )}

                    <div className='custom-scrollbar max-h-[calc(100vh-300px)] space-y-2 overflow-y-auto'>
                        {items.length === 0 ? (
                            <div className='text-muted-foreground py-8 text-center'>{t('common.no_results')}</div>
                        ) : (
                            items.map((item) => (
                                <button
                                    key={item.id}
                                    onClick={() => onSelect(item)}
                                    className='border-border/50 hover:border-primary hover:bg-primary/5 w-full cursor-pointer rounded-xl border p-3 text-left transition-all'
                                >
                                    {renderItem(item)}
                                </button>
                            ))
                        )}
                    </div>

                    {pagination && pagination.total_pages > 1 && (
                        <div className='border-border/50 flex items-center justify-between border-t pt-4'>
                            <div className='text-muted-foreground text-sm'>
                                {t('common.showing', {
                                    from: String((pagination.current_page - 1) * pagination.per_page + 1),
                                    to: String(
                                        Math.min(
                                            pagination.current_page * pagination.per_page,
                                            pagination.total_records,
                                        ),
                                    ),
                                    total: String(pagination.total_records),
                                })}
                            </div>
                            <div className='flex gap-2'>
                                <Button
                                    variant='outline'
                                    size='sm'
                                    onClick={() =>
                                        onPaginationChange({
                                            ...pagination,
                                            current_page: pagination.current_page - 1,
                                        })
                                    }
                                    disabled={!pagination.has_prev}
                                >
                                    <ChevronLeft className='mr-2 h-4 w-4' />
                                    {t('common.previous')}
                                </Button>
                                <Button
                                    variant='outline'
                                    size='sm'
                                    onClick={() =>
                                        onPaginationChange({
                                            ...pagination,
                                            current_page: pagination.current_page + 1,
                                        })
                                    }
                                    disabled={!pagination.has_next}
                                >
                                    {t('common.next')}
                                    <ChevronRight className='ml-2 h-4 w-4' />
                                </Button>
                            </div>
                        </div>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
