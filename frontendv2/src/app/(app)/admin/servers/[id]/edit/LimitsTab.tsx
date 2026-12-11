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
import { Label } from '@/components/ui/label';
import { TabProps } from './types';

export function LimitsTab({ form, setForm }: TabProps) {
    const { t } = useTranslation();

    return (
        <PageCard title={t('admin.servers.edit.limits.title')} description={t('admin.servers.edit.limits.description')}>
            <div className='grid grid-cols-1 gap-6 md:grid-cols-3'>
                <div className='space-y-3'>
                    <Label>{t('admin.servers.form.database_limit')}</Label>
                    <Input
                        type='number'
                        value={form.database_limit}
                        onChange={(e) => setForm((prev) => ({ ...prev, database_limit: Number(e.target.value) }))}
                        min={0}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>{t('admin.servers.form.database_limit_help')}</p>
                </div>

                <div className='space-y-3'>
                    <Label>{t('admin.servers.form.allocation_limit')}</Label>
                    <Input
                        type='number'
                        value={form.allocation_limit}
                        onChange={(e) => setForm((prev) => ({ ...prev, allocation_limit: Number(e.target.value) }))}
                        min={0}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>{t('admin.servers.form.allocation_limit_help')}</p>
                </div>

                <div className='space-y-3'>
                    <Label>{t('admin.servers.form.backup_limit')}</Label>
                    <Input
                        type='number'
                        value={form.backup_limit}
                        onChange={(e) => setForm((prev) => ({ ...prev, backup_limit: Number(e.target.value) }))}
                        min={0}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>{t('admin.servers.form.backup_limit_help')}</p>
                </div>

                <div className='space-y-3 md:col-span-3'>
                    <Label>{t('admin.servers.form.backup_retention_mode')}</Label>
                    <select
                        className='border-input bg-muted/30 h-11 w-full rounded-md border px-3 text-sm'
                        value={form.backup_retention_mode}
                        onChange={(e) =>
                            setForm((prev) => ({
                                ...prev,
                                backup_retention_mode: e.target.value as 'inherit' | 'hard_limit' | 'fifo_rolling',
                            }))
                        }
                    >
                        <option value='inherit'>{t('admin.servers.form.backup_retention_inherit')}</option>
                        <option value='hard_limit'>{t('admin.servers.form.backup_retention_hard_limit')}</option>
                        <option value='fifo_rolling'>{t('admin.servers.form.backup_retention_fifo')}</option>
                    </select>
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.servers.form.backup_retention_mode_help')}
                    </p>
                </div>

                <div className='space-y-3'>
                    <Label htmlFor='bandwidth_limit_gb'>{t('admin.servers.form.bandwidth_limit_gb')}</Label>
                    <Input
                        id='bandwidth_limit_gb'
                        type='number'
                        value={form.bandwidth_limit_gb}
                        onChange={(e) => setForm((prev) => ({ ...prev, bandwidth_limit_gb: e.target.value }))}
                        min={0}
                        step={1}
                        placeholder={t('admin.servers.form.bandwidth_default_placeholder')}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>{t('admin.servers.form.bandwidth_limit_gb_help')}</p>
                </div>

                <div className='space-y-3'>
                    <Label htmlFor='bandwidth_rate_limit_mbit'>
                        {t('admin.servers.form.bandwidth_rate_limit_mbit')}
                    </Label>
                    <Input
                        id='bandwidth_rate_limit_mbit'
                        type='number'
                        value={form.bandwidth_rate_limit_mbit}
                        onChange={(e) => setForm((prev) => ({ ...prev, bandwidth_rate_limit_mbit: e.target.value }))}
                        min={0}
                        step={1}
                        placeholder={t('admin.servers.form.bandwidth_default_placeholder')}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.servers.form.bandwidth_rate_limit_mbit_help')}
                    </p>
                </div>

                <div className='space-y-3'>
                    <Label htmlFor='bandwidth_rate_limit_in_mbit'>
                        {t('admin.servers.form.bandwidth_rate_limit_in_mbit')}
                    </Label>
                    <Input
                        id='bandwidth_rate_limit_in_mbit'
                        type='number'
                        value={form.bandwidth_rate_limit_in_mbit}
                        onChange={(e) => setForm((prev) => ({ ...prev, bandwidth_rate_limit_in_mbit: e.target.value }))}
                        min={0}
                        step={1}
                        placeholder={t('admin.servers.form.bandwidth_direction_placeholder')}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.servers.form.bandwidth_rate_limit_in_mbit_help')}
                    </p>
                </div>

                <div className='space-y-3'>
                    <Label htmlFor='bandwidth_rate_limit_out_mbit'>
                        {t('admin.servers.form.bandwidth_rate_limit_out_mbit')}
                    </Label>
                    <Input
                        id='bandwidth_rate_limit_out_mbit'
                        type='number'
                        value={form.bandwidth_rate_limit_out_mbit}
                        onChange={(e) =>
                            setForm((prev) => ({ ...prev, bandwidth_rate_limit_out_mbit: e.target.value }))
                        }
                        min={0}
                        step={1}
                        placeholder={t('admin.servers.form.bandwidth_direction_placeholder')}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.servers.form.bandwidth_rate_limit_out_mbit_help')}
                    </p>
                </div>

                <div className='space-y-3'>
                    <Label htmlFor='bandwidth_bonus_gb'>{t('admin.servers.form.bandwidth_bonus_gb')}</Label>
                    <Input
                        id='bandwidth_bonus_gb'
                        type='number'
                        value={form.bandwidth_bonus_gb}
                        onChange={(e) => setForm((prev) => ({ ...prev, bandwidth_bonus_gb: e.target.value }))}
                        min={0}
                        step={1}
                        placeholder={t('admin.servers.form.bandwidth_bonus_placeholder')}
                        className='bg-muted/30 h-11'
                    />
                    <p className='text-muted-foreground text-xs'>{t('admin.servers.form.bandwidth_bonus_gb_help')}</p>
                </div>
            </div>
        </PageCard>
    );
}
