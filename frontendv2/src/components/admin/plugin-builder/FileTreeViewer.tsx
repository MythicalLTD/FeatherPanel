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

import { useState } from 'react';
import { FileCode } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import type { GeneratedFile } from '@/lib/plugin-builder';

export function FileTreeViewer({ files }: { files: GeneratedFile[] }) {
    const { t } = useTranslation();
    const [active, setActive] = useState(files[0]?.path ?? '');
    const current = files.find((file) => file.path === active) ?? files[0] ?? null;

    if (files.length === 0) {
        return (
            <div
                className='text-muted-foreground fp-surface rounded-2xl border p-8 text-center text-sm'
                data-testid='plugin-builder-files'
            >
                {t('admin.dev.plugin_builder.files.empty')}
            </div>
        );
    }

    return (
        <div className='grid gap-4 lg:grid-cols-[260px_minmax(0,1fr)]' data-testid='plugin-builder-files'>
            <div className='fp-surface space-y-1 rounded-2xl border p-3'>
                {files.map((file) => (
                    <button
                        key={file.path}
                        type='button'
                        onClick={() => setActive(file.path)}
                        className={cn(
                            'flex w-full items-center gap-2 rounded-xl px-2 py-1.5 text-left text-sm',
                            file.path === current?.path ? 'bg-primary/10 text-foreground' : 'hover:bg-muted/60',
                        )}
                    >
                        <FileCode className='h-3.5 w-3.5 shrink-0' />
                        <span className='min-w-0 truncate'>{file.path}</span>
                    </button>
                ))}
            </div>
            <div className='fp-surface overflow-hidden rounded-2xl border'>
                <div className='text-muted-foreground border-b px-4 py-2 text-xs'>
                    {current?.path} · {current?.bytes} {t('admin.dev.plugin_builder.files.bytes')}
                </div>
                <pre className='max-h-[640px] overflow-auto p-4 font-mono text-xs leading-relaxed'>
                    <code>{current?.content}</code>
                </pre>
            </div>
        </div>
    );
}
