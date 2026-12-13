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

import Link from 'next/link';
import Image from 'next/image';
import type { ReactNode } from 'react';
import ThemeCustomizer from '@/components/layout/ThemeCustomizer';
import { PanelBrandingFooter } from '@/components/branding/PanelBrandingFooter';
import { useTheme } from '@/contexts/ThemeContext';
import { useSettings } from '@/contexts/SettingsContext';
import { parseAuthFooterStyle, parseAuthTemplate, parseAuthVisualPreset } from '@/lib/authPageConfig';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';
import { Gauge, Server, ShieldCheck } from 'lucide-react';

const FEATURES = [
    { icon: Gauge, key: 'auth.shell.feature_fast' },
    { icon: ShieldCheck, key: 'auth.shell.feature_secure' },
    { icon: Server, key: 'auth.shell.feature_modern' },
] as const;

export default function AuthShell({ children }: { children: ReactNode }) {
    const { theme } = useTheme();
    const { settings } = useSettings();
    const { t } = useTranslation();

    const appName = settings?.app_name || 'Panel';
    const logoUrl =
        theme === 'dark'
            ? settings?.app_logo_dark || settings?.app_logo_white || '/assets/logo.png'
            : settings?.app_logo_white || settings?.app_logo_dark || '/assets/logo.png';

    const showThemeCustomizer = settings?.auth_show_theme_customizer !== 'false';
    const footerStyle = parseAuthFooterStyle(settings?.auth_footer_style);
    const template = parseAuthTemplate(settings?.auth_template);
    const visualPreset = parseAuthVisualPreset(settings?.auth_visual_preset);
    const showMarketing = settings?.auth_show_marketing_panel !== 'false';
    const showAside = showMarketing && template === 'split';
    const showSpotlight = showMarketing && template === 'spotlight';
    const asideTitle = settings?.auth_aside_title?.trim() || t('auth.shell.aside_title', { app: appName });
    const tagline = settings?.auth_shell_tagline?.trim() || t('auth.shell.tagline');
    const asideImage = settings?.auth_aside_image_url?.trim();

    const brand = (
        <Link
            href='/'
            className='focus-visible:ring-primary flex items-center gap-2.5 rounded-lg focus:outline-none focus-visible:ring-2'
        >
            <span className='relative h-7 w-7 overflow-hidden rounded-md'>
                <Image
                    src={logoUrl}
                    alt={appName}
                    width={28}
                    height={28}
                    className='object-contain'
                    unoptimized
                    priority
                />
            </span>
            <span className='text-foreground text-sm font-semibold tracking-tight'>{appName}</span>
        </Link>
    );

    return (
        <div
            data-auth-preset={visualPreset}
            className={cn(
                'auth-shell relative flex min-h-svh w-full flex-col',
                visualPreset === 'aurora' && 'bg-background',
                visualPreset === 'glass' && 'bg-background',
                visualPreset === 'contrast' &&
                    'bg-[linear-gradient(135deg,hsl(var(--background)),hsl(var(--muted)/0.4))]',
            )}
        >
            {visualPreset === 'glass' ? (
                /* Opt-in: slow theme-coloured aurora + a faint dot grid. CSS only, off with reduced motion. */
                <div aria-hidden className='pointer-events-none absolute inset-0 overflow-hidden'>
                    <div className='animate-auth-blob-1 bg-primary/25 dark:bg-primary/20 absolute -top-40 -left-32 h-[30rem] w-[30rem] rounded-full blur-3xl will-change-transform motion-reduce:animate-none' />
                    <div className='animate-auth-blob-2 bg-primary/15 absolute -right-40 -bottom-48 h-[34rem] w-[34rem] rounded-full blur-3xl will-change-transform motion-reduce:animate-none' />
                    <div className='animate-auth-blob-3 absolute top-1/2 left-1/2 h-[22rem] w-[22rem] rounded-full bg-sky-400/10 blur-3xl will-change-transform motion-reduce:animate-none dark:bg-sky-400/[0.07]' />
                    <div className='fp-auth-grid absolute inset-0' />
                </div>
            ) : null}

            {showThemeCustomizer ? (
                <div className='pointer-events-auto absolute top-3 right-3 z-50 sm:top-4 sm:right-4'>
                    <ThemeCustomizer />
                </div>
            ) : null}

            <main className='relative z-10 flex min-h-svh w-full flex-1 pt-[env(safe-area-inset-top)] pr-[env(safe-area-inset-right)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)]'>
                {showAside ? (
                    <aside className='bg-card border-border hidden w-[42%] max-w-[34rem] shrink-0 flex-col justify-between border-r p-10 lg:flex xl:p-12'>
                        {brand}
                        <div className='max-w-sm space-y-6'>
                            {asideImage ? (
                                <div className='fp-surface overflow-hidden rounded-lg border'>
                                    {/* eslint-disable-next-line @next/next/no-img-element */}
                                    <img src={asideImage} alt='' className='aspect-[16/9] w-full object-cover' />
                                </div>
                            ) : null}
                            <div className='space-y-2'>
                                <h2 className='text-foreground text-xl leading-snug font-semibold tracking-tight'>
                                    {asideTitle}
                                </h2>
                                <p className='text-muted-foreground max-w-md text-sm leading-relaxed'>{tagline}</p>
                            </div>
                            {!asideImage ? (
                                <ul className='border-border grid gap-3 border-t pt-6'>
                                    {FEATURES.map((f) => (
                                        <li
                                            key={f.key}
                                            className='text-muted-foreground flex items-start gap-3 text-sm'
                                        >
                                            <f.icon
                                                className='text-foreground/70 mt-0.5 h-4 w-4 shrink-0'
                                                aria-hidden
                                            />
                                            <span>{t(f.key)}</span>
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                        </div>
                        {footerStyle !== 'hidden' ? (
                            <PanelBrandingFooter
                                appName={appName}
                                align='left'
                                className={cn(footerStyle === 'minimal' && 'opacity-70')}
                            />
                        ) : (
                            <span />
                        )}
                    </aside>
                ) : null}

                <section className={cn('flex min-w-0 flex-1 flex-col px-5 py-6 sm:px-8 sm:py-8')}>
                    <div className={cn('mb-8 flex shrink-0', showAside && 'lg:hidden')}>{brand}</div>
                    <div className='flex flex-1 flex-col justify-start sm:justify-center'>
                        <div className='relative isolate mx-auto w-full max-w-sm md:max-w-[44rem]'>
                            {showSpotlight ? (
                                <div className='fp-surface mb-5 rounded-lg border p-5'>
                                    <div className='flex items-start gap-3'>
                                        <span className='fp-icon-tile flex h-8 w-8 shrink-0 items-center justify-center rounded-md'>
                                            <Server className='h-4 w-4' />
                                        </span>
                                        <div className='min-w-0'>
                                            <h2 className='text-foreground text-base font-semibold tracking-tight'>
                                                {asideTitle}
                                            </h2>
                                            <p className='text-muted-foreground mt-1 text-sm leading-relaxed'>
                                                {tagline}
                                            </p>
                                        </div>
                                    </div>
                                    <div className='mt-4 flex flex-wrap gap-2'>
                                        {FEATURES.map((feature) => (
                                            <span
                                                key={feature.key}
                                                className='border-border text-muted-foreground inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-xs'
                                            >
                                                <feature.icon className='h-3.5 w-3.5' />
                                                {t(feature.key)}
                                            </span>
                                        ))}
                                    </div>
                                </div>
                            ) : null}
                            {children}
                        </div>
                    </div>
                    {footerStyle !== 'hidden' ? (
                        <PanelBrandingFooter
                            appName={appName}
                            className={cn(
                                'mx-auto mt-8 w-full max-w-md shrink-0 text-center',
                                footerStyle === 'minimal' && 'opacity-70',
                                showAside && 'lg:hidden',
                            )}
                        />
                    ) : null}
                </section>
            </main>
        </div>
    );
}
