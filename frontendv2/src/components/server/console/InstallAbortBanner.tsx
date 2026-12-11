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

import { useState } from 'react';
import { toast } from 'sonner';
import { OctagonX, Loader2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { filesApi } from '@/lib/files-api';

interface InstallAbortBannerProps {
    uuidShort: string;
    onAborted?: () => void;
}

/** Shown on the console while the install script runs, when the daemon can stop it. */
export function InstallAbortBanner({ uuidShort, onAborted }: InstallAbortBannerProps) {
    const { t } = useTranslation();
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [aborting, setAborting] = useState(false);

    const abort = async () => {
        setAborting(true);
        try {
            await filesApi.abortInstall(uuidShort);
            toast.success(t('serverSettings.abortInstallSuccess'));
            setConfirmOpen(false);
            onAborted?.();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverSettings.abortInstallError'));
        } finally {
            setAborting(false);
        }
    };

    return (
        <div
            className='flex flex-wrap items-center gap-3 rounded-xl border border-orange-500/30 bg-orange-500/10 px-4 py-3'
            data-testid='install-abort-banner'
        >
            <Loader2 className='h-4 w-4 shrink-0 animate-spin text-orange-600 dark:text-orange-400' />
            <div className='min-w-0 flex-1'>
                <p className='text-sm font-semibold text-orange-700 dark:text-orange-300'>
                    {t('servers.console.install_abort.title')}
                </p>
                <p className='text-muted-foreground text-xs'>{t('servers.console.install_abort.description')}</p>
            </div>
            <Button
                size='sm'
                variant='destructive'
                className='gap-1.5'
                onClick={() => setConfirmOpen(true)}
                data-testid='install-abort-button'
            >
                <OctagonX className='h-4 w-4' />
                {t('serverSettings.abortInstall')}
            </Button>
            <ConfirmDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                title={t('serverSettings.abortInstall')}
                description={t('serverSettings.abortInstallDescription')}
                confirmLabel={t('serverSettings.abortInstall')}
                cancelLabel={t('common.cancel')}
                onConfirm={abort}
                loading={aborting}
            />
        </div>
    );
}
