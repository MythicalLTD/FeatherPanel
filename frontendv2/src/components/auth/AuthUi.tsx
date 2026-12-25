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

import Link from 'next/link';
import type { ReactNode, Ref } from 'react';
import { Loader2 } from 'lucide-react';
import { cn } from '@/lib/utils';

export function AuthPageHeader({
    title,
    subtitle,
    icon,
    align = 'left',
    className,
}: {
    title: ReactNode;
    subtitle?: ReactNode;
    icon?: ReactNode;
    align?: 'center' | 'left';
    className?: string;
}) {
    return (
        <div className={cn('space-y-1.5', align === 'center' ? 'text-center' : 'text-left', className)}>
            {icon ? (
                <div
                    className={cn(
                        'fp-icon-tile mb-2 inline-flex h-9 w-9 items-center justify-center rounded-md [&>svg]:h-5 [&>svg]:w-5',
                        align === 'center' && 'mx-auto',
                    )}
                >
                    {icon}
                </div>
            ) : null}
            <h1 className='text-foreground text-xl leading-tight font-semibold tracking-tight'>{title}</h1>
            {subtitle ? (
                <p
                    className={cn(
                        'text-muted-foreground text-sm leading-relaxed',
                        align === 'center' && 'mx-auto max-w-sm',
                    )}
                >
                    {subtitle}
                </p>
            ) : null}
        </div>
    );
}

export function AuthAlert({
    variant = 'error',
    children,
    className,
    action,
}: {
    variant?: 'error' | 'success' | 'info';
    children: ReactNode;
    className?: string;
    action?: ReactNode;
}) {
    if (!children) return null;

    return (
        <div
            role={variant === 'error' ? 'alert' : 'status'}
            className={cn(
                'rounded-md border px-3 py-2.5 text-sm leading-relaxed',
                variant === 'error' && 'border-destructive/30 bg-destructive/[0.06] text-destructive',
                variant === 'success' &&
                    'border-emerald-500/30 bg-emerald-500/[0.06] text-emerald-700 dark:text-emerald-400',
                variant === 'info' && 'border-border bg-foreground/[0.03] text-foreground',
                className,
            )}
        >
            <div className='break-words whitespace-pre-line'>{children}</div>
            {action ? <div className='mt-3'>{action}</div> : null}
        </div>
    );
}

export function AuthPanel({ children, className }: { children: ReactNode; className?: string }) {
    return <div className={cn('fp-auth-card', className)}>{children}</div>;
}

export function AuthPage({
    children,
    className,
    rootRef,
}: {
    children: ReactNode;
    className?: string;
    rootRef?: Ref<HTMLDivElement>;
}) {
    return (
        <div ref={rootRef} className={cn('mx-auto flex w-full max-w-sm flex-col gap-6', className)}>
            {children}
        </div>
    );
}

export function AuthDivider({ label }: { label: string }) {
    return (
        <div className='flex items-center gap-3 py-0.5'>
            <span className='h-px flex-1 bg-[var(--fp-surface-border)]' aria-hidden />
            <span className='text-muted-foreground text-xs'>{label}</span>
            <span className='h-px flex-1 bg-[var(--fp-surface-border)]' aria-hidden />
        </div>
    );
}

export function AuthFooterPrompt({
    prompt,
    href,
    linkLabel,
    align = 'center',
    className,
}: {
    prompt: string;
    href: string;
    linkLabel: string;
    align?: 'left' | 'center';
    className?: string;
}) {
    return (
        <p
            className={cn(
                'text-muted-foreground text-sm leading-relaxed',
                align === 'center' ? 'text-center' : 'text-left',
                className,
            )}
        >
            {prompt}{' '}
            <Link
                href={href}
                className='text-primary hover:text-primary/80 font-medium transition-colors hover:underline'
            >
                {linkLabel}
            </Link>
        </p>
    );
}

export function AuthLoadingState({ label }: { label: string }) {
    return (
        <div className='flex flex-col items-center justify-center gap-3 py-14'>
            <Loader2 className='text-muted-foreground h-5 w-5 animate-spin' />
            <p className='text-muted-foreground text-sm'>{label}</p>
        </div>
    );
}

export function AuthHeroCard({
    icon,
    title,
    subtitle,
    tone = 'primary',
    className,
}: {
    icon: ReactNode;
    title: ReactNode;
    subtitle?: ReactNode;
    tone?: 'primary' | 'discord';
    className?: string;
}) {
    return (
        <div
            className={cn(
                'space-y-2 rounded-lg border p-5 text-center',
                tone === 'primary' && 'border-border bg-foreground/[0.02]',
                tone === 'discord' && 'border-[#5865F2]/30 bg-[#5865F2]/10',
                className,
            )}
        >
            <div
                className={cn(
                    'mx-auto mb-1 flex h-10 w-10 items-center justify-center rounded-md',
                    tone === 'primary' && 'fp-icon-tile',
                    tone === 'discord' && 'bg-[#5865F2]/20 text-[#5865F2]',
                )}
            >
                {icon}
            </div>
            <h3 className='text-foreground text-base font-semibold tracking-tight'>{title}</h3>
            {subtitle ? <p className='text-muted-foreground text-xs leading-relaxed sm:text-sm'>{subtitle}</p> : null}
        </div>
    );
}
