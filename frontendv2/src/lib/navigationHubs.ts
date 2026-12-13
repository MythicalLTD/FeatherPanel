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

import { Activity, Archive, Network, ShieldCheck, Workflow, type LucideIcon } from 'lucide-react';
import type { NavigationItem } from '@/types/navigation';

type TFunction = (key: string) => string;

export type NavigationHubScope = 'server' | 'vds' | 'webspace';

interface NavigationHubDef {
    /** Translation key of the merged sidebar entry. */
    labelKey: string;
    icon: LucideIcon;
    /** Sidebar group of the merged entry (defaults to the group of its first page). */
    group?: string;
}

/**
 * Pages that are one topic for the user. When two or more of them are visible they share one
 * sidebar entry, and the page header shows tabs to move between them. The pages keep their URLs,
 * permissions and sidebar customization; only how they are listed changes.
 */
const NAVIGATION_HUBS: Record<NavigationHubScope, Record<string, NavigationHubDef>> = {
    server: {
        activity: { labelKey: 'navigation.hubs.activity', icon: Activity },
        automation: { labelKey: 'navigation.hubs.automation', icon: Workflow, group: 'management' },
        network: { labelKey: 'navigation.hubs.network', icon: Network, group: 'configuration' },
    },
    vds: {
        backups: { labelKey: 'navigation.hubs.backups', icon: Archive },
        network: { labelKey: 'navigation.hubs.network', icon: Network },
    },
    webspace: {
        insights: { labelKey: 'navigation.hubs.insights', icon: Activity },
        security: { labelKey: 'navigation.hubs.security', icon: ShieldCheck, group: 'configuration' },
    },
};

/**
 * Replace the pages of each hub by one sidebar entry, placed where the first of them was. A hub
 * with a single visible page (the others turned off, hidden or not permitted) keeps that page as
 * it is, so nobody gets a one-tab hub.
 */
export function collapseNavigationHubs(
    items: NavigationItem[],
    scope: NavigationHubScope,
    t: TFunction,
): NavigationItem[] {
    const defs = NAVIGATION_HUBS[scope];
    const members = new Map<string, NavigationItem[]>();
    for (const item of items) {
        if (!item.hub || !defs[item.hub]) continue;
        const list = members.get(item.hub) ?? [];
        list.push(item);
        members.set(item.hub, list);
    }

    const emitted = new Set<string>();
    const out: NavigationItem[] = [];
    for (const item of items) {
        const hub = item.hub;
        const pages = hub ? members.get(hub) : undefined;
        if (!hub || !pages || pages.length < 2) {
            out.push(item);
            continue;
        }
        if (emitted.has(hub)) continue;
        emitted.add(hub);

        const def = defs[hub];
        const label = t(def.labelKey);
        const first = pages[0];
        out.push({
            ...first,
            id: `${scope}-hub-${hub}`,
            name: label,
            title: label,
            icon: def.icon,
            lucideIcon: undefined,
            panelIcon: undefined,
            group: def.group ?? first.group,
            isActive: pages.some((page) => page.isActive),
            hubItems: pages,
            children: undefined,
        });
    }
    return out;
}

/** The hub entry for the current page, when the page belongs to a hub of two or more pages. */
export function findActiveHub(items: NavigationItem[]): NavigationItem | null {
    return items.find((item) => item.hubItems && item.hubItems.length > 1 && item.isActive) ?? null;
}
