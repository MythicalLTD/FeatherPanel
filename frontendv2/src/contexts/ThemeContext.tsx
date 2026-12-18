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

import { reportPanelInteraction } from '@/lib/panel-analytics';
import { createContext, useContext, useEffect, useLayoutEffect, useMemo, useState, ReactNode } from 'react';
import { useSettings } from '@/contexts/SettingsContext';
import { isBackgroundAnimatedVariant, type BackgroundAnimatedVariant } from '@/lib/background-variants';
import { APP_FONT_STACKS, isAppFontFamily, type AppFontFamily } from '@/lib/app-fonts';
import { isPresetAccent, isValidAccentValue, resolveAccentForeground, resolveAccentHsl } from '@/lib/accent-colors';
import { usePluginThemes } from '@/hooks/usePluginThemes';
import type { PluginThemePack } from '@/types/plugin-themes';

type Theme = 'light' | 'dark';
type BackgroundType = 'aurora' | 'gradient' | 'solid' | 'image' | 'pattern';
export type { BackgroundAnimatedVariant };
export type BackgroundImageFit = 'cover' | 'contain' | 'fill';
/** Controls animations and transitions app-wide. */
export type MotionLevel = 'full' | 'reduced' | 'none';
/** Layout density: scales Tailwind spacing (padding, gaps, control heights). */
export type UiDensity = 'compact' | 'comfortable' | 'spacious';
/** UI scale: root font size, so text and rem-based sizes scale together. */
export type UiScale = 'sm' | 'md' | 'lg' | 'xl';

export const UI_DENSITIES: readonly UiDensity[] = ['compact', 'comfortable', 'spacious'];
export const UI_SCALES: readonly UiScale[] = ['sm', 'md', 'lg', 'xl'];

function isUiDensity(value: unknown): value is UiDensity {
    return typeof value === 'string' && (UI_DENSITIES as readonly string[]).includes(value);
}

function isUiScale(value: unknown): value is UiScale {
    return typeof value === 'string' && (UI_SCALES as readonly string[]).includes(value);
}

/** Mirrors the boot script in app layout: default values remove the attribute. */
function applyUiDensity(density: UiDensity) {
    const root = document.documentElement;
    if (density === 'comfortable') delete root.dataset.density;
    else root.dataset.density = density;
}

function applyUiScale(scale: UiScale) {
    const root = document.documentElement;
    if (scale === 'md') delete root.dataset.uiScale;
    else root.dataset.uiScale = scale;
}
/** UI font family preference. */
type FontFamily = AppFontFamily;

const THEME_PACK_LS_KEY = 'themePackId';
const THEME_PACK_OVERRIDE_KEY = 'themePackUserOverride';
const THEME_PACK_LINK_ID = 'fp-plugin-theme-css';

const TOKEN_KEYS = [
    'background',
    'foreground',
    'card',
    'card-foreground',
    'popover',
    'popover-foreground',
    'primary',
    'primary-foreground',
    'secondary',
    'secondary-foreground',
    'muted',
    'muted-foreground',
    'accent',
    'accent-foreground',
    'destructive',
    'destructive-foreground',
    'border',
    'input',
    'ring',
    'radius',
] as const;

function parseAndClamp(value: string | null, min: number, max: number, defaultValue: number): number {
    if (value == null) {
        return defaultValue;
    }
    const parsed = parseInt(value, 10);
    if (Number.isNaN(parsed)) {
        return defaultValue;
    }
    return Math.min(max, Math.max(min, parsed));
}

function applyThemePackTokens(root: HTMLElement, pack: PluginThemePack | null, mode: Theme) {
    for (const key of TOKEN_KEYS) {
        root.style.removeProperty(`--${key}`);
        root.style.removeProperty(`--color-${key}`);
    }
    if (!pack || pack.id === 'default') {
        return;
    }
    const tokens = mode === 'dark' ? pack.tokens.dark : pack.tokens.light;
    for (const key of TOKEN_KEYS) {
        const value = tokens[key];
        if (!value) continue;
        if (key === 'radius') {
            root.style.setProperty('--radius', value);
            continue;
        }
        root.style.setProperty(`--${key}`, value);
        root.style.setProperty(`--color-${key}`, `hsl(${value})`);
    }
}

function syncThemePackCssLink(pack: PluginThemePack | null) {
    if (typeof document === 'undefined') return;
    let link = document.getElementById(THEME_PACK_LINK_ID) as HTMLLinkElement | null;
    const href = pack?.cssUrl ?? null;
    if (!href) {
        link?.remove();
        return;
    }
    if (!link) {
        link = document.createElement('link');
        link.id = THEME_PACK_LINK_ID;
        link.rel = 'stylesheet';
        document.head.appendChild(link);
    }
    const next = `${href}${href.includes('?') ? '&' : '?'}v=${encodeURIComponent(pack!.id)}`;
    if (link.href !== new URL(next, window.location.origin).href) {
        link.href = next;
    }
}

interface ThemeContextType {
    theme: Theme;
    accentColor: string;
    backgroundType: BackgroundType;
    backgroundAnimatedVariant: BackgroundAnimatedVariant;
    backgroundImage: string;
    /** Backdrop blur in pixels (0, 4, 8, 12, 16, 24). */
    backdropBlur: number;
    /** Backdrop dark overlay opacity 0-100. */
    backdropDarken: number;
    /** How custom background image fits (cover, contain, fill). */
    backgroundImageFit: BackgroundImageFit;
    /** Animations and transitions: full, reduced, or none. */
    motionLevel: MotionLevel;
    /** Layout density (compact, comfortable, spacious). */
    density: UiDensity;
    /** UI scale (root font size). */
    uiScale: UiScale;
    /** UI font family preference (system, Inter, rounded). */
    fontFamily: FontFamily;
    /** Active plugin theme pack id (`default` or `plugin:id`). */
    themePackId: string;
    /** Resolved active theme pack (may be default). */
    themePack: PluginThemePack | null;
    /** Available theme packs from plugins. */
    themePacks: PluginThemePack[];
    setTheme: (theme: Theme, options?: { markUserOverride?: boolean }) => void;
    setAccentColor: (color: string) => void;
    setBackgroundType: (type: BackgroundType) => void;
    setBackgroundAnimatedVariant: (variant: BackgroundAnimatedVariant) => void;
    setBackgroundImage: (image: string) => void;
    setBackdropBlur: (px: number) => void;
    setBackdropDarken: (percent: number) => void;
    setBackgroundImageFit: (fit: BackgroundImageFit) => void;
    setMotionLevel: (level: MotionLevel) => void;
    setDensity: (density: UiDensity) => void;
    setUiScale: (scale: UiScale) => void;
    setFontFamily: (font: FontFamily) => void;
    setThemePackId: (id: string) => void;
    toggleTheme: () => void;
    mounted: boolean;
}

const ThemeContext = createContext<ThemeContextType | undefined>(undefined);

const USER_OVERRIDE_KEYS = {
    theme: 'themeUserOverride',
    accentColor: 'accentColorUserOverride',
    backgroundType: 'backgroundTypeUserOverride',
    backdropBlur: 'backdropBlurUserOverride',
    backdropDarken: 'backdropDarkenUserOverride',
    backgroundImageFit: 'backgroundImageFitUserOverride',
    themePack: THEME_PACK_OVERRIDE_KEY,
};

function hasUserOverride(key: keyof typeof USER_OVERRIDE_KEYS): boolean {
    return localStorage.getItem(USER_OVERRIDE_KEYS[key]) === 'true';
}

/** Light mode only supports opaque, non-WebGL backgrounds. */
function isLightSafeBackgroundType(type: BackgroundType): boolean {
    return type === 'solid' || type === 'pattern';
}

/** Dot-grid (`pattern`) is retired; map it to a flat solid background. */
function normalizeBackgroundType(type: BackgroundType): BackgroundType {
    return type === 'pattern' ? 'solid' : type;
}

export function ThemeProvider({ children }: { children: ReactNode }) {
    const [mounted, setMounted] = useState(false);
    const [theme, setThemeState] = useState<Theme>('dark');
    const [accentColor, setAccentColorState] = useState('purple');
    const [backgroundType, setBackgroundTypeState] = useState<BackgroundType>('solid');
    const [backgroundAnimatedVariant, setBackgroundAnimatedVariantState] =
        useState<BackgroundAnimatedVariant>('aurora');
    const [backgroundImage, setBackgroundImageState] = useState('');
    const [backdropBlur, setBackdropBlurState] = useState(0);
    const [backdropDarken, setBackdropDarkenState] = useState(0);
    const [backgroundImageFit, setBackgroundImageFitState] = useState<BackgroundImageFit>('cover');
    const [motionLevel, setMotionLevelState] = useState<MotionLevel>('full');
    const [density, setDensityState] = useState<UiDensity>('comfortable');
    const [uiScale, setUiScaleState] = useState<UiScale>('md');
    const [fontFamily, setFontFamilyState] = useState<FontFamily>('inter');
    const [themePackId, setThemePackIdState] = useState('default');
    const { settings } = useSettings();
    const { themes: themePacks, getThemeById } = usePluginThemes();

    const themePack = useMemo(() => {
        if (!themePackId || themePackId === 'default') {
            return themePacks.find((p) => p.id === 'default') ?? null;
        }
        return getThemeById(themePackId) ?? themePacks.find((p) => p.id === 'default') ?? null;
    }, [themePackId, themePacks, getThemeById]);

    useLayoutEffect(() => {
        setMounted(true);
        const saved = localStorage.getItem('theme') as Theme | null;
        const savedAccent = localStorage.getItem('accentColor');
        const savedBgType = localStorage.getItem('backgroundType') as BackgroundType | null;
        const savedAnimatedVariant = localStorage.getItem(
            'backgroundAnimatedVariant',
        ) as BackgroundAnimatedVariant | null;
        const savedBgImage = localStorage.getItem('backgroundImage');
        const savedBlur = localStorage.getItem('backdropBlur');
        const savedDarken = localStorage.getItem('backdropDarken');
        const savedFit = localStorage.getItem('backgroundImageFit') as BackgroundImageFit | null;
        const savedMotion = localStorage.getItem('motionLevel') as MotionLevel | null;
        const savedFontFamily = localStorage.getItem('fontFamily') as FontFamily | null;
        const savedThemePack = localStorage.getItem(THEME_PACK_LS_KEY);
        const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        // Load initial values from localStorage until public admin settings are available.
        const initialTheme: Theme = saved === 'light' || saved === 'dark' ? saved : prefersDark ? 'dark' : 'light';
        const parsedBgType: BackgroundType = normalizeBackgroundType(
            savedBgType === 'aurora' ||
                savedBgType === 'gradient' ||
                savedBgType === 'solid' ||
                savedBgType === 'image' ||
                savedBgType === 'pattern'
                ? savedBgType
                : 'solid',
        );
        // Light tokens + aurora/image canvas = dark page with dark text. Coerce immediately.
        const initialBgType: BackgroundType =
            initialTheme === 'light' && !isLightSafeBackgroundType(parsedBgType) ? 'solid' : parsedBgType;
        if (initialBgType !== savedBgType) {
            localStorage.setItem('backgroundType', initialBgType);
        }

        setThemeState(initialTheme);
        setAccentColorState(savedAccent && isValidAccentValue(savedAccent) ? savedAccent : 'purple');
        setBackgroundTypeState(initialBgType);
        setBackgroundAnimatedVariantState(
            isBackgroundAnimatedVariant(savedAnimatedVariant) ? savedAnimatedVariant : 'aurora',
        );
        setBackgroundImageState(savedBgImage || '');
        setBackdropBlurState(parseAndClamp(savedBlur, 0, 24, 0));
        setBackdropDarkenState(parseAndClamp(savedDarken, 0, 100, 0));
        setBackgroundImageFitState(savedFit === 'contain' || savedFit === 'fill' ? savedFit : 'cover');
        const initialMotion: MotionLevel =
            savedMotion === 'full' || savedMotion === 'reduced' || savedMotion === 'none'
                ? savedMotion
                : prefersReducedMotion
                  ? 'reduced'
                  : 'full';
        setMotionLevelState(initialMotion);
        localStorage.setItem('motionLevel', initialMotion);

        const savedDensity = localStorage.getItem('uiDensity');
        const initialDensity: UiDensity = isUiDensity(savedDensity) ? savedDensity : 'comfortable';
        setDensityState(initialDensity);
        applyUiDensity(initialDensity);
        const savedScale = localStorage.getItem('uiScale');
        const initialScale: UiScale = isUiScale(savedScale) ? savedScale : 'md';
        setUiScaleState(initialScale);
        applyUiScale(initialScale);

        const initialFont: FontFamily = isAppFontFamily(savedFontFamily) ? savedFontFamily : 'inter';
        setFontFamilyState(initialFont);
        localStorage.setItem('fontFamily', initialFont);

        if (savedThemePack) {
            setThemePackIdState(savedThemePack);
        }
    }, []);

    // Apply admin defaults on load and when settings change.
    useEffect(() => {
        if (!mounted || !settings) return;

        const adminBgUrl = (settings.app_background_image_url ?? '').trim();
        const imageLock = settings.app_background_lock === 'true';
        const forcedTheme = settings.app_theme_default as Theme;
        const forcedAccent = settings.app_accent_color_default;
        const forcedBgType = normalizeBackgroundType(
            (settings.app_background_type_default as BackgroundType) || 'solid',
        );
        const forcedBlur = parseAndClamp(settings.app_backdrop_blur_default ?? '0', 0, 24, 0);
        const forcedDarken = parseAndClamp(settings.app_backdrop_darken_default ?? '0', 0, 100, 0);
        const rawFit = (settings.app_background_image_fit_default ?? 'cover').toLowerCase();
        const forcedFit: BackgroundImageFit =
            rawFit === 'contain' || rawFit === 'fill' ? (rawFit as BackgroundImageFit) : 'cover';
        const validThemes: Theme[] = ['light', 'dark'];
        const validBgTypes: BackgroundType[] = ['aurora', 'gradient', 'solid', 'image'];

        // Locked settings always win; unlocked settings use admin defaults until the user chooses otherwise.
        const shouldUseThemeDefault = settings.app_theme_lock === 'true' || !hasUserOverride('theme');
        const shouldUseAccentDefault = settings.app_accent_color_lock === 'true' || !hasUserOverride('accentColor');
        const shouldUseBackgroundTypeDefault =
            settings.app_background_type_lock === 'true' || !hasUserOverride('backgroundType');
        const shouldUseBlurDefault = settings.app_backdrop_blur_lock === 'true' || !hasUserOverride('backdropBlur');
        const shouldUseDarkenDefault =
            settings.app_backdrop_darken_lock === 'true' || !hasUserOverride('backdropDarken');
        const shouldUseFitDefault =
            settings.app_background_image_fit_lock === 'true' || !hasUserOverride('backgroundImageFit');
        const shouldUseThemePackDefault = settings.app_theme_pack_lock === 'true' || !hasUserOverride('themePack');

        if (shouldUseThemeDefault && forcedTheme && validThemes.includes(forcedTheme) && theme !== forcedTheme) {
            setThemeState(forcedTheme);
            localStorage.setItem('theme', forcedTheme);
        }

        const forcedThemePack = (settings.app_theme_pack_default ?? 'default').trim() || 'default';
        if (shouldUseThemePackDefault && themePackId !== forcedThemePack) {
            setThemePackIdState(forcedThemePack);
            localStorage.setItem(THEME_PACK_LS_KEY, forcedThemePack);
        }

        if (shouldUseAccentDefault && forcedAccent && isPresetAccent(forcedAccent) && accentColor !== forcedAccent) {
            setAccentColorState(forcedAccent);
            localStorage.setItem('accentColor', forcedAccent);
        }

        // Enforce background type: light mode limits and forced image when background URL is locked.
        const mustUseImageForLockedBg = imageLock && adminBgUrl !== '';
        if (backgroundType === 'pattern') {
            setBackgroundTypeState('solid');
            localStorage.setItem('backgroundType', 'solid');
        } else if (theme === 'light') {
            if (!isLightSafeBackgroundType(backgroundType)) {
                setBackgroundTypeState('solid');
                localStorage.setItem('backgroundType', 'solid');
            }
        } else if (shouldUseBackgroundTypeDefault || mustUseImageForLockedBg) {
            const targetType: BackgroundType | null = mustUseImageForLockedBg
                ? 'image'
                : forcedBgType && validBgTypes.includes(forcedBgType)
                  ? forcedBgType
                  : null;
            if (targetType && backgroundType !== targetType) {
                setBackgroundTypeState(targetType);
                localStorage.setItem('backgroundType', targetType);
            }
        }

        if (shouldUseBlurDefault && backdropBlur !== forcedBlur) {
            setBackdropBlurState(forcedBlur);
            localStorage.setItem('backdropBlur', String(forcedBlur));
        }

        if (shouldUseDarkenDefault && backdropDarken !== forcedDarken) {
            setBackdropDarkenState(forcedDarken);
            localStorage.setItem('backdropDarken', String(forcedDarken));
        }

        if (shouldUseFitDefault && backgroundImageFit !== forcedFit) {
            setBackgroundImageFitState(forcedFit);
            localStorage.setItem('backgroundImageFit', forcedFit);
        }
    }, [
        settings,
        mounted,
        theme,
        accentColor,
        backgroundType,
        backdropBlur,
        backdropDarken,
        backgroundImageFit,
        themePackId,
    ]);

    useEffect(() => {
        if (!mounted) return;

        const root = document.documentElement;
        root.classList.remove('light', 'dark');
        root.classList.add(theme);
        root.style.colorScheme = theme;
        localStorage.setItem('theme', theme);

        // Apply pack tokens first; accent then overrides --primary when not provided by pack.
        applyThemePackTokens(root, themePack?.id === 'default' ? null : themePack, theme);
        syncThemePackCssLink(themePack?.id === 'default' ? null : themePack);

        const packTokens = theme === 'dark' ? themePack?.tokens.dark : themePack?.tokens.light;
        const packHasPrimary = Boolean(packTokens?.primary);

        if (!packHasPrimary) {
            const accentHSL = resolveAccentHsl(accentColor);
            const primaryForeground = resolveAccentForeground(accentColor);
            root.style.setProperty('--color-primary', `hsl(${accentHSL})`);
            root.style.setProperty('--primary', accentHSL);
            root.style.setProperty('--color-primary-foreground', `hsl(${primaryForeground})`);
            root.style.setProperty('--primary-foreground', primaryForeground);
        }
        localStorage.setItem('accentColor', accentColor);

        const stack = APP_FONT_STACKS[fontFamily] || APP_FONT_STACKS.inter;
        root.style.setProperty('--app-font-family', stack);
        localStorage.setItem('fontFamily', fontFamily);

        root.dataset.themePack = themePackId;
        localStorage.setItem(THEME_PACK_LS_KEY, themePackId);
    }, [theme, accentColor, fontFamily, mounted, themePack, themePackId]);

    // <html> also carries React-managed font classes from the root layout. When that layout
    // re-renders (server refresh, preference reload), React rewrites the class list and the
    // theme class is lost, which drops the page to the light :root palette (white background
    // after changing the font). Put the active theme class back whenever it goes missing.
    useEffect(() => {
        if (!mounted || typeof MutationObserver === 'undefined') return;
        const root = document.documentElement;
        const other = theme === 'dark' ? 'light' : 'dark';
        const ensure = () => {
            if (!root.classList.contains(theme) || root.classList.contains(other)) {
                root.classList.remove(other);
                root.classList.add(theme);
            }
        };
        ensure();
        const observer = new MutationObserver(ensure);
        observer.observe(root, { attributes: true, attributeFilter: ['class'] });
        return () => observer.disconnect();
    }, [theme, mounted]);

    // Locks are still enforced inside setter functions so user controls cannot
    // move away from admin-restricted values between settings refreshes.

    useEffect(() => {
        if (!mounted || typeof document === 'undefined') return;
        document.documentElement.dataset.motion = motionLevel;
    }, [motionLevel, mounted]);

    const setTheme = (newTheme: Theme, options?: { markUserOverride?: boolean }) => {
        // If admin locked theme, ignore user changes.
        if (settings?.app_theme_lock === 'true') return;
        if (newTheme !== theme) reportPanelInteraction('panel.preference.change', 'theme');
        setThemeState(newTheme);
        localStorage.setItem('theme', newTheme);
        // System / OS-shell sync can update the live theme without claiming a user override
        // (so admin defaults and the user's real choice still apply after leaving FeatherOS).
        if (options?.markUserOverride !== false) {
            localStorage.setItem(USER_OVERRIDE_KEYS.theme, 'true');
        }
        // Sync-coerce so light tokens never paint over aurora/image/black WebGL canvases.
        if (newTheme === 'light' && !isLightSafeBackgroundType(backgroundType)) {
            setBackgroundTypeState('solid');
            localStorage.setItem('backgroundType', 'solid');
        }
    };

    const setAccentColor = (color: string) => {
        // If admin locked accent color, ignore user changes.
        if (settings?.app_accent_color_lock === 'true') return;
        if (color !== accentColor) reportPanelInteraction('panel.preference.change', 'accent');
        setAccentColorState(color);
        localStorage.setItem('accentColor', color);
        localStorage.setItem(USER_OVERRIDE_KEYS.accentColor, 'true');
    };

    const setBackgroundType = (type: BackgroundType) => {
        const nextType = normalizeBackgroundType(type);
        const adminUrl = (settings?.app_background_image_url ?? '').trim();
        const imageLocked = settings?.app_background_lock === 'true';
        const mustUseImageForLockedBg = Boolean(imageLocked && adminUrl);
        // Light mode cannot host dark-first animated/image canvases.
        if (theme === 'light' && !isLightSafeBackgroundType(nextType)) {
            return;
        }
        if (mustUseImageForLockedBg && nextType !== 'image') {
            return;
        }
        if (settings?.app_background_type_lock === 'true') {
            if (!mustUseImageForLockedBg) {
                const forced = normalizeBackgroundType(
                    (settings.app_background_type_default as BackgroundType) || 'solid',
                );
                const validBgTypes: BackgroundType[] = ['aurora', 'gradient', 'solid', 'image'];
                if (!validBgTypes.includes(forced) || nextType !== forced) {
                    return;
                }
            }
        }
        if (nextType !== backgroundType) reportPanelInteraction('panel.preference.change', 'background');
        setBackgroundTypeState(nextType);
        localStorage.setItem('backgroundType', nextType);
        localStorage.setItem(USER_OVERRIDE_KEYS.backgroundType, 'true');
    };

    const setBackgroundAnimatedVariant = (variant: BackgroundAnimatedVariant) => {
        // If admin locked background type, also prevent changing the animated variant.
        if (settings?.app_background_type_lock === 'true') return;

        if (variant !== backgroundAnimatedVariant) reportPanelInteraction('panel.preference.change', 'background');
        setBackgroundAnimatedVariantState(variant);
        localStorage.setItem('backgroundAnimatedVariant', variant);
    };

    const setBackgroundImage = (image: string) => {
        if (settings?.app_background_lock === 'true') {
            const adminUrl = (settings.app_background_image_url ?? '').trim();
            const next = image.trim();
            if (adminUrl !== '' && next !== adminUrl) {
                return;
            }
            if (adminUrl === '' && next !== '') {
                return;
            }
        }
        if (image !== backgroundImage) reportPanelInteraction('panel.preference.change', 'background');
        setBackgroundImageState(image);
        localStorage.setItem('backgroundImage', image);
    };

    const setBackdropBlur = (px: number) => {
        // If admin locked blur, ignore user changes.
        if (settings?.app_backdrop_blur_lock === 'true') return;
        const value = Math.min(24, Math.max(0, px));
        if (value !== backdropBlur) reportPanelInteraction('panel.preference.change', 'background');
        setBackdropBlurState(value);
        localStorage.setItem('backdropBlur', String(value));
        localStorage.setItem(USER_OVERRIDE_KEYS.backdropBlur, 'true');
    };

    const setBackdropDarken = (percent: number) => {
        // If admin locked darken, ignore user changes.
        if (settings?.app_backdrop_darken_lock === 'true') return;
        const value = Math.min(100, Math.max(0, percent));
        if (value !== backdropDarken) reportPanelInteraction('panel.preference.change', 'background');
        setBackdropDarkenState(value);
        localStorage.setItem('backdropDarken', String(value));
        localStorage.setItem(USER_OVERRIDE_KEYS.backdropDarken, 'true');
    };

    const setBackgroundImageFit = (fit: BackgroundImageFit) => {
        if (settings?.app_background_image_fit_lock === 'true') {
            const raw = (settings.app_background_image_fit_default ?? 'cover').toLowerCase();
            const forced: BackgroundImageFit =
                raw === 'contain' || raw === 'fill' ? (raw as BackgroundImageFit) : 'cover';
            if (fit !== forced) return;
        }
        if (fit !== backgroundImageFit) reportPanelInteraction('panel.preference.change', 'background');
        setBackgroundImageFitState(fit);
        localStorage.setItem('backgroundImageFit', fit);
        localStorage.setItem(USER_OVERRIDE_KEYS.backgroundImageFit, 'true');
    };

    const setMotionLevel = (level: MotionLevel) => {
        if (level !== motionLevel) reportPanelInteraction('panel.preference.change', 'motion');
        setMotionLevelState(level);
        localStorage.setItem('motionLevel', level);
    };

    const setDensity = (next: UiDensity) => {
        if (!isUiDensity(next)) return;
        if (next !== density) reportPanelInteraction('panel.preference.change', 'density');
        setDensityState(next);
        applyUiDensity(next);
        try {
            localStorage.setItem('uiDensity', next);
        } catch {
            // Storage full or blocked (private mode): keep the choice for this session only.
        }
    };

    const setUiScale = (next: UiScale) => {
        if (!isUiScale(next)) return;
        if (next !== uiScale) reportPanelInteraction('panel.preference.change', 'ui-scale');
        setUiScaleState(next);
        applyUiScale(next);
        try {
            localStorage.setItem('uiScale', next);
        } catch {
            // Storage full or blocked (private mode): keep the choice for this session only.
        }
    };

    const setFontFamily = (font: FontFamily) => {
        if (font !== fontFamily) reportPanelInteraction('panel.preference.change', 'font');
        setFontFamilyState(font);
        localStorage.setItem('fontFamily', font);
    };

    const setThemePackId = (id: string) => {
        if (settings?.app_theme_pack_lock === 'true') return;
        const next = id || 'default';
        if (next !== themePackId) reportPanelInteraction('panel.preference.change', 'theme-pack');
        setThemePackIdState(next);
        localStorage.setItem(THEME_PACK_LS_KEY, next);
        localStorage.setItem(THEME_PACK_OVERRIDE_KEY, 'true');
    };

    const toggleTheme = () => {
        const nextTheme: Theme = theme === 'dark' ? 'light' : 'dark';
        setTheme(nextTheme);
    };

    return (
        <ThemeContext.Provider
            value={{
                theme,
                accentColor,
                backgroundType,
                backgroundAnimatedVariant,
                backgroundImage,
                backdropBlur,
                backdropDarken,
                backgroundImageFit,
                motionLevel,
                density,
                uiScale,
                fontFamily,
                themePackId,
                themePack,
                themePacks,
                setTheme,
                setAccentColor,
                setBackgroundType,
                setBackgroundAnimatedVariant,
                setBackgroundImage,
                setBackdropBlur,
                setBackdropDarken,
                setBackgroundImageFit,
                setMotionLevel,
                setDensity,
                setUiScale,
                setFontFamily,
                setThemePackId,
                toggleTheme,
                mounted,
            }}
        >
            {children}
        </ThemeContext.Provider>
    );
}

export function useTheme() {
    const context = useContext(ThemeContext);
    if (!context) {
        throw new Error('useTheme must be used within ThemeProvider');
    }
    return context;
}

export { ACCENT_COLORS } from '@/lib/accent-colors';
