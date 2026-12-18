/*
This file is part of FeatherPanel.
 */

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

import { Copy, ExternalLink, Globe, Server, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { buildWebSpaceAccessUrls, type WebSpaceAccessUrls } from '@/lib/webspace-urls';
import { copyToClipboard, cn } from '@/lib/utils';

interface WebSpaceAccessLinksProps {
    domains?: string[];
    ssl?: boolean;
    backendPort?: number | null;
    nodeFqdn?: string | null;
    nodeIp?: string | null;
    access?: WebSpaceAccessUrls | null;
    className?: string;
    compact?: boolean;
}

function AccessRow({
    icon: Icon,
    label,
    url,
    openLabel,
    hints,
}: {
    icon: LucideIcon;
    label: string;
    url: string;
    openLabel: string;
    hints?: ReactNode;
}) {
    const { t } = useTranslation();
    return (
        <li className='flex items-start gap-3 py-3 first:pt-0 last:pb-0'>
            <Icon className='text-muted-foreground mt-0.5 h-4 w-4 shrink-0' aria-hidden />
            <div className='min-w-0 flex-1'>
                <p className='text-muted-foreground text-xs'>{label}</p>
                <code className='text-foreground mt-0.5 block truncate font-mono text-sm' title={url}>
                    {url}
                </code>
                {hints}
            </div>
            <div className='flex shrink-0 items-center gap-1'>
                <Button
                    type='button'
                    size='icon'
                    variant='ghost'
                    className='h-8 w-8'
                    onClick={() => void copyToClipboard(url)}
                    aria-label={t('common.copy')}
                    title={t('common.copy')}
                >
                    <Copy className='h-4 w-4' />
                </Button>
                <Button type='button' size='icon' variant='ghost' className='h-8 w-8' asChild>
                    <a href={url} target='_blank' rel='noopener noreferrer' aria-label={openLabel} title={openLabel}>
                        <ExternalLink className='h-4 w-4' />
                    </a>
                </Button>
            </div>
        </li>
    );
}

export function WebSpaceAccessLinks({
    domains = [],
    ssl,
    backendPort,
    nodeFqdn,
    nodeIp,
    access,
    className,
    compact = false,
}: WebSpaceAccessLinksProps) {
    const { t } = useTranslation();
    const urls = access ?? buildWebSpaceAccessUrls({ domains, ssl, backendPort, nodeFqdn, nodeIp });

    if (!urls.public.length && !urls.internal_url) {
        return <p className={cn('text-muted-foreground text-sm', className)}>{t('webSpaces.access.noLinks')}</p>;
    }

    const hint = (text: string) => <p className='text-muted-foreground mt-1 text-xs'>{text}</p>;

    return (
        <ul className={cn('divide-border/60 divide-y', className)}>
            {urls.public.map((entry, i) => (
                <AccessRow
                    key={entry.domain}
                    icon={Globe}
                    label={t('webSpaces.access.publicSite')}
                    url={entry.url}
                    openLabel={t('webSpaces.access.visit')}
                    hints={!compact && i === urls.public.length - 1 ? hint(t('webSpaces.access.publicHint')) : null}
                />
            ))}
            {urls.internal_url && (
                <AccessRow
                    icon={Server}
                    label={t('webSpaces.access.directBackend')}
                    url={urls.internal_url}
                    openLabel={t('webSpaces.access.open')}
                    hints={
                        compact ? null : (
                            <>
                                {hint(t('webSpaces.access.directHint'))}
                                {urls.loopback_url
                                    ? hint(t('webSpaces.access.loopbackNote', { url: urls.loopback_url }))
                                    : null}
                            </>
                        )
                    }
                />
            )}
        </ul>
    );
}
