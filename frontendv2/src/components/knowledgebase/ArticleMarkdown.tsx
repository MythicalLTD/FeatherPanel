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

/* eslint-disable @next/next/no-img-element -- article images come from arbitrary hosts set by admins */
import type { ReactNode } from 'react';
import ReactMarkdown, { type Components } from 'react-markdown';
import remarkGfm from 'remark-gfm';
import { cn } from '@/lib/utils';
import { headingId, nodeText } from '@/lib/knowledgebase';

const IMAGE_HREF = /\.(png|jpe?g|gif|webp|svg|bmp|ico)(\?.*)?$/i;

function Heading({ level, children }: { level: 2 | 3; children: ReactNode }) {
    const id = headingId(nodeText(children));
    if (level === 2) {
        return (
            <h2
                id={id}
                className='text-foreground border-border/60 mt-10 mb-3 scroll-mt-24 border-b pb-2 text-xl font-semibold tracking-tight first:mt-0'
            >
                {children}
            </h2>
        );
    }
    return (
        <h3 id={id} className='text-foreground mt-8 mb-2 scroll-mt-24 text-base font-semibold tracking-tight'>
            {children}
        </h3>
    );
}

const markdownComponents: Components = {
    h1: ({ children }) => (
        <h2 className='text-foreground mt-8 mb-4 text-2xl font-semibold tracking-tight first:mt-0'>{children}</h2>
    ),
    h2: ({ children }) => <Heading level={2}>{children}</Heading>,
    h3: ({ children }) => <Heading level={3}>{children}</Heading>,
    h4: ({ children }) => <h4 className='text-foreground mt-6 mb-2 text-base font-semibold'>{children}</h4>,
    h5: ({ children }) => <h5 className='text-foreground mt-5 mb-1.5 text-sm font-semibold'>{children}</h5>,
    h6: ({ children }) => <h6 className='text-muted-foreground mt-4 mb-1 text-sm font-medium'>{children}</h6>,
    ul: ({ children }) => <ul className='marker:text-muted-foreground my-4 list-disc space-y-1.5 pl-6'>{children}</ul>,
    ol: ({ children }) => (
        <ol className='marker:text-muted-foreground my-4 list-decimal space-y-1.5 pl-6'>{children}</ol>
    ),
    li: ({ children }) => <li className='leading-relaxed'>{children}</li>,
    hr: () => <hr className='border-border my-8' />,
    p: ({ children }) => <p className='mb-4 leading-7 last:mb-0'>{children}</p>,
    code: ({ children, className }) => (
        <code className={cn('bg-muted rounded px-1.5 py-0.5 font-mono text-[0.85em]', className)}>{children}</code>
    ),
    pre: ({ children }) => (
        <pre className='bg-muted/50 border-border/60 custom-scrollbar my-6 overflow-x-auto rounded-lg border p-4 text-sm leading-relaxed [&>code]:bg-transparent [&>code]:p-0 [&>code]:text-[0.9em]'>
            {children}
        </pre>
    ),
    blockquote: ({ children }) => (
        <blockquote className='border-border text-muted-foreground my-6 border-l-2 pl-4'>{children}</blockquote>
    ),
    img: ({ src, alt }) => (
        <img
            src={typeof src === 'string' ? src : undefined}
            alt={alt || ''}
            className='border-border/60 mx-auto my-8 block max-w-full rounded-lg border'
        />
    ),
    a: ({ href, children }) => {
        if (href && IMAGE_HREF.test(href)) {
            return (
                <img
                    src={href}
                    alt={typeof children === 'string' ? children : ''}
                    className='border-border/60 mx-auto my-8 block max-w-full rounded-lg border'
                />
            );
        }
        const external = Boolean(href && /^https?:\/\//.test(href));
        return (
            <a
                href={href}
                target={external ? '_blank' : undefined}
                rel={external ? 'noopener noreferrer' : undefined}
                className='text-primary font-medium underline decoration-current/30 underline-offset-2 hover:decoration-current'
            >
                {children}
            </a>
        );
    },
    table: ({ children }) => (
        <div className='border-border/60 my-6 overflow-x-auto rounded-lg border'>
            <table className='w-full border-collapse text-sm'>{children}</table>
        </div>
    ),
    thead: ({ children }) => <thead className='bg-muted/40'>{children}</thead>,
    tbody: ({ children }) => <tbody className='divide-border/60 divide-y'>{children}</tbody>,
    tr: ({ children }) => <tr>{children}</tr>,
    th: ({ children }) => <th className='text-foreground px-4 py-2.5 text-left font-semibold'>{children}</th>,
    td: ({ children }) => <td className='px-4 py-2.5'>{children}</td>,
    strong: ({ children }) => <strong className='text-foreground font-semibold'>{children}</strong>,
};

/** Renders knowledge base article Markdown the same way everywhere (help center and the admin preview). */
export function ArticleMarkdown({ content, className }: { content: string; className?: string }) {
    return (
        <div className={cn('text-muted-foreground text-[0.95rem]', className)}>
            <ReactMarkdown remarkPlugins={[remarkGfm]} components={markdownComponents}>
                {content}
            </ReactMarkdown>
        </div>
    );
}
