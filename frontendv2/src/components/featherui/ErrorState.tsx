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

import { AlertTriangle, RotateCw } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

interface ErrorStateProps {
    /** What went wrong, usually the API error message. */
    message?: string | null;
    /** Heading; defaults to a generic "couldn't load" line. */
    title?: string;
    onRetry?: () => void;
    retryLabel?: string;
    className?: string;
}

/** Quiet failure block for a page or panel that could not load its data. */
export function ErrorState({ message, title, onRetry, retryLabel, className }: ErrorStateProps) {
    const { t } = useTranslation();

    return (
        <div
            role='alert'
            className={cn('flex min-h-[320px] flex-col items-center justify-center px-4 py-12 text-center', className)}
        >
            <AlertTriangle className='text-muted-foreground mb-3 h-5 w-5' aria-hidden />
            <h3 className='text-foreground text-sm font-semibold'>{title ?? t('ui.errorState.title')}</h3>
            {message ? <p className='text-muted-foreground mt-1 max-w-sm text-sm'>{message}</p> : null}
            {onRetry ? (
                <button
                    type='button'
                    onClick={onRetry}
                    className='border-border text-foreground hover:bg-foreground/[0.05] mt-4 inline-flex h-8 items-center gap-1.5 rounded-md border px-3 text-[13px] font-medium transition-colors'
                >
                    <RotateCw className='h-3.5 w-3.5' aria-hidden />
                    {retryLabel ?? t('common.retry')}
                </button>
            ) : null}
        </div>
    );
}

export default ErrorState;
