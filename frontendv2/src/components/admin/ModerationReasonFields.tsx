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
import { Select } from '@/components/ui/select-native';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';

export const MODERATION_REASON_CATEGORIES = [
    'payment_overdue',
    'terms_violation',
    'abuse_harassment',
    'resource_abuse',
    'security_threat',
    'spam',
    'chargeback',
    'manual_review',
    'other',
] as const;

export type ModerationReasonCategory = (typeof MODERATION_REASON_CATEGORIES)[number];

const HOUR_MS = 3_600_000;

/** Preset lengths of a temporary ban or suspension, in hours. */
export const MODERATION_DURATIONS = {
    '1h': 1,
    '1d': 24,
    '3d': 72,
    '7d': 168,
    '30d': 720,
} as const;

export type ModerationDuration = keyof typeof MODERATION_DURATIONS | 'permanent' | 'custom';

export interface ModerationReasonValue {
    reason_category: ModerationReasonCategory | '';
    reason_details: string;
    duration: ModerationDuration;
    /** Value of a `datetime-local` input, used when `duration` is `custom`. */
    custom_until: string;
}

export const EMPTY_MODERATION_REASON: ModerationReasonValue = {
    reason_category: '',
    reason_details: '',
    duration: 'permanent',
    custom_until: '',
};

interface ModerationReasonFieldsProps {
    value: ModerationReasonValue;
    onChange: (value: ModerationReasonValue) => void;
    disabled?: boolean;
}

export function ModerationReasonFields({ value, onChange, disabled = false }: ModerationReasonFieldsProps) {
    const { t } = useTranslation();

    return (
        <div className='space-y-4'>
            <div className='space-y-2'>
                <label className='text-sm font-medium'>{t('admin.moderation.reason_category_label')}</label>
                <Select
                    disabled={disabled}
                    value={value.reason_category}
                    onChange={(e) =>
                        onChange({
                            ...value,
                            reason_category: e.target.value as ModerationReasonCategory | '',
                        })
                    }
                >
                    <option value=''>{t('admin.moderation.reason_category_placeholder')}</option>
                    {MODERATION_REASON_CATEGORIES.map((category) => (
                        <option key={category} value={category}>
                            {t(`admin.moderation.categories.${category}`)}
                        </option>
                    ))}
                </Select>
            </div>
            <div className='space-y-2'>
                <label className='text-sm font-medium'>{t('admin.moderation.reason_details_label')}</label>
                <Textarea
                    disabled={disabled}
                    rows={4}
                    value={value.reason_details}
                    onChange={(e) => onChange({ ...value, reason_details: e.target.value })}
                    placeholder={t('admin.moderation.reason_details_placeholder')}
                />
                <p className='text-muted-foreground text-xs'>{t('admin.moderation.reason_details_help')}</p>
            </div>
            <div className='space-y-2'>
                <label htmlFor='moderation-duration' className='text-sm font-medium'>
                    {t('admin.moderation.duration_label')}
                </label>
                <Select
                    id='moderation-duration'
                    disabled={disabled}
                    value={value.duration}
                    onChange={(e) => onChange({ ...value, duration: e.target.value as ModerationDuration })}
                >
                    <option value='permanent'>{t('admin.moderation.durations.permanent')}</option>
                    <option value='1h'>{t('admin.moderation.durations.1h')}</option>
                    <option value='1d'>{t('admin.moderation.durations.1d')}</option>
                    <option value='3d'>{t('admin.moderation.durations.3d')}</option>
                    <option value='7d'>{t('admin.moderation.durations.7d')}</option>
                    <option value='30d'>{t('admin.moderation.durations.30d')}</option>
                    <option value='custom'>{t('admin.moderation.durations.custom')}</option>
                </Select>
                {value.duration === 'custom' && (
                    <Input
                        type='datetime-local'
                        aria-label={t('admin.moderation.custom_until_label')}
                        disabled={disabled}
                        value={value.custom_until}
                        onChange={(e) => onChange({ ...value, custom_until: e.target.value })}
                    />
                )}
                <p className='text-muted-foreground text-xs'>
                    {value.duration === 'custom'
                        ? t('admin.moderation.custom_until_help')
                        : t('admin.moderation.duration_help')}
                </p>
            </div>
        </div>
    );
}

/** Request body for the ban and suspend endpoints. Presets count from the moment of submitting. */
export function moderationPayload(value: ModerationReasonValue) {
    let expiresAt: string | null = null;
    if (value.duration === 'custom') {
        expiresAt = new Date(value.custom_until).toISOString();
    } else if (value.duration !== 'permanent') {
        expiresAt = new Date(Date.now() + MODERATION_DURATIONS[value.duration] * HOUR_MS).toISOString();
    }

    return {
        reason_category: value.reason_category,
        reason_details: value.reason_details,
        expires_at: expiresAt,
    };
}

export function isModerationReasonValid(value: ModerationReasonValue): boolean {
    // An empty or unparsable date gives NaN, which is never in the future.
    if (value.duration === 'custom' && !(new Date(value.custom_until).getTime() > Date.now())) {
        return false;
    }
    const details = value.reason_details.trim();
    if (value.reason_category === '' && details.length < 3) {
        return false;
    }
    if (value.reason_category !== '' && details === '') {
        return true;
    }
    return details.length >= 3;
}
