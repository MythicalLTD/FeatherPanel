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
import { Checkbox as HeadlessCheckbox, Description, Field, Label } from '@headlessui/react';
import { Check } from 'lucide-react';
import { cn } from '@/lib/utils';

interface CheckboxProps extends React.AriaAttributes {
    id?: string;
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    className?: string;
    disabled?: boolean;
}

export function Checkbox({ id, checked, onCheckedChange, className, disabled, ...ariaProps }: CheckboxProps) {
    return (
        <HeadlessCheckbox
            {...ariaProps}
            id={id}
            checked={checked}
            onChange={onCheckedChange}
            disabled={disabled}
            className={cn(
                'group border-foreground/25 bg-background data-checked:bg-primary data-checked:border-primary hover:border-foreground/40 focus-visible:ring-primary/30 flex h-4 w-4 shrink-0 items-center justify-center rounded-[4px] border transition-colors focus:outline-none focus-visible:ring-2 data-disabled:cursor-not-allowed data-disabled:opacity-50',
                className,
            )}
        >
            <Check
                className='text-primary-foreground h-3 w-3 opacity-0 transition-opacity group-data-checked:opacity-100'
                strokeWidth={3.5}
            />
        </HeadlessCheckbox>
    );
}

interface CheckboxFieldProps {
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    label: React.ReactNode;
    description?: React.ReactNode;
    disabled?: boolean;
    className?: string;
}

/** Checkbox with a label (and optional hint) that toggles it when clicked. */
export function CheckboxField({
    checked,
    onCheckedChange,
    label,
    description,
    disabled,
    className,
}: CheckboxFieldProps) {
    return (
        <Field disabled={disabled} className={cn('flex items-start gap-3', className)}>
            <Checkbox
                checked={checked}
                onCheckedChange={onCheckedChange}
                disabled={disabled}
                className='mt-0.5 shrink-0'
            />
            <div className='space-y-1'>
                <Label className='text-foreground block cursor-pointer text-sm font-medium data-disabled:cursor-not-allowed'>
                    {label}
                </Label>
                {description ? (
                    <Description className='text-muted-foreground block text-xs'>{description}</Description>
                ) : null}
            </div>
        </Field>
    );
}
