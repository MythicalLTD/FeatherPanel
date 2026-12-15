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

import { useRef, useState, useEffect } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import dynamic from 'next/dynamic';
import {
    Check,
    EyeOff,
    Globe,
    LayoutTemplate,
    Moon,
    Palette,
    PanelLeft,
    Sparkles,
    Sun,
    Type,
    Upload,
    Zap,
} from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { FormSection } from '@/components/featherui/FormSection';
import { PageCard } from '@/components/featherui/PageCard';
import { Input } from '@/components/featherui/Input';
import { useTheme } from '@/contexts/ThemeContext';
import { UI_DENSITIES, UI_SCALES, type BackgroundImageFit } from '@/contexts/ThemeContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { usePluginUi } from '@/contexts/PluginUiContext';
import { useNavbarHoverReveal } from '@/hooks/useNavbarHoverReveal';
import { useNavbarSticky } from '@/hooks/useNavbarSticky';
import { CONSOLE_STATS_LAYOUTS, useConsoleStatsLayout } from '@/hooks/useConsoleStatsLayout';
import { useChromeLayout } from '@/hooks/useChromeLayout';
import { useSidebarPreferences } from '@/hooks/useSidebarPreferences';
import { useFeatherOsSidebarShortcut } from '@/hooks/useFeatherOsSidebarShortcut';
import { isModuleEnabled } from '@/lib/modules';
import { BACKGROUND_ANIMATED_VARIANTS, type BackgroundAnimatedVariant } from '@/lib/background-variants';
import { STATIC_BACKGROUND_PREVIEWS } from '@/lib/background-previews';
import { fontsByCategory, type AppFontCategory } from '@/lib/app-fonts';
import { ACCENT_PRESET_IDS, resolveAccentSwatchCss } from '@/lib/accent-colors';
import { formatCustomAccent, getCustomAccentHex, isCustomAccent } from '@/lib/accent-color-utils';
import { isRtlLocale } from '@/lib/locale-flags';
import LocaleFlag from '@/components/preferences/LocaleFlag';
import {
    ConsoleStatsWireframe,
    DensityWireframe,
    ShellWireframe,
    SidebarPositionWireframe,
    TopBarWireframe,
    VisualChoiceGroup,
    VisualOption,
} from '@/components/preferences/LayoutOptionCards';
import PrivacySettingsPanel from '@/components/preferences/PrivacySettingsPanel';
import { cn } from '@/lib/utils';
import { safeCssUrl } from '@/lib/safe-css-url';

const PREFERENCES_PATH = '/dashboard/preferences';

const BackgroundEffectPreview = dynamic(() => import('@/components/theme/BackgroundEffectPreview'), {
    ssr: false,
});

type AppearanceSection =
    'theme' | 'background' | 'typography' | 'layout' | 'sidebar' | 'motion' | 'language' | 'privacy';
type BackgroundTab = 'animated' | 'static' | 'custom';

const BLUR_STEPS = [0, 4, 8, 12, 16, 24];
const IMAGE_FIT_OPTIONS: { value: BackgroundImageFit; labelKey: string }[] = [
    { value: 'cover', labelKey: 'appearance.background.imageFit.cover' },
    { value: 'contain', labelKey: 'appearance.background.imageFit.contain' },
    { value: 'fill', labelKey: 'appearance.background.imageFit.fill' },
];

const NAV_ITEMS: { id: AppearanceSection; icon: typeof Palette; labelKey: string; descKey: string }[] = [
    { id: 'theme', icon: Palette, labelKey: 'appearance.sections.theme', descKey: 'appearance.sections.themeDesc' },
    {
        id: 'background',
        icon: Sparkles,
        labelKey: 'appearance.sections.background',
        descKey: 'appearance.sections.backgroundDesc',
    },
    {
        id: 'typography',
        icon: Type,
        labelKey: 'appearance.sections.typography',
        descKey: 'appearance.sections.typographyDesc',
    },
    {
        id: 'layout',
        icon: LayoutTemplate,
        labelKey: 'appearance.sections.layout',
        descKey: 'appearance.sections.layoutDesc',
    },
    {
        id: 'sidebar',
        icon: PanelLeft,
        labelKey: 'appearance.sections.sidebar',
        descKey: 'appearance.sections.sidebarDesc',
    },
    { id: 'motion', icon: Zap, labelKey: 'appearance.sections.motion', descKey: 'appearance.sections.motionDesc' },
    {
        id: 'language',
        icon: Globe,
        labelKey: 'appearance.sections.language',
        descKey: 'appearance.sections.languageDesc',
    },
    { id: 'privacy', icon: EyeOff, labelKey: 'privacy.title', descKey: 'privacy.description' },
];

const DOCK_SIZE_KEYS = {
    sm: 'appearance.sidebar.dockSizeSmall',
    md: 'appearance.sidebar.dockSizeMedium',
    lg: 'appearance.sidebar.dockSizeLarge',
} as const;
const GLOW_KEYS = {
    none: 'appearance.sidebar.glowNone',
    subtle: 'appearance.sidebar.glowSubtle',
    accent: 'appearance.sidebar.glowAccent',
} as const;
const ICON_LIBRARY_KEYS = {
    lucide: 'appearance.sidebar.iconLibraryLucide',
    tabler: 'appearance.sidebar.iconLibraryTabler',
    mdi: 'appearance.sidebar.iconLibraryMdi',
    phosphor: 'appearance.sidebar.iconLibraryPhosphor',
} as const;
const TOGGLE_PLACEMENT_KEYS = {
    sidebar: 'appearance.sidebar.toggleOnSidebar',
    navbar: 'appearance.sidebar.toggleOnNavbar',
    both: 'appearance.sidebar.toggleBoth',
} as const;

function SegmentGroup({
    label,
    hint,
    children,
    columns = 2,
}: {
    label: string;
    hint?: string;
    children: React.ReactNode;
    columns?: 2 | 3 | 4 | 5;
}) {
    void columns;
    return (
        <div className='flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-6'>
            <div className='min-w-0'>
                <p className='text-foreground text-sm font-medium'>{label}</p>
                {hint && <p className='text-muted-foreground mt-0.5 text-xs leading-relaxed'>{hint}</p>}
            </div>
            <div
                role='group'
                aria-label={label}
                className='fp-surface-field inline-flex max-w-full shrink-0 flex-wrap gap-0.5 self-start rounded-md border p-0.5 sm:self-auto'
            >
                {children}
            </div>
        </div>
    );
}

function SegmentButton({
    active,
    disabled,
    onClick,
    children,
    className,
}: {
    active: boolean;
    disabled?: boolean;
    onClick: () => void;
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <button
            type='button'
            aria-pressed={active}
            disabled={disabled}
            onClick={onClick}
            className={cn(
                'inline-flex h-8 items-center justify-center gap-1.5 rounded-[5px] px-3 text-[13px] font-medium whitespace-nowrap transition-colors',
                active ? 'bg-foreground/[0.08] text-foreground' : 'text-muted-foreground',
                !active && !disabled && 'hover:text-foreground',
                disabled && 'cursor-not-allowed opacity-50',
                className,
            )}
        >
            {children}
        </button>
    );
}

/**
 * Browsers cap a page at roughly 16 WebGL contexts and drop the oldest one past that, which is the
 * live page background. So the picker keeps at most two live previews (the selected effect and the
 * one under the pointer or keyboard focus) and paints the rest with a cheap static stand-in.
 */
const ANIMATED_PLACEHOLDERS: Record<BackgroundAnimatedVariant, string> = {
    aurora: 'radial-gradient(120% 70% at 50% 0%, hsl(var(--primary) / 0.55), transparent 70%)',
    beams: 'repeating-linear-gradient(90deg, hsl(var(--primary) / 0.28) 0 6%, transparent 6% 18%)',
    colorBends:
        'radial-gradient(60% 90% at 25% 110%, hsl(var(--primary) / 0.6), transparent 70%), radial-gradient(50% 80% at 85% 0%, hsl(var(--primary) / 0.45), transparent 70%)',
    floatingLines:
        'repeating-linear-gradient(165deg, transparent 0 10px, hsl(var(--primary) / 0.35) 10px 12px, transparent 12px 22px)',
    silk: 'repeating-linear-gradient(150deg, hsl(var(--primary) / 0.45) 0 14%, hsl(var(--primary) / 0.12) 14% 28%)',
    waves: 'radial-gradient(140% 60% at 50% 120%, hsl(var(--primary) / 0.45), transparent 70%)',
    softAura: 'linear-gradient(180deg, transparent 40%, hsl(var(--primary) / 0.55) 50%, transparent 60%)',
    plasmaWave: 'radial-gradient(45% 35% at 50% 50%, hsl(var(--primary) / 0.6), transparent 75%)',
    plasma: 'radial-gradient(70% 90% at 70% 30%, hsl(var(--primary) / 0.5), transparent 70%)',
    lineWaves:
        'repeating-linear-gradient(135deg, transparent 0 6px, hsl(var(--primary) / 0.3) 6px 7px, transparent 7px 12px)',
    ghostFibers:
        'radial-gradient(30% 80% at 50% 40%, hsl(var(--primary) / 0.6), transparent 75%), repeating-linear-gradient(90deg, transparent 0 8px, hsl(var(--primary) / 0.12) 8px 9px)',
    crtWarp:
        'repeating-linear-gradient(0deg, hsl(var(--primary) / 0.12) 0 2px, transparent 2px 4px), radial-gradient(80% 60% at 50% 50%, hsl(var(--primary) / 0.4), transparent 75%)',
    ferrofluid:
        'radial-gradient(8% 12% at 20% 35%, hsl(var(--primary) / 0.7), transparent), radial-gradient(6% 9% at 70% 60%, hsl(var(--primary) / 0.6), transparent), radial-gradient(5% 8% at 45% 80%, hsl(var(--primary) / 0.5), transparent)',
};

function AnimatedBackgroundTile({
    variant,
    accentColor,
    active,
    live,
    onClick,
    onPreviewStart,
    onPreviewEnd,
    label,
}: {
    variant: BackgroundAnimatedVariant;
    accentColor: string;
    active: boolean;
    live: boolean;
    onClick: () => void;
    onPreviewStart: () => void;
    onPreviewEnd: () => void;
    label: string;
}) {
    return (
        <button
            type='button'
            onClick={onClick}
            onPointerEnter={onPreviewStart}
            onPointerLeave={onPreviewEnd}
            onFocus={onPreviewStart}
            onBlur={onPreviewEnd}
            aria-pressed={active}
            className={cn(
                'group relative overflow-hidden rounded-lg border text-left transition-all',
                active ? 'border-primary' : 'border-border/50 hover:border-primary/40',
            )}
        >
            {live ? (
                <BackgroundEffectPreview variant={variant} accentColor={accentColor} className='h-32 w-full' preview />
            ) : (
                <div
                    className='bg-background h-32 w-full'
                    style={{ backgroundImage: ANIMATED_PLACEHOLDERS[variant] }}
                    aria-hidden
                />
            )}
            <div className='fp-fade-t absolute inset-x-0 bottom-0 px-3 pt-10 pb-2.5 [--fp-fade-from:0.85] [--fp-fade:0_0%_0%]'>
                <p className='truncate text-xs font-semibold text-white'>{label}</p>
            </div>
            {active && (
                <span className='bg-primary text-primary-foreground absolute top-2 right-2 flex h-5 w-5 items-center justify-center rounded-full'>
                    <Check className='h-3 w-3' strokeWidth={3} aria-hidden />
                </span>
            )}
        </button>
    );
}

function StaticPreviewTile({
    active,
    onClick,
    preview,
    label,
    subtitle,
}: {
    active: boolean;
    onClick: () => void;
    preview?: string;
    label: string;
    subtitle?: string;
}) {
    return (
        <button
            type='button'
            onClick={onClick}
            className={cn(
                'group relative flex flex-col overflow-hidden rounded-lg border text-left transition-all',
                active ? 'border-primary' : 'border-border/50 hover:border-primary/35',
            )}
        >
            <div
                className='relative h-28 w-full'
                style={{
                    background: preview ?? 'hsl(var(--muted))',
                }}
            />
            <div className='border-border/40 bg-card/90 space-y-0.5 border-t px-3 py-2.5'>
                <p className='text-foreground truncate text-sm font-semibold'>{label}</p>
                {subtitle && <p className='text-muted-foreground truncate text-xs'>{subtitle}</p>}
            </div>
            {active && (
                <span className='bg-primary text-primary-foreground absolute top-2 right-2 flex h-6 w-6 items-center justify-center rounded-full'>
                    <Check className='h-3.5 w-3.5' strokeWidth={3} aria-hidden />
                </span>
            )}
        </button>
    );
}

function MotionOptionCard({
    active,
    title,
    description,
    onClick,
}: {
    active: boolean;
    title: string;
    description: string;
    onClick: () => void;
}) {
    return (
        <button
            type='button'
            onClick={onClick}
            className={cn(
                'flex flex-col gap-2 rounded-lg border p-5 text-left transition-all',
                active
                    ? 'border-primary bg-primary/10'
                    : 'border-border/60 bg-background/40 hover:border-primary/30 hover:bg-muted/50',
            )}
        >
            <div className='flex items-center justify-between gap-2'>
                <span className='text-foreground font-semibold'>{title}</span>
                {active && <Check className='text-primary h-4 w-4 shrink-0' aria-hidden />}
            </div>
            <p className='text-muted-foreground text-sm leading-relaxed'>{description}</p>
        </button>
    );
}

function LanguageOptionCard({
    active,
    disabled,
    localeCode,
    nativeName,
    englishName,
    rtl,
    rtlLabel,
    onClick,
}: {
    active: boolean;
    disabled?: boolean;
    localeCode: string;
    nativeName: string;
    englishName?: string;
    rtl?: boolean;
    rtlLabel?: string;
    onClick: () => void;
}) {
    const showEnglishName = englishName && englishName !== nativeName;

    return (
        <button
            type='button'
            disabled={disabled}
            onClick={onClick}
            className={cn(
                'group relative flex items-center gap-3 rounded-lg border p-4 text-left transition-all',
                active
                    ? 'border-primary bg-primary/10'
                    : 'border-border/60 bg-background/40 hover:border-primary/30 hover:bg-muted/50',
                disabled && 'cursor-not-allowed opacity-50',
            )}
        >
            <LocaleFlag locale={localeCode} size='lg' />
            <div className='min-w-0 flex-1'>
                <div className='flex flex-wrap items-center gap-2'>
                    <span className='text-foreground truncate font-semibold'>{nativeName}</span>
                    {rtl && rtlLabel && (
                        <span className='bg-muted text-muted-foreground rounded-md px-1.5 py-0.5 text-xs font-medium'>
                            {rtlLabel}
                        </span>
                    )}
                </div>
                {showEnglishName && <p className='text-muted-foreground mt-0.5 truncate text-xs'>{englishName}</p>}
                <p className='text-muted-foreground/80 mt-1 font-mono text-xs tracking-wide uppercase'>{localeCode}</p>
            </div>
            {active && (
                <span className='bg-primary text-primary-foreground flex h-6 w-6 shrink-0 items-center justify-center rounded-full'>
                    <Check className='h-3.5 w-3.5' strokeWidth={3} aria-hidden />
                </span>
            )}
        </button>
    );
}

export default function AppearanceSettingsPanel() {
    const {
        theme,
        accentColor,
        setAccentColor,
        fontFamily,
        setFontFamily,
        motionLevel,
        setMotionLevel,
        density,
        setDensity,
        uiScale,
        setUiScale,
        toggleTheme,
        mounted,
        backgroundType,
        backgroundImage,
        backgroundAnimatedVariant,
        backdropBlur,
        backdropDarken,
        backgroundImageFit,
        setBackgroundType,
        setBackgroundAnimatedVariant,
        setBackgroundImage,
        setBackdropBlur,
        setBackdropDarken,
        setBackgroundImageFit,
        themePackId,
        themePacks,
        setThemePackId,
    } = useTheme();
    const { navbarHoverReveal, setNavbarHoverReveal } = useNavbarHoverReveal();
    const { navbarSticky, setNavbarSticky } = useNavbarSticky();
    const { statsLayout, setStatsLayout } = useConsoleStatsLayout();
    const { chromeLayout, setChromeLayout } = useChromeLayout();
    const sidebar = useSidebarPreferences();
    const { showOsInSidebar, setShowOsInSidebar } = useFeatherOsSidebarShortcut();
    const { packs: uiPacks, uiPackId, setUiPackId } = usePluginUi();
    const { t, availableLanguages, setLocale, locale, isLocaleLocked } = useTranslation();
    const { settings } = useSettings();
    const gameModuleEnabled = isModuleEnabled(settings, 'game');

    const router = useRouter();
    const searchParams = useSearchParams();

    const [backgroundTab, setBackgroundTab] = useState<BackgroundTab>('animated');
    const [previewVariant, setPreviewVariant] = useState<BackgroundAnimatedVariant | null>(null);
    const [fontCategory, setFontCategory] = useState<AppFontCategory>('sans');
    const [imageUrl, setImageUrl] = useState(backgroundImage);
    const [customAccentHex, setCustomAccentHex] = useState('#7c3aed');
    const fileInputRef = useRef<HTMLInputElement>(null);
    const navRef = useRef<HTMLElement>(null);

    const sectionParam = searchParams.get('section');
    const section: AppearanceSection =
        sectionParam === 'theme' ||
        sectionParam === 'background' ||
        sectionParam === 'typography' ||
        sectionParam === 'layout' ||
        sectionParam === 'sidebar' ||
        sectionParam === 'motion' ||
        sectionParam === 'language' ||
        sectionParam === 'privacy'
            ? sectionParam
            : 'theme';

    const setSection = (next: AppearanceSection) => {
        router.replace(`${PREFERENCES_PATH}?section=${next}`, { scroll: false });
    };

    // On phones the section tabs scroll horizontally; keep the active one in view.
    useEffect(() => {
        const nav = navRef.current;
        if (!nav || nav.scrollWidth <= nav.clientWidth) return;
        const el = nav.querySelector<HTMLElement>('[aria-current="page"]');
        if (!el) return;
        const left = el.offsetLeft - nav.offsetLeft;
        if (left < nav.scrollLeft || left + el.offsetWidth > nav.scrollLeft + nav.clientWidth) {
            nav.scrollTo({ left: Math.max(0, left - 16), behavior: 'smooth' });
        }
    }, [section, mounted]);

    useEffect(() => {
        setImageUrl(backgroundImage);
    }, [backgroundImage]);

    useEffect(() => {
        if (isCustomAccent(accentColor)) {
            setCustomAccentHex(getCustomAccentHex(accentColor));
        }
    }, [accentColor]);

    const isBackgroundDisabled = theme === 'light' || settings?.app_background_type_lock === 'true';
    const isAccentColorLocked = settings?.app_accent_color_lock === 'true';
    const isThemeLocked = settings?.app_theme_lock === 'true';
    const isThemePackLocked = settings?.app_theme_pack_lock === 'true';
    const isUiPackLocked = settings?.app_ui_pack_lock === 'true';

    const applyCustomAccent = (hex: string) => {
        if (isAccentColorLocked) {
            return;
        }
        const normalized = hex.startsWith('#') ? hex : `#${hex}`;
        if (/^#[0-9A-Fa-f]{6}$/.test(normalized)) {
            setCustomAccentHex(normalized.toLowerCase());
            setAccentColor(formatCustomAccent(normalized));
        }
    };

    const activeNav = NAV_ITEMS.find((n) => n.id === section)!;

    const handleFileUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = (event) => {
            const dataUrl = event.target?.result as string;
            setImageUrl(dataUrl);
            setBackgroundImage(dataUrl);
            setBackgroundType('image');
        };
        reader.readAsDataURL(file);
    };

    if (!mounted) {
        return (
            <div className='space-y-4'>
                <div className='bg-muted/30 h-64 animate-pulse rounded-lg' />
            </div>
        );
    }

    return (
        <div className='grid gap-6 lg:grid-cols-[minmax(0,220px)_1fr]'>
            <nav ref={navRef} className='flex flex-wrap gap-1 self-start lg:sticky lg:top-4 lg:flex-col lg:flex-nowrap'>
                {NAV_ITEMS.map((item) => {
                    const Icon = item.icon;
                    const active = section === item.id;
                    return (
                        <button
                            key={item.id}
                            type='button'
                            aria-current={active ? 'page' : undefined}
                            onClick={() => setSection(item.id)}
                            className={cn(
                                'flex h-9 shrink-0 items-center gap-2.5 rounded-md px-3 text-left transition-colors lg:w-full',
                                active
                                    ? 'bg-muted text-foreground [&>svg]:text-primary'
                                    : 'text-muted-foreground hover:bg-muted/50 hover:text-foreground',
                            )}
                        >
                            <Icon className='h-4 w-4 shrink-0' aria-hidden />
                            <span className='text-sm font-medium whitespace-nowrap lg:whitespace-normal'>
                                {t(item.labelKey)}
                            </span>
                        </button>
                    );
                })}
            </nav>

            <PageCard title={t(activeNav.labelKey)} description={t(activeNav.descKey)} className='p-5 sm:p-6'>
                {/* THEME */}
                {section === 'theme' && (
                    <div className='space-y-6'>
                        <FormSection variant='plain'>
                            <SegmentGroup label={t('appearance.theme.modeTitle')} columns={2}>
                                <SegmentButton
                                    active={theme === 'dark'}
                                    disabled={isThemeLocked}
                                    onClick={() => !isThemeLocked && theme !== 'dark' && toggleTheme()}
                                >
                                    <Moon className='h-4 w-4' aria-hidden />
                                    {t('appearance.theme.dark')}
                                </SegmentButton>
                                <SegmentButton
                                    active={theme === 'light'}
                                    disabled={isThemeLocked}
                                    onClick={() => !isThemeLocked && theme !== 'light' && toggleTheme()}
                                >
                                    <Sun className='h-4 w-4 text-amber-400' aria-hidden />
                                    {t('appearance.theme.light')}
                                </SegmentButton>
                            </SegmentGroup>
                        </FormSection>

                        {(themePacks.length > 1 || uiPacks.length > 0) && (
                            <FormSection variant='plain' className='space-y-4'>
                                {themePacks.length > 1 && (
                                    <div>
                                        <p className='text-foreground mb-1 text-sm font-semibold'>
                                            {t('appearance.themePack.title')}
                                        </p>
                                        <p className='text-muted-foreground mb-3 text-xs'>
                                            {t('appearance.themePack.description')}
                                        </p>
                                        <div className='grid gap-2 sm:grid-cols-2 lg:grid-cols-3'>
                                            {themePacks.map((pack) => (
                                                <button
                                                    key={pack.id}
                                                    type='button'
                                                    disabled={isThemePackLocked}
                                                    onClick={() => !isThemePackLocked && setThemePackId(pack.id)}
                                                    className={cn(
                                                        'rounded-lg border px-3.5 py-3 text-left transition-colors',
                                                        themePackId === pack.id
                                                            ? 'border-primary/40 bg-primary/10'
                                                            : 'border-border/60 bg-background/40 hover:bg-muted/50',
                                                        isThemePackLocked && 'cursor-not-allowed opacity-50',
                                                    )}
                                                >
                                                    <p className='text-foreground text-sm font-medium'>{pack.name}</p>
                                                    <p className='text-muted-foreground mt-0.5 text-xs'>
                                                        {pack.pluginName}
                                                    </p>
                                                </button>
                                            ))}
                                        </div>
                                        {isThemePackLocked && (
                                            <p className='text-muted-foreground mt-2 text-xs'>
                                                {t('appearance.themePack.lockedByAdmin')}
                                            </p>
                                        )}
                                    </div>
                                )}
                                {uiPacks.length > 0 && (
                                    <div>
                                        <p className='text-foreground mb-1 text-sm font-semibold'>
                                            {t('appearance.uiPack.title')}
                                        </p>
                                        <p className='text-muted-foreground mb-3 text-xs'>
                                            {t('appearance.uiPack.description')}
                                        </p>
                                        <div className='grid gap-2 sm:grid-cols-2'>
                                            <button
                                                type='button'
                                                disabled={isUiPackLocked}
                                                onClick={() => !isUiPackLocked && setUiPackId('none')}
                                                className={cn(
                                                    'rounded-lg border px-3.5 py-3 text-left transition-colors',
                                                    uiPackId === 'none' || !uiPackId
                                                        ? 'border-primary/40 bg-primary/10'
                                                        : 'border-border/60 bg-background/40 hover:bg-muted/50',
                                                    isUiPackLocked && 'cursor-not-allowed opacity-50',
                                                )}
                                            >
                                                <p className='text-foreground text-sm font-medium'>
                                                    {t('appearance.uiPack.none')}
                                                </p>
                                            </button>
                                            {uiPacks.map((pack) => (
                                                <button
                                                    key={pack.id}
                                                    type='button'
                                                    disabled={isUiPackLocked}
                                                    onClick={() => !isUiPackLocked && setUiPackId(pack.id)}
                                                    className={cn(
                                                        'rounded-lg border px-3.5 py-3 text-left transition-colors',
                                                        uiPackId === pack.id
                                                            ? 'border-primary/40 bg-primary/10'
                                                            : 'border-border/60 bg-background/40 hover:bg-muted/50',
                                                        isUiPackLocked && 'cursor-not-allowed opacity-50',
                                                    )}
                                                >
                                                    <p className='text-foreground text-sm font-medium'>{pack.name}</p>
                                                    <p className='text-muted-foreground mt-0.5 text-xs'>
                                                        {pack.pluginName}
                                                    </p>
                                                </button>
                                            ))}
                                        </div>
                                        {isUiPackLocked && (
                                            <p className='text-muted-foreground mt-2 text-xs'>
                                                {t('appearance.uiPack.lockedByAdmin')}
                                            </p>
                                        )}
                                    </div>
                                )}
                            </FormSection>
                        )}

                        <FormSection variant='plain'>
                            <p className='text-foreground mb-4 text-sm font-semibold'>{t('appearance.accentColor')}</p>
                            <div className='grid grid-cols-5 gap-3 sm:grid-cols-8 lg:grid-cols-10'>
                                {ACCENT_PRESET_IDS.map((presetId) => {
                                    const swatch = resolveAccentSwatchCss(presetId);
                                    const isLightSwatch =
                                        presetId === 'yellow' ||
                                        presetId === 'gold' ||
                                        presetId === 'lavender' ||
                                        presetId === 'amber';
                                    return (
                                        <button
                                            key={presetId}
                                            type='button'
                                            title={t(`appearance.colors.${presetId}`)}
                                            disabled={isAccentColorLocked}
                                            onClick={() => !isAccentColorLocked && setAccentColor(presetId)}
                                            className={cn(
                                                'ring-border/60 relative mx-auto flex h-10 w-10 items-center justify-center rounded-full ring-1 transition-transform',
                                                accentColor === presetId && 'ring-foreground/80 ring-2',
                                                !isAccentColorLocked && 'hover:scale-110',
                                                isAccentColorLocked && 'cursor-not-allowed opacity-50',
                                            )}
                                            style={{ backgroundColor: swatch }}
                                        >
                                            {accentColor === presetId && (
                                                <Check
                                                    className={cn(
                                                        'h-3.5 w-3.5',
                                                        isLightSwatch ? 'text-foreground' : 'text-white',
                                                    )}
                                                    strokeWidth={3}
                                                    aria-hidden
                                                />
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        </FormSection>

                        <FormSection variant='plain' className='space-y-4'>
                            <div>
                                <p className='text-foreground text-sm font-semibold'>
                                    {t('appearance.customAccent.title')}
                                </p>
                                <p className='text-muted-foreground mt-1 text-xs leading-relaxed'>
                                    {t('appearance.customAccent.description')}
                                </p>
                            </div>
                            <div className='flex flex-wrap items-end gap-3'>
                                <input
                                    type='color'
                                    value={customAccentHex}
                                    disabled={isAccentColorLocked}
                                    onChange={(e) => applyCustomAccent(e.target.value)}
                                    className='border-border h-9 w-16 cursor-pointer rounded-md border disabled:cursor-not-allowed disabled:opacity-50'
                                    aria-label={t('appearance.customAccent.pickerLabel')}
                                />
                                <Input
                                    label={t('appearance.customAccent.hexLabel')}
                                    value={customAccentHex}
                                    disabled={isAccentColorLocked}
                                    onChange={(e) => setCustomAccentHex(e.target.value)}
                                    onBlur={() => applyCustomAccent(customAccentHex)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            applyCustomAccent(customAccentHex);
                                        }
                                    }}
                                    className='max-w-xs font-mono'
                                />
                                <Button
                                    type='button'
                                    variant='outline'
                                    disabled={isAccentColorLocked}
                                    onClick={() => applyCustomAccent(customAccentHex)}
                                >
                                    {t('appearance.customAccent.apply')}
                                </Button>
                            </div>
                            {isCustomAccent(accentColor) && (
                                <div className='flex items-center gap-2'>
                                    <span
                                        className='ring-border/60 h-8 w-8 rounded-full ring-1'
                                        style={{ backgroundColor: resolveAccentSwatchCss(accentColor) }}
                                        aria-hidden
                                    />
                                    <p className='text-muted-foreground text-sm'>
                                        {t('appearance.currentlySelected')}:{' '}
                                        <span className='text-foreground font-mono font-medium'>
                                            {getCustomAccentHex(accentColor)}
                                        </span>
                                    </p>
                                </div>
                            )}
                            {isAccentColorLocked && (
                                <p className='text-muted-foreground text-xs'>
                                    {t('appearance.customAccent.lockedByAdmin')}
                                </p>
                            )}
                        </FormSection>
                    </div>
                )}

                {/* BACKGROUND */}
                {section === 'background' && (
                    <div className='space-y-6'>
                        {isBackgroundDisabled ? (
                            <FormSection variant='plain'>
                                <p className='text-foreground text-sm font-medium'>
                                    {theme === 'light'
                                        ? t('appearance.background.notAvailableInLight')
                                        : t('appearance.background.lockedByAdmin')}
                                </p>
                            </FormSection>
                        ) : (
                            <>
                                <SegmentGroup label={t('appearance.background.tabsTitle')} columns={3}>
                                    {(['animated', 'static', 'custom'] as BackgroundTab[]).map((tab) => (
                                        <SegmentButton
                                            key={tab}
                                            active={backgroundTab === tab}
                                            onClick={() => setBackgroundTab(tab)}
                                        >
                                            {t(`appearance.background.tabs.${tab}`)}
                                        </SegmentButton>
                                    ))}
                                </SegmentGroup>

                                {backgroundTab === 'animated' && (
                                    <div className='grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4'>
                                        {BACKGROUND_ANIMATED_VARIANTS.map((variant) => {
                                            const isActive =
                                                backgroundType === 'aurora' && backgroundAnimatedVariant === variant;
                                            return (
                                                <AnimatedBackgroundTile
                                                    key={variant}
                                                    variant={variant}
                                                    accentColor={accentColor}
                                                    active={isActive}
                                                    live={isActive || previewVariant === variant}
                                                    onPreviewStart={() => setPreviewVariant(variant)}
                                                    onPreviewEnd={() =>
                                                        setPreviewVariant((cur) => (cur === variant ? null : cur))
                                                    }
                                                    label={t(`appearance.background.variants.${variant}`)}
                                                    onClick={() => {
                                                        setBackgroundType('aurora');
                                                        setBackgroundAnimatedVariant(variant);
                                                    }}
                                                />
                                            );
                                        })}
                                    </div>
                                )}

                                {backgroundTab === 'static' && (
                                    <div className='grid grid-cols-2 gap-3 sm:grid-cols-3'>
                                        <StaticPreviewTile
                                            active={backgroundType === 'gradient'}
                                            onClick={() => setBackgroundType('gradient')}
                                            preview={STATIC_BACKGROUND_PREVIEWS.gradient}
                                            label={t('appearance.background.themeGradient')}
                                            subtitle={t('appearance.background.themeGradientDescription')}
                                        />
                                        <StaticPreviewTile
                                            active={backgroundType === 'solid' || backgroundType === 'pattern'}
                                            onClick={() => setBackgroundType('solid')}
                                            preview={
                                                backgroundImage.startsWith('#')
                                                    ? backgroundImage
                                                    : STATIC_BACKGROUND_PREVIEWS.solid
                                            }
                                            label={t('appearance.background.solidColor')}
                                        />
                                    </div>
                                )}

                                {backgroundTab === 'custom' && (
                                    <FormSection variant='plain' className='space-y-5'>
                                        <StaticPreviewTile
                                            active={backgroundType === 'image'}
                                            onClick={() => setBackgroundType('image')}
                                            preview={
                                                backgroundImage && safeCssUrl(backgroundImage)
                                                    ? `${safeCssUrl(backgroundImage)} center/cover`
                                                    : undefined
                                            }
                                            label={t('appearance.background.customImage')}
                                            subtitle={t('appearance.background.uploadLocal')}
                                        />
                                        <input
                                            ref={fileInputRef}
                                            type='file'
                                            accept='image/*'
                                            onChange={handleFileUpload}
                                            className='hidden'
                                        />
                                        <Button
                                            type='button'
                                            variant='outline'
                                            className='w-full'
                                            onClick={() => fileInputRef.current?.click()}
                                        >
                                            <Upload className='mr-2 h-4 w-4' />
                                            {t('appearance.background.chooseFile')}
                                        </Button>
                                        {backgroundType === 'solid' && (
                                            <div className='flex flex-wrap items-end gap-3'>
                                                <input
                                                    type='color'
                                                    value={
                                                        backgroundImage.startsWith('#') ? backgroundImage : '#0a0a0a'
                                                    }
                                                    onChange={(e) => {
                                                        setBackgroundImage(e.target.value);
                                                        setBackgroundType('solid');
                                                    }}
                                                    className='border-border h-9 w-16 cursor-pointer rounded-md border'
                                                />
                                                <Input
                                                    label={t('appearance.background.customColor')}
                                                    value={
                                                        backgroundImage.startsWith('#') ? backgroundImage : '#0a0a0a'
                                                    }
                                                    onChange={(e) => {
                                                        const color = e.target.value;
                                                        if (/^#[0-9A-Fa-f]{6}$/.test(color)) {
                                                            setBackgroundImage(color);
                                                            setBackgroundType('solid');
                                                        }
                                                    }}
                                                    className='max-w-xs font-mono'
                                                />
                                            </div>
                                        )}
                                        {backgroundType === 'image' && (
                                            <>
                                                <Input
                                                    label={t('appearance.background.imageUrl')}
                                                    type='url'
                                                    value={imageUrl}
                                                    onChange={(e) => setImageUrl(e.target.value)}
                                                    placeholder={t('appearance.background.imageUrlPlaceholder')}
                                                />
                                                <Button
                                                    type='button'
                                                    onClick={() => {
                                                        setBackgroundImage(imageUrl);
                                                        setBackgroundType('image');
                                                    }}
                                                >
                                                    {t('appearance.background.applyImage')}
                                                </Button>
                                            </>
                                        )}
                                    </FormSection>
                                )}

                                <FormSection variant='plain' className='space-y-6'>
                                    <SegmentGroup label={t('appearance.background.backdropBlur')} columns={3}>
                                        {BLUR_STEPS.map((px) => (
                                            <SegmentButton
                                                key={px}
                                                active={backdropBlur === px}
                                                onClick={() => setBackdropBlur(px)}
                                            >
                                                {px === 0 ? t('appearance.background.off') : `${px}px`}
                                            </SegmentButton>
                                        ))}
                                    </SegmentGroup>
                                    <div>
                                        <label className='text-foreground mb-2 block text-sm font-semibold'>
                                            {t('appearance.background.backdropDarkenValue', {
                                                percent: String(backdropDarken),
                                            })}
                                        </label>
                                        <input
                                            type='range'
                                            min={0}
                                            max={100}
                                            value={backdropDarken}
                                            onChange={(e) => setBackdropDarken(Number(e.target.value))}
                                            className='bg-muted accent-primary h-2 w-full appearance-none rounded-lg'
                                        />
                                    </div>
                                    {backgroundType === 'image' && (
                                        <SegmentGroup label={t('appearance.background.imageFit.title')} columns={3}>
                                            {IMAGE_FIT_OPTIONS.map((opt) => (
                                                <SegmentButton
                                                    key={opt.value}
                                                    active={backgroundImageFit === opt.value}
                                                    onClick={() => setBackgroundImageFit(opt.value)}
                                                >
                                                    {t(opt.labelKey)}
                                                </SegmentButton>
                                            ))}
                                        </SegmentGroup>
                                    )}
                                </FormSection>
                            </>
                        )}
                    </div>
                )}

                {/* TYPOGRAPHY */}
                {section === 'typography' && (
                    <div className='space-y-5'>
                        <SegmentGroup
                            label={t('appearance.uiScale.title')}
                            hint={t('appearance.uiScale.hint')}
                            columns={4}
                        >
                            {UI_SCALES.map((scale) => (
                                <SegmentButton key={scale} active={uiScale === scale} onClick={() => setUiScale(scale)}>
                                    {t(`appearance.uiScale.${scale}`)}
                                </SegmentButton>
                            ))}
                        </SegmentGroup>
                        <SegmentGroup label={t('appearance.fontCategoriesTitle')} columns={3}>
                            {(['sans', 'serif', 'mono'] as AppFontCategory[]).map((cat) => (
                                <SegmentButton
                                    key={cat}
                                    active={fontCategory === cat}
                                    onClick={() => setFontCategory(cat)}
                                >
                                    {t(`appearance.fontCategories.${cat}`)}
                                </SegmentButton>
                            ))}
                        </SegmentGroup>
                        <div className='grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3'>
                            {fontsByCategory(fontCategory).map((font) => (
                                <button
                                    key={font.value}
                                    type='button'
                                    onClick={() => setFontFamily(font.value)}
                                    className={cn(
                                        'fp-surface-inset hover:border-primary/40 flex flex-col rounded-lg border p-4 text-left transition-colors',
                                        fontFamily === font.value && 'border-primary bg-primary/10',
                                    )}
                                >
                                    <div className='mb-3 flex items-start justify-between gap-2'>
                                        <div>
                                            <p className='text-foreground text-sm font-semibold'>{font.name}</p>
                                            {font.sampleKey && (
                                                <p className='text-muted-foreground text-xs'>
                                                    {t(`appearance.fonts.samples.${font.sampleKey}`)}
                                                </p>
                                            )}
                                        </div>
                                        {fontFamily === font.value && (
                                            <Check className='text-primary h-4 w-4 shrink-0' aria-hidden />
                                        )}
                                    </div>
                                    <p
                                        className='text-foreground text-2xl leading-none font-semibold'
                                        style={{ fontFamily: font.preview }}
                                    >
                                        Aa Bb Cc
                                    </p>
                                    <p
                                        className='text-muted-foreground mt-2 text-sm leading-snug'
                                        style={{ fontFamily: font.preview }}
                                    >
                                        {t('appearance.fontPreviewSentence')}
                                    </p>
                                </button>
                            ))}
                        </div>
                    </div>
                )}

                {/* LAYOUT */}
                {section === 'layout' && (
                    <div className='space-y-6'>
                        <FormSection variant='plain' className='space-y-6'>
                            <VisualChoiceGroup label={t('appearance.chromeLayout.title')}>
                                {(['modern', 'classic'] as const).map((value) => (
                                    <VisualOption
                                        key={value}
                                        active={chromeLayout === value}
                                        onClick={() => setChromeLayout(value)}
                                        label={t(
                                            value === 'modern'
                                                ? 'appearance.chromeLayout.compactModern'
                                                : 'appearance.chromeLayout.compactClassic',
                                        )}
                                        hint={t(`appearance.chromeLayout.${value}Hint`)}
                                        preview={<ShellWireframe variant={value} />}
                                    />
                                ))}
                            </VisualChoiceGroup>
                            <VisualChoiceGroup
                                label={t('appearance.density.title')}
                                hint={t('appearance.density.hint')}
                                columns={3}
                            >
                                {UI_DENSITIES.map((value) => (
                                    <VisualOption
                                        key={value}
                                        active={density === value}
                                        onClick={() => setDensity(value)}
                                        label={t(`appearance.density.${value}`)}
                                        preview={<DensityWireframe density={value} />}
                                    />
                                ))}
                            </VisualChoiceGroup>
                        </FormSection>

                        <FormSection variant='plain' className='space-y-6'>
                            <VisualChoiceGroup label={t('appearance.navbarSticky.title')}>
                                {([true, false] as const).map((value) => (
                                    <VisualOption
                                        key={String(value)}
                                        active={navbarSticky === value}
                                        onClick={() => setNavbarSticky(value)}
                                        label={t(value ? 'appearance.navbarSticky.on' : 'appearance.navbarSticky.off')}
                                        hint={t(
                                            value
                                                ? 'appearance.navbarSticky.onHint'
                                                : 'appearance.navbarSticky.offHint',
                                        )}
                                        preview={<TopBarWireframe sticky={value} />}
                                    />
                                ))}
                            </VisualChoiceGroup>
                            {chromeLayout === 'modern' && (
                                <SegmentGroup
                                    label={t('appearance.navbarHoverReveal.title')}
                                    hint={navbarHoverReveal ? t('appearance.navbarHoverReveal.onHint') : undefined}
                                    columns={2}
                                >
                                    <SegmentButton
                                        active={!navbarHoverReveal}
                                        onClick={() => setNavbarHoverReveal(false)}
                                    >
                                        {t('appearance.navbarHoverReveal.compactOff')}
                                    </SegmentButton>
                                    <SegmentButton
                                        active={navbarHoverReveal}
                                        onClick={() => setNavbarHoverReveal(true)}
                                    >
                                        {t('appearance.navbarHoverReveal.compactOn')}
                                    </SegmentButton>
                                </SegmentGroup>
                            )}
                        </FormSection>

                        <FormSection variant='plain'>
                            <VisualChoiceGroup
                                label={t('appearance.consoleStatsLayout.title')}
                                hint={t('appearance.consoleStatsLayout.hint')}
                            >
                                {CONSOLE_STATS_LAYOUTS.map((value) => (
                                    <VisualOption
                                        key={value}
                                        active={statsLayout === value}
                                        onClick={() => setStatsLayout(value)}
                                        label={t(`appearance.consoleStatsLayout.${value}`)}
                                        preview={<ConsoleStatsWireframe layout={value} />}
                                    />
                                ))}
                            </VisualChoiceGroup>
                        </FormSection>
                    </div>
                )}

                {/* SIDEBAR */}
                {section === 'sidebar' && (
                    <div className='space-y-6'>
                        <FormSection variant='plain' className='space-y-6'>
                            <VisualChoiceGroup label={t('appearance.sidebar.positionTitle')} columns={3}>
                                {(
                                    [
                                        ['left', 'positionLeft'],
                                        ['right', 'positionRight'],
                                        ['bottom', 'positionBottom'],
                                    ] as const
                                ).map(([value, key]) => (
                                    <VisualOption
                                        key={value}
                                        active={sidebar.sidebarPosition === value}
                                        onClick={() => sidebar.setSidebarPosition(value)}
                                        label={t(`appearance.sidebar.${key}`)}
                                        hint={t(`appearance.sidebar.${key}Hint`)}
                                        preview={<SidebarPositionWireframe position={value} />}
                                    />
                                ))}
                            </VisualChoiceGroup>
                            {sidebar.sidebarPosition === 'bottom' && (
                                <>
                                    <SegmentGroup
                                        label={t('appearance.sidebar.dockDisplayTitle')}
                                        hint={t(
                                            sidebar.dockDisplay === 'icons'
                                                ? 'appearance.sidebar.dockIconsHint'
                                                : 'appearance.sidebar.dockLabelsHint',
                                        )}
                                        columns={2}
                                    >
                                        <SegmentButton
                                            active={sidebar.dockDisplay === 'icons'}
                                            onClick={() => sidebar.setDockDisplay('icons')}
                                        >
                                            {t('appearance.sidebar.dockIcons')}
                                        </SegmentButton>
                                        <SegmentButton
                                            active={sidebar.dockDisplay === 'labels'}
                                            onClick={() => sidebar.setDockDisplay('labels')}
                                        >
                                            {t('appearance.sidebar.dockLabels')}
                                        </SegmentButton>
                                    </SegmentGroup>
                                    <SegmentGroup
                                        label={t('appearance.sidebar.dockSizeTitle')}
                                        hint={t(DOCK_SIZE_KEYS[sidebar.dockSize] + 'Hint')}
                                        columns={3}
                                    >
                                        {(['sm', 'md', 'lg'] as const).map((value) => (
                                            <SegmentButton
                                                key={value}
                                                active={sidebar.dockSize === value}
                                                onClick={() => sidebar.setDockSize(value)}
                                            >
                                                {t(DOCK_SIZE_KEYS[value])}
                                            </SegmentButton>
                                        ))}
                                    </SegmentGroup>
                                </>
                            )}
                        </FormSection>

                        <FormSection variant='plain' className='space-y-6'>
                            {chromeLayout === 'modern' && (
                                <SegmentGroup
                                    label={t('appearance.sidebar.styleTitle')}
                                    hint={t(`appearance.sidebar.${sidebar.sidebarStyle}Hint`)}
                                    columns={2}
                                >
                                    <SegmentButton
                                        active={sidebar.sidebarStyle === 'glass'}
                                        onClick={() => sidebar.setSidebarStyle('glass')}
                                    >
                                        {t('appearance.sidebar.glass')}
                                    </SegmentButton>
                                    <SegmentButton
                                        active={sidebar.sidebarStyle === 'solid'}
                                        onClick={() => sidebar.setSidebarStyle('solid')}
                                    >
                                        {t('appearance.sidebar.solid')}
                                    </SegmentButton>
                                </SegmentGroup>
                            )}
                            <SegmentGroup
                                label={t('appearance.sidebar.glowTitle')}
                                hint={t(GLOW_KEYS[sidebar.sidebarGlow] + 'Hint')}
                                columns={3}
                            >
                                {(['none', 'subtle', 'accent'] as const).map((value) => (
                                    <SegmentButton
                                        key={value}
                                        active={sidebar.sidebarGlow === value}
                                        onClick={() => sidebar.setSidebarGlow(value)}
                                    >
                                        {value !== 'none' && <Sparkles className='h-3 w-3' aria-hidden />}
                                        {t(GLOW_KEYS[value])}
                                    </SegmentButton>
                                ))}
                            </SegmentGroup>
                            <SegmentGroup
                                label={t('appearance.sidebar.densityTitle')}
                                hint={t(`appearance.sidebar.${sidebar.sidebarDensity}Hint`)}
                                columns={2}
                            >
                                <SegmentButton
                                    active={sidebar.sidebarDensity === 'comfortable'}
                                    onClick={() => sidebar.setSidebarDensity('comfortable')}
                                >
                                    {t('appearance.sidebar.comfortable')}
                                </SegmentButton>
                                <SegmentButton
                                    active={sidebar.sidebarDensity === 'compact'}
                                    onClick={() => sidebar.setSidebarDensity('compact')}
                                >
                                    {t('appearance.sidebar.compact')}
                                </SegmentButton>
                            </SegmentGroup>
                            <SegmentGroup
                                label={t('appearance.sidebar.iconLibraryTitle')}
                                hint={t(ICON_LIBRARY_KEYS[sidebar.iconLibrary] + 'Hint')}
                                columns={2}
                            >
                                {(['lucide', 'tabler', 'mdi', 'phosphor'] as const).map((value) => (
                                    <SegmentButton
                                        key={value}
                                        active={sidebar.iconLibrary === value}
                                        onClick={() => sidebar.setIconLibrary(value)}
                                    >
                                        {t(ICON_LIBRARY_KEYS[value])}
                                    </SegmentButton>
                                ))}
                            </SegmentGroup>
                        </FormSection>

                        <FormSection variant='plain' className='space-y-6'>
                            <SegmentGroup
                                label={t('appearance.sidebar.togglePlacementTitle')}
                                hint={t(TOGGLE_PLACEMENT_KEYS[sidebar.sidebarTogglePlacement] + 'Hint')}
                                columns={3}
                            >
                                {(['sidebar', 'navbar', 'both'] as const).map((value) => (
                                    <SegmentButton
                                        key={value}
                                        active={sidebar.sidebarTogglePlacement === value}
                                        onClick={() => sidebar.setSidebarTogglePlacement(value)}
                                    >
                                        {t(TOGGLE_PLACEMENT_KEYS[value])}
                                    </SegmentButton>
                                ))}
                            </SegmentGroup>
                            {gameModuleEnabled && (
                                <SegmentGroup
                                    label={t('appearance.sidebar.osShortcutTitle')}
                                    hint={t('appearance.sidebar.osShortcutHint')}
                                    columns={2}
                                >
                                    <SegmentButton active={showOsInSidebar} onClick={() => setShowOsInSidebar(true)}>
                                        {t('appearance.sidebar.osShortcutShow')}
                                    </SegmentButton>
                                    <SegmentButton active={!showOsInSidebar} onClick={() => setShowOsInSidebar(false)}>
                                        {t('appearance.sidebar.osShortcutHide')}
                                    </SegmentButton>
                                </SegmentGroup>
                            )}
                        </FormSection>
                    </div>
                )}

                {/* MOTION */}
                {section === 'motion' && (
                    <div>
                        <p className='text-muted-foreground mb-5 text-sm leading-relaxed'>
                            {t('appearance.motion.description')}
                        </p>
                        <div className='grid gap-3 sm:grid-cols-3'>
                            <MotionOptionCard
                                active={motionLevel === 'full'}
                                title={t('appearance.motion.full')}
                                description={t('appearance.motion.fullHint')}
                                onClick={() => setMotionLevel('full')}
                            />
                            <MotionOptionCard
                                active={motionLevel === 'reduced'}
                                title={t('appearance.motion.reduced')}
                                description={t('appearance.motion.reducedHint')}
                                onClick={() => setMotionLevel('reduced')}
                            />
                            <MotionOptionCard
                                active={motionLevel === 'none'}
                                title={t('appearance.motion.none')}
                                description={t('appearance.motion.noneHint')}
                                onClick={() => setMotionLevel('none')}
                            />
                        </div>
                    </div>
                )}

                {/* LANGUAGE */}
                {section === 'language' && (
                    <div className='space-y-4'>
                        {isLocaleLocked && (
                            <FormSection variant='plain'>
                                <p className='text-foreground text-sm font-medium'>
                                    {t('appearance.languageLockedByAdmin')}
                                </p>
                            </FormSection>
                        )}
                        <FormSection variant='plain'>
                            <div className='mb-4 flex items-start gap-3'>
                                <div className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                                    <Globe className='h-4 w-4' aria-hidden />
                                </div>
                                <div>
                                    <p className='text-foreground text-sm font-semibold'>{t('appearance.language')}</p>
                                    <p className='text-muted-foreground mt-0.5 text-xs leading-relaxed'>
                                        {t('appearance.languageSectionHint')}
                                    </p>
                                </div>
                            </div>
                            <div className='grid gap-3 sm:grid-cols-2 xl:grid-cols-3'>
                                {availableLanguages.map((language) => (
                                    <LanguageOptionCard
                                        key={language.code}
                                        localeCode={language.code}
                                        nativeName={language.nativeName}
                                        englishName={language.name}
                                        rtl={isRtlLocale(language.code)}
                                        rtlLabel={t('appearance.languageRtl')}
                                        active={locale === language.code}
                                        disabled={isLocaleLocked}
                                        onClick={() => !isLocaleLocked && setLocale(language.code)}
                                    />
                                ))}
                            </div>
                        </FormSection>
                    </div>
                )}

                {/* PRIVACY */}
                {section === 'privacy' && <PrivacySettingsPanel />}
            </PageCard>
        </div>
    );
}
