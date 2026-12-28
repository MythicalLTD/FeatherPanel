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

import type { OrganizedSettings, Setting } from '@/lib/admin-settings-api';
import type { GlobalSearchResult } from '@/lib/global-search';
import Permissions from '@/lib/permissions';
import { groupSearchText, vdsGroupSearchText } from '@/lib/admin-settings-groups';

const ADMIN_SETTING_DISPLAY_NAMES: Record<string, string> = {
    server_require_subdomain: 'Require subdomain before server start',
    server_lifecycle_hooks_enabled: 'Lifecycle hooks (pre-start / pre-stop / post-start / crash)',
    server_lifecycle_hooks_container_shell_enabled: 'Container shell (docker exec) for lifecycle hooks and schedules',
    auth_shell_tagline: 'Sign-in page tagline',
    auth_aside_title: 'Side panel title',
    auth_login_headline: 'Login headline',
    auth_login_subheadline: 'Login subheadline',
    auth_register_headline: 'Register headline',
    auth_register_subheadline: 'Register subheadline',
    auth_sso_headline: 'SSO portal headline',
    auth_sso_subheadline: 'SSO portal subheadline',
    auth_show_qr_login: 'QR code login',
    auth_show_marketing_panel: 'Side panel (desktop)',
    auth_aside_image_url: 'Side panel image',
    auth_template: 'Login page template',
    auth_visual_preset: 'Login visual preset',
    auth_form_density: 'Form density',
    auth_secondary_layout: 'Alternate methods layout',
    auth_show_theme_customizer: 'Theme customizer on sign-in pages',
    auth_footer_style: 'Sign-in footer style',
    login_default_method: 'Default login method',
    login_methods_order: 'Login methods order',
    login_hidden_methods: 'Hidden login methods',
    oidc_allow_unverified_id_token: 'Allow OIDC id_tokens without a checkable signature',
    vnc_proxy_via_panel: 'Proxy VNC through the panel',
    vnc_use_pve_redirect: 'Open Proxmox noVNC in a new tab',
};

/** Words that keep their own casing when a setting key is turned into a label. */
const ADMIN_SETTING_WORD_CASE: Record<string, string> = {
    api: 'API',
    url: 'URL',
    urls: 'URLs',
    uri: 'URI',
    id: 'ID',
    ip: 'IP',
    ips: 'IPs',
    sso: 'SSO',
    oidc: 'OIDC',
    oauth: 'OAuth',
    smtp: 'SMTP',
    imap: 'IMAP',
    dns: 'DNS',
    ssl: 'SSL',
    tls: 'TLS',
    vds: 'VDS',
    vnc: 'VNC',
    iso: 'ISO',
    pwa: 'PWA',
    seo: 'SEO',
    ui: 'UI',
    ai: 'AI',
    sftp: 'SFTP',
    ftp: 'FTP',
    http: 'HTTP',
    https: 'HTTPS',
    cdn: 'CDN',
    mb: 'MB',
    gb: 'GB',
    tpm: 'TPM',
    vapid: 'VAPID',
    discord: 'Discord',
    google: 'Google',
    github: 'GitHub',
    cloudflare: 'Cloudflare',
    wings: 'Wings',
    proxmox: 'Proxmox',
    turnstile: 'Turnstile',
    recaptcha: 'reCAPTCHA',
    abuseipdb: 'AbuseIPDB',
    vpn: 'VPN',
    ip2location: 'IP2Location',
    ip2proxy: 'IP2Proxy',
    featherpanel: 'FeatherPanel',
    featherwings: 'FeatherWings',
    featherquilld: 'FeatherQuilld',
};

/** Turns a setting key such as `app_sso_token_lifetime_minutes` into "App SSO token lifetime minutes". */
export function formatAdminSettingName(name: string, key: string): string {
    if (ADMIN_SETTING_DISPLAY_NAMES[key]) {
        return ADMIN_SETTING_DISPLAY_NAMES[key];
    }
    const textToFormat = name || key;
    if (!/^[a-z0-9_:.-]+$/.test(textToFormat)) return textToFormat;
    return textToFormat
        .split(/[_:.-]+/)
        .filter(Boolean)
        .map((word, index) => {
            const fixed = ADMIN_SETTING_WORD_CASE[word];
            if (fixed) return fixed;
            return index === 0 ? word.charAt(0).toUpperCase() + word.slice(1) : word;
        })
        .join(' ');
}

/** Category name and description from the translations, falling back to what the backend sent. */
export function resolveAdminSettingCategory(
    categoryKey: string,
    category: { name: string; description: string },
    t: (key: string) => string,
): { name: string; description: string } {
    const nameKey = `admin.settings.categories.${categoryKey}.name`;
    const descriptionKey = `admin.settings.categories.${categoryKey}.description`;
    const name = t(nameKey);
    const description = t(descriptionKey);
    return {
        name: name !== nameKey ? name : category.name,
        description: description !== descriptionKey ? description : category.description,
    };
}

function settingValueAsSearchText(setting: Setting): string {
    if (setting.type === 'password') return '';
    const value = setting.value;
    if (value === null || value === undefined) return '';
    return String(value);
}

export function resolveAdminSettingLabel(
    settingKey: string,
    setting: Setting,
    t: (key: string) => string,
): { title: string; description: string } {
    const labelKey = `admin.settings.fields.${settingKey}.label`;
    const descriptionKey = `admin.settings.fields.${settingKey}.description`;
    const translatedLabel = t(labelKey);
    const translatedDescription = t(descriptionKey);

    return {
        title: translatedLabel !== labelKey ? translatedLabel : formatAdminSettingName(setting.name, settingKey),
        description: translatedDescription !== descriptionKey ? translatedDescription : setting.description,
    };
}

export { vdsGroupSearchText };

export function matchesAdminSettingQuery(
    query: string,
    settingKey: string,
    setting: Setting,
    categoryKey: string,
    categoryName: string,
    title: string,
    description: string,
    extraHaystack = '',
): boolean {
    const trimmed = query.trim().toLowerCase();
    if (!trimmed) return true;

    const haystack = [
        settingKey,
        title,
        description,
        setting.placeholder,
        settingValueAsSearchText(setting),
        categoryKey,
        categoryName,
        extraHaystack,
    ]
        .join('\n')
        .toLowerCase();

    const terms = trimmed.split(/\s+/).filter(Boolean);
    return terms.every((term) => haystack.includes(term));
}

export function adminSettingsToSearchResults(
    organized: OrganizedSettings,
    t: (key: string) => string,
): GlobalSearchResult[] {
    const results: GlobalSearchResult[] = [];

    for (const [categoryKey, data] of Object.entries(organized)) {
        for (const [settingKey, setting] of Object.entries(data.settings)) {
            const { title, description } = resolveAdminSettingLabel(settingKey, setting, t);
            const groupText = groupSearchText(categoryKey, settingKey, t);
            const categoryName = resolveAdminSettingCategory(categoryKey, data.category, t).name;

            results.push({
                id: `admin-setting-${settingKey}`,
                title,
                subtitle: `${categoryName} · ${t('admin.settings.panel_setting')}`,
                href: `/admin/settings?category=${encodeURIComponent(categoryKey)}&q=${encodeURIComponent(title)}`,
                category: 'adminSettings',
                panelIcon: data.category.icon,
                lucideIcon: data.category.icon,
                permission: Permissions.ADMIN_SETTINGS_VIEW,
                keywords: [
                    settingKey,
                    title,
                    description,
                    categoryName,
                    data.category.name,
                    categoryKey,
                    setting.placeholder,
                    groupText,
                    'panel setting',
                    'admin setting',
                ].filter(Boolean) as string[],
            });
        }
    }

    return results;
}
