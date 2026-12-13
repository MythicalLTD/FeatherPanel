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

import { Check } from 'lucide-react';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';

interface StepIndicatorProps {
    steps: {
        title: string;
        subtitle: string;
    }[];
    currentStep: number;
    /** When set, completed steps become buttons that jump back to them. */
    onStepClick?: (step: number) => void;
}

export function StepIndicator({ steps, currentStep, onStepClick }: StepIndicatorProps) {
    const { t } = useTranslation();
    const current = steps[currentStep - 1];
    return (
        <div className='w-full'>
            {/* One compact row: numbered dots with their titles, joined by hairlines. */}
            <ol className='flex items-center gap-2'>
                {steps.map((step, index) => {
                    const stepNumber = index + 1;
                    const isActive = stepNumber === currentStep;
                    const isCompleted = stepNumber < currentStep;
                    const isLast = index === steps.length - 1;
                    const clickable = Boolean(onStepClick) && isCompleted;
                    const Item = clickable ? 'button' : 'div';

                    return (
                        <li
                            key={index}
                            className={cn('flex min-w-0 items-center gap-2', !isLast && 'flex-1')}
                            aria-current={isActive ? 'step' : undefined}
                        >
                            <Item
                                {...(clickable
                                    ? {
                                          type: 'button' as const,
                                          onClick: () => onStepClick?.(stepNumber),
                                          'aria-label': t('common.goToStep', {
                                              step: String(stepNumber),
                                              title: step.title,
                                          }),
                                          title: step.title,
                                      }
                                    : {})}
                                className={cn(
                                    'flex min-w-0 shrink-0 items-center gap-2 rounded-md',
                                    clickable &&
                                        'focus-visible:ring-ring cursor-pointer hover:opacity-80 focus-visible:ring-2 focus-visible:outline-none',
                                )}
                            >
                                <span
                                    className={cn(
                                        'flex h-6 w-6 shrink-0 items-center justify-center rounded-full border text-xs font-medium tabular-nums transition-colors',
                                        isCompleted && 'border-primary bg-primary text-primary-foreground',
                                        isActive && 'border-primary text-foreground',
                                        !isActive && !isCompleted && 'border-border text-muted-foreground',
                                    )}
                                >
                                    {isCompleted ? <Check className='h-3.5 w-3.5' strokeWidth={3} /> : stepNumber}
                                </span>
                                <span
                                    className={cn(
                                        'hidden truncate text-[13px] font-medium xl:inline',
                                        isActive ? 'text-foreground' : 'text-muted-foreground',
                                    )}
                                >
                                    {step.title}
                                </span>
                            </Item>
                            {!isLast && (
                                <span
                                    aria-hidden
                                    className={cn(
                                        'h-px min-w-3 flex-1 transition-colors',
                                        isCompleted ? 'bg-primary/60' : 'bg-border',
                                    )}
                                />
                            )}
                        </li>
                    );
                })}
            </ol>

            <div className='mt-3 xl:hidden'>
                <h3 className='text-sm font-semibold'>{current.title}</h3>
                <p className='text-muted-foreground mt-0.5 text-sm'>{current.subtitle}</p>
            </div>
        </div>
    );
}
