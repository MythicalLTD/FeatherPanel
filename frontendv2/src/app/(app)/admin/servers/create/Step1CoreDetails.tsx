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

import { useTranslation } from '@/contexts/TranslationContext';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { SettingToggleCard } from '@/components/admin/SettingToggleCard';
import { Label } from '@/components/ui/label';
import { Settings, Search, UserCircle } from 'lucide-react';
import { StepProps, User } from './types';
import { Sensitive } from '@/components/common/Sensitive';
import { SystemBadge } from '@/components/admin/SystemBadge';

interface Step1Props extends StepProps {
    owners: User[];
    ownerSearch: string;
    setOwnerSearch: (val: string) => void;
    ownerModalOpen: boolean;
    setOwnerModalOpen: (val: boolean) => void;
    fetchOwners: () => void;
}

export function Step1CoreDetails({
    formData,
    setFormData,
    selectedEntities,
    setOwnerModalOpen,
    fetchOwners,
}: Step1Props) {
    const { t } = useTranslation();

    const openOwnerModal = () => {
        fetchOwners();
        setOwnerModalOpen(true);
    };

    return (
        <div className='space-y-8'>
            <PageCard
                title={t('admin.servers.form.wizard.step1_title')}
                icon={Settings}
                className='animate-in fade-in-0 slide-in-from-right-4 duration-300'
            >
                <div className='space-y-6'>
                    <div className='space-y-3'>
                        <Label className='flex items-center gap-1.5'>
                            {t('admin.servers.form.name')}
                            <span className='font-semibold text-red-500'>*</span>
                        </Label>
                        <Input
                            value={formData.name}
                            onChange={(e) => setFormData((prev) => ({ ...prev, name: e.target.value }))}
                            placeholder={t('ui.admin.servers.create.step1CoreDetails.myServer')}
                            className='bg-muted/30'
                        />
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.name_help')}</p>
                    </div>

                    <div className='space-y-3'>
                        <Label className='flex items-center gap-1.5'>{t('admin.servers.form.description')}</Label>
                        <Input
                            value={formData.description}
                            onChange={(e) => setFormData((prev) => ({ ...prev, description: e.target.value }))}
                            placeholder={t('ui.admin.servers.create.step1CoreDetails.aBriefDescription')}
                            className='bg-muted/30'
                        />
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.description_help')}</p>
                    </div>

                    <SettingToggleCard
                        title={t('admin.system_resources.server_toggle')}
                        description={t('admin.system_resources.server_toggle_help')}
                        checked={formData.isSystem}
                        onCheckedChange={(checked) => setFormData((prev) => ({ ...prev, isSystem: checked }))}
                    />

                    {formData.isSystem ? (
                        <div className='border-primary/20 bg-primary/5 flex items-start gap-3 rounded-lg border p-4'>
                            <SystemBadge />
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.system_resources.server_no_owner')}
                            </p>
                        </div>
                    ) : (
                        <div className='space-y-3'>
                            <Label className='flex items-center gap-1.5'>
                                {t('admin.servers.form.owner')}
                                <span className='font-semibold text-red-500'>*</span>
                            </Label>
                            <div className='flex gap-2'>
                                <div
                                    role='button'
                                    tabIndex={0}
                                    className='fp-surface-inset focus-visible:ring-ring flex h-9 flex-1 cursor-pointer items-center rounded-md border px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-offset-2'
                                    onClick={openOwnerModal}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter' || e.key === ' ') {
                                            e.preventDefault();
                                            openOwnerModal();
                                        }
                                    }}
                                >
                                    {selectedEntities.owner ? (
                                        <div className='flex items-center gap-2'>
                                            <UserCircle className='text-primary h-4 w-4' />
                                            <span className='text-foreground font-medium'>
                                                {selectedEntities.owner.username}
                                            </span>
                                            <span className='text-muted-foreground'>
                                                (<Sensitive>{selectedEntities.owner.email}</Sensitive>)
                                            </span>
                                        </div>
                                    ) : (
                                        <span className='text-muted-foreground'>
                                            {t('admin.servers.form.select_owner')}
                                        </span>
                                    )}
                                </div>
                                <Button
                                    aria-label={t('common.search')}
                                    variant='outline'
                                    type='button'
                                    size='icon'
                                    onClick={openOwnerModal}
                                >
                                    <Search className='h-4 w-4' />
                                </Button>
                            </div>
                            <p className='text-muted-foreground text-xs'>{t('admin.servers.form.owner_help')}</p>
                        </div>
                    )}

                    <SettingToggleCard
                        title={t('admin.servers.form.skip_scripts')}
                        description={t('admin.servers.form.skip_scripts_help')}
                        checked={formData.skipScripts}
                        onCheckedChange={(checked) => setFormData((prev) => ({ ...prev, skipScripts: checked }))}
                    />

                    <SettingToggleCard
                        title={t('admin.servers.edit.details.show_on_status')}
                        description={t('admin.servers.edit.details.show_on_status_help')}
                        checked={formData.showOnStatus}
                        onCheckedChange={(checked) => setFormData((prev) => ({ ...prev, showOnStatus: checked }))}
                    />

                    <SettingToggleCard
                        title={t('admin.servers.edit.details.auto_start')}
                        description={t('admin.servers.edit.details.auto_start_help')}
                        checked={formData.autoStart}
                        onCheckedChange={(checked) => setFormData((prev) => ({ ...prev, autoStart: checked }))}
                    />

                    <div className='fp-surface-inset space-y-3 rounded-lg border p-4'>
                        <Label>{t('admin.servers.edit.details.auto_start_delay')}</Label>
                        <Input
                            type='number'
                            min={0}
                            max={3600}
                            value={formData.autoStartDelay}
                            disabled={!formData.autoStart}
                            onChange={(e) =>
                                setFormData((prev) => ({
                                    ...prev,
                                    autoStartDelay: Math.max(0, Math.min(3600, parseInt(e.target.value) || 0)),
                                }))
                            }
                            className='bg-muted/30'
                        />
                        <p className='text-muted-foreground text-xs'>
                            {t('admin.servers.edit.details.auto_start_delay_help')}
                        </p>
                    </div>
                </div>
            </PageCard>
        </div>
    );
}
