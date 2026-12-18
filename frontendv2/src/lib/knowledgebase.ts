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

import { Children, isValidElement, type ReactNode } from 'react';

/** Plain-text preview of a markdown article for list rows and cards. */
export function markdownExcerpt(content: string | null | undefined, length = 160): string {
    const text = (content || '')
        .replace(/```[\s\S]*?```/g, ' ')
        .replace(/^\s{0,3}#{1,6}\s+.*$/gm, ' ')
        .replace(/!\[[^\]]*\]\([^)]*\)/g, ' ')
        .replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
        .replace(/<[^>]+>/g, ' ')
        .replace(/^\s{0,3}(#{1,6}|>|[-*+]|\d+\.)\s+/gm, '')
        .replace(/[*_`~|]/g, '')
        .replace(/\s+/g, ' ')
        .trim();
    if (text.length <= length) return text;
    const cut = text.slice(0, length);
    const space = cut.lastIndexOf(' ');
    return `${(space > length * 0.6 ? cut.slice(0, space) : cut).trimEnd()}…`;
}

/** Minutes to read an article at about 220 words a minute, never under one. */
export function readingMinutes(content: string | null | undefined): number {
    const words = markdownExcerpt(content, Number.MAX_SAFE_INTEGER).split(' ').filter(Boolean).length;
    return Math.max(1, Math.round(words / 220));
}

/** Anchor id for a heading, stable between the table of contents and the rendered article. */
export function headingId(text: string): string {
    return (
        text
            .toLowerCase()
            .normalize('NFKD')
            .replace(/[̀-ͯ]/g, '')
            .replace(/[^a-z0-9\s-]/g, '')
            .trim()
            .replace(/\s+/g, '-')
            .slice(0, 80) || 'section'
    );
}

/** Text inside rendered markdown children, for building heading ids. */
export function nodeText(children: ReactNode): string {
    let out = '';
    Children.forEach(children, (child) => {
        if (typeof child === 'string' || typeof child === 'number') out += String(child);
        else if (isValidElement<{ children?: ReactNode }>(child)) out += nodeText(child.props.children);
    });
    return out;
}

export interface ArticleHeading {
    id: string;
    text: string;
    level: 2 | 3;
}

/** Level 2 and 3 headings of a markdown article, outside code fences, for an "On this page" list. */
export function articleHeadings(content: string | null | undefined): ArticleHeading[] {
    const out: ArticleHeading[] = [];
    let inFence = false;
    for (const line of (content || '').split('\n')) {
        if (/^\s*```/.test(line)) {
            inFence = !inFence;
            continue;
        }
        if (inFence) continue;
        const match = /^(#{2,3})\s+(.+?)\s*#*\s*$/.exec(line);
        if (!match) continue;
        const text = match[2].replace(/[*_`]/g, '').replace(/\[([^\]]*)\]\([^)]*\)/g, '$1');
        out.push({ id: headingId(text), text, level: match[1].length === 2 ? 2 : 3 });
    }
    return out;
}
