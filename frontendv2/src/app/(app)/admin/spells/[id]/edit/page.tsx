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

import { useState, useEffect } from 'react';
import { useRouter, useParams } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Select } from '@/components/ui/select-native';
import { Tabs, TabsContent, TabsTrigger } from '@/components/ui/tabs';
import { ScrollableTabsList } from '@/components/ui/scrollable-tabs-list';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import { Badge } from '@/components/ui/badge';
import { toast } from 'sonner';
import {
    Sparkles,
    ArrowLeft,
    Trash2,
    Plus,
    Pencil,
    Settings,
    Container,
    Zap,
    FileCode,
    Terminal,
    Star,
} from 'lucide-react';
import { ImageAttachmentField } from '@/components/featherui/ImageAttachmentField';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { SpellInheritanceField } from '@/components/admin/SpellInheritanceField';
import { SpellConfigField } from '@/components/admin/SpellConfigField';
import { SpellVersionsPanel } from '@/components/admin/spell-versions/SpellVersionsPanel';
import { spellConfigPayload, spellConfigText } from '@/lib/spellConfig';
import { isEnabled } from '@/lib/utils';
import { UnsavedChangesBar } from '@/components/featherui/UnsavedChangesBar';
import {
    EMPTY_SPELL_CRASH_POLICY,
    SpellCrashPolicyCard,
    spellCrashPolicyFromSpell,
    spellCrashPolicyPayload,
    spellCrashPolicyValid,
    type SpellCrashPolicyForm,
} from '@/components/admin/spells/SpellCrashPolicyCard';
import { useFormBaseline } from '@/hooks/useFormBaseline';

interface Variable {
    id: number;
    name: string;
    env_variable: string;
    description: string;
    default_value: string;
    field_type: string;
    rules?: string;
    user_viewable: string | boolean | number;
    user_editable: string | boolean | number;
}

export default function EditSpellPage() {
    const { t } = useTranslation();
    const router = useRouter();
    const params = useParams();
    const spellId = params?.id as string;

    const [loading, setLoading] = useState(true);
    // Bumped after an update or rollback from the versions tab reloads the spell and variables.
    const [reloadKey, setReloadKey] = useState(0);
    const [saving, setSaving] = useState(false);
    const [activeTab, setActiveTab] = useState('general');

    const [form, setForm] = useState({
        realm_id: '',
        config_from: '',
        copy_script_from: '',
        name: '',
        author: '',
        description: '',
        update_url: '',
        banner: '',
        docker_images: '{}',
        script_container: '',
        script_entry: '',
        force_outgoing_ip: false,
        features: '[]',
        file_denylist: '[]',
        config_files: '{}',
        config_startup: '{}',
        config_logs: '{}',
        config_stop: '',
        script_install: '',
        script_is_privileged: false,
        startup: '',
    });

    const [variables, setVariables] = useState<Variable[]>([]);
    const [addingVariable, setAddingVariable] = useState(false);
    const [editingVariable, setEditingVariable] = useState<Variable | null>(null);
    const [variableForm, setVariableForm] = useState({
        name: '',
        env_variable: '',
        description: '',
        default_value: '',
        field_type: 'text',
        rules: '',
        user_viewable: 'true',
        user_editable: 'true',
    });
    const [confirmDeleteVariable, setConfirmDeleteVariable] = useState<number | null>(null);
    const [deletingVariable, setDeletingVariable] = useState(false);

    const [dockerImages, setDockerImages] = useState<{ name: string; value: string }[]>([]);
    const [defaultDockerImage, setDefaultDockerImage] = useState('');
    const [features, setFeatures] = useState<string[]>([]);
    const [inheritFeatures, setInheritFeatures] = useState(false);
    const [crashPolicy, setCrashPolicy] = useState<SpellCrashPolicyForm>(EMPTY_SPELL_CRASH_POLICY);
    const {
        dirty: unsaved,
        markClean,
        restore: restoreSaved,
    } = useFormBaseline({ form, dockerImages, defaultDockerImage, features, inheritFeatures, crashPolicy });

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-spells-edit');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const fetchSpell = async () => {
            try {
                const { data } = await axios.get(`/api/admin/spells/${spellId}`);
                const spell = data.data.spell;

                setForm({
                    realm_id: String(spell.realm_id),
                    config_from: spell.config_from ? String(spell.config_from) : '',
                    copy_script_from: spell.copy_script_from ? String(spell.copy_script_from) : '',
                    name: spell.name || '',
                    author: spell.author || '',
                    description: spell.description || '',
                    update_url: spell.update_url || '',
                    banner: spell.banner || '',
                    docker_images: spell.docker_images || '{}',
                    script_container: spell.script_container || '',
                    script_entry: spell.script_entry || '',
                    force_outgoing_ip: spell.force_outgoing_ip || false,
                    features: spell.features || '[]',
                    file_denylist: spell.file_denylist || '[]',
                    config_files: spellConfigText(spell.config_files),
                    config_startup: spellConfigText(spell.config_startup),
                    config_logs: spellConfigText(spell.config_logs),
                    config_stop: spell.config_stop || '',
                    script_install: spell.script_install || '',
                    script_is_privileged: spell.script_is_privileged || false,
                    startup: spell.startup || '',
                });
                setInheritFeatures(spell.features == null && !!spell.config_from);
                setCrashPolicy(spellCrashPolicyFromSpell(spell));

                try {
                    const dockerImagesData = spell.docker_images || '{}';
                    const images = JSON.parse(dockerImagesData);

                    setDockerImages(Object.entries(images).map(([name, value]) => ({ name, value: value as string })));
                    setDefaultDockerImage(spell.default_docker_image || '');
                } catch (e) {
                    console.error('Failed to parse docker images:', e);
                    setDockerImages([]);
                }

                try {
                    const featuresData = spell.features || '[]';
                    const parsedFeatures = JSON.parse(featuresData);
                    setFeatures(Array.isArray(parsedFeatures) ? parsedFeatures : []);
                } catch (e) {
                    console.error('Failed to parse features:', e);
                    setFeatures([]);
                }
            } catch (error) {
                console.error('Error fetching spell:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.spells.messages.fetch_failed'));
                router.push('/admin/spells');
            } finally {
                markClean();
                setLoading(false);
            }
        };

        fetchSpell();
    }, [spellId, router, t, markClean, reloadKey]);

    useEffect(() => {
        const fetchVariables = async () => {
            try {
                const { data } = await axios.get(`/api/admin/spells/${spellId}/variables`);
                setVariables(data.data.variables || []);
            } catch (error) {
                console.error('Error fetching variables:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.spells.messages.fetch_failed'));
            }
        };

        if (!loading) {
            fetchVariables();
        }
    }, [spellId, loading, t, reloadKey]);

    const handleSave = async () => {
        if (!spellCrashPolicyValid(crashPolicy)) {
            toast.error(t('admin.spells.crashPolicy.invalid'));
            setActiveTab('features');
            return;
        }
        setSaving(true);
        try {
            const dockerImagesObj = dockerImages.reduce(
                (acc, img) => {
                    acc[img.name] = img.value;
                    return acc;
                },
                {} as Record<string, string>,
            );

            await axios.patch(`/api/admin/spells/${spellId}`, {
                ...form,
                ...spellConfigPayload(form),
                config_from: form.config_from ? Number(form.config_from) : null,
                copy_script_from: form.copy_script_from ? Number(form.copy_script_from) : null,
                docker_images: JSON.stringify(dockerImagesObj),
                default_docker_image: defaultDockerImage || null,
                features: form.config_from && inheritFeatures ? null : JSON.stringify(features),
                ...spellCrashPolicyPayload(crashPolicy),
            });

            toast.success(t('admin.spells.messages.updated'));
            router.push('/admin/spells');
        } catch (error) {
            console.error('Error updating spell:', error);
            toast.error(
                axios.isAxiosError(error)
                    ? getApiErrorMessage(error, t, 'admin.spells.messages.update_failed')
                    : t('admin.spells.messages.invalid_config'),
            );
        } finally {
            setSaving(false);
        }
    };

    const addDockerImage = () => {
        setDockerImages([...dockerImages, { name: '', value: '' }]);
    };

    const removeDockerImage = (index: number) => {
        const removed = dockerImages[index];
        const next = dockerImages.filter((_, i) => i !== index);
        setDockerImages(next);
        if (removed?.value && defaultDockerImage === removed.value) {
            setDefaultDockerImage(next[0]?.value ?? '');
        }
    };

    const updateDockerImage = (index: number, field: 'name' | 'value', value: string) => {
        const updated = [...dockerImages];
        const previousValue = updated[index].value;
        updated[index][field] = value;
        setDockerImages(updated);
        if (field === 'value' && defaultDockerImage === previousValue) {
            setDefaultDockerImage(value);
        }
    };

    const addFeature = () => {
        setFeatures([...features, '']);
    };

    const removeFeature = (index: number) => {
        setFeatures(features.filter((_, i) => i !== index));
    };

    const updateFeature = (index: number, value: string) => {
        const updated = [...features];
        updated[index] = value;
        setFeatures(updated);
    };

    const startAddVariable = () => {
        setVariableForm({
            name: '',
            env_variable: '',
            description: '',
            default_value: '',
            field_type: 'text',
            rules: '',
            user_viewable: 'true',
            user_editable: 'true',
        });
        setAddingVariable(true);
        setEditingVariable(null);
    };

    const startEditVariable = (variable: Variable) => {
        setVariableForm({
            name: variable.name,
            env_variable: variable.env_variable,
            description: variable.description,
            default_value: variable.default_value,
            field_type: variable.field_type,
            rules: variable.rules || '',
            user_viewable: isEnabled(variable.user_viewable) ? 'true' : 'false',
            user_editable: isEnabled(variable.user_editable) ? 'true' : 'false',
        });
        setEditingVariable(variable);
        setAddingVariable(false);
    };

    const cancelVariableEdit = () => {
        setAddingVariable(false);
        setEditingVariable(null);
        setVariableForm({
            name: '',
            env_variable: '',
            description: '',
            default_value: '',
            field_type: 'text',
            rules: '',
            user_viewable: 'true',
            user_editable: 'true',
        });
    };

    const submitVariable = async () => {
        try {
            if (editingVariable) {
                await axios.patch(`/api/admin/spell-variables/${editingVariable.id}`, variableForm);
                toast.success(t('admin.spells.messages.variable_updated'));
            } else {
                await axios.post(`/api/admin/spells/${spellId}/variables`, variableForm);
                toast.success(t('admin.spells.messages.variable_created'));
            }

            const { data } = await axios.get(`/api/admin/spells/${spellId}/variables`);
            setVariables(data.data.variables || []);
            cancelVariableEdit();
        } catch (error) {
            console.error('Error saving variable:', error);
            toast.error(
                editingVariable
                    ? t('admin.spells.messages.variable_update_failed')
                    : t('admin.spells.messages.variable_create_failed'),
            );
        }
    };

    const deleteVariable = async (variable: Variable) => {
        if (confirmDeleteVariable !== variable.id) {
            setConfirmDeleteVariable(variable.id);
            return;
        }

        setDeletingVariable(true);
        try {
            await axios.delete(`/api/admin/spell-variables/${variable.id}`);
            toast.success(t('admin.spells.messages.variable_deleted'));

            const { data } = await axios.get(`/api/admin/spells/${spellId}/variables`);
            setVariables(data.data.variables || []);
            setConfirmDeleteVariable(null);
        } catch (error) {
            console.error('Error deleting variable:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.spells.messages.variable_delete_failed'));
        } finally {
            setDeletingVariable(false);
        }
    };

    if (loading) {
        return (
            <div className='flex items-center justify-center py-12'>
                <div className='flex items-center gap-3'>
                    <div className='border-primary h-6 w-6 animate-spin rounded-full border-2 border-t-transparent'></div>
                    <span className='text-muted-foreground'>{t('admin.spells.form.loading_spell')}</span>
                </div>
            </div>
        );
    }

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-spells-edit', 'top-of-page')} context={{ id: spellId }} />

            <PageHeader
                title={t('admin.spells.form.edit_title')}
                description={t('admin.spells.form.edit_description', { name: form.name })}
                icon={Sparkles}
                actions={
                    <div className='flex items-center gap-2'>
                        <Button variant='outline' onClick={() => router.push('/admin/spells')}>
                            <ArrowLeft className='mr-2 h-4 w-4' />
                            {t('common.back')}
                        </Button>
                        <Button onClick={handleSave} loading={saving} data-fp-save-shortcut>
                            {t('admin.spells.form.submit_update')}
                        </Button>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-spells-edit', 'after-header')} context={{ id: spellId }} />

            <Tabs value={activeTab} onValueChange={setActiveTab}>
                <ScrollableTabsList className='flex h-auto w-full md:grid md:grid-cols-7'>
                    <TabsTrigger value='general'>{t('admin.spells.tabs.general')}</TabsTrigger>
                    <TabsTrigger value='docker'>{t('admin.spells.tabs.docker')}</TabsTrigger>
                    <TabsTrigger value='features'>{t('admin.spells.tabs.features')}</TabsTrigger>
                    <TabsTrigger value='config'>{t('admin.spells.tabs.config')}</TabsTrigger>
                    <TabsTrigger value='script'>{t('admin.spells.tabs.script')}</TabsTrigger>
                    <TabsTrigger value='variables'>{t('admin.spells.tabs.variables')}</TabsTrigger>
                    <TabsTrigger value='versions'>{t('admin.spells.tabs.versions')}</TabsTrigger>
                </ScrollableTabsList>

                <TabsContent value='general' className='space-y-4'>
                    <PageCard title={t('admin.spells.form.basic_information')} icon={Sparkles}>
                        <div className='space-y-4'>
                            <div className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                                <div className='space-y-2'>
                                    <Label>
                                        {t('admin.spells.form.name')}{' '}
                                        <span className='font-semibold text-red-500'>*</span>
                                    </Label>
                                    <Input
                                        value={form.name}
                                        onChange={(e) => setForm({ ...form, name: e.target.value })}
                                    />
                                </div>
                                <div className='space-y-2'>
                                    <Label>{t('admin.spells.form.author')}</Label>
                                    <Input
                                        value={form.author}
                                        onChange={(e) => setForm({ ...form, author: e.target.value })}
                                    />
                                </div>
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.description')}</Label>
                                <Textarea
                                    value={form.description}
                                    onChange={(e) => setForm({ ...form, description: e.target.value })}
                                    rows={3}
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.update_url')}</Label>
                                <Input
                                    value={form.update_url}
                                    onChange={(e) => setForm({ ...form, update_url: e.target.value })}
                                    placeholder='https://example.com/update'
                                />
                            </div>
                            <ImageAttachmentField
                                id='spell-banner'
                                label={t('admin.spells.form.banner_url')}
                                value={form.banner}
                                onChange={(url) => setForm({ ...form, banner: url })}
                                placeholder='https://example.com/banner.jpg'
                            />
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='docker' className='space-y-4'>
                    <PageCard title={t('admin.spells.form.docker_configuration')} icon={Container}>
                        <div className='space-y-4'>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.docker_images')}</Label>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spells.form.default_docker_image_help')}
                                </p>
                                <div className='space-y-2'>
                                    {dockerImages.map((image, index) => (
                                        <div key={index} className='flex gap-2'>
                                            <Button
                                                type='button'
                                                size='sm'
                                                variant={
                                                    defaultDockerImage === image.value && image.value
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                onClick={() => setDefaultDockerImage(image.value)}
                                                disabled={!image.value}
                                                title={t('admin.spells.form.set_default_docker_image')}
                                            >
                                                <Star className='h-4 w-4' />
                                            </Button>
                                            <Input
                                                value={image.name}
                                                onChange={(e) => updateDockerImage(index, 'name', e.target.value)}
                                                placeholder='Java 8'
                                                className='flex-1'
                                            />
                                            <Input
                                                value={image.value}
                                                onChange={(e) => updateDockerImage(index, 'value', e.target.value)}
                                                placeholder='ghcr.io/parkervcp/yolks:java_8'
                                                className='flex-1'
                                            />
                                            <Button
                                                aria-label={t('common.delete')}
                                                type='button'
                                                size='sm'
                                                variant='destructive'
                                                onClick={() => removeDockerImage(index)}
                                            >
                                                <Trash2 className='h-4 w-4' />
                                            </Button>
                                        </div>
                                    ))}
                                    <Button type='button' size='sm' variant='outline' onClick={addDockerImage}>
                                        {t('admin.spells.form.add_docker_image')}
                                    </Button>
                                </div>
                            </div>
                            <div className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                                <div className='space-y-2'>
                                    <Label>{t('admin.spells.form.script_container')}</Label>
                                    <Input
                                        value={form.script_container}
                                        disabled={!!form.copy_script_from}
                                        onChange={(e) => setForm({ ...form, script_container: e.target.value })}
                                        placeholder='alpine:3.4'
                                    />
                                </div>
                                <div className='space-y-2'>
                                    <Label>{t('admin.spells.form.script_entry')}</Label>
                                    <Input
                                        value={form.script_entry}
                                        disabled={!!form.copy_script_from}
                                        onChange={(e) => setForm({ ...form, script_entry: e.target.value })}
                                        placeholder='ash'
                                    />
                                </div>
                            </div>
                            <div className='flex items-center space-x-2'>
                                <Checkbox
                                    id='force-ip'
                                    checked={form.force_outgoing_ip}
                                    onCheckedChange={(checked) =>
                                        setForm({ ...form, force_outgoing_ip: checked as boolean })
                                    }
                                />
                                <label htmlFor='force-ip' className='cursor-pointer text-sm font-medium'>
                                    {t('admin.spells.form.force_outgoing_ip')}
                                </label>
                            </div>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='features' className='space-y-4'>
                    <PageCard title={t('admin.spells.form.server_features')} icon={Zap}>
                        {form.config_from && (
                            <label className='mb-4 flex items-center gap-2'>
                                <Checkbox
                                    checked={inheritFeatures}
                                    onCheckedChange={(checked) => setInheritFeatures(checked === true)}
                                />
                                {t('admin.spells.form.inherit_features')}
                            </label>
                        )}
                        <div className='space-y-2'>
                            <Label>{t('admin.spells.form.features')}</Label>
                            <div className='space-y-2'>
                                {features.map((feature, index) => (
                                    <div key={index} className='flex gap-2'>
                                        <Input
                                            value={feature}
                                            onChange={(e) => updateFeature(index, e.target.value)}
                                            placeholder='eula'
                                            className='flex-1'
                                        />
                                        <Button
                                            aria-label={t('common.delete')}
                                            type='button'
                                            size='sm'
                                            variant='destructive'
                                            onClick={() => removeFeature(index)}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    </div>
                                ))}
                                <Button type='button' size='sm' variant='outline' onClick={addFeature}>
                                    {t('admin.spells.form.add_feature')}
                                </Button>
                            </div>
                        </div>
                    </PageCard>
                    <SpellCrashPolicyCard value={crashPolicy} onChange={setCrashPolicy} />
                </TabsContent>

                <TabsContent value='config' className='space-y-4'>
                    <PageCard title={t('admin.spells.form.server_configuration')} icon={FileCode}>
                        <SpellInheritanceField
                            realmId={form.realm_id}
                            spellId={spellId}
                            kind='config_from'
                            value={form.config_from}
                            onChange={(value) => setForm({ ...form, config_from: value })}
                        />
                        <div className='space-y-4'>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.file_denylist')}</Label>
                                <Textarea
                                    value={form.file_denylist}
                                    disabled={!!form.config_from}
                                    onChange={(e) => setForm({ ...form, file_denylist: e.target.value })}
                                    placeholder='["file1", "file2"]'
                                    rows={3}
                                />
                            </div>
                            <SpellConfigField
                                field='config_files'
                                value={form.config_files}
                                inheritable={!!form.config_from}
                                onChange={(value) => setForm({ ...form, config_files: value })}
                            />
                            <div className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                                <SpellConfigField
                                    field='config_startup'
                                    value={form.config_startup}
                                    inheritable={!!form.config_from}
                                    onChange={(value) => setForm({ ...form, config_startup: value })}
                                />
                                <SpellConfigField
                                    field='config_logs'
                                    value={form.config_logs}
                                    inheritable={!!form.config_from}
                                    onChange={(value) => setForm({ ...form, config_logs: value })}
                                />
                            </div>
                            <SpellConfigField
                                field='config_stop'
                                value={form.config_stop}
                                inheritable={!!form.config_from}
                                onChange={(value) => setForm({ ...form, config_stop: value })}
                            />
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='script' className='space-y-4'>
                    <PageCard title={t('admin.spells.form.installation_startup_scripts')} icon={Terminal}>
                        <SpellInheritanceField
                            realmId={form.realm_id}
                            spellId={spellId}
                            kind='copy_script_from'
                            value={form.copy_script_from}
                            onChange={(value) => setForm({ ...form, copy_script_from: value })}
                        />
                        <div className='space-y-4'>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.script_install')}</Label>
                                <Textarea
                                    value={form.script_install}
                                    disabled={!!form.copy_script_from}
                                    onChange={(e) => setForm({ ...form, script_install: e.target.value })}
                                    placeholder='#!/bin/bash...'
                                    rows={8}
                                    className='font-mono text-sm'
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.script_privilege')}</Label>
                                <Select
                                    value={form.script_is_privileged ? 'true' : 'false'}
                                    onChange={(e) =>
                                        setForm({ ...form, script_is_privileged: e.target.value === 'true' })
                                    }
                                >
                                    <option value='true'>{t('admin.spells.form.privileged')}</option>
                                    <option value='false'>{t('admin.spells.form.non_privileged')}</option>
                                </Select>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spells.form.script_privilege_help')}
                                </p>
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.startup_command')}</Label>
                                <Textarea
                                    value={form.startup}
                                    onChange={(e) => setForm({ ...form, startup: e.target.value })}
                                    placeholder='java -jar server.jar'
                                    rows={3}
                                />
                            </div>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='variables' className='space-y-6'>
                    <PageCard
                        title={t('admin.spells.variables.title')}
                        description={t('admin.spells.variables.description')}
                        icon={Settings}
                        action={
                            <Button
                                size='sm'
                                disabled={addingVariable || editingVariable !== null}
                                onClick={startAddVariable}
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('admin.spells.variables.add')}
                            </Button>
                        }
                    >
                        <div className='text-muted-foreground space-y-2 text-sm'>
                            <p>{t('admin.spells.variables.help_text')}</p>
                            <div className='space-y-1'>
                                <p className='text-foreground font-semibold'>
                                    {t('admin.spells.variables.field_types_help')}
                                </p>
                                <ul className='ml-2 list-inside list-disc space-y-0.5'>
                                    <li>{t('admin.spells.variables.field_types_info')}</li>
                                    <li>{t('admin.spells.variables.rules_info')}</li>
                                </ul>
                            </div>
                        </div>
                    </PageCard>

                    {addingVariable && (
                        <PageCard
                            title={t('admin.spells.variables.new')}
                            description={t('admin.spells.variables.adding')}
                            icon={Plus}
                            variant='default'
                            footer={
                                <div className='flex justify-end gap-2'>
                                    <Button size='sm' variant='outline' onClick={cancelVariableEdit}>
                                        {t('common.cancel')}
                                    </Button>
                                    <Button size='sm' onClick={submitVariable}>
                                        <Plus className='mr-2 h-4 w-4' />
                                        {t('admin.spells.variables.create_variable')}
                                    </Button>
                                </div>
                            }
                        >
                            <div className='space-y-4'>
                                <div className='grid grid-cols-1 gap-3 sm:grid-cols-2'>
                                    <div className='space-y-2'>
                                        <Label>
                                            {t('admin.spells.variables.name')}{' '}
                                            <span className='font-semibold text-red-500'>*</span>
                                        </Label>
                                        <Input
                                            value={variableForm.name}
                                            onChange={(e) => setVariableForm({ ...variableForm, name: e.target.value })}
                                            placeholder={t('ui.admin.spells.edit.serverPort')}
                                        />
                                    </div>
                                    <div className='space-y-2'>
                                        <Label>
                                            {t('admin.spells.variables.env_variable')}{' '}
                                            <span className='font-semibold text-red-500'>*</span>
                                        </Label>
                                        <Input
                                            value={variableForm.env_variable}
                                            onChange={(e) =>
                                                setVariableForm({ ...variableForm, env_variable: e.target.value })
                                            }
                                            placeholder='SERVER_PORT'
                                        />
                                    </div>
                                </div>
                                <div className='space-y-2'>
                                    <Label>
                                        {t('admin.spells.variables.description_label')}{' '}
                                        <span className='font-semibold text-red-500'>*</span>
                                    </Label>
                                    <Textarea
                                        value={variableForm.description}
                                        onChange={(e) =>
                                            setVariableForm({ ...variableForm, description: e.target.value })
                                        }
                                        placeholder={t('ui.admin.spells.edit.thePortThatTheServerWill')}
                                        rows={2}
                                    />
                                </div>
                                <div className='grid grid-cols-1 gap-3 sm:grid-cols-2'>
                                    <div className='space-y-2'>
                                        <Label>{t('admin.spells.variables.default_value')}</Label>
                                        <Input
                                            value={variableForm.default_value}
                                            onChange={(e) =>
                                                setVariableForm({ ...variableForm, default_value: e.target.value })
                                            }
                                            placeholder='25565'
                                        />
                                    </div>
                                    <div className='space-y-2'>
                                        <Label>{t('admin.spells.variables.field_type')}</Label>
                                        <Select
                                            value={variableForm.field_type}
                                            onChange={(e) =>
                                                setVariableForm({ ...variableForm, field_type: e.target.value })
                                            }
                                        >
                                            <option value='text'>{t('admin.spells.variables.field_types.text')}</option>
                                            <option value='number'>
                                                {t('admin.spells.variables.field_types.number')}
                                            </option>
                                            <option value='boolean'>
                                                {t('admin.spells.variables.field_types.boolean')}
                                            </option>
                                            <option value='select'>
                                                {t('admin.spells.variables.field_types.select')}
                                            </option>
                                            <option value='textarea'>
                                                {t('admin.spells.variables.field_types.textarea')}
                                            </option>
                                        </Select>
                                    </div>
                                </div>
                                <div className='space-y-2'>
                                    <Label>{t('admin.spells.variables.validation_rules')}</Label>
                                    <Input
                                        value={variableForm.rules}
                                        onChange={(e) => setVariableForm({ ...variableForm, rules: e.target.value })}
                                        placeholder='required|numeric|min:1|max:65535'
                                    />
                                </div>
                                <div className='flex items-center gap-6'>
                                    <div className='flex items-center space-x-2'>
                                        <Checkbox
                                            id='add-viewable'
                                            checked={variableForm.user_viewable === 'true'}
                                            onCheckedChange={(checked) =>
                                                setVariableForm({
                                                    ...variableForm,
                                                    user_viewable: checked ? 'true' : 'false',
                                                })
                                            }
                                        />
                                        <label htmlFor='add-viewable' className='cursor-pointer text-sm font-medium'>
                                            {t('admin.spells.variables.user_viewable')}
                                        </label>
                                    </div>
                                    <div className='flex items-center space-x-2'>
                                        <Checkbox
                                            id='add-editable'
                                            checked={variableForm.user_editable === 'true'}
                                            onCheckedChange={(checked) =>
                                                setVariableForm({
                                                    ...variableForm,
                                                    user_editable: checked ? 'true' : 'false',
                                                })
                                            }
                                        />
                                        <label htmlFor='add-editable' className='cursor-pointer text-sm font-medium'>
                                            {t('admin.spells.variables.user_editable')}
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </PageCard>
                    )}

                    <div className='space-y-3'>
                        {variables.map((variable) => (
                            <PageCard
                                key={variable.id}
                                title={variable.name}
                                description={variable.env_variable}
                                icon={Settings}
                                variant='default'
                                action={
                                    editingVariable?.id !== variable.id && (
                                        <div className='flex gap-2'>
                                            <Button
                                                aria-label={t('common.edit')}
                                                size='sm'
                                                variant='outline'
                                                disabled={addingVariable || editingVariable !== null}
                                                onClick={() => startEditVariable(variable)}
                                            >
                                                <Pencil className='h-4 w-4' />
                                            </Button>
                                            {confirmDeleteVariable === variable.id ? (
                                                <>
                                                    <Button
                                                        size='sm'
                                                        variant='destructive'
                                                        loading={deletingVariable}
                                                        onClick={() => deleteVariable(variable)}
                                                    >
                                                        {t('common.confirm')}
                                                    </Button>
                                                    <Button
                                                        size='sm'
                                                        variant='outline'
                                                        disabled={deletingVariable}
                                                        onClick={() => setConfirmDeleteVariable(null)}
                                                    >
                                                        {t('common.cancel')}
                                                    </Button>
                                                </>
                                            ) : (
                                                <Button
                                                    aria-label={t('common.delete')}
                                                    size='sm'
                                                    variant='destructive'
                                                    disabled={addingVariable || editingVariable !== null}
                                                    onClick={() => deleteVariable(variable)}
                                                >
                                                    <Trash2 className='h-4 w-4' />
                                                </Button>
                                            )}
                                        </div>
                                    )
                                }
                                footer={
                                    editingVariable?.id === variable.id && (
                                        <div className='flex justify-end gap-2'>
                                            <Button size='sm' variant='outline' onClick={cancelVariableEdit}>
                                                {t('common.cancel')}
                                            </Button>
                                            <Button size='sm' onClick={submitVariable}>
                                                <Pencil className='mr-2 h-4 w-4' />
                                                {t('admin.spells.variables.save_changes')}
                                            </Button>
                                        </div>
                                    )
                                }
                            >
                                {editingVariable?.id === variable.id ? (
                                    <div className='space-y-4'>
                                        <div className='grid grid-cols-1 gap-3 sm:grid-cols-2'>
                                            <div className='space-y-2'>
                                                <Label>
                                                    {t('admin.spells.variables.name')}{' '}
                                                    <span className='font-semibold text-red-500'>*</span>
                                                </Label>
                                                <Input
                                                    value={variableForm.name}
                                                    onChange={(e) =>
                                                        setVariableForm({ ...variableForm, name: e.target.value })
                                                    }
                                                />
                                            </div>
                                            <div className='space-y-2'>
                                                <Label>
                                                    {t('admin.spells.variables.env_variable')}{' '}
                                                    <span className='font-semibold text-red-500'>*</span>
                                                </Label>
                                                <Input
                                                    value={variableForm.env_variable}
                                                    onChange={(e) =>
                                                        setVariableForm({
                                                            ...variableForm,
                                                            env_variable: e.target.value,
                                                        })
                                                    }
                                                />
                                            </div>
                                        </div>
                                        <div className='space-y-2'>
                                            <Label>
                                                {t('admin.spells.variables.description_label')}{' '}
                                                <span className='font-semibold text-red-500'>*</span>
                                            </Label>
                                            <Textarea
                                                value={variableForm.description}
                                                onChange={(e) =>
                                                    setVariableForm({
                                                        ...variableForm,
                                                        description: e.target.value,
                                                    })
                                                }
                                                rows={2}
                                            />
                                        </div>
                                        <div className='grid grid-cols-1 gap-3 sm:grid-cols-2'>
                                            <div className='space-y-2'>
                                                <Label>{t('admin.spells.variables.default_value')}</Label>
                                                <Input
                                                    value={variableForm.default_value}
                                                    onChange={(e) =>
                                                        setVariableForm({
                                                            ...variableForm,
                                                            default_value: e.target.value,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className='space-y-2'>
                                                <Label>{t('admin.spells.variables.field_type')}</Label>
                                                <Select
                                                    value={variableForm.field_type}
                                                    onChange={(e) =>
                                                        setVariableForm({
                                                            ...variableForm,
                                                            field_type: e.target.value,
                                                        })
                                                    }
                                                >
                                                    <option value='text'>
                                                        {t('admin.spells.variables.field_types.text')}
                                                    </option>
                                                    <option value='number'>
                                                        {t('admin.spells.variables.field_types.number')}
                                                    </option>
                                                    <option value='boolean'>
                                                        {t('admin.spells.variables.field_types.boolean')}
                                                    </option>
                                                    <option value='select'>
                                                        {t('admin.spells.variables.field_types.select')}
                                                    </option>
                                                    <option value='textarea'>
                                                        {t('admin.spells.variables.field_types.textarea')}
                                                    </option>
                                                </Select>
                                            </div>
                                        </div>
                                        <div className='space-y-2'>
                                            <Label>{t('admin.spells.variables.validation_rules')}</Label>
                                            <Input
                                                value={variableForm.rules}
                                                onChange={(e) =>
                                                    setVariableForm({ ...variableForm, rules: e.target.value })
                                                }
                                                placeholder='required|numeric|min:1|max:65535'
                                            />
                                        </div>
                                        <div className='flex items-center gap-6'>
                                            <div className='flex items-center space-x-2'>
                                                <Checkbox
                                                    id={`edit-viewable-${variable.id}`}
                                                    checked={variableForm.user_viewable === 'true'}
                                                    onCheckedChange={(checked) =>
                                                        setVariableForm({
                                                            ...variableForm,
                                                            user_viewable: checked ? 'true' : 'false',
                                                        })
                                                    }
                                                />
                                                <label
                                                    htmlFor={`edit-viewable-${variable.id}`}
                                                    className='cursor-pointer text-sm font-medium'
                                                >
                                                    {t('admin.spells.variables.user_viewable')}
                                                </label>
                                            </div>
                                            <div className='flex items-center space-x-2'>
                                                <Checkbox
                                                    id={`edit-editable-${variable.id}`}
                                                    checked={variableForm.user_editable === 'true'}
                                                    onCheckedChange={(checked) =>
                                                        setVariableForm({
                                                            ...variableForm,
                                                            user_editable: checked ? 'true' : 'false',
                                                        })
                                                    }
                                                />
                                                <label
                                                    htmlFor={`edit-editable-${variable.id}`}
                                                    className='cursor-pointer text-sm font-medium'
                                                >
                                                    {t('admin.spells.variables.user_editable')}
                                                </label>
                                            </div>
                                        </div>
                                    </div>
                                ) : (
                                    <div className='space-y-3'>
                                        <p className='text-muted-foreground text-sm leading-relaxed'>
                                            {variable.description}
                                        </p>
                                        <div className='grid grid-cols-2 gap-4 text-sm'>
                                            <div className='space-y-2'>
                                                <div className='flex justify-between'>
                                                    <span className='text-muted-foreground'>
                                                        {t('ui.admin.spells.edit.defaultValue')}
                                                    </span>
                                                    <span className='font-mono text-xs'>
                                                        {variable.default_value || '-'}
                                                    </span>
                                                </div>
                                                <div className='flex justify-between'>
                                                    <span className='text-muted-foreground'>
                                                        {t('ui.admin.spells.edit.fieldType')}
                                                    </span>
                                                    <Badge variant='outline' className='text-xs'>
                                                        {variable.field_type || 'text'}
                                                    </Badge>
                                                </div>
                                            </div>
                                            <div className='space-y-2'>
                                                <div className='flex justify-between'>
                                                    <span className='text-muted-foreground'>
                                                        {t('ui.admin.spells.edit.userViewable')}
                                                    </span>
                                                    <Badge
                                                        variant={
                                                            isEnabled(variable.user_viewable) ? 'default' : 'secondary'
                                                        }
                                                        className='text-xs'
                                                    >
                                                        {isEnabled(variable.user_viewable)
                                                            ? t('common.yes')
                                                            : t('common.no')}
                                                    </Badge>
                                                </div>
                                                <div className='flex justify-between'>
                                                    <span className='text-muted-foreground'>
                                                        {t('ui.admin.spells.edit.userEditable')}
                                                    </span>
                                                    <Badge
                                                        variant={
                                                            isEnabled(variable.user_editable) ? 'default' : 'secondary'
                                                        }
                                                        className='text-xs'
                                                    >
                                                        {isEnabled(variable.user_editable)
                                                            ? t('common.yes')
                                                            : t('common.no')}
                                                    </Badge>
                                                </div>
                                            </div>
                                        </div>
                                        {variable.rules && (
                                            <div className='border-t pt-2 text-sm'>
                                                <span className='text-muted-foreground'>
                                                    {t('ui.admin.spells.edit.validationRules')}
                                                </span>
                                                <code className='bg-muted ml-2 rounded px-2 py-1 font-mono text-xs'>
                                                    {variable.rules}
                                                </code>
                                            </div>
                                        )}
                                    </div>
                                )}
                            </PageCard>
                        ))}
                    </div>

                    {!addingVariable && variables.length === 0 && (
                        <div className='py-8 text-center'>
                            <Settings className='text-muted-foreground mx-auto mb-3 h-6 w-6' />
                            <p className='text-muted-foreground text-sm'>{t('admin.spells.variables.no_variables')}</p>
                            <p className='text-muted-foreground mt-1 text-xs'>
                                {t('admin.spells.variables.no_variables_help')}
                            </p>
                        </div>
                    )}
                </TabsContent>

                <TabsContent value='versions' className='space-y-6'>
                    <SpellVersionsPanel
                        spellId={Number(spellId)}
                        onSpellChanged={() => setReloadKey((key) => key + 1)}
                        hasUnsavedEdits={unsaved}
                    />
                </TabsContent>
            </Tabs>

            <WidgetRenderer widgets={getWidgets('admin-spells-edit', 'bottom-of-page')} context={{ id: spellId }} />

            <UnsavedChangesBar
                dirty={unsaved}
                saving={saving}
                onSave={() => void handleSave()}
                onDiscard={() => {
                    const saved = restoreSaved();
                    if (!saved) return;
                    setForm(saved.form);
                    setDockerImages(saved.dockerImages);
                    setDefaultDockerImage(saved.defaultDockerImage);
                    setFeatures(saved.features);
                    setInheritFeatures(saved.inheritFeatures);
                    setCrashPolicy(saved.crashPolicy);
                }}
            />
        </div>
    );
}
