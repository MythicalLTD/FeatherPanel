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

export interface MailPlaceholder {
    key: string;
    label: string;
    category: string;
    sample: string;
    raw: boolean;
    description: string;
}

export interface MailCategory {
    id: string;
    label: string;
}

export interface MailBlockType {
    type: string;
    label: string;
}

export interface MailInfoRow {
    label: string;
    value: string;
}

export type MailBlock = {
    id?: string;
} & (
    | { type: 'header'; show_logo?: boolean; align?: 'left' | 'center' | 'right' }
    | { type: 'heading'; text: string; align?: 'left' | 'center' | 'right' }
    | { type: 'text'; text: string; align?: 'left' | 'center' | 'right' }
    | { type: 'button'; text: string; url: string }
    | { type: 'info'; rows: MailInfoRow[] }
    | { type: 'code'; label?: string; value: string }
    | { type: 'alert'; tone?: 'info' | 'warning' | 'danger' | 'success'; text: string }
    | { type: 'divider' }
    | { type: 'spacer'; height?: number }
    | { type: 'footer'; text?: string }
    | { type: 'component'; slug: string }
);

export interface MailTemplateRow {
    id: number;
    name: string;
    subject: string;
    body: string;
    deleted?: string;
    locked?: string;
    created_at: string;
    updated_at: string;
    category?: string;
    label?: string;
    description?: string;
    has_default?: boolean;
    builder_supported?: boolean;
    placeholders?: MailPlaceholder[];
    unknown_placeholders?: string[];
}

export interface MailPreviewResult {
    subject: string;
    html: string;
    text: string;
    source_html: string;
    source_subject: string;
    builder_supported: boolean;
    blocks: MailBlock[] | null;
    options: { title?: string; preheader?: string } | null;
    placeholders: string[];
    unknown: string[];
    missing: string[];
    missing_components?: string[];
    component_cycles?: string[];
}

export interface MailComponentRow {
    id: number;
    name: string;
    slug: string;
    description: string;
    body: string;
    blocks: MailBlock[];
    locked: boolean;
    builtin: boolean;
    used_by: Array<{ id: number; name: string; kind: 'template' | 'component' }>;
    used_by_count: number;
    created_at: string;
    updated_at: string;
}

export interface MailTemplateMeta {
    templates: Array<{
        name: string;
        label: string;
        category: string;
        description: string;
        subject: string;
        placeholders: MailPlaceholder[];
        raw_html_keys: string[];
        has_default: boolean;
    }>;
    globals: MailPlaceholder[];
    categories: MailCategory[];
    block_types: MailBlockType[];
}

export const BLOCK_TYPES: MailBlockType[] = [
    { type: 'header', label: 'Header' },
    { type: 'heading', label: 'Heading' },
    { type: 'text', label: 'Text' },
    { type: 'button', label: 'Button' },
    { type: 'info', label: 'Info box' },
    { type: 'code', label: 'Code / OTP' },
    { type: 'alert', label: 'Alert' },
    { type: 'divider', label: 'Divider' },
    { type: 'spacer', label: 'Spacer' },
    { type: 'footer', label: 'Footer' },
];

export function newBlockId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return `block-${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

export function ensureBlockId(block: MailBlock): MailBlock {
    return block.id ? block : { ...block, id: newBlockId() };
}

export function ensureBlockIds(blocks: MailBlock[]): MailBlock[] {
    return blocks.map(ensureBlockId);
}

/** Drop client-only ids before sending blocks to the API. */
export function serializeBlocks(blocks: MailBlock[]): MailBlock[] {
    return blocks.map((block) => {
        const copy = { ...block };
        delete copy.id;
        return copy;
    });
}

export function createBlock(type: string): MailBlock {
    const id = newBlockId();
    switch (type) {
        case 'header':
            return { id, type: 'header', show_logo: true, align: 'center' };
        case 'heading':
            return { id, type: 'heading', text: 'Heading', align: 'left' };
        case 'text':
            return { id, type: 'text', text: 'Write your message here.', align: 'left' };
        case 'button':
            return { id, type: 'button', text: 'Open dashboard', url: '{dashboard_url}' };
        case 'info':
            return {
                id,
                type: 'info',
                rows: [
                    { label: 'Label', value: '{username}' },
                    { label: 'Email', value: '{email}' },
                ],
            };
        case 'code':
            return { id, type: 'code', label: 'Code', value: '{login_code}' };
        case 'alert':
            return { id, type: 'alert', tone: 'info', text: 'Something the recipient should notice.' };
        case 'divider':
            return { id, type: 'divider' };
        case 'spacer':
            return { id, type: 'spacer', height: 16 };
        case 'footer':
            return { id, type: 'footer', text: '' };
        case 'component':
            return { id, type: 'component', slug: '' };
        default:
            return { id, type: 'text', text: '', align: 'left' };
    }
}

export function blockContentEquals(left: MailBlock, right: MailBlock): boolean {
    const a = { ...left };
    const b = { ...right };
    delete a.id;
    delete b.id;
    return JSON.stringify(a) === JSON.stringify(b);
}

export function createComponentBlock(slug: string): MailBlock {
    return { id: newBlockId(), type: 'component', slug };
}

export function componentToken(slug: string): string {
    return `{component:${slug}}`;
}

export function placeholderToken(key: string): string {
    return `{${key}}`;
}

export function insertAtCursor(
    value: string,
    token: string,
    start: number,
    end: number,
): { next: string; caret: number } {
    const from = Math.max(0, Math.min(start, value.length));
    const to = Math.max(from, Math.min(end, value.length));
    const next = value.slice(0, from) + token + value.slice(to);
    return { next, caret: from + token.length };
}

export const PLACEHOLDER_CATEGORY_ORDER = ['global', 'user', 'auth', 'account', 'server', 'vds', 'ticket', 'security'];
