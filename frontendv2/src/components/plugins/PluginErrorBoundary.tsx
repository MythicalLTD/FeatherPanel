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

import React, { type ReactNode } from 'react';
import { AlertTriangle } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

interface PluginErrorBoundaryProps {
    children: ReactNode;
    /** Optional plugin identifier shown in the fallback. */
    plugin?: string;
    /** Extra reason shown to admins (and stored for the fallback). */
    reason?: string;
    className?: string;
}

interface PluginErrorBoundaryState {
    failed: boolean;
    attempt: number;
    message: string | null;
}

function isAdminView(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }
    return window.location.pathname.startsWith('/admin');
}

export function PluginUnavailableFallback({
    plugin,
    reason,
    onRetry,
    className,
}: {
    plugin?: string;
    reason?: string | null;
    onRetry?: () => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const showReason = Boolean(reason) && isAdminView();

    return (
        <div
            className={cn(
                'border-border bg-card/60 text-muted-foreground flex min-h-[4.5rem] flex-col items-center justify-center gap-2 rounded-lg border px-3 py-4 text-center',
                className,
            )}
            data-testid='plugin-unavailable'
            data-plugin={plugin || undefined}
        >
            <AlertTriangle className='text-muted-foreground h-4 w-4' aria-hidden='true' />
            <p className='text-foreground text-sm font-medium'>{t('plugins.unavailable')}</p>
            {plugin ? <p className='text-xs'>{plugin}</p> : null}
            {showReason ? <p className='text-muted-foreground max-w-full text-xs break-words'>{reason}</p> : null}
            {onRetry ? (
                <button
                    type='button'
                    onClick={onRetry}
                    className='border-border bg-background text-foreground rounded-md border px-2.5 py-1 text-xs font-medium'
                    data-testid='plugin-unavailable-retry'
                >
                    {t('plugins.retry')}
                </button>
            ) : null}
        </div>
    );
}

/**
 * Keeps a broken plugin slot, widget or iframe from taking down the page.
 */
export class PluginErrorBoundary extends React.Component<PluginErrorBoundaryProps, PluginErrorBoundaryState> {
    state: PluginErrorBoundaryState = { failed: false, attempt: 0, message: null };

    static getDerivedStateFromError(error: unknown): Partial<PluginErrorBoundaryState> {
        const message = error instanceof Error ? error.message : typeof error === 'string' ? error : 'Unexpected error';
        return { failed: true, message };
    }

    componentDidCatch(error: unknown) {
        if (typeof console !== 'undefined') {
            console.error('Plugin UI failed', this.props.plugin ?? '', error);
        }
    }

    private retry = () => {
        this.setState((s) => ({ failed: false, message: null, attempt: s.attempt + 1 }));
    };

    render() {
        if (this.state.failed) {
            return (
                <PluginUnavailableFallback
                    plugin={this.props.plugin}
                    reason={this.props.reason || this.state.message}
                    onRetry={this.retry}
                    className={this.props.className}
                />
            );
        }
        return <React.Fragment key={this.state.attempt}>{this.props.children}</React.Fragment>;
    }
}
