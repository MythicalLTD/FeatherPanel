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
import {
    Dialog as HeadlessDialog,
    DialogPanel,
    DialogTitle,
    Description,
    Transition,
    TransitionChild,
} from '@headlessui/react';
import { cn } from '@/lib/utils';
import { reportPanelInteraction } from '@/lib/panel-analytics';
import { useTranslation } from '@/contexts/TranslationContext';
import { triggerSaveShortcutTarget, useSaveShortcut } from '@/hooks/useSaveShortcut';

interface DialogProps {
    open: boolean;
    onClose?: () => void;
    onOpenChange?: (open: boolean) => void;
    children: React.ReactNode;
    className?: string;
    /** Full viewport sheet - for settings-style panels. */
    fullscreen?: boolean;
    /**
     * When true (default), Ctrl/Cmd+S submits a child form marked with
     * `data-fp-save-shortcut` while the dialog is open.
     */
    enableSaveShortcut?: boolean;
}

/** Phones only: the bar on top of a bottom sheet. Tap it or drag it down to close the sheet. */
function SheetHandle({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const startY = React.useRef<number | null>(null);
    return (
        <button
            type='button'
            // Not a tab stop, so opening a dialog still focuses its first field.
            tabIndex={-1}
            aria-label={t('common.close')}
            data-testid='dialog-sheet-handle'
            className='before:bg-muted-foreground/30 absolute top-0 left-1/2 z-10 h-8 w-32 -translate-x-1/2 touch-none before:absolute before:top-2.5 before:left-1/2 before:h-1 before:w-10 before:-translate-x-1/2 before:rounded-full sm:hidden'
            onClick={onClose}
            onPointerDown={(e) => {
                startY.current = e.clientY;
                e.currentTarget.setPointerCapture(e.pointerId);
            }}
            onPointerUp={(e) => {
                if (startY.current !== null && e.clientY - startY.current > 40) onClose();
                startY.current = null;
            }}
            onPointerCancel={() => {
                startY.current = null;
            }}
        />
    );
}

export function Dialog({
    open,
    onClose,
    onOpenChange,
    children,
    className,
    fullscreen = false,
    enableSaveShortcut = true,
}: DialogProps) {
    const wasOpen = React.useRef(false);
    const panelRef = React.useRef<HTMLDivElement>(null);
    React.useEffect(() => {
        if (open !== wasOpen.current) reportPanelInteraction(open ? 'panel.dialog.open' : 'panel.dialog.close');
        wasOpen.current = open;
    }, [open]);
    const handleClose = () => {
        onClose?.();
        onOpenChange?.(false);
    };

    useSaveShortcut(
        () => {
            // Always claim while open so we don't save a page form behind the dialog.
            triggerSaveShortcutTarget(panelRef.current ?? undefined);
            return true;
        },
        {
            enabled: open && enableSaveShortcut,
            capture: true,
        },
    );

    return (
        <Transition show={open} as={React.Fragment}>
            <HeadlessDialog as='div' className='relative z-50' onClose={handleClose}>
                <TransitionChild
                    as={React.Fragment}
                    enter='ease-out duration-200'
                    enterFrom='opacity-0'
                    enterTo='opacity-100'
                    leave='ease-in duration-150'
                    leaveFrom='opacity-100'
                    leaveTo='opacity-0'
                >
                    <div className='fp-scrim fixed inset-0' aria-hidden='true' />
                </TransitionChild>

                <div className={cn('fixed inset-0', fullscreen ? 'overflow-hidden' : 'overflow-y-auto')}>
                    <div
                        className={cn(
                            'flex min-h-full text-center',
                            fullscreen
                                ? 'h-dvh items-stretch justify-stretch p-0'
                                : 'items-end justify-center p-0 pt-10 sm:items-center sm:p-4',
                        )}
                    >
                        <TransitionChild
                            as={React.Fragment}
                            enter='ease-out duration-200'
                            enterFrom={
                                fullscreen
                                    ? 'opacity-0 translate-y-2'
                                    : 'opacity-0 translate-y-10 sm:translate-y-0 sm:scale-[0.98]'
                            }
                            enterTo={
                                fullscreen ? 'opacity-100 translate-y-0' : 'opacity-100 translate-y-0 sm:scale-100'
                            }
                            leave='ease-in duration-150'
                            leaveFrom={
                                fullscreen ? 'opacity-100 translate-y-0' : 'opacity-100 translate-y-0 sm:scale-100'
                            }
                            leaveTo={
                                fullscreen
                                    ? 'opacity-0 translate-y-2'
                                    : 'opacity-0 translate-y-10 sm:translate-y-0 sm:scale-[0.98]'
                            }
                        >
                            <DialogPanel
                                className={cn(
                                    'bg-card border-border w-full transform text-left align-middle shadow-xl transition-all',
                                    fullscreen
                                        ? 'flex h-dvh max-h-dvh max-w-none flex-col overflow-hidden rounded-none border-0 p-0'
                                        : // Phones: bottom sheet with a grab handle and home-bar padding. sm+: centred card.
                                          'relative max-h-[calc(100dvh-2.5rem)] overflow-y-auto rounded-t-3xl rounded-b-none border border-b-0 p-6 pt-8 pb-[calc(1.5rem+env(safe-area-inset-bottom))] motion-reduce:transition-none sm:max-h-none sm:overflow-hidden sm:rounded-lg sm:border-b sm:p-6',
                                    !fullscreen && !className?.includes('max-w-') && 'max-w-md',
                                    className,
                                )}
                            >
                                {!fullscreen && <SheetHandle onClose={handleClose} />}
                                <div
                                    ref={panelRef}
                                    className={cn(fullscreen && 'flex min-h-0 flex-1 flex-col overflow-hidden')}
                                >
                                    {children}
                                </div>
                            </DialogPanel>
                        </TransitionChild>
                    </div>
                </div>
            </HeadlessDialog>
        </Transition>
    );
}

interface DialogHeaderProps {
    children: React.ReactNode;
    className?: string;
}

export function DialogHeader({ children, className }: DialogHeaderProps) {
    return <div className={cn('mb-4', className)}>{children}</div>;
}

interface DialogTitleProps {
    children: React.ReactNode;
    className?: string;
}

export function DialogTitleComponent({ children, className }: DialogTitleProps) {
    return (
        <DialogTitle className={cn('text-foreground text-lg leading-6 font-semibold', className)}>
            {children}
        </DialogTitle>
    );
}

interface DialogDescriptionProps {
    children: React.ReactNode;
    className?: string;
}

export function DialogDescription({ children, className }: DialogDescriptionProps) {
    return <Description className={cn('text-muted-foreground mt-2 text-sm', className)}>{children}</Description>;
}

interface DialogFooterProps {
    children: React.ReactNode;
    className?: string;
}

export function DialogFooter({ children, className }: DialogFooterProps) {
    return <div className={cn('mt-6 flex justify-end gap-3', className)}>{children}</div>;
}

export function DialogContent({ className, children }: { className?: string; children: React.ReactNode }) {
    return <div className={className}>{children}</div>;
}

export { DialogTitleComponent as DialogTitleCustom, DialogTitleComponent as DialogTitle };
