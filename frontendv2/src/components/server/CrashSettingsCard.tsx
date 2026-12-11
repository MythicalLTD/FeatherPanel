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

import * as React from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { RotateCcw, Settings2 } from 'lucide-react';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn } from '@/lib/utils';

type CrashSettingKey = 'auto_restart' | 'max_restarts' | 'window_seconds' | 'cooldown_seconds' | 'alert_enabled';
type CrashSettingValue = boolean | number | null;
type CrashSource = 'server' | 'spell' | 'default';

export interface CrashSettings {
    values: Record<CrashSettingKey, CrashSettingValue>;
    sources: Record<CrashSettingKey, CrashSource>;
    server: Record<CrashSettingKey, CrashSettingValue>;
    spell: Record<CrashSettingKey, CrashSettingValue>;
    defaults: Record<CrashSettingKey, CrashSettingValue>;
    limits: Partial<Record<CrashSettingKey, [number, number]>>;
}

const BOOL_KEYS: CrashSettingKey[] = ['auto_restart', 'alert_enabled'];
const INT_KEYS: CrashSettingKey[] = ['max_restarts', 'window_seconds', 'cooldown_seconds'];

/** Value a server gets when it has no override: the spell value, else the default. */
function inherited(settings: CrashSettings, key: CrashSettingKey): CrashSettingValue {
    return settings.spell[key] ?? settings.defaults[key];
}

/**
 * Crash policy of a server: each setting shows whether it comes from the server, its
 * spell or the default, and can be overridden or reset to the inherited value.
 */
export function CrashSettingsCard({ uuidShort, canEdit }: { uuidShort: string; canEdit: boolean }) {
    const { t } = useTranslation();
    const url = `/api/user/servers/${encodeURIComponent(uuidShort)}/crash-settings`;
    const [settings, setSettings] = React.useState<CrashSettings | null>(null);
    const [draft, setDraft] = React.useState<Record<CrashSettingKey, string>>({
        auto_restart: '',
        max_restarts: '',
        window_seconds: '',
        cooldown_seconds: '',
        alert_enabled: '',
    });
    const [saving, setSaving] = React.useState(false);
    const [loadError, setLoadError] = React.useState<string | null>(null);

    const applySettings = React.useCallback((next: CrashSettings) => {
        setSettings(next);
        const d = {} as Record<CrashSettingKey, string>;
        for (const key of [...BOOL_KEYS, ...INT_KEYS]) {
            const v = next.server[key];
            d[key] = v === null || v === undefined ? '' : typeof v === 'boolean' ? (v ? 'on' : 'off') : String(v);
        }
        setDraft(d);
    }, []);

    React.useEffect(() => {
        let cancelled = false;
        axios
            .get(url)
            .then(({ data }) => {
                if (!cancelled && data?.success) applySettings(data.data as CrashSettings);
            })
            .catch((e) => {
                if (!cancelled) setLoadError(getApiErrorMessage(e, t, 'serverCrashes.settings.loadFailed'));
            });
        return () => {
            cancelled = true;
        };
    }, [url, applySettings, t]);

    if (loadError) {
        return (
            <PageCard title={t('serverCrashes.settings.title')} icon={Settings2}>
                <p className='text-destructive text-sm'>{loadError}</p>
            </PageCard>
        );
    }
    if (!settings) return null;

    const toPayloadValue = (key: CrashSettingKey, raw: string): CrashSettingValue => {
        if (raw === '') return null;
        if (BOOL_KEYS.includes(key)) return raw === 'on';
        return Number.parseInt(raw, 10);
    };

    const changes: Partial<Record<CrashSettingKey, CrashSettingValue>> = {};
    for (const key of [...BOOL_KEYS, ...INT_KEYS]) {
        const next = toPayloadValue(key, draft[key]);
        if (next !== (settings.server[key] ?? null)) changes[key] = next;
    }
    const invalid = INT_KEYS.some((key) => {
        if (draft[key] === '') return false;
        const n = Number(draft[key]);
        const [min, max] = settings.limits[key] ?? [0, Number.MAX_SAFE_INTEGER];
        return !Number.isInteger(n) || n < min || n > max;
    });
    const dirty = Object.keys(changes).length > 0;

    const save = async () => {
        setSaving(true);
        try {
            const { data } = await axios.patch(url, changes);
            applySettings(data.data as CrashSettings);
            if (data.data?.synced === false) toast.warning(t('servers.crash.syncPending'));
            else toast.success(t('serverCrashes.settings.saved'));
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'servers.crash.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const describe = (key: CrashSettingKey, value: CrashSettingValue): string => {
        if (value === null || value === undefined) return t('serverCrashes.settings.nodeDefault');
        if (typeof value === 'boolean') return value ? t('serverCrashes.settings.on') : t('serverCrashes.settings.off');
        if (key === 'max_restarts' && value === 0) return t('serverCrashes.settings.unlimited');
        if (key !== 'max_restarts') return t('serverCrashes.settings.seconds', { count: String(value) });
        return String(value);
    };

    const sourceLabel = (key: CrashSettingKey): string => {
        const override = draft[key] !== '';
        if (override) return t('serverCrashes.settings.sourceServer');
        return settings.spell[key] !== null && settings.spell[key] !== undefined
            ? t('serverCrashes.settings.sourceSpell')
            : t('serverCrashes.settings.sourceDefault');
    };

    return (
        <PageCard
            title={t('serverCrashes.settings.title')}
            description={t('serverCrashes.settings.description')}
            icon={Settings2}
            footer={
                canEdit ? (
                    <div className='flex justify-end'>
                        <Button size='sm' onClick={() => void save()} disabled={!dirty || invalid} loading={saving}>
                            {t('common.saveChanges')}
                        </Button>
                    </div>
                ) : undefined
            }
        >
            <div className='divide-border/50 divide-y'>
                {[...BOOL_KEYS, ...INT_KEYS].map((key) => {
                    const override = draft[key] !== '';
                    const inheritedValue = inherited(settings, key);
                    const limits = settings.limits[key];
                    return (
                        <div
                            key={key}
                            className='flex flex-col gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between'
                            data-testid={`crash-setting-${key}`}
                        >
                            <div className='min-w-0 space-y-1'>
                                <div className='flex flex-wrap items-center gap-2'>
                                    <span className='text-sm font-medium'>
                                        {t(`serverCrashes.settings.fields.${key}.label`)}
                                    </span>
                                    <span
                                        className={cn(
                                            'rounded-full border px-2 py-0.5 text-[11px] font-medium',
                                            override
                                                ? 'border-primary/30 bg-primary/10 text-primary'
                                                : 'border-border/60 bg-muted/40 text-muted-foreground',
                                        )}
                                        data-testid={`crash-setting-source-${key}`}
                                    >
                                        {sourceLabel(key)}
                                    </span>
                                </div>
                                <p className='text-muted-foreground text-xs'>
                                    {t(`serverCrashes.settings.fields.${key}.description`)}
                                </p>
                                <p className='text-muted-foreground text-xs'>
                                    {t('serverCrashes.settings.inheritedValue', {
                                        value: describe(key, inheritedValue),
                                    })}
                                </p>
                            </div>
                            <div className='flex shrink-0 items-center gap-2 sm:w-64'>
                                {BOOL_KEYS.includes(key) ? (
                                    <Select
                                        value={draft[key]}
                                        disabled={!canEdit || saving}
                                        onChange={(e) => setDraft((d) => ({ ...d, [key]: e.target.value }))}
                                        className='h-10'
                                        aria-label={t(`serverCrashes.settings.fields.${key}.label`)}
                                    >
                                        <option value=''>
                                            {t('serverCrashes.settings.inheritOption', {
                                                value: describe(key, inheritedValue),
                                            })}
                                        </option>
                                        <option value='on'>{t('serverCrashes.settings.on')}</option>
                                        <option value='off'>{t('serverCrashes.settings.off')}</option>
                                    </Select>
                                ) : (
                                    <Input
                                        type='number'
                                        inputMode='numeric'
                                        min={limits?.[0]}
                                        max={limits?.[1]}
                                        value={draft[key]}
                                        disabled={!canEdit || saving}
                                        placeholder={t('serverCrashes.settings.inheritPlaceholder', {
                                            value: describe(key, inheritedValue),
                                        })}
                                        onChange={(e) => setDraft((d) => ({ ...d, [key]: e.target.value }))}
                                        aria-label={t(`serverCrashes.settings.fields.${key}.label`)}
                                    />
                                )}
                                {canEdit && override && (
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => setDraft((d) => ({ ...d, [key]: '' }))}
                                        title={t('serverCrashes.settings.reset')}
                                        aria-label={t('serverCrashes.settings.reset')}
                                    >
                                        <RotateCcw className='h-4 w-4' />
                                    </Button>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>
        </PageCard>
    );
}
