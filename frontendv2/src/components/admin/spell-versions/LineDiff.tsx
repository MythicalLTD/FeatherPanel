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

type Op = 'same' | 'add' | 'del';
interface DiffLine {
    op: Op;
    text: string;
}

function toText(value: unknown): string {
    if (value === null || value === undefined) return '';
    if (typeof value === 'string') {
        // JSON text stored as a string reads better pretty printed.
        const trimmed = value.trim();
        if (trimmed.startsWith('{') || trimmed.startsWith('[')) {
            try {
                return JSON.stringify(JSON.parse(trimmed), null, 2);
            } catch {
                return value;
            }
        }
        return value;
    }
    if (typeof value === 'object') return JSON.stringify(value, null, 2);
    return String(value);
}

/** Line diff (longest common subsequence). Very long inputs fall back to a plain before/after. */
export function diffLines(beforeText: string, afterText: string): DiffLine[] {
    const a = beforeText === '' ? [] : beforeText.split('\n');
    const b = afterText === '' ? [] : afterText.split('\n');
    if (a.length * b.length > 4_000_000) {
        return [...a.map((text) => ({ op: 'del' as Op, text })), ...b.map((text) => ({ op: 'add' as Op, text }))];
    }
    const lcs: number[][] = Array.from({ length: a.length + 1 }, () => new Array<number>(b.length + 1).fill(0));
    for (let i = a.length - 1; i >= 0; i--) {
        for (let j = b.length - 1; j >= 0; j--) {
            lcs[i][j] = a[i] === b[j] ? lcs[i + 1][j + 1] + 1 : Math.max(lcs[i + 1][j], lcs[i][j + 1]);
        }
    }
    const result: DiffLine[] = [];
    let i = 0;
    let j = 0;
    while (i < a.length && j < b.length) {
        if (a[i] === b[j]) {
            result.push({ op: 'same', text: a[i] });
            i++;
            j++;
        } else if (lcs[i + 1][j] >= lcs[i][j + 1]) {
            result.push({ op: 'del', text: a[i] });
            i++;
        } else {
            result.push({ op: 'add', text: b[j] });
            j++;
        }
    }
    while (i < a.length) result.push({ op: 'del', text: a[i++] });
    while (j < b.length) result.push({ op: 'add', text: b[j++] });

    return result;
}

export function LineDiff({ before, after, emptyLabel }: { before: unknown; after: unknown; emptyLabel: string }) {
    const lines = diffLines(toText(before), toText(after));
    if (lines.length === 0) {
        return <p className='text-muted-foreground px-3 py-2 text-xs'>{emptyLabel}</p>;
    }

    return (
        <pre className='bg-muted/40 border-border/70 max-h-80 overflow-auto rounded-md border text-xs leading-5'>
            {lines.map((line, index) => (
                <div
                    key={index}
                    className={
                        'flex px-2 font-mono whitespace-pre ' +
                        (line.op === 'add'
                            ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                            : line.op === 'del'
                              ? 'bg-red-500/10 text-red-700 dark:text-red-300'
                              : 'text-muted-foreground')
                    }
                >
                    <span className='w-4 shrink-0 select-none'>
                        {line.op === 'add' ? '+' : line.op === 'del' ? '-' : ' '}
                    </span>
                    <span>{line.text}</span>
                </div>
            ))}
        </pre>
    );
}
