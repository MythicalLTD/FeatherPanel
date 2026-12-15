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
import { useRouter, useSearchParams } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Select } from '@/components/ui/select-native';
import { Tabs, TabsContent, TabsTrigger } from '@/components/ui/tabs';
import { ScrollableTabsList } from '@/components/ui/scrollable-tabs-list';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import { toast } from 'sonner';
import { Sparkles, ArrowLeft, Trash2, Plus, Container, Zap, FileCode, Terminal, Star } from 'lucide-react';
import { PageCard } from '@/components/featherui/PageCard';
import { ImageAttachmentField } from '@/components/featherui/ImageAttachmentField';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { SpellInheritanceField } from '@/components/admin/SpellInheritanceField';
import { SpellConfigField } from '@/components/admin/SpellConfigField';
import { spellConfigPayload } from '@/lib/spellConfig';
import { UnsavedChangesBar } from '@/components/featherui/UnsavedChangesBar';
import {
    EMPTY_SPELL_CRASH_POLICY,
    SpellCrashPolicyCard,
    spellCrashPolicyPayload,
    spellCrashPolicyValid,
    type SpellCrashPolicyForm,
} from '@/components/admin/spells/SpellCrashPolicyCard';
import { useFormBaseline } from '@/hooks/useFormBaseline';

interface Realm {
    id: number;
    name: string;
}

export default function CreateSpellPage() {
    const { t } = useTranslation();
    const router = useRouter();
    const searchParams = useSearchParams();
    const realmIdParam = searchParams?.get('realm_id');

    const [saving, setSaving] = useState(false);
    const [activeTab, setActiveTab] = useState('general');
    const [realms, setRealms] = useState<Realm[]>([]);

    const [form, setForm] = useState({
        name: '',
        author: '',
        description: '',
        realm_id: realmIdParam || '',
        config_from: '',
        copy_script_from: '',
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
    const { dirty: unsaved, restore: restoreForm } = useFormBaseline(form, { trackFromStart: true });

    const [dockerImages, setDockerImages] = useState<{ name: string; value: string }[]>([]);
    const [defaultDockerImage, setDefaultDockerImage] = useState('');
    const [features, setFeatures] = useState<string[]>([]);
    const [inheritFeatures, setInheritFeatures] = useState(false);
    const [crashPolicy, setCrashPolicy] = useState<SpellCrashPolicyForm>(EMPTY_SPELL_CRASH_POLICY);

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-spells-create');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const fetchRealms = async () => {
            try {
                const { data } = await axios.get('/api/admin/realms');
                setRealms(data.data.realms || []);
            } catch (error) {
                console.error('Error fetching realms:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.realms.messages.fetch_failed'));
            }
        };
        fetchRealms();
    }, [t]);

    const handleCreate = async () => {
        if (!form.name || !form.realm_id) {
            toast.error(t('admin.spells.messages.name_realm_required'));
            return;
        }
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

            await axios.put('/api/admin/spells', {
                ...form,
                ...spellConfigPayload(form),
                config_from: form.config_from ? Number(form.config_from) : null,
                copy_script_from: form.copy_script_from ? Number(form.copy_script_from) : null,
                docker_images: JSON.stringify(dockerImagesObj),
                default_docker_image: defaultDockerImage || null,
                features: form.config_from && inheritFeatures ? null : JSON.stringify(features),
                ...spellCrashPolicyPayload(crashPolicy),
            });

            toast.success(t('admin.spells.messages.created'));
            router.push('/admin/spells');
        } catch (error) {
            console.error('Error creating spell:', error);
            toast.error(
                axios.isAxiosError(error)
                    ? getApiErrorMessage(error, t, 'admin.spells.messages.create_failed')
                    : t('admin.spells.messages.invalid_config'),
            );
        } finally {
            setSaving(false);
        }
    };

    const addDockerImage = () => {
        const next = [...dockerImages, { name: '', value: '' }];
        setDockerImages(next);
        if (!defaultDockerImage && next.length === 1) {
            setDefaultDockerImage('');
        }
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

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-spells-create', 'top-of-page')} />

            <PageHeader
                title={t('admin.spells.form.create_title')}
                description={t('admin.spells.form.create_description')}
                icon={Sparkles}
                actions={
                    <div className='flex items-center gap-2'>
                        <Button variant='outline' onClick={() => router.push('/admin/spells')}>
                            <ArrowLeft className='mr-2 h-4 w-4' />
                            {t('common.back')}
                        </Button>
                        <Button onClick={handleCreate} loading={saving} data-fp-save-shortcut>
                            {t('admin.spells.form.submit_create')}
                        </Button>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-spells-create', 'after-header')} />

            <Tabs value={activeTab} onValueChange={setActiveTab}>
                <ScrollableTabsList className='flex h-auto w-full md:grid md:grid-cols-5'>
                    <TabsTrigger value='general'>{t('admin.spells.tabs.general')}</TabsTrigger>
                    <TabsTrigger value='docker'>{t('admin.spells.tabs.docker')}</TabsTrigger>
                    <TabsTrigger value='features'>{t('admin.spells.tabs.features')}</TabsTrigger>
                    <TabsTrigger value='config'>{t('admin.spells.tabs.config')}</TabsTrigger>
                    <TabsTrigger value='script'>{t('admin.spells.tabs.script')}</TabsTrigger>
                </ScrollableTabsList>

                <TabsContent value='general' className='space-y-4'>
                    <PageCard title={t('admin.spells.form.basic_information')} icon={Sparkles}>
                        <div className='space-y-4'>
                            <div className='grid grid-cols-2 gap-4'>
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
                                    <Label>
                                        {t('admin.spells.form.realm')}{' '}
                                        <span className='font-semibold text-red-500'>*</span>
                                    </Label>
                                    <Select
                                        value={form.realm_id}
                                        onChange={(e) => setForm({ ...form, realm_id: e.target.value })}
                                    >
                                        <option value=''>{t('admin.spells.form.realm_placeholder')}</option>
                                        {realms.map((realm) => (
                                            <option key={realm.id} value={realm.id}>
                                                {realm.name}
                                            </option>
                                        ))}
                                    </Select>
                                </div>
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.spells.form.author')}</Label>
                                <Input
                                    value={form.author}
                                    onChange={(e) => setForm({ ...form, author: e.target.value })}
                                />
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
                                        <Plus className='mr-2 h-4 w-4' />
                                        {t('admin.spells.form.add_docker_image')}
                                    </Button>
                                </div>
                            </div>
                            <div className='grid grid-cols-2 gap-4'>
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
                                    <Plus className='mr-2 h-4 w-4' />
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
            </Tabs>

            <WidgetRenderer widgets={getWidgets('admin-spells-create', 'bottom-of-page')} />

            <UnsavedChangesBar
                dirty={unsaved}
                saving={saving}
                onSave={() => void handleCreate()}
                onDiscard={() => {
                    const saved = restoreForm();
                    if (saved) setForm(saved);
                }}
                saveLabel={t('common.create')}
            />
        </div>
    );
}
