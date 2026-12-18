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

import { AnalyticsConsentToggle } from '@/components/account/AnalyticsConsentToggle';
import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';

/** Cookie names are fixed identifiers, shown as they appear in the browser. */
const COOKIES: { names: string[]; key: string; kind: 'necessary' | 'preference' | 'optional' }[] = [
    { names: ['remember_token'], key: 'session', kind: 'necessary' },
    { names: ['featherpanel_analytics_consent_v2'], key: 'consent', kind: 'necessary' },
    { names: ['_fp_ui_sid'], key: 'device', kind: 'optional' },
    { names: ['fp_locale', 'fp_icon_library'], key: 'display', kind: 'preference' },
    { names: ['serverUuid', 'webspaceUuid', 'vdsId'], key: 'context', kind: 'preference' },
];

const STORED = ['account', 'security', 'activity', 'services'] as const;

function Section({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <section className='border-border/60 space-y-3 border-t pt-8'>
            <h2 className='text-foreground text-lg font-semibold tracking-tight'>{title}</h2>
            <div className='text-muted-foreground space-y-3 text-sm leading-7'>{children}</div>
        </section>
    );
}

export default function PrivacyPage() {
    const { t } = useTranslation();
    const { settings, core } = useSettings();
    const panel = settings?.app_name?.trim() || 'FeatherPanel';
    // With telemetry off, nothing goes to the panel's makers, so the page does not mention them.
    const stats = core?.telemetry === true;
    const contact = settings?.app_support_url?.trim() || settings?.website_url?.trim();

    return (
        <article className='mx-auto w-full max-w-2xl space-y-8 px-4 py-12 md:py-16'>
            <header className='space-y-3'>
                <h1 className='text-foreground text-3xl font-semibold tracking-tight'>{t('privacyPage.title')}</h1>
                <p className='text-muted-foreground text-base leading-7'>{t('privacyPage.intro', { panel })}</p>
            </header>

            <Section title={t('privacyPage.stored.title')}>
                <dl className='space-y-3'>
                    {STORED.map((item) => (
                        <div key={item} className='grid gap-1 sm:grid-cols-[8rem_1fr] sm:gap-4'>
                            <dt className='text-foreground font-medium'>{t(`privacyPage.stored.${item}.label`)}</dt>
                            <dd>{t(`privacyPage.stored.${item}.text`)}</dd>
                        </div>
                    ))}
                </dl>
            </Section>

            <Section title={t('privacyPage.cookies.title')}>
                <p>{t('privacyPage.cookies.intro', { panel })}</p>
                <div className='border-border/60 overflow-hidden rounded-lg border'>
                    <table className='w-full table-fixed text-left text-xs'>
                        <thead className='bg-muted/40 text-foreground'>
                            <tr>
                                <th className='w-[42%] px-3 py-2 font-medium'>{t('privacyPage.cookies.name')}</th>
                                <th className='px-3 py-2 font-medium'>{t('privacyPage.cookies.purpose')}</th>
                            </tr>
                        </thead>
                        <tbody className='divide-border/60 divide-y'>
                            {COOKIES.map((cookie) => (
                                <tr key={cookie.key} className='align-top'>
                                    <td className='space-y-1 px-3 py-2.5'>
                                        {cookie.names.map((name) => (
                                            <code
                                                key={name}
                                                className='text-foreground block font-mono text-[11px] break-all'
                                            >
                                                {name}
                                            </code>
                                        ))}
                                    </td>
                                    <td className='px-3 py-2.5 leading-5'>
                                        {t(`privacyPage.cookies.items.${cookie.key}`)}
                                        <span className='text-muted-foreground/70 mt-0.5 block text-[11px]'>
                                            {t(`privacyPage.cookies.kinds.${cookie.kind}`)}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Section>

            <Section title={t(stats ? 'privacyPage.optional.titleWithStats' : 'privacyPage.optional.title')}>
                <p>{t('privacyPage.optional.device', { panel })}</p>
                {stats && (
                    <>
                        <p>{t('privacyPage.usage.text', { panel })}</p>
                        <p>{t('privacyPage.usage.never')}</p>
                    </>
                )}
                <p>{t('privacyPage.optional.declined')}</p>
                <div className='border-border/60 bg-muted/20 rounded-lg border px-4 py-3'>
                    <AnalyticsConsentToggle />
                </div>
            </Section>

            {stats && (
                <Section title={t('privacyPage.installation.title')}>
                    <p>{t('privacyPage.installation.text', { panel })}</p>
                </Section>
            )}

            <Section title={t('privacyPage.rights.title')}>
                <p>{t('privacyPage.rights.text', { panel })}</p>
                {contact && (
                    <a
                        href={contact}
                        target='_blank'
                        rel='noopener noreferrer'
                        className='text-primary inline-block font-medium underline-offset-4 hover:underline'
                    >
                        {t('privacyPage.rights.contact')}
                    </a>
                )}
            </Section>
        </article>
    );
}
