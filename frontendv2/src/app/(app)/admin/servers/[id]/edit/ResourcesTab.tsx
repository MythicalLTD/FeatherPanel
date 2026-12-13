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
import { Input } from '@/components/featherui/Input';
import { SizeInput } from '@/components/featherui/SizeInput';
import { Label } from '@/components/ui/label';
import { Button } from '@/components/featherui/Button';
import { SERVER_RESOURCE_LIMITS } from '@/lib/server-utils';
import { TabProps } from './types';

export function ResourcesTab({
    form,
    setForm,
    errors,
    onSizeValidityChange,
}: TabProps & { onSizeValidityChange: (field: 'memory' | 'swap' | 'disk', valid: boolean) => void }) {
    const { t } = useTranslation();

    return (
        <PageCard
            title={t('admin.servers.edit.resources.title')}
            description={t('admin.servers.edit.resources.description')}
        >
            <div className='space-y-6'>
                <div className='grid grid-cols-1 gap-6 md:grid-cols-2'>
                    <div className='space-y-3'>
                        <Label>{t('admin.servers.form.memory')}</Label>
                        <div className='mb-2 flex items-center gap-2'>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.memory === 0 ? 'selected' : 'outline'}
                                className={form.memory === 0 ? 'bg-emerald-600 text-white hover:bg-emerald-700' : ''}
                                onClick={() => {
                                    setForm((prev) => ({ ...prev, memory: 0 }));
                                    onSizeValidityChange('memory', true);
                                }}
                            >
                                {t('admin.servers.form.unlimited')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.memory !== 0 ? 'selected' : 'outline'}
                                className={form.memory !== 0 ? 'bg-amber-600 text-white hover:bg-amber-700' : ''}
                                onClick={() => {
                                    if (form.memory === 0) setForm((prev) => ({ ...prev, memory: 1024 }));
                                }}
                            >
                                {t('admin.servers.form.limited')}
                            </Button>
                        </div>
                        {form.memory !== 0 && (
                            <SizeInput
                                value={form.memory}
                                onValueChange={(value) => setForm((prev) => ({ ...prev, memory: Number(value) }))}
                                unit='MiB'
                                ariaLabel={t('admin.servers.form.memory')}
                                onValidityChange={(valid) => onSizeValidityChange('memory', valid)}
                                min={SERVER_RESOURCE_LIMITS.memory.min}
                            />
                        )}
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.memory_help')}</p>
                    </div>

                    <div className='space-y-3'>
                        <Label>{t('admin.servers.form.swap')}</Label>
                        <div className='mb-2 flex items-center gap-2'>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.swap === 0 ? 'selected' : 'outline'}
                                className={form.swap === 0 ? 'bg-red-600 text-white hover:bg-red-700' : ''}
                                onClick={() => {
                                    setForm((prev) => ({ ...prev, swap: 0 }));
                                    onSizeValidityChange('swap', true);
                                }}
                            >
                                {t('admin.servers.form.disabled')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.swap !== 0 && form.swap !== -1 ? 'selected' : 'outline'}
                                className={
                                    form.swap !== 0 && form.swap !== -1
                                        ? 'bg-amber-600 text-white hover:bg-amber-700'
                                        : ''
                                }
                                onClick={() => {
                                    if (form.swap === 0 || form.swap === -1)
                                        setForm((prev) => ({ ...prev, swap: 256 }));
                                }}
                            >
                                {t('admin.servers.form.limited')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.swap === -1 ? 'selected' : 'outline'}
                                className={form.swap === -1 ? 'bg-emerald-600 text-white hover:bg-emerald-700' : ''}
                                onClick={() => {
                                    setForm((prev) => ({ ...prev, swap: -1 }));
                                    onSizeValidityChange('swap', true);
                                }}
                            >
                                {t('admin.servers.form.unlimited')}
                            </Button>
                        </div>
                        {form.swap !== 0 && form.swap !== -1 && (
                            <SizeInput
                                value={form.swap}
                                onValueChange={(value) => setForm((prev) => ({ ...prev, swap: Number(value) }))}
                                unit='MiB'
                                ariaLabel={t('admin.servers.form.swap')}
                                onValidityChange={(valid) => onSizeValidityChange('swap', valid)}
                                min={1}
                            />
                        )}
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.swap_help')}</p>
                    </div>

                    <div className='space-y-3'>
                        <Label>{t('admin.servers.form.disk')}</Label>
                        <div className='mb-2 flex items-center gap-2'>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.disk === 0 ? 'selected' : 'outline'}
                                className={form.disk === 0 ? 'bg-emerald-600 text-white hover:bg-emerald-700' : ''}
                                onClick={() => {
                                    setForm((prev) => ({ ...prev, disk: 0 }));
                                    onSizeValidityChange('disk', true);
                                }}
                            >
                                {t('admin.servers.form.unlimited')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.disk !== 0 ? 'selected' : 'outline'}
                                className={form.disk !== 0 ? 'bg-amber-600 text-white hover:bg-amber-700' : ''}
                                onClick={() => {
                                    if (form.disk === 0) setForm((prev) => ({ ...prev, disk: 1024 }));
                                }}
                            >
                                {t('admin.servers.form.limited')}
                            </Button>
                        </div>
                        {form.disk !== 0 && (
                            <SizeInput
                                value={form.disk}
                                onValueChange={(value) => setForm((prev) => ({ ...prev, disk: Number(value) }))}
                                unit='MiB'
                                ariaLabel={t('admin.servers.form.disk')}
                                onValidityChange={(valid) => onSizeValidityChange('disk', valid)}
                                min={SERVER_RESOURCE_LIMITS.disk.min}
                            />
                        )}
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.disk_help')}</p>
                    </div>

                    <div className='space-y-3'>
                        <Label>{t('admin.servers.form.cpu')}</Label>
                        <div className='mb-2 flex items-center gap-2'>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.cpu === 0 ? 'selected' : 'outline'}
                                className={form.cpu === 0 ? 'bg-emerald-600 text-white hover:bg-emerald-700' : ''}
                                onClick={() => setForm((prev) => ({ ...prev, cpu: 0 }))}
                            >
                                {t('admin.servers.form.unlimited')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.cpu !== 0 ? 'selected' : 'outline'}
                                className={form.cpu !== 0 ? 'bg-amber-600 text-white hover:bg-amber-700' : ''}
                                onClick={() => {
                                    if (form.cpu === 0) setForm((prev) => ({ ...prev, cpu: 100 }));
                                }}
                            >
                                {t('admin.servers.form.limited')}
                            </Button>
                        </div>
                        {form.cpu !== 0 && (
                            <Input
                                type='number'
                                value={form.cpu}
                                onChange={(e) => setForm((prev) => ({ ...prev, cpu: Number(e.target.value) }))}
                                min={SERVER_RESOURCE_LIMITS.cpu.min}
                                className={`bg-muted/30 h-11 ${errors.cpu ? 'border-red-500' : ''}`}
                            />
                        )}
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.cpu_help')}</p>
                    </div>

                    <div className='space-y-3'>
                        <Label>{t('admin.servers.form.io')}</Label>
                        <Input
                            type='number'
                            value={form.io}
                            onChange={(e) => setForm((prev) => ({ ...prev, io: Number(e.target.value) }))}
                            min={10}
                            max={1000}
                            className={`bg-muted/30 h-11 ${errors.io ? 'border-red-500' : ''}`}
                        />
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.io_help')}</p>
                    </div>

                    <div className='space-y-3'>
                        <Label>{t('admin.servers.form.oom_killer')}</Label>
                        <div className='flex items-center gap-2'>
                            <Button
                                type='button'
                                size='sm'
                                variant={form.oom_killer ? 'selected' : 'outline'}
                                className={form.oom_killer ? 'bg-red-600 text-white hover:bg-red-700' : ''}
                                onClick={() => setForm((prev) => ({ ...prev, oom_killer: true }))}
                            >
                                {t('admin.servers.form.enabled')}
                            </Button>
                            <Button
                                type='button'
                                size='sm'
                                variant={!form.oom_killer ? 'selected' : 'outline'}
                                className={!form.oom_killer ? 'bg-emerald-600 text-white hover:bg-emerald-700' : ''}
                                onClick={() => setForm((prev) => ({ ...prev, oom_killer: false }))}
                            >
                                {t('admin.servers.form.disabled')}
                            </Button>
                        </div>
                        <p className='text-muted-foreground text-xs'>{t('admin.servers.form.oom_killer_help')}</p>
                    </div>
                </div>

                <div className='space-y-3'>
                    <Label>{t('admin.servers.form.threads')}</Label>
                    <Input
                        value={form.threads}
                        onChange={(e) => setForm((prev) => ({ ...prev, threads: e.target.value }))}
                        placeholder={t('admin.servers.form.threads_placeholder')}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>{t('admin.servers.form.threads_help')}</p>
                </div>
            </div>
        </PageCard>
    );
}
