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

import { ShieldAlert } from 'lucide-react';
import { PageCard } from '@/components/featherui/PageCard';
import { Input } from '@/components/featherui/Input';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';

/** Crash policy of a spell as form strings: '' means "not set" (servers fall back to the default). */
export interface SpellCrashPolicyForm {
    crash_auto_restart: string;
    crash_max_restarts: string;
    crash_window_seconds: string;
    crash_cooldown_seconds: string;
    crash_alert_enabled: string;
}

export const EMPTY_SPELL_CRASH_POLICY: SpellCrashPolicyForm = {
    crash_auto_restart: '',
    crash_max_restarts: '',
    crash_window_seconds: '',
    crash_cooldown_seconds: '',
    crash_alert_enabled: '',
};

const BOOL_FIELDS = ['crash_auto_restart', 'crash_alert_enabled'] as const;
const INT_FIELDS = [
    { key: 'crash_max_restarts', max: 1000 },
    { key: 'crash_window_seconds', max: 604800 },
    { key: 'crash_cooldown_seconds', max: 604800 },
] as const;

function boolText(value: unknown): string {
    if (value === null || value === undefined || value === '') return '';
    return value === true || value === 1 || value === '1' || value === 'true' ? 'on' : 'off';
}

/** Form values from a spell row. */
export function spellCrashPolicyFromSpell(spell: Record<string, unknown>): SpellCrashPolicyForm {
    const intText = (v: unknown) => (v === null || v === undefined || v === '' ? '' : String(v));
    return {
        crash_auto_restart: boolText(spell.crash_auto_restart),
        crash_max_restarts: intText(spell.crash_max_restarts),
        crash_window_seconds: intText(spell.crash_window_seconds),
        crash_cooldown_seconds: intText(spell.crash_cooldown_seconds),
        crash_alert_enabled: boolText(spell.crash_alert_enabled),
    };
}

/** API payload: null clears a value. */
export function spellCrashPolicyPayload(form: SpellCrashPolicyForm): Record<string, boolean | number | null> {
    const out: Record<string, boolean | number | null> = {};
    for (const key of BOOL_FIELDS) out[key] = form[key] === '' ? null : form[key] === 'on';
    for (const { key } of INT_FIELDS) out[key] = form[key] === '' ? null : Number.parseInt(form[key], 10);
    return out;
}

/** True when every number is empty or a whole number within its limit. */
export function spellCrashPolicyValid(form: SpellCrashPolicyForm): boolean {
    return INT_FIELDS.every(({ key, max }) => {
        if (form[key] === '') return true;
        const n = Number(form[key]);
        return Number.isInteger(n) && n >= 0 && n <= max;
    });
}

export function SpellCrashPolicyCard({
    value,
    onChange,
}: {
    value: SpellCrashPolicyForm;
    onChange: (next: SpellCrashPolicyForm) => void;
}) {
    const { t } = useTranslation();
    return (
        <PageCard
            title={t('admin.spells.crashPolicy.title')}
            description={t('admin.spells.crashPolicy.description')}
            icon={ShieldAlert}
        >
            <div className='grid grid-cols-1 gap-4 sm:grid-cols-2' data-testid='spell-crash-policy'>
                {BOOL_FIELDS.map((key) => (
                    <Select
                        key={key}
                        label={t(`admin.spells.crashPolicy.fields.${key}`)}
                        value={value[key]}
                        onChange={(e) => onChange({ ...value, [key]: e.target.value })}
                    >
                        <option value=''>{t('admin.spells.crashPolicy.notSet')}</option>
                        <option value='on'>{t('serverCrashes.settings.on')}</option>
                        <option value='off'>{t('serverCrashes.settings.off')}</option>
                    </Select>
                ))}
                {INT_FIELDS.map(({ key, max }) => (
                    <Input
                        key={key}
                        type='number'
                        inputMode='numeric'
                        min={0}
                        max={max}
                        label={t(`admin.spells.crashPolicy.fields.${key}`)}
                        placeholder={t('admin.spells.crashPolicy.nodeDefault')}
                        value={value[key]}
                        onChange={(e) => onChange({ ...value, [key]: e.target.value })}
                    />
                ))}
            </div>
            <p className='text-muted-foreground mt-3 text-xs'>{t('admin.spells.crashPolicy.hint')}</p>
        </PageCard>
    );
}
