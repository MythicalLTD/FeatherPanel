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
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select-native';
import { Checkbox } from '@/components/ui/checkbox';
import type { FeatherNestEngine } from '@/types/server';

export interface FeatherNestSettings {
    scheme: 'https' | 'http';
    engines: FeatherNestEngine[];
    exposure: 'public' | 'private';
    default_limits: { cpu: number; memory: number; disk: number };
    max_instances_per_server: number;
}

export const FEATHERNEST_TYPE = 'feathernest';
export const FEATHERNEST_DEFAULT_PORT = 8090;

export const FEATHERNEST_ENGINES: { id: FeatherNestEngine; label: string }[] = [
    { id: 'mariadb', label: 'MariaDB' },
    { id: 'mysql', label: 'MySQL' },
    { id: 'postgresql', label: 'PostgreSQL' },
    { id: 'redis', label: 'Redis' },
    { id: 'mongodb', label: 'MongoDB' },
];

export function defaultFeatherNestSettings(): FeatherNestSettings {
    return {
        scheme: 'https',
        engines: FEATHERNEST_ENGINES.map((e) => e.id),
        exposure: 'public',
        default_limits: { cpu: 100, memory: 512, disk: 2048 },
        max_instances_per_server: 0,
    };
}

/** Settings as stored on the host row (a JSON string, or already decoded). */
export function parseFeatherNestSettings(raw: unknown): FeatherNestSettings {
    const base = defaultFeatherNestSettings();
    let value: unknown = raw;
    if (typeof raw === 'string') {
        try {
            value = JSON.parse(raw);
        } catch {
            value = null;
        }
    }
    if (!value || typeof value !== 'object') {
        return base;
    }
    const v = value as Partial<FeatherNestSettings>;
    const known = FEATHERNEST_ENGINES.map((e) => e.id);
    return {
        scheme: v.scheme === 'http' ? 'http' : 'https',
        engines: Array.isArray(v.engines) ? v.engines.filter((e) => known.includes(e)) : base.engines,
        exposure: v.exposure === 'private' ? 'private' : 'public',
        default_limits: {
            cpu: Number(v.default_limits?.cpu ?? base.default_limits.cpu),
            memory: Number(v.default_limits?.memory ?? base.default_limits.memory),
            disk: Number(v.default_limits?.disk ?? base.default_limits.disk),
        },
        max_instances_per_server: Number(v.max_instances_per_server ?? 0),
    };
}

interface Props {
    value: FeatherNestSettings;
    onChange: (next: FeatherNestSettings) => void;
}

/** The settings a FeatherNest node needs beyond the API address and token. */
export function FeatherNestHostFields({ value, onChange }: Props) {
    const { t } = useTranslation();

    const toggleEngine = (engine: FeatherNestEngine, on: boolean) => {
        const engines = on ? [...value.engines, engine] : value.engines.filter((e) => e !== engine);
        onChange({ ...value, engines: FEATHERNEST_ENGINES.map((e) => e.id).filter((e) => engines.includes(e)) });
    };

    const setLimit = (key: 'cpu' | 'memory' | 'disk', raw: string) => {
        onChange({ ...value, default_limits: { ...value.default_limits, [key]: parseInt(raw, 10) || 0 } });
    };

    return (
        <div className='border-primary/20 bg-primary/5 space-y-4 rounded-xl border p-4'>
            <p className='text-muted-foreground text-xs'>{t('admin.node_databases.feathernest.intro')}</p>

            <div className='space-y-2'>
                <Label>{t('admin.node_databases.feathernest.scheme')}</Label>
                <Select
                    value={value.scheme}
                    onChange={(e) => onChange({ ...value, scheme: e.target.value === 'http' ? 'http' : 'https' })}
                >
                    <option value='https'>HTTPS</option>
                    <option value='http'>HTTP</option>
                </Select>
                <p className='text-muted-foreground text-xs'>{t('admin.node_databases.feathernest.scheme_help')}</p>
            </div>

            <div className='space-y-2'>
                <Label>{t('admin.node_databases.feathernest.engines')}</Label>
                <div className='grid grid-cols-2 gap-2'>
                    {FEATHERNEST_ENGINES.map((engine) => (
                        <label key={engine.id} className='flex items-center gap-2 text-sm'>
                            <Checkbox
                                checked={value.engines.includes(engine.id)}
                                onCheckedChange={(checked) => toggleEngine(engine.id, checked === true)}
                            />
                            {engine.label}
                        </label>
                    ))}
                </div>
                <p className='text-muted-foreground text-xs'>{t('admin.node_databases.feathernest.engines_help')}</p>
            </div>

            <div className='space-y-2'>
                <Label>{t('admin.node_databases.feathernest.exposure')}</Label>
                <Select
                    value={value.exposure}
                    onChange={(e) =>
                        onChange({ ...value, exposure: e.target.value === 'private' ? 'private' : 'public' })
                    }
                >
                    <option value='public'>{t('admin.node_databases.feathernest.exposure_public')}</option>
                    <option value='private'>{t('admin.node_databases.feathernest.exposure_private')}</option>
                </Select>
                <p className='text-muted-foreground text-xs'>{t('admin.node_databases.feathernest.exposure_help')}</p>
            </div>

            <div className='space-y-2'>
                <Label>{t('admin.node_databases.feathernest.default_limits')}</Label>
                <div className='grid grid-cols-3 gap-2'>
                    <div className='space-y-1'>
                        <span className='text-muted-foreground text-xs'>
                            {t('admin.node_databases.feathernest.cpu')}
                        </span>
                        <Input
                            type='number'
                            min={0}
                            value={value.default_limits.cpu}
                            onChange={(e) => setLimit('cpu', e.target.value)}
                        />
                    </div>
                    <div className='space-y-1'>
                        <span className='text-muted-foreground text-xs'>
                            {t('admin.node_databases.feathernest.memory')}
                        </span>
                        <Input
                            type='number'
                            min={64}
                            value={value.default_limits.memory}
                            onChange={(e) => setLimit('memory', e.target.value)}
                        />
                    </div>
                    <div className='space-y-1'>
                        <span className='text-muted-foreground text-xs'>
                            {t('admin.node_databases.feathernest.disk')}
                        </span>
                        <Input
                            type='number'
                            min={128}
                            value={value.default_limits.disk}
                            onChange={(e) => setLimit('disk', e.target.value)}
                        />
                    </div>
                </div>
                <p className='text-muted-foreground text-xs'>{t('admin.node_databases.feathernest.limits_help')}</p>
            </div>

            <div className='space-y-2'>
                <Label>{t('admin.node_databases.feathernest.max_per_server')}</Label>
                <Input
                    type='number'
                    min={0}
                    value={value.max_instances_per_server}
                    onChange={(e) =>
                        onChange({ ...value, max_instances_per_server: parseInt(e.target.value, 10) || 0 })
                    }
                />
                <p className='text-muted-foreground text-xs'>
                    {t('admin.node_databases.feathernest.max_per_server_help')}
                </p>
            </div>
        </div>
    );
}
