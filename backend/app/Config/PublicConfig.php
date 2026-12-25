<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Config;

class PublicConfig extends ConfigFactory
{
    /**
     * ⚠️ DANGER ZONE - HANDLE WITH EXTREME CAUTION ⚠️.
     *
     * This is a critical configuration section that defines default values for public settings.
     * Any changes made here will affect the entire application's behavior.
     *
     * IMPORTANT SECURITY CONSIDERATIONS:
     * - This is the ONLY place where default values should be modified
     * - All values defined here are PUBLIC and accessible from the frontend
     * - These values are visible to ALL users of the application
     * - The data is also collected and sent to telemetry services
     *
     * NEVER add sensitive information such as:
     * - API keys or tokens
     * - Passwords or credentials
     * - Private configuration values
     * - Internal system details
     *
     * Any sensitive data added here will be exposed publicly and could lead to
     * security vulnerabilities. Always use proper secure storage for sensitive values.
     *
     * @return array An array of public configuration defaults
     */
    public static function getPublicSettingsWithDefaults(): array
    {
        // Define settings configuration with defaults
        return [
            // App settings
            ConfigInterface::APP_NAME => 'FeatherPanel',
            ConfigInterface::APP_URL => 'https://featherpanel.mythical.systems',
            ConfigInterface::APP_DEVELOPER_MODE => 'false',
            ConfigInterface::APP_TIMEZONE => 'UTC',
            ConfigInterface::APP_LOGO_WHITE => 'https://github.com/featherpanel-com.png',
            ConfigInterface::APP_LOGO_DARK => 'https://github.com/featherpanel-com.png',
            ConfigInterface::APP_SSO_REDIRECT_PATH => '/',
            ConfigInterface::APP_SSO_TOKEN_LIFETIME_MINUTES => '5',
            // Appearance defaults (safe, non-sensitive)
            // Optional global background image URL and a lock flag to force it for all users.
            ConfigInterface::APP_BACKGROUND_IMAGE_URL => '',
            ConfigInterface::APP_BACKGROUND_LOCK => 'false',
            // Source code offer shown to every user (AGPL-3.0 section 13). Empty falls back to the upstream repository.
            ConfigInterface::APP_SOURCE_CODE_URL => '',
            // Optional admin default/lock for panel language (locale).
            ConfigInterface::APP_LOCALE_DEFAULT => 'en',
            ConfigInterface::APP_LOCALE_LOCK => 'false',
            // Spell/egg banner on server pages (opt-in; off by default).
            ConfigInterface::APP_SERVER_SPELL_BANNER_ENABLED => 'false',
            ConfigInterface::APP_SERVER_SPELL_BANNER_STYLE => 'off',
            ConfigInterface::APP_SERVER_SPELL_BANNER_BACKGROUND => 'off',
            // Optional admin defaults/locks for theme + accent + background type.
            ConfigInterface::APP_ACCENT_COLOR_DEFAULT => 'purple',
            ConfigInterface::APP_ACCENT_COLOR_LOCK => 'false',
            ConfigInterface::APP_THEME_DEFAULT => 'dark',
            ConfigInterface::APP_THEME_LOCK => 'false',
            ConfigInterface::APP_THEME_PACK_DEFAULT => 'default',
            ConfigInterface::APP_THEME_PACK_LOCK => 'false',
            ConfigInterface::APP_UI_PACK_DEFAULT => '',
            ConfigInterface::APP_UI_PACK_LOCK => 'false',
            // background type: aurora, gradient, solid, image, pattern
            ConfigInterface::APP_BACKGROUND_TYPE_DEFAULT => 'pattern',
            ConfigInterface::APP_BACKGROUND_TYPE_LOCK => 'false',

            ConfigInterface::BRANDING_SHOW_POWERED_BY => 'true',
            ConfigInterface::BRANDING_SHOW_VERSION => 'true',
            ConfigInterface::CHATBOT_DISPLAY_NAME => '',
            ConfigInterface::CHATBOT_AVATAR_URL => '',
            ConfigInterface::SIDEBAR_NAVIGATION_CONFIG => '',

            // backdrop blur/darken and image fit defaults + locks
            ConfigInterface::APP_BACKDROP_BLUR_DEFAULT => '0',
            ConfigInterface::APP_BACKDROP_BLUR_LOCK => 'false',
            ConfigInterface::APP_BACKDROP_DARKEN_DEFAULT => '0',
            ConfigInterface::APP_BACKDROP_DARKEN_LOCK => 'false',
            // image fit: cover, contain, fill
            ConfigInterface::APP_BACKGROUND_IMAGE_FIT_DEFAULT => 'cover',
            ConfigInterface::APP_BACKGROUND_IMAGE_FIT_LOCK => 'false',

            ConfigInterface::APP_SUPPORT_URL => 'https://discord.mythical.systems',

            // SEO Settings
            ConfigInterface::APP_SEO_TITLE => 'FeatherPanel',
            ConfigInterface::APP_SEO_DESCRIPTION => 'A powerful game server management panel.',
            ConfigInterface::APP_SEO_KEYWORDS => 'game, server, management, panel, hosting',
            // By default, do NOT allow search engine indexing.
            ConfigInterface::APP_SEO_INDEXING => 'false',

            // PWA Settings
            ConfigInterface::APP_PWA_ENABLED => 'false',
            ConfigInterface::APP_PWA_SHORT_NAME => '',
            ConfigInterface::APP_PWA_DESCRIPTION => '',
            ConfigInterface::APP_PWA_THEME_COLOR => '#000000',
            ConfigInterface::APP_PWA_BG_COLOR => '#ffffff',
            ConfigInterface::APP_PWA_PUSH_ENABLED => 'false',
            ConfigInterface::APP_PWA_VAPID_PUBLIC => '',

            // Social Media Links
            ConfigInterface::LINKEDIN_URL => '',
            ConfigInterface::TELEGRAM_URL => '',
            ConfigInterface::TIKTOK_URL => '',
            ConfigInterface::TWITTER_URL => '',
            ConfigInterface::WHATSAPP_URL => '',
            ConfigInterface::YOUTUBE_URL => '',
            ConfigInterface::DISCORD_URL => '',
            ConfigInterface::WEBSITE_URL => '',
            ConfigInterface::STATUS_PAGE_URL => '',

            // Captcha settings
            ConfigInterface::CAPTCHA_PROVIDER => 'turnstile',
            ConfigInterface::TURNSTILE_ENABLED => 'false',
            ConfigInterface::TURNSTILE_KEY_PUB => 'XXXX',
            ConfigInterface::HCAPTCHA_SITE_KEY => 'XXXX',
            ConfigInterface::RECAPTCHA_SITE_KEY => 'XXXX',
            ConfigInterface::RECAPTCHA_VERSION => 'v2',
            ConfigInterface::RECAPTCHA_V3_MIN_SCORE => '0.5',
            ConfigInterface::RECAPTCHA_V3_ACTION => 'submit',
            ConfigInterface::FRIENDLY_CAPTCHA_SITE_KEY => 'XXXX',

            // Legal links
            ConfigInterface::LEGAL_TOS => '/tos',
            ConfigInterface::LEGAL_PRIVACY => '/privacy',

            // Email settings
            ConfigInterface::SMTP_ENABLED => 'false',
            ConfigInterface::REGISTRATION_ENABLED => 'true',
            ConfigInterface::REGISTRATION_REQUIRE_EMAIL_VERIFICATION => 'false',
            ConfigInterface::EMAIL_DOMAIN_BLOCKING_ENABLED => 'false',
            ConfigInterface::REQUIRE_TWO_FA_ADMINS => 'false',

            // Telemetry settings
            ConfigInterface::TELEMETRY => 'true',

            // Discord OAuth settings
            ConfigInterface::DISCORD_OAUTH_ENABLED => 'false',
            ConfigInterface::DISCORD_OAUTH_CLIENT_ID => 'XXXX',

            // Google / GitHub single sign-on (only the enabled flags are public)
            ConfigInterface::SSO_GOOGLE_ENABLED => 'false',
            ConfigInterface::SSO_GITHUB_ENABLED => 'false',

            // OIDC (generic OpenID Connect SSO) settings
            // Only non-sensitive values are exposed here.
            ConfigInterface::OIDC_ENABLED => 'false',
            // Human friendly name displayed on the login button (e.g. "SSO", "Company SSO").
            ConfigInterface::OIDC_PROVIDER_NAME => 'SSO',
            // When true, hide/disable the local username/password login form for non-admins.
            ConfigInterface::OIDC_DISABLE_LOCAL_LOGIN => 'false',

            // Web hosting related settings
            ConfigInterface::WEB_ALLOW_WEBPLATE_CHANGE => 'true',
            ConfigInterface::WEB_ALLOW_STARTUP_CHANGE => 'false',

            // Servers related settings
            ConfigInterface::SERVER_ALLOW_EGG_CHANGE => 'false',
            ConfigInterface::SERVER_ALLOW_STARTUP_CHANGE => 'false',
            ConfigInterface::SERVER_ALLOW_CUSTOM_DOCKER_IMAGE => 'false',
            ConfigInterface::SERVER_ALLOW_SUBUSERS => 'true',
            ConfigInterface::SERVER_ALLOW_SCHEDULES => 'true',
            ConfigInterface::SERVER_LIFECYCLE_HOOKS_ENABLED => 'false',
            ConfigInterface::SERVER_LIFECYCLE_HOOKS_CONTAINER_SHELL_ENABLED => 'false',
            ConfigInterface::SERVER_RUN_SCRIPT_ENABLED => 'false',
            ConfigInterface::SERVER_BACKUP_RETENTION_MODE => 'hard_limit',
            ConfigInterface::SERVER_ALLOW_USER_BACKUP_POLICY_EDIT => 'true',
            ConfigInterface::SERVER_ALLOW_ALLOCATION_SELECT => 'false',
            ConfigInterface::SERVER_ALLOW_USER_MADE_FIREWALL => 'false',
            ConfigInterface::SERVER_ALLOW_USER_MADE_PROXY => 'false',
            ConfigInterface::SERVER_PROXY_MAX_PER_SERVER => '5',
            ConfigInterface::SERVER_ALLOW_USER_SERVER_DELETION => 'false',
            ConfigInterface::SERVER_ALLOW_CROSS_REALM_SPELL_CHANGE => 'false',
            ConfigInterface::SERVER_ALLOW_USER_MADE_IMPORT => 'false',
            ConfigInterface::SERVER_ALLOW_USER_MADE_FASTDL => 'false',
            ConfigInterface::SERVER_ALLOW_USER_MADE_SUBDOMAINS => 'false',
            ConfigInterface::SERVER_REQUIRE_SUBDOMAIN => 'false',
            ConfigInterface::SERVER_AUTO_START_ON_NODE_RECONNECT => 'true',
            ConfigInterface::SERVER_AUTO_START_STAGGER_SECONDS => '5',
            ConfigInterface::SERVER_AUTO_START_INITIAL_DELAY_SECONDS => '15',
            ConfigInterface::SERVER_ALLOW_USER_AUTO_START => 'false',
            ConfigInterface::SERVER_HIDE_IPS => 'false',
            ConfigInterface::FILE_TRASH_ENABLED => 'false',
            ConfigInterface::NODE_VIEWER_ENABLED => 'true',
            ConfigInterface::NODE_DAEMON_HEALTH_ENABLED => 'true',
            ConfigInterface::NODE_DIAGNOSTICS_ENABLED => 'true',
            ConfigInterface::NODE_SYSTEM_LOGS_ENABLED => 'true',
            ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED => 'true',
            ConfigInterface::SERVER_FILE_HISTORY_ENABLED => 'true',
            ConfigInterface::SERVER_FILE_COLLABORATION_ENABLED => 'true',
            ConfigInterface::USER_NODE_VIEWER_ENABLED => 'true',
            ConfigInterface::SERVER_COMMAND_SNIPPETS_ENABLED => 'true',
            ConfigInterface::SERVER_CRASH_HISTORY_ENABLED => 'true',
            ConfigInterface::TEAMS_ENABLED => 'true',
            ConfigInterface::SERVER_GROUPS_ENABLED => 'true',
            ConfigInterface::FILE_TRASH_MAX_SIZE_MB => '512',
            ConfigInterface::FILE_TRASH_RETENTION_DAYS => '30',
            ConfigInterface::SERVER_BANDWIDTH_ENABLED => 'true',

            // User related settings
            ConfigInterface::AVATAR_PROVIDER => 'gravatar',
            ConfigInterface::AVATAR_CUSTOM_URL => '',
            ConfigInterface::USER_ALLOW_AVATAR_CHANGE => 'true',
            ConfigInterface::USER_ALLOW_USERNAME_CHANGE => 'true',
            ConfigInterface::USER_ALLOW_EMAIL_CHANGE => 'true',
            ConfigInterface::USER_ALLOW_FIRST_NAME_CHANGE => 'true',
            ConfigInterface::USER_ALLOW_LAST_NAME_CHANGE => 'true',
            ConfigInterface::USER_ALLOW_API_KEYS_CREATE => 'true',
            ConfigInterface::USER_ALLOW_ACCOUNT_DELETION => 'false',
            ConfigInterface::USER_ACCOUNT_DELETION_MODE => 'instant',
            ConfigInterface::USER_ACCOUNT_DELETION_DELAY_DAYS => '7',
            ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_2FA => 'true',
            ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_EMAIL_OTP => 'true',

            // Chatbot related settings
            ConfigInterface::CHATBOT_ENABLED => 'false',
            ConfigInterface::CHATBOT_EDITOR_HELPER_ENABLED => 'true',
            ConfigInterface::CHATBOT_AI_PROVIDER => 'basic',
            ConfigInterface::CHATBOT_TEMPERATURE => '0.7',
            ConfigInterface::CHATBOT_MAX_TOKENS => '2048',
            ConfigInterface::CHATBOT_MAX_HISTORY => '10',

            // Status page settings
            ConfigInterface::STATUS_PAGE_ENABLED => 'false',
            ConfigInterface::MAINTENANCE_MODE_ENABLED => 'false',
            ConfigInterface::MAINTENANCE_MODE_MESSAGE => '',
            ConfigInterface::STATUS_PAGE_PUBLIC_ENABLED => 'true',
            ConfigInterface::STATUS_PAGE_ALLOW_IFRAME => 'false',
            ConfigInterface::STATUS_PAGE_SHOW_RAW_VALUES => 'false',
            ConfigInterface::STATUS_PAGE_SHOW_PLAYER_COUNT => 'false',
            ConfigInterface::STATUS_PAGE_SHOW_WEB_NODES => 'true',
            ConfigInterface::STATUS_PAGE_SHOW_VDS_NODES => 'true',
            ConfigInterface::STATUS_PAGE_SHOW_INCIDENTS => 'true',
            ConfigInterface::STATUS_PAGE_SHOW_MAP => 'true',

            // Knowledgebase settings
            ConfigInterface::KNOWLEDGEBASE_ENABLED => 'true',
            ConfigInterface::MODULE_GAME_ENABLED => 'true',
            ConfigInterface::MODULE_WEB_ENABLED => 'true',
            ConfigInterface::MODULE_VDS_ENABLED => 'true',
            ConfigInterface::SETUP_COMPLETED => 'false',
            ConfigInterface::PTERODACTYL_IMPORTER_VISIBILITY => 'auto',
            ConfigInterface::KNOWLEDGEBASE_PUBLIC_ENABLED => 'true',
            ConfigInterface::KNOWLEDGEBASE_SHOW_CATEGORIES => 'true',
            ConfigInterface::KNOWLEDGEBASE_SHOW_ARTICLES => 'true',
            ConfigInterface::KNOWLEDGEBASE_SHOW_ATTACHMENTS => 'true',
            ConfigInterface::KNOWLEDGEBASE_SHOW_TAGS => 'true',

            // Ticket system settings
            ConfigInterface::TICKET_SYSTEM_ENABLED => 'true',
            ConfigInterface::TICKET_SYSTEM_ALLOW_ATTACHMENTS => 'true',
            ConfigInterface::TICKET_SYSTEM_MAX_OPEN_TICKETS => '10',

            // Custom JS/CSS settings
            ConfigInterface::CUSTOM_JS => '// dummy script - does nothing',
            ConfigInterface::CUSTOM_CSS => '/* dummy css - does nothing */',

            // Cache driver settings
            ConfigInterface::CACHE_DRIVER => 'file',

            // Demo mode settings
            ConfigInterface::APP_DEMO_YES => 'false',
            ConfigInterface::EMAIL_LOGIN_ENABLED => 'false',

            ConfigInterface::LOGIN_DEFAULT_METHOD => 'local',
            ConfigInterface::LOGIN_METHODS_ORDER => 'local,passkey,ldap,email_code,discord,oidc',
            ConfigInterface::LOGIN_HIDDEN_METHODS => '',

            ConfigInterface::AUTH_SHELL_TAGLINE => '',
            ConfigInterface::AUTH_ASIDE_TITLE => '',
            ConfigInterface::AUTH_LOGIN_HEADLINE => '',
            ConfigInterface::AUTH_LOGIN_SUBHEADLINE => '',
            ConfigInterface::AUTH_REGISTER_HEADLINE => '',
            ConfigInterface::AUTH_REGISTER_SUBHEADLINE => '',
            ConfigInterface::AUTH_SSO_HEADLINE => '',
            ConfigInterface::AUTH_SSO_SUBHEADLINE => '',
            ConfigInterface::AUTH_SHOW_QR_LOGIN => 'true',
            ConfigInterface::AUTH_SHOW_MARKETING_PANEL => 'true',
            ConfigInterface::AUTH_ASIDE_IMAGE_URL => '',
            ConfigInterface::AUTH_TEMPLATE => 'split',
            ConfigInterface::AUTH_VISUAL_PRESET => 'aurora',
            ConfigInterface::AUTH_FORM_DENSITY => 'compact',
            ConfigInterface::AUTH_SECONDARY_LAYOUT => 'chips',
            ConfigInterface::AUTH_SHOW_THEME_CUSTOMIZER => 'true',
            ConfigInterface::AUTH_FOOTER_STYLE => 'full',
        ];
    }
}
