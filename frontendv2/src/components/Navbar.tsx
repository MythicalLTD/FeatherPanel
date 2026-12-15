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

import { useContext, useEffect, useMemo, useState } from 'react';
import { CircleUser, Compass, Smartphone } from 'lucide-react';
import { useRouter, usePathname } from 'next/navigation';
import { useSession } from '@/contexts/SessionContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { ServerContext } from '@/contexts/ServerContext';
import { VmInstanceContext } from '@/contexts/VmInstanceContext';
import { WebSpaceContext } from '@/contexts/WebSpaceContext';
import Permissions from '@/lib/permissions';
import { LocalStorageManagerDialog } from '@/components/layout/LocalStorageManagerDialog';
import { useNavbarHoverReveal } from '@/hooks/useNavbarHoverReveal';
import { useNavbarSticky } from '@/hooks/useNavbarSticky';
import { useChromeLayout } from '@/hooks/useChromeLayout';
import { readSidebarCollapsed, subscribeSidebarCollapsed } from '@/lib/sidebarChrome';
import { useSidebarPreferences } from '@/hooks/useSidebarPreferences';
import { NavbarClassicChrome, NavbarModernChrome } from '@/components/NavbarChromeVariants';
import { ServerSwitcher } from '@/components/server/ServerSwitcher';
import { WebSpaceSwitcher } from '@/components/webspace/WebSpaceSwitcher';
import { useSettings } from '@/contexts/SettingsContext';
import { getAdminNavigationItems, getMainNavigationItems } from '@/config/navigation';
import { resolveNavigationTitle } from '@/lib/navigation-title';

interface NavbarProps {
    onMenuClick: () => void;
}

export default function Navbar({ onMenuClick }: NavbarProps) {
    const router = useRouter();
    const pathname = usePathname();
    const { user, logout, hasPermission, isLoading: sessionLoading } = useSession();
    const { t } = useTranslation();
    const userLoading = sessionLoading && !user;
    const serverContext = useContext(ServerContext);
    const vmInstanceContext = useContext(VmInstanceContext);
    const webSpaceContext = useContext(WebSpaceContext);
    const isOnServerPage = pathname?.startsWith('/server/');
    const isOnVdsPage = pathname?.startsWith('/vds/');
    const isOnWebSpacePage = pathname?.startsWith('/webspace/');
    const isOnAdminPage = pathname?.startsWith('/admin');
    const serverName = isOnServerPage ? serverContext?.server?.name : null;
    const webSpaceName = isOnWebSpacePage ? webSpaceContext?.webspace?.name : null;
    const isKnowledgeBaseSection = pathname?.startsWith('/dashboard/knowledgebase');
    const { settings } = useSettings();
    // Title for the current section (e.g. "Users" on /admin/users) instead of always "Dashboard".
    // Only the static config is used here; permissions do not matter for a label lookup.
    const sectionTitle = useMemo(() => {
        if (!pathname || isKnowledgeBaseSection) return null;
        const hubMatch = /^\/admin\/section\/([^/]+)$/.exec(pathname);
        if (hubMatch) {
            const key = `navigation.hubs.${hubMatch[1]}`;
            const label = t(key);
            return label === key ? null : label;
        }
        if (isOnAdminPage) return resolveNavigationTitle(pathname, getAdminNavigationItems(t, settings, true));
        if (pathname.startsWith('/dashboard'))
            return resolveNavigationTitle(
                pathname,
                getMainNavigationItems(t, settings, () => true),
                ['/dashboard'],
            );
        return null;
    }, [pathname, isOnAdminPage, isKnowledgeBaseSection, t, settings]);
    const vdsName = isOnVdsPage ? vmInstanceContext?.instance?.hostname : null;
    const headerTitle = isKnowledgeBaseSection
        ? t('dashboard.knowledgebase.title')
        : vdsName || sectionTitle || t('dashboard.title');
    const headerContent = isOnServerPage ? (
        <ServerSwitcher fallbackTitle={serverName ?? undefined} />
    ) : isOnWebSpacePage ? (
        <WebSpaceSwitcher fallbackTitle={webSpaceName ?? undefined} />
    ) : undefined;

    const userNavigation = [
        { name: t('navbar.profile'), href: '/dashboard/account', icon: CircleUser },
        { name: t('account.loginDevice.menuLabel'), href: '/dashboard/account/login-device', icon: Smartphone },
        { name: t('onboarding.tour.menu'), href: '/dashboard?tour=1', icon: Compass },
    ];

    const handleLogout = async () => {
        await logout();
    };

    const getUserInitials = () => {
        if (!user) return 'U';
        const u = user.username?.trim();
        if (u && u.length >= 2) return u.slice(0, 2).toUpperCase();
        if (u) return u.slice(0, 1).toUpperCase();
        return 'U';
    };

    const getUsername = () => {
        if (!user) return t('navbar.user');
        return user.username?.trim() || t('navbar.user');
    };

    const getLegalName = () => {
        if (!user) return '';
        const parts = [user.first_name?.trim(), user.last_name?.trim()].filter(Boolean);
        return parts.join(' ');
    };

    const [emailRevealed, setEmailRevealed] = useState(false);
    const [localStorageOpen, setLocalStorageOpen] = useState(false);
    const [sidebarCollapsed, setSidebarCollapsed] = useState(false);

    useEffect(() => {
        setSidebarCollapsed(readSidebarCollapsed());
        return subscribeSidebarCollapsed(setSidebarCollapsed);
    }, []);

    const { navbarHoverReveal } = useNavbarHoverReveal();
    const { navbarSticky } = useNavbarSticky();
    const { chromeLayout } = useChromeLayout();
    const { sidebarPosition, sidebarTogglePlacement, sidebarGlow } = useSidebarPreferences();

    const canAccessAdmin = hasPermission(Permissions.ADMIN_DASHBOARD_VIEW);
    const showAdminAreaButton = canAccessAdmin && !isOnAdminPage;
    const adminAreaHref =
        isOnServerPage && serverContext?.server?.id
            ? `/admin/servers/${serverContext.server.id}/edit`
            : isOnVdsPage && vmInstanceContext?.instance?.id
              ? `/admin/vm-instances/${vmInstanceContext.instance.id}/edit`
              : isOnWebSpacePage && webSpaceContext?.webspace?.uuid
                ? `/admin/webspaces/${webSpaceContext.webspace.uuid}/edit`
                : '/admin';

    const chromeProps = {
        onMenuClick,
        sidebarCollapsed,
        headerTitle,
        headerContent,
        showAdminAreaButton,
        adminAreaHref,
        user,
        userLoading,
        router,
        userNavigation,
        t,
        emailRevealed,
        setEmailRevealed,
        setLocalStorageOpen,
        getUserInitials,
        getUsername,
        getLegalName,
        handleLogout,
        desktopHoverDock: navbarHoverReveal,
        navbarSticky,
        sidebarPosition,
        sidebarTogglePlacement,
        sidebarGlow,
        settings,
    };

    const Chrome = chromeLayout === 'classic' ? NavbarClassicChrome : NavbarModernChrome;

    return (
        <>
            <Chrome {...chromeProps} />
            <LocalStorageManagerDialog open={localStorageOpen} onOpenChange={setLocalStorageOpen} />
        </>
    );
}
