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

import ReactMarkdown from 'react-markdown';
import { Flag } from 'lucide-react';
import { cn } from '@/lib/utils';

export interface TicketMetaValue {
    id?: number;
    name: string;
    color?: string | null;
}

/** Status of a ticket: the panel colour sits in the dot, the name stays in text ink. */
export function TicketStatusPill({ status, className }: { status?: TicketMetaValue | null; className?: string }) {
    if (!status) return null;
    return (
        <span
            className={cn(
                'border-border/70 bg-background/40 text-foreground inline-flex h-6 shrink-0 items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium whitespace-nowrap',
                className,
            )}
        >
            <span
                aria-hidden
                className='h-1.5 w-1.5 rounded-full'
                style={{ backgroundColor: status.color || 'currentColor' }}
            />
            {status.name}
        </span>
    );
}

/** Priority of a ticket: a small flag in the panel colour next to the name. */
export function TicketPriorityTag({
    priority,
    className,
    muted = true,
}: {
    priority?: TicketMetaValue | null;
    className?: string;
    muted?: boolean;
}) {
    if (!priority) return null;
    return (
        <span
            className={cn(
                'inline-flex shrink-0 items-center gap-1 text-xs whitespace-nowrap',
                muted ? 'text-muted-foreground' : 'text-foreground font-medium',
                className,
            )}
        >
            <Flag aria-hidden className='h-3 w-3' style={{ color: priority.color || undefined }} />
            {priority.name}
        </span>
    );
}

/** Collapses the empty separators and blank-line runs older replies were saved with. */
export function cleanTicketMarkdown(text: string): string {
    return (text || '')
        .replace(/\n---\n-\n/g, '\n---\n')
        .replace(/\n---\n---\n/g, '\n---\n')
        .replace(/\n\s*\n\s*\n/g, '\n\n')
        .trim();
}

/** Markdown body of a ticket message, sized for a chat bubble. */
export function TicketMarkdown({ children, className }: { children: string; className?: string }) {
    return (
        <div className={cn('text-sm leading-relaxed wrap-break-word', className)}>
            <ReactMarkdown
                components={{
                    p: ({ children }) => <p className='mb-2 whitespace-pre-wrap last:mb-0'>{children}</p>,
                    a: ({ children, href }) => (
                        <a
                            href={href}
                            target='_blank'
                            rel='noopener noreferrer'
                            className='text-primary underline decoration-current/30 underline-offset-2 hover:decoration-current'
                        >
                            {children}
                        </a>
                    ),
                    strong: ({ children }) => <strong className='font-semibold'>{children}</strong>,
                    hr: () => <hr className='border-border/70 my-3 border-t' />,
                    ul: ({ children }) => <ul className='mb-2 list-disc space-y-1 pl-5 last:mb-0'>{children}</ul>,
                    ol: ({ children }) => <ol className='mb-2 list-decimal space-y-1 pl-5 last:mb-0'>{children}</ol>,
                    li: ({ children }) => <li>{children}</li>,
                    blockquote: ({ children }) => (
                        <blockquote className='border-border text-muted-foreground mb-2 border-l-2 pl-3 last:mb-0'>
                            {children}
                        </blockquote>
                    ),
                    pre: ({ children }) => (
                        <pre className='bg-background/70 border-border/60 custom-scrollbar mb-2 overflow-x-auto rounded-md border p-3 font-mono text-xs leading-relaxed last:mb-0 [&_code]:bg-transparent [&_code]:p-0'>
                            {children}
                        </pre>
                    ),
                    code: ({ children }) => (
                        <code className='bg-background/70 rounded px-1 py-0.5 font-mono text-[0.85em]'>{children}</code>
                    ),
                    h1: ({ children }) => <p className='mb-2 font-semibold'>{children}</p>,
                    h2: ({ children }) => <p className='mb-2 font-semibold'>{children}</p>,
                    h3: ({ children }) => <p className='mb-2 font-semibold'>{children}</p>,
                }}
            >
                {cleanTicketMarkdown(children)}
            </ReactMarkdown>
        </div>
    );
}
