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

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import axios from 'axios';
import { toast } from 'sonner';
import { useSession } from '@/contexts/SessionContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { MailCategory } from '@/lib/mail-templates';
import Permissions from '@/lib/permissions';
import { Button } from '@/components/featherui/Button';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { Badge } from '@/components/ui/badge';
import { Switch } from '@/components/ui/switch';

interface MailType {
    key: string;
    label: string;
    description: string;
    category: string;
    required: boolean;
    contains_password: boolean;
    enabled: boolean;
}

interface DeliveryData {
    types: MailType[];
    categories: MailCategory[];
}

export function MailDeliveryPanel() {
    const { t } = useTranslation();
    const { hasPermission } = useSession();
    const canEdit = hasPermission(Permissions.ADMIN_TEMPLATE_EMAIL_EDIT);
    const [data, setData] = useState<DeliveryData | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const load = useCallback(async () => {
        setError(null);
        try {
            const response = await axios.get('/api/admin/mail-templates/delivery');
            setData(response.data.data);
        } catch (err: unknown) {
            setError(getApiErrorMessage(err, t, 'admin.mail_templates.delivery.load_failed'));
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const setEnabled = async (types: MailType[], enabled: boolean) => {
        const changes = Object.fromEntries(types.map((type) => [type.key, enabled]));
        setSaving(true);
        try {
            const response = await axios.patch('/api/admin/mail-templates/delivery', { types: changes });
            setData(response.data.data);
            toast.success(
                t(enabled ? 'admin.mail_templates.delivery.saved_on' : 'admin.mail_templates.delivery.saved_off'),
            );
        } catch (err: unknown) {
            toast.error(getApiErrorMessage(err, t, 'admin.mail_templates.delivery.save_failed'));
        } finally {
            setSaving(false);
        }
    };

    if (error) return <ErrorState message={error} onRetry={() => void load()} />;
    if (!data) return <TableSkeleton count={6} />;

    return (
        <div className='space-y-6'>
            <div className='text-muted-foreground max-w-3xl space-y-2 text-sm'>
                <p>{t('admin.mail_templates.delivery.description')}</p>
                <p>
                    {t('admin.mail_templates.delivery.separate')}{' '}
                    <Link href='/admin/security' className='text-primary hover:underline'>
                        {t('admin.mail_templates.delivery.security_link')}
                    </Link>
                    {', '}
                    <Link href='/admin/nodes/status' className='text-primary hover:underline'>
                        {t('admin.mail_templates.delivery.nodes_link')}
                    </Link>
                </p>
            </div>

            {data.categories.map((category) => {
                const types = data.types.filter((type) => type.category === category.id);
                const optional = types.filter((type) => !type.required);
                const anyOn = optional.some((type) => type.enabled);
                return (
                    <section key={category.id} aria-labelledby={`mail-delivery-${category.id}`}>
                        <div className='mb-2 flex min-h-9 items-center justify-between gap-3'>
                            <h2 id={`mail-delivery-${category.id}`} className='text-sm font-semibold'>
                                {category.label}
                            </h2>
                            {canEdit && optional.length > 1 && (
                                <Button
                                    type='button'
                                    size='sm'
                                    variant='ghost'
                                    disabled={saving}
                                    onClick={() => void setEnabled(optional, !anyOn)}
                                >
                                    {t(
                                        anyOn
                                            ? 'admin.mail_templates.delivery.turn_all_off'
                                            : 'admin.mail_templates.delivery.turn_all_on',
                                    )}
                                </Button>
                            )}
                        </div>
                        <div className='fp-surface divide-border divide-y rounded-lg border'>
                            {types.map((type) => {
                                const id = `mail-type-${type.key}`;
                                const notes = [
                                    type.description,
                                    type.required ? t('admin.mail_templates.delivery.required_help') : '',
                                    type.contains_password ? t('admin.mail_templates.delivery.contains_password') : '',
                                ].filter(Boolean);
                                return (
                                    <div key={type.key} className='flex items-center justify-between gap-4 px-4 py-3'>
                                        <div className='min-w-0'>
                                            <label htmlFor={id} className='text-sm font-medium'>
                                                {type.label}
                                            </label>
                                            {notes.length > 0 && (
                                                <p id={`${id}-notes`} className='text-muted-foreground mt-0.5 text-xs'>
                                                    {notes.join(' ')}
                                                </p>
                                            )}
                                        </div>
                                        <div className='flex shrink-0 items-center gap-3'>
                                            {type.required && (
                                                <Badge variant='outline'>
                                                    {t('admin.mail_templates.delivery.required')}
                                                </Badge>
                                            )}
                                            <Switch
                                                id={id}
                                                aria-describedby={notes.length > 0 ? `${id}-notes` : undefined}
                                                checked={type.enabled}
                                                disabled={!canEdit || type.required || saving}
                                                onCheckedChange={(enabled) => void setEnabled([type], enabled)}
                                            />
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
