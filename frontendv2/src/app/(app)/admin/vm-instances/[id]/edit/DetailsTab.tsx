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
import { Label } from '@/components/ui/label';
import { Server, Search as SearchIcon, Save } from 'lucide-react';
import type { OwnerUser } from './types';
import { Sensitive } from '@/components/common/Sensitive';
import { SettingToggleCard } from '@/components/admin/SettingToggleCard';
import { SystemBadge } from '@/components/admin/SystemBadge';

interface DetailsTabProps {
    hostname: string;
    setHostname: (v: string) => void;
    notes: string;
    setNotes: (v: string) => void;
    expiresAt: string | null;
    setExpiresAt: (v: string | null) => void;
    selectedOwner: OwnerUser | null;
    setSelectedOwner: (v: OwnerUser | null) => void;
    isSystem: boolean;
    setIsSystem: (v: boolean) => void;
    onOpenOwnerModal: () => void;
    onSave: (e: React.FormEvent) => void;
    saving: boolean;
    isLxc?: boolean;
    dnsNameserver?: string;
    setDnsNameserver?: (v: string) => void;
    dnsSearchDomain?: string;
    setDnsSearchDomain?: (v: string) => void;
}

export function DetailsTab({
    hostname,
    setHostname,
    notes,
    setNotes,
    expiresAt,
    setExpiresAt,
    selectedOwner,
    setSelectedOwner,
    isSystem,
    setIsSystem,
    onOpenOwnerModal,
    onSave,
    saving,
    isLxc,
    dnsNameserver = '',
    setDnsNameserver,
    dnsSearchDomain = '',
    setDnsSearchDomain,
}: DetailsTabProps) {
    const { t } = useTranslation();

    return (
        <form onSubmit={onSave} data-fp-save-shortcut>
            <PageCard title={t('admin.vmInstances.edit_tabs.details')} icon={Server}>
                <div className='space-y-4'>
                    <div>
                        <Label>{t('admin.vmInstances.hostname')}</Label>
                        <Input
                            value={hostname}
                            onChange={(e) => setHostname(e.target.value)}
                            placeholder='e.g. my-vm'
                            className='bg-muted/30 mt-1 h-9'
                        />
                    </div>
                    <div>
                        <Label>{t('admin.vmInstances.notes')}</Label>
                        <Input
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            placeholder={t('ui.admin.vmInstances.edit.detailsTab.optionalNotes')}
                            className='bg-muted/30 mt-1 min-h-[80px]'
                        />
                    </div>
                    <div>
                        <Label>{t('admin.vmInstances.expires_at')}</Label>
                        <Input
                            type='datetime-local'
                            value={expiresAt || ''}
                            onChange={(e) => setExpiresAt(e.target.value || null)}
                            className='bg-muted/30 mt-1 h-9'
                        />
                        <p className='text-muted-foreground mt-1 text-xs'>{t('admin.vmInstances.expires_at_help')}</p>
                    </div>
                    {isLxc && setDnsNameserver != null && setDnsSearchDomain != null && (
                        <>
                            <div>
                                <Label>{t('admin.vmInstances.dns_server')}</Label>
                                <Input
                                    value={dnsNameserver}
                                    onChange={(e) => setDnsNameserver(e.target.value)}
                                    placeholder='e.g. 1.1.1.1 8.8.8.8'
                                    className='bg-muted/30 mt-1 h-9'
                                />
                            </div>
                            <div>
                                <Label>{t('admin.vmInstances.dns_domain')}</Label>
                                <Input
                                    value={dnsSearchDomain}
                                    onChange={(e) => setDnsSearchDomain(e.target.value)}
                                    placeholder='e.g. local'
                                    className='bg-muted/30 mt-1 h-9'
                                />
                            </div>
                        </>
                    )}
                    <SettingToggleCard
                        title={t('admin.system_resources.vm_toggle')}
                        description={t('admin.system_resources.vm_toggle_edit_help')}
                        checked={isSystem}
                        onCheckedChange={setIsSystem}
                    />
                    {isSystem ? (
                        <div className='border-primary/20 bg-primary/5 flex items-start gap-3 rounded-lg border p-4'>
                            <SystemBadge />
                            <p className='text-muted-foreground text-xs'>{t('admin.system_resources.vm_no_owner')}</p>
                        </div>
                    ) : (
                        <div>
                            <Label>{t('admin.vmInstances.owner')}</Label>
                            <div className='mt-1 flex gap-2'>
                                <div className='fp-surface-inset text-foreground flex h-9 flex-1 items-center rounded-md border px-3 text-sm'>
                                    {selectedOwner ? (
                                        <span>
                                            {selectedOwner.username || selectedOwner.uuid}
                                            {selectedOwner.email ? (
                                                <>
                                                    {' '}
                                                    (<Sensitive>{selectedOwner.email}</Sensitive>)
                                                </>
                                            ) : null}
                                        </span>
                                    ) : (
                                        <span className='text-muted-foreground'>
                                            {t('admin.vmInstances.no_owner_assigned')}
                                        </span>
                                    )}
                                </div>
                                <Button
                                    type='button'
                                    variant='outline'
                                    size='icon'
                                    onClick={onOpenOwnerModal}
                                    className='h-9 w-9'
                                    aria-label={t('common.search')}
                                >
                                    <SearchIcon className='h-4 w-4' />
                                </Button>
                                {selectedOwner && (
                                    <Button
                                        type='button'
                                        size='icon'
                                        variant='ghost'
                                        onClick={() => setSelectedOwner(null)}
                                        className='h-11 w-11'
                                    >
                                        ×
                                    </Button>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            </PageCard>
            <div className='mt-4 flex justify-end'>
                <Button type='submit' loading={saving}>
                    <Save className='mr-2 h-4 w-4' />
                    {t('common.saveChanges')}
                </Button>
            </div>
        </form>
    );
}
