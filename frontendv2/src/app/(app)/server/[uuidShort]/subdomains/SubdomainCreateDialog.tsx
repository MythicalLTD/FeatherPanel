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
import { Globe } from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { Input } from '@/components/featherui/Input';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { getApiErrorMessage } from '@/lib/api-errors';
import type { SubdomainOverview } from '@/types/server';

interface SubdomainCreateDialogProps {
    uuidShort: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    overview: SubdomainOverview | null;
    onCreated: () => void;
}

/** Create a subdomain without leaving the list (was its own page). */
export function SubdomainCreateDialog({
    uuidShort,
    open,
    onOpenChange,
    overview,
    onCreated,
}: SubdomainCreateDialogProps) {
    const { t } = useTranslation();
    const { getWidgets } = usePluginWidgets('server-subdomains-new');
    const domains = React.useMemo(() => overview?.domains ?? [], [overview]);
    const limitReached = (overview?.current_total ?? 0) >= (overview?.max_allowed ?? 0);

    const [domainUuid, setDomainUuid] = React.useState('');
    const [subdomain, setSubdomain] = React.useState('');
    const [saving, setSaving] = React.useState(false);

    React.useEffect(() => {
        if (!open) return;
        setSubdomain('');
        setDomainUuid((current) => (domains.some((d) => d.uuid === current) ? current : (domains[0]?.uuid ?? '')));
    }, [open, domains]);

    const handleCreate = async () => {
        if (!domainUuid || !subdomain.trim()) {
            toast.error(t('serverSubdomains.subdomainRequired'));
            return;
        }
        if (limitReached) {
            toast.error(t('serverSubdomains.limitReached'));
            return;
        }
        setSaving(true);
        try {
            await axios.put(`/api/user/servers/${uuidShort}/subdomains`, {
                domain_uuid: domainUuid,
                subdomain: subdomain.trim(),
            });
            toast.success(t('serverSubdomains.created'));
            onOpenChange(false);
            onCreated();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverSubdomains.createFailed'));
        } finally {
            setSaving(false);
        }
    };

    const domainName = domains.find((d) => d.uuid === domainUuid)?.domain;

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Globe}
            title={t('serverSubdomains.createButton')}
            description={t('serverSubdomains.newSubdomainDescription')}
            submitLabel={t('serverSubdomains.createButton')}
            onSubmit={handleCreate}
            submitting={saving}
            submitDisabled={limitReached || domains.length === 0}
        >
            <WidgetRenderer widgets={getWidgets('server-subdomains-new', 'top-of-page')} />
            {domains.length === 0 ? (
                <p className='text-muted-foreground text-sm'>{t('serverSubdomains.noDomainsAvailable')}</p>
            ) : (
                <>
                    {limitReached && (
                        <p className='text-foreground rounded-lg border border-yellow-500/30 bg-yellow-500/[0.04] px-3 py-2 text-sm [&_svg]:text-yellow-500'>
                            {t('serverSubdomains.limitReachedDescription', {
                                limit: String(overview?.max_allowed),
                            })}
                        </p>
                    )}
                    <FormField label={t('serverSubdomains.subdomainLabel')} required htmlFor='subdomain-name'>
                        <div className='flex items-stretch gap-2'>
                            <Input
                                id='subdomain-name'
                                autoFocus
                                value={subdomain}
                                onChange={(e) => setSubdomain(e.target.value)}
                                placeholder={t('serverSubdomains.subdomainPlaceholder')}
                                disabled={saving}
                            />
                            <HeadlessSelect
                                value={domainUuid}
                                onChange={(val) => setDomainUuid(String(val))}
                                options={domains.map((d) => ({ id: d.uuid, name: `.${d.domain}` }))}
                                placeholder={t('serverSubdomains.domainPlaceholder')}
                                disabled={saving}
                                className='w-48 shrink-0'
                                buttonClassName='h-10 rounded-lg text-sm'
                            />
                        </div>
                    </FormField>
                    <p className='text-muted-foreground text-xs'>
                        {subdomain.trim() && domainName ? (
                            <span className='text-foreground font-mono'>{`${subdomain.trim()}.${domainName}`}</span>
                        ) : (
                            t('serverSubdomains.subdomainHint')
                        )}
                    </p>
                </>
            )}
            <WidgetRenderer widgets={getWidgets('server-subdomains-new', 'bottom-of-page')} />
        </FormDialog>
    );
}
