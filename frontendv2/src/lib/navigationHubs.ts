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

import {
    Activity,
    Archive,
    Cloud,
    Code,
    FileCode2,
    Globe,
    HardDrive,
    Home,
    LifeBuoy,
    Network,
    Package,
    Puzzle,
    Server,
    Settings,
    ShieldCheck,
    UserCircle,
    Users,
    Wrench,
    Workflow,
    type LucideIcon,
} from 'lucide-react';
import type { NavigationItem } from '@/types/navigation';

type TFunction = (key: string) => string;

export type NavigationHubScope = 'server' | 'vds' | 'webspace' | 'admin' | 'main';

interface NavigationHubDef {
    /** Translation key of the merged sidebar entry. */
    labelKey: string;
    icon: LucideIcon;
    /** Sidebar group of the merged entry (defaults to the group of its first page). */
    group?: string;
    /**
     * The hub has its own overview page (a grid of its pages with a line on each) that the sidebar
     * entry opens and the tabs start with. For admin sections with many rarely used pages.
     */
    overview?: boolean;
    /** Translation key of the line under the hub title on its overview page. */
    descriptionKey?: string;
}

/** URL of a hub's overview page. */
export function hubOverviewUrl(scope: NavigationHubScope, hub: string): string | null {
    return scope === 'admin' ? `/admin/section/${hub}` : null;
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
        backups: { labelKey: 'navigation.hubs.backups', icon: Archive, group: 'management' },
        network: { labelKey: 'navigation.hubs.network', icon: Network },
    },
    webspace: {
        insights: { labelKey: 'navigation.hubs.insights', icon: Activity },
        security: { labelKey: 'navigation.hubs.security', icon: ShieldCheck, group: 'configuration' },
    },
    // The admin area had ~70 sidebar rows in ten groups. Each hub is one row now, in four groups;
    // the pages are reached from the hub's overview and from the tabs at the top of every page.
    admin: {
        home: { labelKey: 'navigation.hubs.home', icon: Home, group: 'overview' },
        users: adminHub('users', Users, 'overview'),
        support: adminHub('support', LifeBuoy, 'overview'),
        servers: adminHub('servers', Server, 'servers'),
        backups: { ...adminHub('backups', Archive, 'servers'), labelKey: 'navigation.hubs.serverBackups' },
        templates: adminHub('templates', FileCode2, 'servers'),
        nodes: adminHub('nodes', HardDrive, 'infrastructure'),
        monitoring: adminHub('monitoring', Activity, 'infrastructure'),
        vds: adminHub('vds', Package, 'infrastructure'),
        webhosting: adminHub('webhosting', Globe, 'infrastructure'),
        security: adminHub('security', ShieldCheck, 'system'),
        settings: adminHub('settings', Settings, 'system'),
        extensions: adminHub('extensions', Puzzle, 'system'),
        maintenance: adminHub('maintenance', Wrench, 'system'),
        feathercloud: adminHub('feathercloud', Cloud, 'system'),
        developer: adminHub('developer', Code, 'system'),
    },
    main: {
        servers: { labelKey: 'navigation.hubs.servers', icon: Server, group: 'overview' },
        account: { labelKey: 'navigation.hubs.account', icon: UserCircle, group: 'account' },
    },
};

function adminHub(hub: string, icon: LucideIcon, group: string): NavigationHubDef {
    return {
        labelKey: `navigation.hubs.${hub}`,
        descriptionKey: `navigation.hubDescriptions.${hub}`,
        icon,
        group,
        overview: true,
    };
}

/** Hub definition of a scope, for pages that render a hub themselves (the overview page). */
export function getNavigationHub(scope: NavigationHubScope, hub: string): NavigationHubDef | null {
    return NAVIGATION_HUBS[scope][hub] ?? null;
}

/**
 * Replace the pages of each hub by one sidebar entry, placed where the first of them was. A hub
 * with a single visible page (the others turned off, hidden or not permitted) keeps that page as
 * it is, so nobody gets a one-tab hub.
 */
export function collapseNavigationHubs(
    items: NavigationItem[],
    scope: NavigationHubScope,
    t: TFunction,
    pathname = '',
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
            // A lone admin page still moves to its hub's group, so no group is left with one stray row.
            const def = hub ? defs[hub] : undefined;
            out.push(def?.group && (scope === 'admin' || scope === 'main') ? { ...item, group: def.group } : item);
            continue;
        }
        if (emitted.has(hub)) continue;
        emitted.add(hub);

        const def = defs[hub];
        const label = t(def.labelKey);
        const first = pages[0];
        const overviewUrl = def.overview ? hubOverviewUrl(scope, hub) : null;
        const onOverview = Boolean(overviewUrl && pathname === overviewUrl);
        out.push({
            ...first,
            id: `${scope}-hub-${hub}`,
            name: label,
            title: label,
            url: overviewUrl ?? first.url,
            icon: def.icon,
            lucideIcon: undefined,
            panelIcon: undefined,
            description: def.descriptionKey ? t(def.descriptionKey) : undefined,
            badge: undefined,
            module: undefined,
            isPlugin: undefined,
            pluginJs: undefined,
            pluginRedirect: undefined,
            group: def.group ?? first.group,
            isActive: onOverview || pages.some((page) => page.isActive),
            hub,
            hubOverviewUrl: overviewUrl ?? undefined,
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
