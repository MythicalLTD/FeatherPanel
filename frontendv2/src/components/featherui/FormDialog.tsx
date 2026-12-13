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
import type { LucideIcon } from 'lucide-react';
import { Dialog, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

interface FormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: React.ReactNode;
    icon?: LucideIcon;
    children: React.ReactNode;
    /** Label of the primary button. Leave out for a dialog without a form footer. */
    submitLabel?: string;
    onSubmit?: () => void | Promise<void>;
    submitting?: boolean;
    submitDisabled?: boolean;
    /** Extra buttons on the left of the footer. */
    footerStart?: React.ReactNode;
    size?: 'md' | 'lg' | 'xl';
    className?: string;
}

const SIZES = { md: 'max-w-md', lg: 'sm:max-w-xl', xl: 'sm:max-w-3xl' } as const;

/**
 * Dialog for short create/edit forms that used to be full pages. Enter and Ctrl/Cmd+S submit,
 * Escape and Cancel close (unless a request is running).
 */
export function FormDialog({
    open,
    onOpenChange,
    title,
    description,
    icon: Icon,
    children,
    submitLabel,
    onSubmit,
    submitting = false,
    submitDisabled = false,
    footerStart,
    size = 'lg',
    className,
}: FormDialogProps) {
    const { t } = useTranslation();
    const close = () => {
        if (!submitting) onOpenChange(false);
    };

    return (
        <Dialog
            open={open}
            onClose={close}
            className={cn('max-w-md sm:p-0', SIZES[size], 'sm:overflow-visible', className)}
        >
            <form
                className='flex max-h-[inherit] flex-col sm:max-h-[calc(100dvh-4rem)]'
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!submitting && !submitDisabled) void onSubmit?.();
                }}
            >
                <div className='flex items-start gap-3 sm:px-6 sm:pt-5'>
                    {Icon && (
                        <span className='fp-icon-tile mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                            <Icon className='h-4.5 w-4.5' aria-hidden />
                        </span>
                    )}
                    <div className='min-w-0'>
                        <DialogTitle className='text-base'>{title}</DialogTitle>
                        {description && <DialogDescription className='mt-1'>{description}</DialogDescription>}
                    </div>
                </div>

                <div className='custom-scrollbar mt-4 min-h-0 flex-1 space-y-4 overflow-y-auto sm:px-6'>{children}</div>

                {submitLabel && (
                    <div className='mt-5 flex flex-wrap items-center justify-between gap-2 border-t border-[var(--fp-surface-border)] pt-4 sm:px-6 sm:pb-5'>
                        <div className='flex items-center gap-2'>{footerStart}</div>
                        <div className='ml-auto flex items-center gap-2'>
                            <Button type='button' variant='ghost' onClick={close} disabled={submitting}>
                                {t('common.cancel')}
                            </Button>
                            <Button type='submit' loading={submitting} disabled={submitDisabled} data-fp-save-shortcut>
                                {submitLabel}
                            </Button>
                        </div>
                    </div>
                )}
            </form>
        </Dialog>
    );
}

/** One labelled field row for FormDialog bodies (and any compact form). */
export function FormField({
    label,
    hint,
    required,
    htmlFor,
    children,
    className,
}: {
    label: React.ReactNode;
    hint?: React.ReactNode;
    required?: boolean;
    htmlFor?: string;
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('space-y-1.5', className)}>
            <label htmlFor={htmlFor} className='text-foreground block text-sm font-medium'>
                {label}
                {required && <span className='text-primary ml-0.5'>*</span>}
            </label>
            {children}
            {hint && <p className='text-muted-foreground text-xs'>{hint}</p>}
        </div>
    );
}
