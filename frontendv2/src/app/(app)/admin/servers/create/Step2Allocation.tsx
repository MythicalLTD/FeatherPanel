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
import { HideIpsToggle } from '@/components/preferences/HideIpsToggle';
import { maskEndpoint } from '@/lib/ip-mask';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Label } from '@/components/ui/label';
import { Network, Search, MapPin, Server, Plug, Gauge, Hand } from 'lucide-react';
import { cn } from '@/lib/utils';
import { StepProps, Location, Node, Allocation } from './types';
import { Sensitive } from '@/components/common/Sensitive';
import { AutoNodePreview, usePlacementPreview } from './AutoNodePreview';

interface Step2Props extends StepProps {
    locations: Location[];
    nodes: Node[];
    allocations: Allocation[];
    locationModalOpen: boolean;
    setLocationModalOpen: (val: boolean) => void;
    nodeModalOpen: boolean;
    setNodeModalOpen: (val: boolean) => void;
    allocationModalOpen: boolean;
    setAllocationModalOpen: (val: boolean) => void;
    fetchLocations: () => void;
    fetchNodes: () => void;
    fetchAllocations: () => void;
    /** Automatic node selection is turned on in the panel settings. */
    autoNodeEnabled: boolean;
    onAutoNodeChange: (auto: boolean) => void;
}

export function Step2Allocation({
    formData,
    selectedEntities,
    setLocationModalOpen,
    setNodeModalOpen,
    setAllocationModalOpen,
    fetchLocations,
    fetchNodes,
    fetchAllocations,
    autoNodeEnabled,
    onAutoNodeChange,
}: Step2Props) {
    const { t } = useTranslation();
    const autoNode = autoNodeEnabled && formData.autoNode;
    const preview = usePlacementPreview(
        {
            locationId: formData.locationId,
            memory: formData.memoryUnlimited ? 0 : formData.memory,
            disk: formData.diskUnlimited ? 0 : formData.disk,
        },
        autoNode,
    );

    const openLocationModal = () => {
        fetchLocations();
        setLocationModalOpen(true);
    };

    const openNodeModal = () => {
        if (!formData.locationId) return;
        fetchNodes();
        setNodeModalOpen(true);
    };

    const openAllocationModal = () => {
        if (!formData.nodeId) return;
        fetchAllocations();
        setAllocationModalOpen(true);
    };

    return (
        <div className='space-y-8'>
            <PageCard
                title={t('admin.servers.form.wizard.step2_title')}
                icon={Network}
                className='animate-in fade-in-0 slide-in-from-right-4 duration-300'
            >
                <div className='space-y-6'>
                    <div className='space-y-3'>
                        <Label className='flex items-center gap-1.5'>
                            {t('admin.servers.form.location')}
                            <span className='font-semibold text-red-500'>*</span>
                        </Label>
                        <div className='flex gap-2'>
                            <div
                                role='button'
                                tabIndex={0}
                                className='fp-surface-inset focus-visible:ring-ring flex h-9 flex-1 cursor-pointer items-center rounded-md border px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-offset-2'
                                onClick={openLocationModal}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' || e.key === ' ') {
                                        e.preventDefault();
                                        openLocationModal();
                                    }
                                }}
                            >
                                {selectedEntities.location ? (
                                    <div className='flex items-center gap-2'>
                                        <MapPin className='text-primary h-4 w-4' />
                                        <span className='text-foreground font-medium'>
                                            {selectedEntities.location.name}
                                        </span>
                                    </div>
                                ) : (
                                    <span className='text-muted-foreground'>
                                        {t('admin.servers.form.select_location')}
                                    </span>
                                )}
                            </div>
                            <Button
                                aria-label={t('common.search')}
                                variant='outline'
                                type='button'
                                size='icon'
                                onClick={openLocationModal}
                            >
                                <Search className='h-4 w-4' />
                            </Button>
                        </div>
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.location_help')}</p>
                    </div>

                    {autoNodeEnabled && (
                        <div className={cn('space-y-3', !formData.locationId && 'pointer-events-none opacity-50')}>
                            <Label>{t('admin.servers.form.auto_node.placement')}</Label>
                            <div role='radiogroup' className='grid gap-3 sm:grid-cols-2'>
                                {(
                                    [
                                        { auto: true, icon: Gauge, key: 'auto' },
                                        { auto: false, icon: Hand, key: 'manual' },
                                    ] as const
                                ).map((option) => {
                                    const selected = autoNode === option.auto;
                                    return (
                                        <button
                                            key={option.key}
                                            type='button'
                                            role='radio'
                                            aria-checked={selected}
                                            onClick={() => {
                                                if (selected) return;
                                                onAutoNodeChange(option.auto);
                                            }}
                                            className={cn(
                                                'focus-visible:ring-ring flex items-start gap-3 rounded-lg border p-4 text-left outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                                selected
                                                    ? 'border-primary bg-primary/5'
                                                    : 'border-border/50 bg-muted/20 hover:bg-muted/40',
                                            )}
                                        >
                                            <option.icon
                                                className={cn(
                                                    'mt-0.5 h-4 w-4 shrink-0',
                                                    selected ? 'text-primary' : 'text-muted-foreground',
                                                )}
                                            />
                                            <span className='space-y-1'>
                                                <span className='text-foreground block text-sm font-medium'>
                                                    {t(`admin.servers.form.auto_node.option_${option.key}`)}
                                                </span>
                                                <span className='text-muted-foreground block text-xs'>
                                                    {t(`admin.servers.form.auto_node.option_${option.key}_help`)}
                                                </span>
                                            </span>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    {autoNode ? (
                        <div className={cn('space-y-3', !formData.locationId && 'pointer-events-none opacity-50')}>
                            <AutoNodePreview state={preview} />
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.servers.form.auto_node.preview_help')}
                            </p>
                        </div>
                    ) : (
                        <>
                            <div className={cn('space-y-3', !formData.locationId && 'pointer-events-none opacity-50')}>
                                <Label className='flex items-center gap-1.5'>
                                    {t('admin.servers.form.node')}
                                    <span className='font-semibold text-red-500'>*</span>
                                </Label>
                                <div className='flex gap-2'>
                                    <div
                                        role='button'
                                        tabIndex={formData.locationId ? 0 : -1}
                                        className={cn(
                                            'fp-surface-inset focus-visible:ring-ring flex h-11 flex-1 items-center rounded-lg border px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                            formData.locationId ? 'cursor-pointer' : 'cursor-not-allowed opacity-50',
                                        )}
                                        onClick={openNodeModal}
                                        onKeyDown={(e) => {
                                            if (!formData.locationId) return;
                                            if (e.key === 'Enter' || e.key === ' ') {
                                                e.preventDefault();
                                                openNodeModal();
                                            }
                                        }}
                                    >
                                        {selectedEntities.node ? (
                                            <div className='flex items-center gap-2'>
                                                <Server className='text-primary h-4 w-4' />
                                                <span className='text-foreground font-medium'>
                                                    {selectedEntities.node.name}
                                                </span>
                                                <span className='text-muted-foreground text-xs'>
                                                    (<Sensitive>{selectedEntities.node.fqdn}</Sensitive>)
                                                </span>
                                            </div>
                                        ) : (
                                            <span className='text-muted-foreground'>
                                                {t('admin.servers.form.select_node')}
                                            </span>
                                        )}
                                    </div>
                                    <Button
                                        aria-label={t('common.search')}
                                        variant='outline'
                                        type='button'
                                        size='icon'
                                        onClick={openNodeModal}
                                        disabled={!formData.locationId}
                                    >
                                        <Search className='h-4 w-4' />
                                    </Button>
                                </div>
                                <p className='text-muted-foreground text-xs'>{t('admin.servers.form.node_help')}</p>
                            </div>

                            <div className={cn('space-y-3', !formData.nodeId && 'pointer-events-none opacity-50')}>
                                <Label className='flex items-center gap-1.5'>
                                    {t('admin.servers.form.allocation')}
                                    <span className='font-semibold text-red-500'>*</span>
                                </Label>
                                <div className='flex gap-2'>
                                    <div
                                        role='button'
                                        tabIndex={formData.nodeId ? 0 : -1}
                                        className={cn(
                                            'fp-surface-inset focus-visible:ring-ring flex h-11 flex-1 items-center rounded-lg border px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                            formData.nodeId ? 'cursor-pointer' : 'cursor-not-allowed opacity-50',
                                        )}
                                        onClick={openAllocationModal}
                                        onKeyDown={(e) => {
                                            if (!formData.nodeId) return;
                                            if (e.key === 'Enter' || e.key === ' ') {
                                                e.preventDefault();
                                                openAllocationModal();
                                            }
                                        }}
                                    >
                                        {selectedEntities.allocation ? (
                                            <div className='flex items-center gap-2'>
                                                <Plug className='text-primary h-4 w-4' />
                                                <span className='text-foreground font-medium'>
                                                    <Sensitive>
                                                        {maskEndpoint(
                                                            selectedEntities.allocation.ip,
                                                            selectedEntities.allocation.port,
                                                            false,
                                                        )}
                                                    </Sensitive>
                                                </span>
                                            </div>
                                        ) : (
                                            <span className='text-muted-foreground'>
                                                {t('admin.servers.form.select_allocation')}
                                            </span>
                                        )}
                                    </div>
                                    <Button
                                        aria-label={t('common.search')}
                                        variant='outline'
                                        type='button'
                                        size='icon'
                                        onClick={openAllocationModal}
                                        disabled={!formData.nodeId}
                                    >
                                        <Search className='h-4 w-4' />
                                    </Button>
                                </div>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.servers.form.allocation_help')}
                                </p>
                            </div>
                        </>
                    )}

                    <HideIpsToggle />
                </div>
            </PageCard>
        </div>
    );
}
