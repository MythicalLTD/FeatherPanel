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

import { useEffect, useState } from 'react';
import axios from 'axios';
import { GitBranch, X } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';

interface SpellNotice {
    revision: number | null;
    version: string | null;
    summary: string;
    at: string | null;
}

/** Shown when an admin updated or rolled back this server's spell and chose to notify servers. */
export function ServerSpellNoticeBanner({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const [notice, setNotice] = useState<SpellNotice | null>(null);
    const [dismissing, setDismissing] = useState(false);

    useEffect(() => {
        let active = true;
        axios
            .get(`/api/user/servers/${uuidShort}/spell-notice`)
            .then(({ data }) => {
                if (active) setNotice(data?.data?.notice ?? null);
            })
            .catch(() => {
                // No permission or unavailable: nothing to show.
            });
        return () => {
            active = false;
        };
    }, [uuidShort]);

    if (!notice) return null;

    const dismiss = async () => {
        setDismissing(true);
        try {
            await axios.delete(`/api/user/servers/${uuidShort}/spell-notice`);
            setNotice(null);
        } catch {
            // Keep showing the notice if it could not be dismissed.
        } finally {
            setDismissing(false);
        }
    };

    const at = notice.at ? new Date(notice.at) : null;

    return (
        <div className='border-border/70 bg-muted/40 flex items-start gap-3 rounded-lg border p-4 text-sm'>
            <GitBranch className='text-muted-foreground mt-0.5 h-4 w-4 shrink-0' />
            <div className='min-w-0 flex-1'>
                <p className='font-medium'>{t('server.spell_notice.title')}</p>
                <p className='text-muted-foreground break-words'>
                    {notice.summary}
                    {at && !Number.isNaN(at.getTime()) ? ' · ' + at.toLocaleString() : ''}
                </p>
            </div>
            <button
                type='button'
                onClick={dismiss}
                disabled={dismissing}
                aria-label={t('server.spell_notice.dismiss')}
                className='text-muted-foreground hover:bg-accent hover:text-foreground rounded-md p-1 transition-colors'
            >
                <X className='h-4 w-4' />
            </button>
        </div>
    );
}
