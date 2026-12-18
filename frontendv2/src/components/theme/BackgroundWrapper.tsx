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

import { useContext, useEffect, useRef, useState } from 'react';
import { usePathname } from 'next/navigation';
import { useTheme } from '@/contexts/ThemeContext';
import { useSettings } from '@/contexts/SettingsContext';
import { ServerContext } from '@/contexts/ServerContext';

import { backgroundFitToCssSize } from '@/lib/backgroundImageFit';
import BackgroundAnimatedLayer from '@/components/theme/BackgroundAnimatedLayer';
import { resolveServerSpellBannerBackground, resolveSpellBannerUrl } from '@/lib/server-spell-banner';
import { cn } from '@/lib/utils';
import { safeCssUrl } from '@/lib/safe-css-url';

export default function BackgroundWrapper({
    children,
    fillViewport = false,
}: {
    children: React.ReactNode;
    /** Lock shell to viewport height - dashboard uses a single inner scroll area. */
    fillViewport?: boolean;
}) {
    const {
        theme,
        backgroundType,
        backgroundImage,
        backdropBlur,
        backdropDarken,
        backgroundImageFit,
        accentColor,
        backgroundAnimatedVariant,
        setBackgroundType,
        setBackgroundImage,
    } = useTheme();
    const { settings } = useSettings();
    const serverCtx = useContext(ServerContext);
    const pathname = usePathname();
    const [mounted, setMounted] = useState(false);

    useEffect(() => {
        setMounted(true);
    }, []);

    const isServerRoute = Boolean(pathname?.startsWith('/server/'));
    const isLight = theme === 'light';
    // Server artwork is dark-first and reduces contrast across the light theme. Keep it disabled
    // there even when the server-level banner preference is enabled.
    const spellBgMode = isLight ? 'off' : resolveServerSpellBannerBackground(settings);
    const spellBannerUrl =
        isServerRoute && spellBgMode !== 'off' ? resolveSpellBannerUrl(serverCtx?.server?.spell?.banner) : null;
    const useSpellReplace = Boolean(spellBannerUrl && spellBgMode === 'replace');
    const useSpellBlend = Boolean(spellBannerUrl && spellBgMode === 'blend');
    // Light mode only paints solid; never aurora/image/gradient canvases. Dot-grid is retired.
    const resolvedBackgroundType = backgroundType === 'pattern' ? 'solid' : backgroundType;
    const effectiveBackgroundType = isLight && resolvedBackgroundType !== 'solid' ? 'solid' : resolvedBackgroundType;

    useEffect(() => {
        if (!mounted) return;
        if (!settings) return;
        // Don't fight a server-route spell replace background with admin image seeding.
        if (useSpellReplace) return;
        // Image backgrounds are dark-first and disabled while Light is active.
        if (isLight) return;

        const imageUrl = settings.app_background_image_url;
        const lock = settings.app_background_lock === 'true';

        // If admin has configured a global background image
        if (imageUrl) {
            if (lock) {
                // Hard force: always apply admin background for everyone
                setBackgroundImage(imageUrl);
                setBackgroundType('image');
            } else if (!backgroundImage) {
                // Soft default: seed only when user has not chosen anything yet
                setBackgroundImage(imageUrl);
                setBackgroundType('image');
            }
        }
    }, [
        mounted,
        settings,
        settings?.app_background_image_url,
        settings?.app_background_lock,
        backgroundImage,
        setBackgroundImage,
        setBackgroundType,
        useSpellReplace,
        isLight,
    ]);

    const getBackgroundStyle = (): React.CSSProperties => {
        const opaqueBase: React.CSSProperties = {
            backgroundColor: 'hsl(var(--background))',
        };

        if (useSpellReplace && spellBannerUrl) {
            return {
                ...opaqueBase,
                backgroundImage: safeCssUrl(spellBannerUrl),
                backgroundSize: backgroundFitToCssSize(backgroundImageFit),
                backgroundPosition: 'center',
                backgroundRepeat: 'no-repeat',
            };
        }

        if (effectiveBackgroundType === 'image' && backgroundImage) {
            return {
                ...opaqueBase,
                backgroundImage: safeCssUrl(backgroundImage),
                backgroundSize: backgroundFitToCssSize(backgroundImageFit),
                backgroundPosition: 'center',
                backgroundRepeat: 'no-repeat',
            };
        }

        if (effectiveBackgroundType === 'gradient') {
            return {
                background:
                    'linear-gradient(135deg, hsl(var(--primary) / 0.12) 0%, hsl(var(--primary) / 0.04) 50%, hsl(var(--primary) / 0.12) 100%), hsl(var(--background))',
            };
        }

        if (effectiveBackgroundType === 'solid' && backgroundImage) {
            if (backgroundImage.startsWith('#')) {
                return {
                    backgroundColor: backgroundImage,
                };
            }
        }

        return opaqueBase;
    };

    const useAurora = !isLight && !useSpellReplace && effectiveBackgroundType === 'aurora';

    // The browser drops the oldest WebGL context once a page holds too many, and the page background
    // is usually the oldest. Remount it when that happens instead of leaving a dead canvas. Effects
    // remove their canvas before releasing it on unmount, so a normal variant switch never lands here.
    const animatedWrapRef = useRef<HTMLDivElement>(null);
    const [animatedRemountKey, setAnimatedRemountKey] = useState(0);
    const recentRemountsRef = useRef<number[]>([]);
    const animatedLayerShown = mounted && useAurora;
    useEffect(() => {
        if (!animatedLayerShown) return;
        const wrap = animatedWrapRef.current;
        if (!wrap) return;
        let timer: ReturnType<typeof setTimeout> | undefined;
        const recentRemounts = recentRemountsRef.current;
        const handleLost = (event: Event) => {
            if (!(event.target instanceof HTMLCanvasElement) || !wrap.contains(event.target)) return;
            const now = Date.now();
            while (recentRemounts.length && now - recentRemounts[0] > 60_000) recentRemounts.shift();
            // Stop after a few tries so two pages fighting over contexts can't loop forever.
            if (recentRemounts.length >= 3) return;
            recentRemounts.push(now);
            clearTimeout(timer);
            timer = setTimeout(() => setAnimatedRemountKey((k) => k + 1), 500);
        };
        wrap.addEventListener('webglcontextlost', handleLost, true);
        return () => {
            clearTimeout(timer);
            wrap.removeEventListener('webglcontextlost', handleLost, true);
        };
    }, [animatedLayerShown]);
    // A uniform page colour makes card backdrop blur pixel-identical to no blur while still costing a
    // compositing pass per card on every scroll frame; globals.css skips it for this case.
    const plainBackground =
        mounted &&
        !useAurora &&
        !useSpellReplace &&
        !useSpellBlend &&
        effectiveBackgroundType !== 'gradient' &&
        !(effectiveBackgroundType === 'image' && backgroundImage);
    // Cards are flat over a uniform page; glass only pays off over a picture or animation. The flag
    // lives on <html> so chrome rendered outside this wrapper (the sidebar) follows it too.
    useEffect(() => {
        if (!mounted) return;
        const root = document.documentElement;
        if (plainBackground) root.removeAttribute('data-fp-glass');
        else root.setAttribute('data-fp-glass', '');
        return () => root.removeAttribute('data-fp-glass');
    }, [mounted, plainBackground]);

    // Darken veil breaks light-mode contrast; keep blur only when useful.
    const effectiveDarken = isLight ? 0 : backdropDarken;
    const effectiveBlur = isLight ? 0 : backdropBlur;
    const hasOverlay = effectiveBlur > 0 || effectiveDarken > 0 || useSpellReplace;
    const overlayStyle: React.CSSProperties = {
        backdropFilter: effectiveBlur > 0 ? `blur(${effectiveBlur}px)` : undefined,
        WebkitBackdropFilter: effectiveBlur > 0 ? `blur(${effectiveBlur}px)` : undefined,
        backgroundColor:
            effectiveDarken > 0 || useSpellReplace
                ? `rgba(0,0,0,${Math.max(effectiveDarken, useSpellReplace ? 35 : 0) / 100})`
                : undefined,
    };

    return (
        <div
            className={cn(
                'relative transition-all duration-500',
                // overflow-clip (not hidden): a hidden box can still be scrolled by scrollIntoView()/focus(),
                // which pushed the top bar out of view on mobile.
                fillViewport ? 'flex h-svh max-h-svh flex-col overflow-clip' : 'min-h-svh',
            )}
            data-fp-bg={plainBackground ? 'plain' : undefined}
        >
            {/* Background layer: Aurora or gradient/solid/pattern/image (or spell replace on server pages).
                Painted only after mount (theme prefs live in localStorage), but the wrapper and the
                children slot below never change shape: swapping `<>{children}</>` for this tree used
                to remount the whole page right after load, re-running every fetch and WebGL setup. */}
            {!mounted ? null : useAurora ? (
                <>
                    <div
                        ref={animatedWrapRef}
                        className='auth-aurora-wrap pointer-events-none fixed inset-0 z-0'
                        style={{ background: 'hsl(var(--background))' }}
                        aria-hidden
                    >
                        <BackgroundAnimatedLayer
                            key={animatedRemountKey}
                            variant={backgroundAnimatedVariant}
                            accentColor={accentColor}
                        />
                    </div>
                    <div
                        className='pointer-events-none fixed inset-0 z-[1]'
                        style={{
                            background:
                                'radial-gradient(ellipse 80% 70% at 50% 50%, transparent 40%, hsl(var(--background) / 0.35) 100%)',
                        }}
                        aria-hidden
                    />
                </>
            ) : (
                <div
                    className='pointer-events-none fixed inset-0 z-0 transition-all duration-500'
                    style={getBackgroundStyle()}
                    aria-hidden
                />
            )}

            {/* Soft spell banner over the existing theme background on server pages */}
            {mounted && useSpellBlend && spellBannerUrl ? (
                <div
                    className='pointer-events-none fixed inset-0 z-[1] bg-cover bg-center bg-no-repeat opacity-45 transition-all duration-500'
                    style={{ backgroundImage: safeCssUrl(spellBannerUrl) }}
                    aria-hidden
                />
            ) : null}

            {mounted && hasOverlay && (
                <div
                    className='pointer-events-none fixed inset-0 z-[2] transition-all duration-500'
                    style={overlayStyle}
                    aria-hidden
                />
            )}
            <div className={cn('relative z-10', fillViewport && 'flex min-h-0 flex-1 flex-col')}>{children}</div>
        </div>
    );
}
