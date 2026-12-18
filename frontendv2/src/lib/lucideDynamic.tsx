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

import dynamic from 'next/dynamic';
import type { ComponentProps, ComponentType } from 'react';

/**
 * Lucide's dynamic icon module carries an import map for every icon (~150 KB). Loading it on
 * demand keeps it out of the bundle every page ships; it is fetched once, the first time an icon
 * chosen by name (plugin and sidebar icons) has to render.
 */
type DynamicModule = typeof import('lucide-react/dynamic');

let modulePromise: Promise<DynamicModule> | null = null;

export function loadLucideDynamic(): Promise<DynamicModule> {
    modulePromise ??= import('lucide-react/dynamic');
    return modulePromise;
}

const LUCIDE_SLUG = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

/** Cheap, synchronous shape check for a Lucide slug. Use hasLucideIcon for the real lookup. */
export function looksLikeLucideName(name: string | null | undefined): name is string {
    return Boolean(name) && LUCIDE_SLUG.test(name as string);
}

/** True when Lucide ships an icon with this slug. Loads the icon map on first use. */
export async function hasLucideIcon(name: string | null | undefined): Promise<boolean> {
    if (!looksLikeLucideName(name)) return false;
    const mod = await loadLucideDynamic();
    return name in mod.dynamicIconImports;
}

type DynamicIconProps = ComponentProps<DynamicModule['DynamicIcon']>;

/** Drop-in for Lucide's DynamicIcon that loads the icon map lazily. */
export const LazyDynamicIcon = dynamic(
    () => loadLucideDynamic().then((mod) => mod.DynamicIcon as ComponentType<DynamicIconProps>),
    { ssr: false },
);
