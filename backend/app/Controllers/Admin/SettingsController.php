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

namespace App\Controllers\Admin;

use App\App;
use App\Chat\Activity;
use App\Chat\Database;
use App\Helpers\VpnGuard;
use App\Helpers\DemoGuard;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\ServerBandwidth;
use App\Helpers\IpAddressMatcher;
use App\Telemetry\UmamiTelemetry;
use App\Mail\MailTemplateRenderer;
use App\CloudFlare\CloudFlareRealIP;
use App\Telemetry\UmamiTelemetryState;
use App\Plugins\Events\Events\SettingsEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\VpnDetection\Ip2ProxyDatabaseService;
use App\Services\VpnDetection\Ip2ProxyDatabaseUpdater;

#[OA\Schema(
    schema: 'Setting',
    type: 'object',
    properties: [
        new OA\Property(
            property: 'name',
            type: 'string',
            description: 'Setting name/key',
        ),
        new OA\Property(
            property: 'value',
            type: 'string',
            description: 'Current setting value',
        ),
        new OA\Property(
            property: 'description',
            type: 'string',
            description: 'Setting description',
        ),
        new OA\Property(
            property: 'type',
            type: 'string',
            description: 'Setting input type',
            enum: ['text', 'select', 'number', 'textarea'],
        ),
        new OA\Property(
            property: 'required',
            type: 'boolean',
            description: 'Whether the setting is required',
        ),
        new OA\Property(
            property: 'placeholder',
            type: 'string',
            description: 'Placeholder text for the input',
        ),
        new OA\Property(
            property: 'validation',
            type: 'string',
            description: 'Validation rules',
        ),
        new OA\Property(
            property: 'options',
            type: 'array',
            items: new OA\Items(type: 'string'),
            description: 'Available options for select fields',
        ),
        new OA\Property(
            property: 'category',
            type: 'string',
            description: 'Setting category',
            enum: ['app', 'security', 'email', 'other'],
        ),
    ],
),]
#[OA\Schema(
    schema: 'SettingCategory',
    type: 'object',
    properties: [
        new OA\Property(
            property: 'id',
            type: 'string',
            description: 'Category ID',
        ),
        new OA\Property(
            property: 'name',
            type: 'string',
            description: 'Category name',
        ),
        new OA\Property(
            property: 'description',
            type: 'string',
            description: 'Category description',
        ),
        new OA\Property(
            property: 'icon',
            type: 'string',
            description: 'Category icon',
        ),
        new OA\Property(
            property: 'settings_count',
            type: 'integer',
            description: 'Number of settings in this category',
        ),
    ],
),]
#[OA\Schema(
    schema: 'SettingsUpdate',
    type: 'object',
    additionalProperties: new OA\AdditionalProperties(type: 'string'),
    description: 'Key-value pairs of settings to update',
),]
#[OA\Schema(
    schema: 'OrganizedSettings',
    type: 'object',
    additionalProperties: new OA\AdditionalProperties(
        type: 'object',
        properties: [
            new OA\Property(
                property: 'category',
                type: 'object',
                description: 'Category information',
            ),
            new OA\Property(
                property: 'settings',
                type: 'object',
                additionalProperties: new OA\AdditionalProperties(
                    ref: '#/components/schemas/Setting',
                ),
                description: 'Settings in this category',
            ),
        ],
    ),
    description: 'Settings organized by category',
),]
class SettingsController
{
    /** Whole-number bandwidth settings and their allowed range. */
    private const SERVER_BANDWIDTH_RANGES = [
        ConfigInterface::SERVER_BANDWIDTH_QUOTA_GB => [0, ServerBandwidth::MAX_QUOTA_GB],
        ConfigInterface::SERVER_BANDWIDTH_THROTTLE_MBIT => [1, ServerBandwidth::MAX_MBIT],
        ConfigInterface::SERVER_BANDWIDTH_RATE_LIMIT_MBIT => [0, ServerBandwidth::MAX_MBIT],
        ConfigInterface::SERVER_BANDWIDTH_WARN_PERCENT => [0, 100],
    ];

    /** Settings whose value must be one of their declared options. */
    private const STRICT_OPTION_SETTINGS = [
        ConfigInterface::VPN_DETECTION_ENABLED,
        ConfigInterface::VPN_DETECTION_PROVIDER,
        ConfigInterface::VPN_DETECTION_IP2PROXY_DOWNLOAD,
        ConfigInterface::VPN_DETECTION_SCOPE,
        ConfigInterface::MODULE_GAME_ENABLED,
        ConfigInterface::SERVER_AUTO_NODE_ENABLED,
        ConfigInterface::SERVER_AUTO_NODE_DEFAULT,
        ConfigInterface::MODULE_WEB_ENABLED,
        ConfigInterface::WEB_ALLOW_WEBPLATE_CHANGE,
        ConfigInterface::WEB_ALLOW_STARTUP_CHANGE,
        ConfigInterface::MODULE_VDS_ENABLED,
        ConfigInterface::PTERODACTYL_IMPORTER_VISIBILITY,
        ConfigInterface::VNC_PROXY_VIA_PANEL,
        ConfigInterface::VNC_USE_PVE_REDIRECT,
        ConfigInterface::VDS_GRAPHS_ENABLED,
        ConfigInterface::VDS_GRAPHS_MAX_TIMEFRAME,
        ConfigInterface::VDS_CONSOLE_PASTE_ENABLED,
        ConfigInterface::VDS_CONSOLE_SCREENSHOT_ENABLED,
        ConfigInterface::VDS_CTRL_ALT_DEL_ENABLED,
        ConfigInterface::VDS_ISO_MODE,
        ConfigInterface::VDS_ISO_LIBRARY_ONLY,
        ConfigInterface::VDS_ISO_USER_UPLOAD_ENABLED,
        ConfigInterface::VDS_ISO_USER_URL_ENABLED,
        ConfigInterface::VDS_ISO_USER_REQUIRE_APPROVAL,
        ConfigInterface::VDS_RESCUE_ENABLED,
        ConfigInterface::VDS_SNAPSHOTS_ENABLED,
        ConfigInterface::VDS_SNAPSHOTS_INCLUDE_RAM,
        ConfigInterface::VDS_MONITOR_ENABLED,
        ConfigInterface::VDS_NOTIFY_DOWN_ENABLED,
        ConfigInterface::VDS_NOTIFY_HIGH_CPU_ENABLED,
        ConfigInterface::VDS_NOTIFY_BACKUP_FAILED_ENABLED,
        ConfigInterface::VDS_FIREWALL_ENABLED,
        ConfigInterface::VDS_FIREWALL_ALLOW_POLICY,
        ConfigInterface::VDS_SCHEDULES_ENABLED,
        ConfigInterface::VDS_SCHEDULES_ALLOW_HOURLY,
        ConfigInterface::VDS_REAUTH_MODE,
        ConfigInterface::VDS_BANDWIDTH_ENABLED,
        ConfigInterface::VDS_BANDWIDTH_COUNT,
        ConfigInterface::VDS_BANDWIDTH_ACTION,
        ConfigInterface::SERVER_BANDWIDTH_ENABLED,
        ConfigInterface::SERVER_BANDWIDTH_PERIOD,
        ConfigInterface::SERVER_BANDWIDTH_COUNT,
        ConfigInterface::SERVER_BANDWIDTH_ACTION,
        ConfigInterface::VDS_SUSPEND_SHOW_REASON,
        ConfigInterface::VDS_EXPIRY_STOP_VM,
        ConfigInterface::VDS_PLACEMENT_STRATEGY,
        ConfigInterface::VDS_MIGRATION_ENABLED,
    ];

    private $app;
    private $settings;
    private $sensitiveSettings = [
        ConfigInterface::SMTP_PASS,
        ConfigInterface::MAIL_API_KEY,
        ConfigInterface::TURNSTILE_KEY_PRIV,
        ConfigInterface::CHATBOT_GOOGLE_AI_API_KEY,
        ConfigInterface::CHATBOT_OPENROUTER_API_KEY,
        ConfigInterface::CHATBOT_OPENAI_API_KEY,
        ConfigInterface::CHATBOT_GROK_API_KEY,
        ConfigInterface::CHATBOT_PERPLEXITY_API_KEY,
        ConfigInterface::DISCORD_OAUTH_CLIENT_SECRET,
        ConfigInterface::SSO_GOOGLE_CLIENT_SECRET,
        ConfigInterface::SSO_GITHUB_CLIENT_SECRET,
        ConfigInterface::HCAPTCHA_SECRET_KEY,
        ConfigInterface::RECAPTCHA_SECRET_KEY,
        ConfigInterface::FRIENDLY_CAPTCHA_SECRET_KEY,
        ConfigInterface::ABUSEIPDB_API_KEY,
        ConfigInterface::VPN_DETECTION_API_KEY,
        ConfigInterface::VPN_DETECTION_VPNDETECTION_API_KEY,
        ConfigInterface::VPN_DETECTION_IP2LOCATION_API_KEY,
        ConfigInterface::VPN_DETECTION_IP2PROXY_TOKEN,
        ConfigInterface::TEMP_FILES_API_TOKEN,
        ConfigInterface::APP_PWA_VAPID_PRIVATE,
        // Add other sensitive settings here
    ];

    private $settingsCategories = [
        'app' => [
            'name' => 'App',
            'description' => 'Some default settings for the application',
            'icon' => 'settings',
            'settings' => [
                ConfigInterface::APP_NAME,
                ConfigInterface::APP_URL,
                ConfigInterface::WINGS_REMOTE_URL,
                ConfigInterface::APP_LOGO_WHITE,
                ConfigInterface::APP_LOGO_DARK,
                ConfigInterface::APP_TIMEZONE,
                ConfigInterface::APP_SSO_REDIRECT_PATH,
                ConfigInterface::APP_SSO_TOKEN_LIFETIME_MINUTES,
                ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH,
                ConfigInterface::APP_BACKGROUND_IMAGE_URL,
                ConfigInterface::APP_BACKGROUND_LOCK,
                ConfigInterface::APP_SOURCE_CODE_URL,
                ConfigInterface::APP_LOCALE_DEFAULT,
                ConfigInterface::APP_LOCALE_LOCK,
                ConfigInterface::APP_SERVER_SPELL_BANNER_STYLE,
                ConfigInterface::APP_SERVER_SPELL_BANNER_BACKGROUND,
                ConfigInterface::APP_ACCENT_COLOR_DEFAULT,
                ConfigInterface::APP_ACCENT_COLOR_LOCK,
                ConfigInterface::APP_THEME_DEFAULT,
                ConfigInterface::APP_THEME_LOCK,
                ConfigInterface::APP_THEME_PACK_DEFAULT,
                ConfigInterface::APP_THEME_PACK_LOCK,
                ConfigInterface::APP_UI_PACK_DEFAULT,
                ConfigInterface::APP_UI_PACK_LOCK,
                ConfigInterface::APP_BACKGROUND_TYPE_DEFAULT,
                ConfigInterface::APP_BACKGROUND_TYPE_LOCK,
                ConfigInterface::APP_BACKDROP_BLUR_DEFAULT,
                ConfigInterface::APP_BACKDROP_BLUR_LOCK,
                ConfigInterface::APP_BACKDROP_DARKEN_DEFAULT,
                ConfigInterface::APP_BACKDROP_DARKEN_LOCK,
                ConfigInterface::APP_BACKGROUND_IMAGE_FIT_DEFAULT,
                ConfigInterface::APP_BACKGROUND_IMAGE_FIT_LOCK,
                ConfigInterface::TEMP_FILES_ENABLED,
                ConfigInterface::TEMP_FILES_API_TOKEN,
            ],
        ],
        'modules' => [
            'name' => 'Modules',
            'description' => 'Turn whole panel modules on or off. A disabled module disappears from sidebars, dashboard and search, and its API refuses requests.',
            'icon' => 'boxes',
            'settings' => [
                ConfigInterface::MODULE_GAME_ENABLED,
                ConfigInterface::MODULE_WEB_ENABLED,
                ConfigInterface::MODULE_VDS_ENABLED,
                ConfigInterface::PTERODACTYL_IMPORTER_VISIBILITY,
            ],
        ],
        'web' => [
            'name' => 'Web hosting',
            'description' => 'What users may change on their own WebSpaces',
            'icon' => 'globe',
            'settings' => [
                ConfigInterface::WEB_ALLOW_WEBPLATE_CHANGE,
                ConfigInterface::WEB_ALLOW_STARTUP_CHANGE,
            ],
        ],
        'vds' => [
            'name' => 'VDS',
            'description' => 'Virtual server (Proxmox) console, VNC, graphs, snapshots, rescue/ISO actions and monitoring notifications. Panel proxy needs async-runner and reverse-proxy /vnc-proxy* → :9100.',
            'icon' => 'server',
            'settings' => [
                ConfigInterface::VNC_PROXY_VIA_PANEL,
                ConfigInterface::VNC_USE_PVE_REDIRECT,
                ConfigInterface::VDS_GRAPHS_ENABLED,
                ConfigInterface::VDS_GRAPHS_MAX_TIMEFRAME,
                ConfigInterface::VDS_CONSOLE_PASTE_ENABLED,
                ConfigInterface::VDS_CONSOLE_PASTE_MAX_CHARS,
                ConfigInterface::VDS_CONSOLE_SCREENSHOT_ENABLED,
                ConfigInterface::VDS_CTRL_ALT_DEL_ENABLED,
                ConfigInterface::VDS_ISO_MODE,
                ConfigInterface::VDS_ISO_ALLOWED_ISOS,
                ConfigInterface::VDS_ISO_LIBRARY_ONLY,
                ConfigInterface::VDS_ISO_USER_UPLOAD_ENABLED,
                ConfigInterface::VDS_ISO_USER_URL_ENABLED,
                ConfigInterface::VDS_ISO_USER_MAX_SIZE_MB,
                ConfigInterface::VDS_ISO_USER_MAX_PER_USER,
                ConfigInterface::VDS_ISO_USER_URL_DOMAINS,
                ConfigInterface::VDS_ISO_USER_REQUIRE_APPROVAL,
                ConfigInterface::VDS_RESCUE_ENABLED,
                ConfigInterface::VDS_SNAPSHOTS_ENABLED,
                ConfigInterface::VDS_SNAPSHOTS_DEFAULT_LIMIT,
                ConfigInterface::VDS_SNAPSHOTS_INCLUDE_RAM,
                ConfigInterface::VDS_MONITOR_ENABLED,
                ConfigInterface::VDS_MONITOR_INTERVAL_MINUTES,
                ConfigInterface::VDS_NOTIFY_DOWN_ENABLED,
                ConfigInterface::VDS_NOTIFY_HIGH_CPU_ENABLED,
                ConfigInterface::VDS_HIGH_CPU_THRESHOLD,
                ConfigInterface::VDS_HIGH_CPU_DURATION_MINUTES,
                ConfigInterface::VDS_NOTIFY_BACKUP_FAILED_ENABLED,
                ConfigInterface::VDS_NOTIFY_COOLDOWN_HOURS,
                ConfigInterface::VDS_SUSPEND_SHOW_REASON,
                ConfigInterface::VDS_SUSPEND_MESSAGE,
                ConfigInterface::VDS_EXPIRY_WARN_DAYS,
                ConfigInterface::VDS_EXPIRY_STOP_VM,
                ConfigInterface::VDS_PLACEMENT_STRATEGY,
                ConfigInterface::VDS_PLACEMENT_OVERCOMMIT_PERCENT,
                ConfigInterface::VDS_MIGRATION_ENABLED,
                ConfigInterface::VDS_CONSOLE_BRAND_NAME,
                ConfigInterface::VDS_CONSOLE_BRAND_LOGO,
                ConfigInterface::VDS_REAUTH_MODE,
                ConfigInterface::VDS_REAUTH_ACTIONS,
                ConfigInterface::VDS_BANDWIDTH_ENABLED,
                ConfigInterface::VDS_BANDWIDTH_LIMIT_GB,
                ConfigInterface::VDS_BANDWIDTH_COUNT,
                ConfigInterface::VDS_BANDWIDTH_ACTION,
                ConfigInterface::VDS_BANDWIDTH_THROTTLE_MBIT,
                ConfigInterface::VDS_BANDWIDTH_WARN_PERCENT,
                ConfigInterface::VDS_FIREWALL_ENABLED,
                ConfigInterface::VDS_FIREWALL_MAX_RULES,
                ConfigInterface::VDS_FIREWALL_ALLOW_POLICY,
                ConfigInterface::VDS_FIREWALL_PRESETS,
                ConfigInterface::VDS_SCHEDULES_ENABLED,
                ConfigInterface::VDS_SCHEDULES_MAX_PER_VDS,
                ConfigInterface::VDS_SCHEDULES_ACTIONS,
                ConfigInterface::VDS_SCHEDULES_ALLOW_HOURLY,
                ConfigInterface::VDS_SCHEDULES_MAX_KEEP,
            ],
        ],
        'links' => [
            'name' => 'Links',
            'description' => 'Public links shown across the panel footer (support, social media, legal)',
            'icon' => 'link',
            'settings' => [
                ConfigInterface::APP_SUPPORT_URL,
                ConfigInterface::WEBSITE_URL,
                ConfigInterface::DISCORD_URL,
                ConfigInterface::LINKEDIN_URL,
                ConfigInterface::TELEGRAM_URL,
                ConfigInterface::TIKTOK_URL,
                ConfigInterface::TWITTER_URL,
                ConfigInterface::WHATSAPP_URL,
                ConfigInterface::YOUTUBE_URL,
                ConfigInterface::STATUS_PAGE_URL,
                ConfigInterface::LEGAL_TOS,
                ConfigInterface::LEGAL_PRIVACY,
            ],
        ],
        'auth_page' => [
            'name' => 'Auth Page',
            'description' => 'Customize the login and register experience, marketing panel, QR sign-in, and method layout',
            'icon' => 'lock',
            'settings' => [
                ConfigInterface::AUTH_SHELL_TAGLINE,
                ConfigInterface::AUTH_ASIDE_TITLE,
                ConfigInterface::AUTH_LOGIN_HEADLINE,
                ConfigInterface::AUTH_LOGIN_SUBHEADLINE,
                ConfigInterface::AUTH_REGISTER_HEADLINE,
                ConfigInterface::AUTH_REGISTER_SUBHEADLINE,
                ConfigInterface::AUTH_SSO_HEADLINE,
                ConfigInterface::AUTH_SSO_SUBHEADLINE,
                ConfigInterface::AUTH_SHOW_MARKETING_PANEL,
                ConfigInterface::AUTH_ASIDE_IMAGE_URL,
                ConfigInterface::AUTH_TEMPLATE,
                ConfigInterface::AUTH_VISUAL_PRESET,
                ConfigInterface::AUTH_SHOW_QR_LOGIN,
                ConfigInterface::AUTH_FORM_DENSITY,
                ConfigInterface::AUTH_SECONDARY_LAYOUT,
                ConfigInterface::AUTH_SHOW_THEME_CUSTOMIZER,
                ConfigInterface::AUTH_FOOTER_STYLE,
                ConfigInterface::LOGIN_DEFAULT_METHOD,
                ConfigInterface::LOGIN_METHODS_ORDER,
                ConfigInterface::LOGIN_HIDDEN_METHODS,
                ConfigInterface::OIDC_ALLOW_UNVERIFIED_ID_TOKEN,
            ],
        ],
        'telemetry' => [
            'name' => 'Telemetry',
            'description' => 'Enable or disable installation reports, browser analytics, heatmaps, and session recordings to FeatherPanel.',
            'icon' => 'activity',
            'settings' => [ConfigInterface::TELEMETRY],
        ],
        'security' => [
            'name' => 'Security',
            'description' => 'Security and authentication settings',
            'icon' => 'shield',
            'settings' => [
                ConfigInterface::EMAIL_LOGIN_ENABLED,
                ConfigInterface::CAPTCHA_PROVIDER,
                ConfigInterface::TURNSTILE_ENABLED,
                ConfigInterface::TURNSTILE_KEY_PUB,
                ConfigInterface::TURNSTILE_KEY_PRIV,
                ConfigInterface::HCAPTCHA_SITE_KEY,
                ConfigInterface::HCAPTCHA_SECRET_KEY,
                ConfigInterface::RECAPTCHA_SITE_KEY,
                ConfigInterface::RECAPTCHA_SECRET_KEY,
                ConfigInterface::RECAPTCHA_VERSION,
                ConfigInterface::RECAPTCHA_V3_MIN_SCORE,
                ConfigInterface::RECAPTCHA_V3_ACTION,
                ConfigInterface::FRIENDLY_CAPTCHA_SITE_KEY,
                ConfigInterface::FRIENDLY_CAPTCHA_SECRET_KEY,
                ConfigInterface::REGISTRATION_ENABLED,

                ConfigInterface::REGISTRATION_REQUIRE_EMAIL_VERIFICATION,
                ConfigInterface::REGISTRATION_DEVICE_LIMIT_ENABLED,
                ConfigInterface::REGISTRATION_DEVICE_MAX_ACCOUNTS,
                ConfigInterface::EMAIL_DOMAIN_BLOCKING_ENABLED,
                ConfigInterface::ABUSEIPDB_ENABLED,
                ConfigInterface::ABUSEIPDB_API_KEY,
                ConfigInterface::ABUSEIPDB_CHECK_ON_REGISTER,
                ConfigInterface::ABUSEIPDB_MIN_CONFIDENCE_SCORE,
                ConfigInterface::ABUSEIPDB_MAX_AGE_DAYS,
                ConfigInterface::ABUSEIPDB_REGISTER_ACTION,
                ConfigInterface::VPN_DETECTION_ENABLED,
                ConfigInterface::VPN_DETECTION_PROVIDER,
                ConfigInterface::VPN_DETECTION_API_KEY,
                ConfigInterface::VPN_DETECTION_VPNDETECTION_API_KEY,
                ConfigInterface::VPN_DETECTION_IP2LOCATION_API_KEY,
                ConfigInterface::VPN_DETECTION_IP2PROXY_DOWNLOAD,
                ConfigInterface::VPN_DETECTION_IP2PROXY_TOKEN,
                ConfigInterface::VPN_DETECTION_SCOPE,
                ConfigInterface::VPN_DETECTION_ALLOWED_IPS,
                ConfigInterface::REQUIRE_TWO_FA_ADMINS,
                ConfigInterface::AVATAR_PROVIDER,
                ConfigInterface::AVATAR_CUSTOM_URL,
                ConfigInterface::USER_ALLOW_AVATAR_CHANGE,
                ConfigInterface::USER_ALLOW_USERNAME_CHANGE,
                ConfigInterface::USER_ALLOW_EMAIL_CHANGE,
                ConfigInterface::USER_ALLOW_FIRST_NAME_CHANGE,
                ConfigInterface::USER_ALLOW_LAST_NAME_CHANGE,
                ConfigInterface::USER_ALLOW_API_KEYS_CREATE,
                ConfigInterface::USER_ALLOW_ACCOUNT_DELETION,
                ConfigInterface::USER_ACCOUNT_DELETION_MODE,
                ConfigInterface::USER_ACCOUNT_DELETION_DELAY_DAYS,
                ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_2FA,
                ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_EMAIL_OTP,
            ],
        ],
        'email' => [
            'name' => 'Email',
            'description' => 'Email configuration settings',
            'icon' => 'mail',
            'settings' => [
                ConfigInterface::SMTP_ENABLED,
                ConfigInterface::MAIL_PROVIDER_PRESET,
                ConfigInterface::MAIL_TRANSPORT,
                ConfigInterface::SMTP_FROM,
                ConfigInterface::SMTP_HOST,
                ConfigInterface::SMTP_PORT,
                ConfigInterface::SMTP_USER,
                ConfigInterface::SMTP_PASS,
                ConfigInterface::SMTP_ENCRYPTION,
                ConfigInterface::MAIL_API_KEY,
                ConfigInterface::MAIL_API_DOMAIN,
                ConfigInterface::MAIL_API_REGION,
            ],
        ],
        'status_page' => [
            'name' => 'Status Page',
            'description' => 'User-facing status page configuration',
            'icon' => 'activity',
            'settings' => [
                ConfigInterface::STATUS_PAGE_ENABLED,
                ConfigInterface::MAINTENANCE_MODE_ENABLED,
                ConfigInterface::MAINTENANCE_MODE_MESSAGE,
                ConfigInterface::STATUS_PAGE_PUBLIC_ENABLED,
                ConfigInterface::STATUS_PAGE_SHOW_NODE_STATUS,
                ConfigInterface::STATUS_PAGE_SHOW_LOAD_USAGE,
                ConfigInterface::STATUS_PAGE_SHOW_TOTAL_SERVERS,
                ConfigInterface::STATUS_PAGE_SHOW_INDIVIDUAL_NODES,
                ConfigInterface::STATUS_PAGE_ALLOW_IFRAME,
                ConfigInterface::STATUS_PAGE_SHOW_RAW_VALUES,
                ConfigInterface::STATUS_PAGE_SHOW_PLAYER_COUNT,
                ConfigInterface::STATUS_PAGE_SERVERS_VISIBLE_BY_DEFAULT,
                ConfigInterface::STATUS_PAGE_SHOW_WEB_NODES,
                ConfigInterface::STATUS_PAGE_SHOW_VDS_NODES,
                ConfigInterface::STATUS_PAGE_SHOW_INCIDENTS,
                ConfigInterface::STATUS_PAGE_SHOW_MAP,
            ],
        ],
        'knowledgebase' => [
            'name' => 'Knowledgebase',
            'description' => 'Knowledgebase and documentation settings',
            'icon' => 'book',
            'settings' => [
                ConfigInterface::KNOWLEDGEBASE_ENABLED,
                ConfigInterface::KNOWLEDGEBASE_PUBLIC_ENABLED,
                ConfigInterface::KNOWLEDGEBASE_SHOW_CATEGORIES,
                ConfigInterface::KNOWLEDGEBASE_SHOW_ARTICLES,
                ConfigInterface::KNOWLEDGEBASE_SHOW_ATTACHMENTS,
                ConfigInterface::KNOWLEDGEBASE_SHOW_TAGS,
            ],
        ],
        'oauth' => [
            'name' => 'OAuth',
            'description' => 'Discord, Google and GitHub sign-in, plus shared SSO rules. For OIDC/SSO use Admin → OIDC / SSO Providers.',
            'icon' => 'shield',
            'settings' => [
                ConfigInterface::DISCORD_OAUTH_ENABLED,
                ConfigInterface::DISCORD_OAUTH_CLIENT_ID,
                ConfigInterface::DISCORD_OAUTH_CLIENT_SECRET,
                ConfigInterface::SSO_GOOGLE_ENABLED,
                ConfigInterface::SSO_GOOGLE_CLIENT_ID,
                ConfigInterface::SSO_GOOGLE_CLIENT_SECRET,
                ConfigInterface::SSO_GITHUB_ENABLED,
                ConfigInterface::SSO_GITHUB_CLIENT_ID,
                ConfigInterface::SSO_GITHUB_CLIENT_SECRET,
                ConfigInterface::SSO_ALLOWED_EMAIL_DOMAINS,
                ConfigInterface::SSO_ALLOW_REGISTRATION,
                ConfigInterface::SSO_AUTO_LINK_VERIFIED_EMAIL,
            ],
        ],
        'servers' => [
            'name' => 'Servers',
            'description' => 'Servers configuration settings',
            'icon' => 'server',
            'settings' => [
                ConfigInterface::SERVER_ALLOW_EGG_CHANGE,
                ConfigInterface::SERVER_ALLOW_STARTUP_CHANGE,
                ConfigInterface::SERVER_ALLOW_CUSTOM_DOCKER_IMAGE,
                ConfigInterface::SERVER_ALLOW_SUBUSERS,
                ConfigInterface::SERVER_ALLOW_SCHEDULES,
                ConfigInterface::SERVER_LIFECYCLE_HOOKS_ENABLED,
                ConfigInterface::SERVER_LIFECYCLE_HOOKS_CONTAINER_SHELL_ENABLED,
                ConfigInterface::SERVER_RUN_SCRIPT_ENABLED,
                ConfigInterface::SERVER_BACKUP_RETENTION_MODE,
                ConfigInterface::SERVER_ALLOW_USER_BACKUP_POLICY_EDIT,
                ConfigInterface::SERVER_ALLOW_ALLOCATION_SELECT,
                ConfigInterface::SERVER_AUTO_NODE_ENABLED,
                ConfigInterface::SERVER_AUTO_NODE_DEFAULT,
                ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE,
                ConfigInterface::SERVER_ALLOW_USER_MADE_FIREWALL,
                ConfigInterface::SERVER_ALLOW_USER_MADE_PROXY,
                ConfigInterface::SERVER_PROXY_MAX_PER_SERVER,
                ConfigInterface::SERVER_UPLOAD_CHUNK_SIZE_MB,
                ConfigInterface::SERVER_ALLOW_CROSS_REALM_SPELL_CHANGE,
                ConfigInterface::SERVER_ALLOW_USER_SERVER_DELETION,
                ConfigInterface::SERVER_ALLOW_USER_MADE_IMPORT,
                ConfigInterface::SERVER_ALLOW_USER_MADE_FASTDL,
                ConfigInterface::SERVER_ALLOW_USER_MADE_SUBDOMAINS,
                ConfigInterface::SERVER_REQUIRE_SUBDOMAIN,
                ConfigInterface::SERVER_AUTO_START_ON_NODE_RECONNECT,
                ConfigInterface::SERVER_AUTO_START_STAGGER_SECONDS,
                ConfigInterface::SERVER_AUTO_START_INITIAL_DELAY_SECONDS,
                ConfigInterface::SERVER_ALLOW_USER_AUTO_START,
                ConfigInterface::SERVER_HIDE_IPS,
                ConfigInterface::NODE_VIEWER_ENABLED,
                ConfigInterface::NODE_DAEMON_HEALTH_ENABLED,
                ConfigInterface::NODE_DIAGNOSTICS_ENABLED,
                ConfigInterface::NODE_SYSTEM_LOGS_ENABLED,
                ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED,
                ConfigInterface::SERVER_FILE_HISTORY_ENABLED,
                ConfigInterface::SERVER_FILE_COLLABORATION_ENABLED,
                ConfigInterface::USER_NODE_VIEWER_ENABLED,
                ConfigInterface::SERVER_COMMAND_SNIPPETS_ENABLED,
                ConfigInterface::SERVER_CRASH_HISTORY_ENABLED,
                ConfigInterface::TEAMS_ENABLED,
                ConfigInterface::SERVER_GROUPS_ENABLED,
                ConfigInterface::FILE_TRASH_ENABLED,
                ConfigInterface::FILE_TRASH_MAX_SIZE_MB,
                ConfigInterface::FILE_TRASH_RETENTION_DAYS,
                ConfigInterface::SERVER_BANDWIDTH_ENABLED,
                ConfigInterface::SERVER_BANDWIDTH_QUOTA_GB,
                ConfigInterface::SERVER_BANDWIDTH_PERIOD,
                ConfigInterface::SERVER_BANDWIDTH_COUNT,
                ConfigInterface::SERVER_BANDWIDTH_ACTION,
                ConfigInterface::SERVER_BANDWIDTH_THROTTLE_MBIT,
                ConfigInterface::SERVER_BANDWIDTH_RATE_LIMIT_MBIT,
                ConfigInterface::SERVER_BANDWIDTH_WARN_PERCENT,
            ],
        ],
        'chatbot' => [
            'name' => 'Chatbot',
            'description' => 'AI chatbot configuration settings',
            'icon' => 'bot',
            'settings' => [
                ConfigInterface::CHATBOT_ENABLED,
                ConfigInterface::CHATBOT_EDITOR_HELPER_ENABLED,
                ConfigInterface::CHATBOT_AI_PROVIDER,
                ConfigInterface::CHATBOT_TEMPERATURE,
                ConfigInterface::CHATBOT_MAX_TOKENS,
                ConfigInterface::CHATBOT_MAX_HISTORY,
                ConfigInterface::CHATBOT_SYSTEM_PROMPT,
                ConfigInterface::CHATBOT_USER_PROMPT,
                ConfigInterface::CHATBOT_GOOGLE_AI_API_KEY,
                ConfigInterface::CHATBOT_GOOGLE_AI_MODEL,
                ConfigInterface::CHATBOT_OPENROUTER_API_KEY,
                ConfigInterface::CHATBOT_OPENROUTER_MODEL,
                ConfigInterface::CHATBOT_OPENAI_API_KEY,
                ConfigInterface::CHATBOT_OPENAI_MODEL,
                ConfigInterface::CHATBOT_OPENAI_BASE_URL,
                ConfigInterface::CHATBOT_OLLAMA_BASE_URL,
                ConfigInterface::CHATBOT_OLLAMA_MODEL,
                ConfigInterface::CHATBOT_GROK_API_KEY,
                ConfigInterface::CHATBOT_GROK_MODEL,
                ConfigInterface::CHATBOT_PERPLEXITY_API_KEY,
                ConfigInterface::CHATBOT_PERPLEXITY_MODEL,
                ConfigInterface::CHATBOT_PERPLEXITY_BASE_URL,
            ],
        ],
        'ticket_system' => [
            'name' => 'Ticket System',
            'description' => 'Ticket system configuration settings',
            'icon' => 'ticket',
            'settings' => [
                ConfigInterface::TICKET_SYSTEM_ENABLED,
                ConfigInterface::TICKET_SYSTEM_ALLOW_ATTACHMENTS,
                ConfigInterface::TICKET_SYSTEM_MAX_OPEN_TICKETS,
            ],
        ],
        'seo' => [
            'name' => 'SEO',
            'description' => 'Search Engine Optimization settings',
            'icon' => 'search',
            'settings' => [
                ConfigInterface::APP_SEO_TITLE,
                ConfigInterface::APP_SEO_DESCRIPTION,
                ConfigInterface::APP_SEO_KEYWORDS,
                ConfigInterface::APP_SEO_INDEXING,
            ],
        ],
        'pwa' => [
            'name' => 'PWA',
            'description' => 'Progressive Web App settings',
            'icon' => 'smartphone',
            'settings' => [
                ConfigInterface::APP_PWA_ENABLED,
                ConfigInterface::APP_PWA_SHORT_NAME,
                ConfigInterface::APP_PWA_DESCRIPTION,
                ConfigInterface::APP_PWA_THEME_COLOR,
                ConfigInterface::APP_PWA_BG_COLOR,
                ConfigInterface::APP_PWA_PUSH_ENABLED,
                ConfigInterface::APP_PWA_VAPID_SUBJECT,
                ConfigInterface::APP_PWA_VAPID_PUBLIC,
            ],
        ],
        'other' => [
            'name' => 'Other',
            'description' => 'Other configuration settings',
            'icon' => 'settings',
            'settings' => [
                ConfigInterface::APP_DEVELOPER_MODE,
                ConfigInterface::CUSTOM_JS,
                ConfigInterface::CUSTOM_CSS,
                ConfigInterface::CACHE_DRIVER,
            ],
        ],
    ];

    public function __construct()
    {
        $this->app = App::getInstance(true);
        $this->settingsCategories[\App\Services\Storage\StorageSettings::CATEGORY] = \App\Services\Storage\StorageSettings::category();
        $this->sensitiveSettings = array_merge($this->sensitiveSettings, \App\Services\Storage\StorageSettings::SENSITIVE);
        $this->settings = [
            ConfigInterface::MODULE_GAME_ENABLED => [
                'name' => ConfigInterface::MODULE_GAME_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::MODULE_GAME_ENABLED,
                        'true',
                    ),
                'description' => 'Game servers module (Wings nodes, servers, spells and realms)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'modules',
            ],
            ConfigInterface::MODULE_WEB_ENABLED => [
                'name' => ConfigInterface::MODULE_WEB_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::MODULE_WEB_ENABLED,
                        'true',
                    ),
                'description' => 'Web hosting module (WebSpaces, web nodes, mail and DNS hosts)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'modules',
            ],
            ConfigInterface::MODULE_VDS_ENABLED => [
                'name' => ConfigInterface::MODULE_VDS_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::MODULE_VDS_ENABLED,
                        'true',
                    ),
                'description' => 'VDS module (virtual servers on Proxmox)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'modules',
            ],
            ConfigInterface::VNC_PROXY_VIA_PANEL => [
                'name' => ConfigInterface::VNC_PROXY_VIA_PANEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::VNC_PROXY_VIA_PANEL,
                        'false',
                    ),
                'description' => 'Proxy VNC through the panel (wss://panel/vnc-proxy/{token}). Requires async-runner and reverse-proxy forwarding /vnc-proxy* to it. Hides Proxmox from the browser.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VNC_USE_PVE_REDIRECT => [
                'name' => ConfigInterface::VNC_USE_PVE_REDIRECT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::VNC_USE_PVE_REDIRECT,
                        'false',
                    ),
                'description' => 'Open Proxmox noVNC in a new tab (creates a short-lived PVE console user). Takes priority over the panel VNC proxy when enabled.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_GRAPHS_ENABLED => [
                'name' => ConfigInterface::VDS_GRAPHS_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_GRAPHS_ENABLED, 'true'),
                'description' => 'Show resource history graphs (Proxmox RRD data) on the VDS console.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_GRAPHS_MAX_TIMEFRAME => [
                'name' => ConfigInterface::VDS_GRAPHS_MAX_TIMEFRAME,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_GRAPHS_MAX_TIMEFRAME, 'week'),
                'description' => 'Longest time range users can pick in the VDS resource graphs.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'week',
                'validation' => 'required|string|in:hour,day,week,month,year',
                'options' => ['hour', 'day', 'week', 'month', 'year'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_CONSOLE_PASTE_ENABLED => [
                'name' => ConfigInterface::VDS_CONSOLE_PASTE_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_CONSOLE_PASTE_ENABLED, 'true'),
                'description' => 'Allow typing text and pasting the clipboard into the VDS console (sent as key presses over VNC).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_CONSOLE_PASTE_MAX_CHARS => [
                'name' => ConfigInterface::VDS_CONSOLE_PASTE_MAX_CHARS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_CONSOLE_PASTE_MAX_CHARS, '2000'),
                'description' => 'Maximum number of characters a single paste may send to the VDS console.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '2000',
                'validation' => 'required|integer|min:1|max:20000',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_CONSOLE_SCREENSHOT_ENABLED => [
                'name' => ConfigInterface::VDS_CONSOLE_SCREENSHOT_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_CONSOLE_SCREENSHOT_ENABLED, 'true'),
                'description' => 'Show the screenshot button on the VDS console (captured in the browser as PNG).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_CTRL_ALT_DEL_ENABLED => [
                'name' => ConfigInterface::VDS_CTRL_ALT_DEL_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_CTRL_ALT_DEL_ENABLED, 'true'),
                'description' => 'Allow sending Ctrl+Alt+Del from the VDS console actions menu.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_MODE => [
                'name' => ConfigInterface::VDS_ISO_MODE,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_MODE, 'provider'),
                'description' => 'Who can supply ISOs for VDS users: provider = only ISOs from the admin library / allowed storages, provider_user = users may also upload or download their own ISOs, disabled = no ISO mounting for users. Can be overridden per VDS.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'provider',
                'validation' => 'required|string|in:provider,provider_user,disabled',
                'options' => ['provider', 'provider_user', 'disabled'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_ALLOWED_STORAGES => [
                'name' => ConfigInterface::VDS_ISO_ALLOWED_STORAGES,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_ALLOWED_STORAGES, ''),
                'description' => 'Comma separated Proxmox storages users may pick ISOs from. Empty = every storage with ISO content.',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:1024',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_ALLOWED_ISOS => [
                'name' => ConfigInterface::VDS_ISO_ALLOWED_ISOS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_ALLOWED_ISOS, ''),
                'description' => 'Comma or newline separated ISO file names or volids (wildcards * allowed) users may mount. Empty = all ISOs on the allowed storages.',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:8192',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_FIREWALL_ENABLED => [
                'name' => ConfigInterface::VDS_FIREWALL_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_FIREWALL_ENABLED, 'false'),
                'description' => 'Let VDS users manage their own Proxmox VM firewall (rules, presets, inbound policy). Requires the Proxmox datacenter firewall to be enabled. Off by default.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_FIREWALL_MAX_RULES => [
                'name' => ConfigInterface::VDS_FIREWALL_MAX_RULES,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_FIREWALL_MAX_RULES, '50'),
                'description' => 'Maximum firewall rules per VDS.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '50',
                'validation' => 'required|integer|min:1|max:500',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_FIREWALL_ALLOW_POLICY => [
                'name' => ConfigInterface::VDS_FIREWALL_ALLOW_POLICY,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_FIREWALL_ALLOW_POLICY, 'true'),
                'description' => 'Allow users to change the default inbound policy (ACCEPT / DROP / REJECT) of their VDS firewall.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_FIREWALL_PRESETS => [
                'name' => ConfigInterface::VDS_FIREWALL_PRESETS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_FIREWALL_PRESETS, 'ssh,web,rdp,mail,dns,ping'),
                'description' => 'Comma separated rule presets offered to users: ssh, web, rdp, mail, dns, ping, ftp, mysql, minecraft. Empty = no presets.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'ssh,web,rdp,mail,dns,ping',
                'validation' => 'nullable|string|max:500',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SCHEDULES_ENABLED => [
                'name' => ConfigInterface::VDS_SCHEDULES_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SCHEDULES_ENABLED, 'true'),
                'description' => 'Let VDS users create scheduled tasks (auto reboot, auto snapshot with rotation) executed by the panel cron.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SCHEDULES_MAX_PER_VDS => [
                'name' => ConfigInterface::VDS_SCHEDULES_MAX_PER_VDS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SCHEDULES_MAX_PER_VDS, '5'),
                'description' => 'Maximum scheduled tasks per VDS.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '5',
                'validation' => 'required|integer|min:0|max:50',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SCHEDULES_ACTIONS => [
                'name' => ConfigInterface::VDS_SCHEDULES_ACTIONS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SCHEDULES_ACTIONS, 'reboot,snapshot'),
                'description' => 'Comma separated schedule actions users may pick: reboot, snapshot.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'reboot,snapshot',
                'validation' => 'nullable|string|max:200',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SCHEDULES_ALLOW_HOURLY => [
                'name' => ConfigInterface::VDS_SCHEDULES_ALLOW_HOURLY,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SCHEDULES_ALLOW_HOURLY, 'false'),
                'description' => 'Allow hourly schedules (otherwise only daily and weekly).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SCHEDULES_MAX_KEEP => [
                'name' => ConfigInterface::VDS_SCHEDULES_MAX_KEEP,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SCHEDULES_MAX_KEEP, '5'),
                'description' => 'Maximum automatic snapshots a snapshot schedule may keep (still limited by the VDS snapshot limit).',
                'type' => 'number',
                'required' => true,
                'placeholder' => '5',
                'validation' => 'required|integer|min:1|max:50',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_REAUTH_MODE => [
                'name' => ConfigInterface::VDS_REAUTH_MODE,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_REAUTH_MODE, 'off'),
                'description' => 'Ask users to re-confirm dangerous VDS actions: off, password = account password, 2fa_or_password = 2FA code when the user has 2FA enabled, otherwise the password.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'off',
                'validation' => 'required|string|in:off,password,2fa_or_password',
                'options' => ['off', 'password', '2fa_or_password'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_REAUTH_ACTIONS => [
                'name' => ConfigInterface::VDS_REAUTH_ACTIONS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_REAUTH_ACTIONS, 'reinstall,rollback,restore'),
                'description' => 'Comma separated actions that need re-confirmation: reinstall, rollback (snapshot), restore (backup), firewall_policy.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'reinstall,rollback,restore',
                'validation' => 'nullable|string|max:200',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::SERVER_BANDWIDTH_ENABLED => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_ENABLED, 'true'),
                'description' => 'Collect the daily network traffic of game servers from FeatherWings (every 15 minutes) and show it to admins and server owners. Quotas and speed limits below are sent to Wings either way; nodes need a FeatherWings version with bandwidth support.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BANDWIDTH_QUOTA_GB => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_QUOTA_GB,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_QUOTA_GB, '0'),
                'description' => 'Default transfer quota per server and period in GB. 0 = unlimited. Can be overridden per server.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '0',
                'validation' => 'required|integer|min:0|max:10000000',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BANDWIDTH_PERIOD => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_PERIOD,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_PERIOD, 'month'),
                'description' => 'Quota period: calendar month or day (both in UTC). The quota resets when the next period starts.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'month',
                'validation' => 'required|string|in:month,day',
                'options' => ['month', 'day'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BANDWIDTH_COUNT => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_COUNT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_COUNT, 'both'),
                'description' => 'Which traffic counts towards the quota: both directions, outbound only (sent by the server) or inbound only.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'both',
                'validation' => 'required|string|in:both,out,in',
                'options' => ['both', 'out', 'in'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BANDWIDTH_ACTION => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_ACTION,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_ACTION, 'notify'),
                'description' => 'What happens when a server uses up its quota: notify the owner, throttle it to the speed below, or stop it (it cannot start again until the next period). Throttle and stop end automatically when the next period starts.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'notify',
                'validation' => 'required|string|in:notify,throttle,stop',
                'options' => ['notify', 'throttle', 'stop'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BANDWIDTH_THROTTLE_MBIT => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_THROTTLE_MBIT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_THROTTLE_MBIT, '10'),
                'description' => 'Network speed (Mbit/s, each direction) applied by the throttle action. Needs tc, ip and nsenter on the node.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '10',
                'validation' => 'required|integer|min:1|max:100000',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BANDWIDTH_RATE_LIMIT_MBIT => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_RATE_LIMIT_MBIT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_RATE_LIMIT_MBIT, '0'),
                'description' => 'Default permanent speed limit per server in Mbit/s, each direction. 0 = none. Can be overridden per server. Needs tc, ip and nsenter on the node.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '0',
                'validation' => 'required|integer|min:0|max:100000',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BANDWIDTH_WARN_PERCENT => [
                'name' => ConfigInterface::SERVER_BANDWIDTH_WARN_PERCENT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_WARN_PERCENT, '80'),
                'description' => 'Notify the server owner when this percentage of the quota is used. 0 = no early warning.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '80',
                'validation' => 'required|integer|min:0|max:100',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::VDS_BANDWIDTH_ENABLED => [
                'name' => ConfigInterface::VDS_BANDWIDTH_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_BANDWIDTH_ENABLED, 'true'),
                'description' => 'Count monthly VDS traffic (sampled by the VDS monitor cron, which must be enabled).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_BANDWIDTH_LIMIT_GB => [
                'name' => ConfigInterface::VDS_BANDWIDTH_LIMIT_GB,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_BANDWIDTH_LIMIT_GB, '0'),
                'description' => 'Default monthly traffic limit per VDS in GB. 0 = unlimited. Can be overridden per VDS.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '0',
                'validation' => 'required|integer|min:0|max:10000000',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_BANDWIDTH_COUNT => [
                'name' => ConfigInterface::VDS_BANDWIDTH_COUNT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_BANDWIDTH_COUNT, 'both'),
                'description' => 'Which traffic counts towards the limit: both directions, outbound only or inbound only.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'both',
                'validation' => 'required|string|in:both,out,in',
                'options' => ['both', 'out', 'in'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_BANDWIDTH_ACTION => [
                'name' => ConfigInterface::VDS_BANDWIDTH_ACTION,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_BANDWIDTH_ACTION, 'notify'),
                'description' => 'What happens when a VDS exceeds its monthly limit: notify only, throttle the network interfaces, or suspend the VDS. Throttle/suspend are lifted automatically when the next month starts.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'notify',
                'validation' => 'required|string|in:notify,throttle,suspend',
                'options' => ['notify', 'throttle', 'suspend'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_BANDWIDTH_THROTTLE_MBIT => [
                'name' => ConfigInterface::VDS_BANDWIDTH_THROTTLE_MBIT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_BANDWIDTH_THROTTLE_MBIT, '10'),
                'description' => 'Network speed (Mbit/s) applied to every interface of a throttled VDS.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '10',
                'validation' => 'required|integer|min:1|max:100000',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_BANDWIDTH_WARN_PERCENT => [
                'name' => ConfigInterface::VDS_BANDWIDTH_WARN_PERCENT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_BANDWIDTH_WARN_PERCENT, '80'),
                'description' => 'Notify users when this percentage of the monthly limit is used. 0 = no early warning.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '80',
                'validation' => 'required|integer|min:0|max:100',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SUSPEND_SHOW_REASON => [
                'name' => ConfigInterface::VDS_SUSPEND_SHOW_REASON,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SUSPEND_SHOW_REASON, 'true'),
                'description' => 'Show the suspension reason to the VDS owner on the suspended screen.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SUSPEND_MESSAGE => [
                'name' => ConfigInterface::VDS_SUSPEND_MESSAGE,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SUSPEND_MESSAGE, ''),
                'description' => 'Custom message shown to users on a suspended VDS (e.g. how to contact billing). Empty = default text.',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:500',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_EXPIRY_WARN_DAYS => [
                'name' => ConfigInterface::VDS_EXPIRY_WARN_DAYS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_EXPIRY_WARN_DAYS, '3'),
                'description' => 'Notify the owner this many days before a VDS expires (0 = no warning).',
                'type' => 'number',
                'required' => true,
                'placeholder' => '3',
                'validation' => 'required|integer|min:0|max:60',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_EXPIRY_STOP_VM => [
                'name' => ConfigInterface::VDS_EXPIRY_STOP_VM,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_EXPIRY_STOP_VM, 'true'),
                'description' => 'Also power off a VDS when it is auto-suspended because it expired.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_PLACEMENT_STRATEGY => [
                'name' => ConfigInterface::VDS_PLACEMENT_STRATEGY,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_PLACEMENT_STRATEGY, 'most_free_memory'),
                'description' => 'How the recommended node for new VDS is picked in the node capacity overview and the create form.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'most_free_memory',
                'validation' => 'required|string|in:most_free_memory,most_free_disk,fewest_instances',
                'options' => ['most_free_memory', 'most_free_disk', 'fewest_instances'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_PLACEMENT_OVERCOMMIT_PERCENT => [
                'name' => ConfigInterface::VDS_PLACEMENT_OVERCOMMIT_PERCENT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_PLACEMENT_OVERCOMMIT_PERCENT, '100'),
                'description' => 'Memory that may be allocated per node, as a percentage of its physical RAM (100 = no overcommit). Full nodes are never recommended.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '100',
                'validation' => 'required|integer|min:50|max:1000',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_MIGRATION_ENABLED => [
                'name' => ConfigInterface::VDS_MIGRATION_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_MIGRATION_ENABLED, 'false'),
                'description' => 'Allow admins to live-migrate a VDS to another Proxmox node of the same cluster (needs shared or migratable storage).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_CONSOLE_BRAND_NAME => [
                'name' => ConfigInterface::VDS_CONSOLE_BRAND_NAME,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_CONSOLE_BRAND_NAME, ''),
                'description' => 'White-label name shown on the VDS console screen header. Empty = default.',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:64',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_CONSOLE_BRAND_LOGO => [
                'name' => ConfigInterface::VDS_CONSOLE_BRAND_LOGO,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_CONSOLE_BRAND_LOGO, ''),
                'description' => 'White-label logo URL (https) shown on the VDS console screen header. Empty = none.',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:500',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_LIBRARY_ONLY => [
                'name' => ConfigInterface::VDS_ISO_LIBRARY_ONLY,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_LIBRARY_ONLY, 'true'),
                'description' => 'Default on: only offer provider ISOs registered in Admin → VDS ISO library. Set to false to also list unregistered ISO files on the allowed storages (advanced).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_USER_STORAGE => [
                'name' => ConfigInterface::VDS_ISO_USER_STORAGE,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_USER_STORAGE, ''),
                'description' => 'Proxmox storage (must allow ISO content) that receives user uploaded / downloaded ISOs on the node of each VDS. Required for user ISOs.',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:64',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_USER_UPLOAD_ENABLED => [
                'name' => ConfigInterface::VDS_ISO_USER_UPLOAD_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_USER_UPLOAD_ENABLED, 'true'),
                'description' => 'Let users upload an ISO file from their computer (when the ISO mode allows user ISOs).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_USER_URL_ENABLED => [
                'name' => ConfigInterface::VDS_ISO_USER_URL_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_USER_URL_ENABLED, 'true'),
                'description' => 'Let users have Proxmox download an ISO from a URL (when the ISO mode allows user ISOs).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_USER_MAX_SIZE_MB => [
                'name' => ConfigInterface::VDS_ISO_USER_MAX_SIZE_MB,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_USER_MAX_SIZE_MB, '4096'),
                'description' => 'Maximum size of a user ISO in MB.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '4096',
                'validation' => 'required|integer|min:1|max:102400',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_USER_MAX_PER_USER => [
                'name' => ConfigInterface::VDS_ISO_USER_MAX_PER_USER,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_USER_MAX_PER_USER, '3'),
                'description' => 'Maximum number of ISOs a single user may keep (across all VDS).',
                'type' => 'number',
                'required' => true,
                'placeholder' => '3',
                'validation' => 'required|integer|min:0|max:100',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_USER_URL_DOMAINS => [
                'name' => ConfigInterface::VDS_ISO_USER_URL_DOMAINS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_USER_URL_DOMAINS, ''),
                'description' => 'Comma or newline separated domains users may download ISOs from (subdomains included, e.g. debian.org). Empty = any public host.',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:4096',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_ISO_USER_REQUIRE_APPROVAL => [
                'name' => ConfigInterface::VDS_ISO_USER_REQUIRE_APPROVAL,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_ISO_USER_REQUIRE_APPROVAL, 'false'),
                'description' => 'New user ISOs stay pending until an admin approves them in the VDS ISO library.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_RESCUE_ENABLED => [
                'name' => ConfigInterface::VDS_RESCUE_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_RESCUE_ENABLED, 'false'),
                'description' => 'Allow users to reboot their VDS into a rescue ISO from the console actions menu (QEMU only).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_RESCUE_ISO => [
                'name' => ConfigInterface::VDS_RESCUE_ISO,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_RESCUE_ISO, ''),
                'description' => 'Proxmox volid of the rescue ISO, e.g. local:iso/systemrescue.iso. Rescue mode stays hidden while empty.',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:512',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SNAPSHOTS_ENABLED => [
                'name' => ConfigInterface::VDS_SNAPSHOTS_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SNAPSHOTS_ENABLED, 'true'),
                'description' => 'Enable the VDS snapshots tab (Proxmox snapshots: list, create, rollback, delete).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SNAPSHOTS_DEFAULT_LIMIT => [
                'name' => ConfigInterface::VDS_SNAPSHOTS_DEFAULT_LIMIT,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SNAPSHOTS_DEFAULT_LIMIT, '3'),
                'description' => 'Default number of snapshots per VDS. Can be overridden per VDS in the admin instance editor. 0 disables creating snapshots.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '3',
                'validation' => 'required|integer|min:0|max:100',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_SNAPSHOTS_INCLUDE_RAM => [
                'name' => ConfigInterface::VDS_SNAPSHOTS_INCLUDE_RAM,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_SNAPSHOTS_INCLUDE_RAM, 'false'),
                'description' => 'Let users include the RAM state when creating a snapshot of a running QEMU VDS (uses more storage).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_MONITOR_ENABLED => [
                'name' => ConfigInterface::VDS_MONITOR_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_MONITOR_ENABLED, 'true'),
                'description' => 'Run the VDS monitor cron that powers the down, high CPU and backup failed notifications.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_MONITOR_INTERVAL_MINUTES => [
                'name' => ConfigInterface::VDS_MONITOR_INTERVAL_MINUTES,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_MONITOR_INTERVAL_MINUTES, '5'),
                'description' => 'How often (minutes) the VDS monitor checks Proxmox.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '5',
                'validation' => 'required|integer|min:1|max:60',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_NOTIFY_DOWN_ENABLED => [
                'name' => ConfigInterface::VDS_NOTIFY_DOWN_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_NOTIFY_DOWN_ENABLED, 'true'),
                'description' => 'Notify users when their VDS stops unexpectedly (not through a panel power action).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_NOTIFY_HIGH_CPU_ENABLED => [
                'name' => ConfigInterface::VDS_NOTIFY_HIGH_CPU_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_NOTIFY_HIGH_CPU_ENABLED, 'true'),
                'description' => 'Notify users when their VDS stays above the CPU threshold.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_HIGH_CPU_THRESHOLD => [
                'name' => ConfigInterface::VDS_HIGH_CPU_THRESHOLD,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_HIGH_CPU_THRESHOLD, '90'),
                'description' => 'CPU usage (percent of all vCPUs) that counts as high for VDS notifications.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '90',
                'validation' => 'required|integer|min:1|max:100',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_HIGH_CPU_DURATION_MINUTES => [
                'name' => ConfigInterface::VDS_HIGH_CPU_DURATION_MINUTES,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_HIGH_CPU_DURATION_MINUTES, '15'),
                'description' => 'How long (minutes) CPU must stay above the threshold before users are notified.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '15',
                'validation' => 'required|integer|min:1|max:1440',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_NOTIFY_BACKUP_FAILED_ENABLED => [
                'name' => ConfigInterface::VDS_NOTIFY_BACKUP_FAILED_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_NOTIFY_BACKUP_FAILED_ENABLED, 'true'),
                'description' => 'Notify users when a VDS backup fails.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'vds',
            ],
            ConfigInterface::VDS_NOTIFY_COOLDOWN_HOURS => [
                'name' => ConfigInterface::VDS_NOTIFY_COOLDOWN_HOURS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::VDS_NOTIFY_COOLDOWN_HOURS, '6'),
                'description' => 'Minimum hours between two notifications of the same kind for the same VDS and user.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '6',
                'validation' => 'required|integer|min:1|max:168',
                'options' => [],
                'category' => 'vds',
            ],
            ConfigInterface::PTERODACTYL_IMPORTER_VISIBILITY => [
                'name' => ConfigInterface::PTERODACTYL_IMPORTER_VISIBILITY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::PTERODACTYL_IMPORTER_VISIBILITY,
                        'auto',
                    ),
                'description' => 'When the Pterodactyl importer shows up in the admin sidebar and search',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'auto',
                'validation' => 'required|string|in:auto,always,hidden',
                'options' => ['auto', 'always', 'hidden'],
                'category' => 'modules',
            ],
            ConfigInterface::APP_NAME => [
                'name' => ConfigInterface::APP_NAME,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                'description' => 'The name of the application (shown in the sidebar and browser title)',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'FeatherPanel',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKGROUND_IMAGE_URL => [
                'name' => ConfigInterface::APP_BACKGROUND_IMAGE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_BACKGROUND_IMAGE_URL, ''),
                'description' => 'Default background image URL for all users (leave empty to use theme defaults)',
                'type' => 'image',
                'required' => false,
                'placeholder' => 'https://example.com/background.jpg',
                'validation' => 'string|max:2048',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKGROUND_LOCK => [
                'name' => ConfigInterface::APP_BACKGROUND_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_BACKGROUND_LOCK, 'false'),
                'description' => 'Force the configured background image URL for all users (disables per-user background overrides)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_SOURCE_CODE_URL => [
                'name' => ConfigInterface::APP_SOURCE_CODE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_SOURCE_CODE_URL, ''),
                'description' => 'Public URL of the source code this panel runs. FeatherPanel is AGPL-3.0: if you changed the code, link your own repository here so users can get your modified source. Leave empty to link the upstream FeatherPanel repository.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://github.com/MythicalLTD/FeatherPanel',
                'validation' => 'string|max:2048',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_LOCALE_DEFAULT => [
                'name' => ConfigInterface::APP_LOCALE_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_LOCALE_DEFAULT, 'en'),
                'description' => 'Default panel language for users who have not chosen one (must match an installed translation code, e.g. en, de, fr)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'en',
                'validation' => 'required|string|max:16',
                'options' => $this->getAvailableLocaleOptions(),
                'category' => 'app',
            ],
            ConfigInterface::APP_LOCALE_LOCK => [
                'name' => ConfigInterface::APP_LOCALE_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_LOCALE_LOCK, 'false'),
                'description' => 'Force the configured language for all users (disables per-user language selection)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_SERVER_SPELL_BANNER_STYLE => [
                'name' => ConfigInterface::APP_SERVER_SPELL_BANNER_STYLE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_SERVER_SPELL_BANNER_STYLE, 'off'),
                'description' => 'How spell/egg banners appear on the server console header: off, cover (side art), strip (top bar), or hero (image behind header controls)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'off',
                'validation' => 'required|string|max:32',
                'options' => ['off', 'cover', 'strip', 'hero'],
                'category' => 'app',
            ],
            ConfigInterface::APP_SERVER_SPELL_BANNER_BACKGROUND => [
                'name' => ConfigInterface::APP_SERVER_SPELL_BANNER_BACKGROUND,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_SERVER_SPELL_BANNER_BACKGROUND, 'off'),
                'description' => 'Use the spell/egg banner as the full panel background on server pages (same layer as the dashboard theme background): off, blend (soft over current theme), or replace (spell image instead of theme background)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'off',
                'validation' => 'required|string|max:32',
                'options' => ['off', 'blend', 'replace'],
                'category' => 'app',
            ],
            ConfigInterface::APP_LOGO_WHITE => [
                'name' => ConfigInterface::APP_LOGO_WHITE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_LOGO_WHITE,
                        'https://github.com/mythicalltd.png',
                    ),
                'description' => 'The logo of the application (sidebar & UI, light mode)',
                'type' => 'image',
                'required' => true,
                'placeholder' => 'https://github.com/mythicalltd.png',
                'validation' => 'required|string|max:2048',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::TELEMETRY => [
                'name' => ConfigInterface::TELEMETRY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TELEMETRY, 'true'),
                'description' => 'Send daily aggregate counts to Umami: resource totals, backup outcomes, scheduling, databases, shared access, API keys, SSH keys, mounts, tickets, mailboxes, and feature usage over the last 30 days. No installation identifiers or individual activity records are sent. Browser tracking, recordings, and external error reporting remain disabled. The collector receives the server connection IP. Disable to stop reports.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|in:true,false',
                'options' => ['true', 'false'],
                'category' => 'telemetry',
            ],
            ConfigInterface::APP_LOGO_DARK => [
                'name' => ConfigInterface::APP_LOGO_DARK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_LOGO_DARK,
                        'https://github.com/featherpanel-com.png',
                    ),
                'description' => 'The logo of the application (sidebar & UI, dark mode)',
                'type' => 'image',
                'required' => true,
                'placeholder' => 'https://github.com/featherpanel-com.png',
                'validation' => 'required|string|max:2048',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_URL => [
                'name' => ConfigInterface::APP_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_URL,
                        'https://featherpanel.mythical.systems',
                    ),
                'description' => 'The URL of the application',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'https://featherpanel.mythical.systems',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::WINGS_REMOTE_URL => [
                'name' => ConfigInterface::WINGS_REMOTE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::WINGS_REMOTE_URL, ''),
                'description' => 'Optional URL Wings uses for panel callbacks (SFTP auth, remote APIs). Set to a DNS-only (grey-cloud) hostname when Cloudflare Precursor Maximize Security or Under Attack Mode blocks daemon traffic to App URL. Leave empty to use App URL. Re-fetch each node config after changing.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://panel-origin.example.com',
                'validation' => 'nullable|string|max:255',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::TEMP_FILES_ENABLED => [
                'name' => ConfigInterface::TEMP_FILES_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TEMP_FILES_ENABLED, 'true'),
                'description' => 'Allow users to share server files via temp uploads (uploaded from Wings, not through the panel).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::TEMP_FILES_API_TOKEN => [
                'name' => ConfigInterface::TEMP_FILES_API_TOKEN,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TEMP_FILES_API_TOKEN, ''),
                'description' => 'Optional temp uploads API token (tf_…). Empty = anonymous uploads (15 GB max). With token = 30 GB max.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'tf_…',
                'validation' => 'nullable|string|max:255',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_SSO_REDIRECT_PATH => [
                'name' => ConfigInterface::APP_SSO_REDIRECT_PATH,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_SSO_REDIRECT_PATH, '/'),
                'description' => 'Path used by generated SSO login links after authentication (must start with /, e.g. /dashboard)',
                'type' => 'text',
                'required' => true,
                'placeholder' => '/dashboard',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_SSO_TOKEN_LIFETIME_MINUTES => [
                'name' => ConfigInterface::APP_SSO_TOKEN_LIFETIME_MINUTES,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_SSO_TOKEN_LIFETIME_MINUTES, '5'),
                'description' => 'Default lifetime in minutes for admin-generated SSO login tokens (1-1440)',
                'type' => 'number',
                'required' => true,
                'placeholder' => '5',
                'validation' => 'required|integer|min:1|max:1440',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH => [
                'name' => ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH,
                'value' => \App\Middleware\AuthMiddleware::normalizePublicKeyAuthMode($this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH, 'legacy')),
                'description' => 'Public key sign-in for API clients (deprecated). legacy: keys created before v1.6.0 may still use their public key as a Bearer token. false: only the private key works.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'legacy',
                'validation' => 'required|string|max:255',
                'options' => ['legacy', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_TIMEZONE => [
                'name' => ConfigInterface::APP_TIMEZONE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_TIMEZONE, 'UTC'),
                'description' => 'The timezone of the application',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'UTC',
                'validation' => 'required|string|max:255',
                'options' => \DateTimeZone::listIdentifiers(),
                'category' => 'app',
            ],
            ConfigInterface::APP_ACCENT_COLOR_DEFAULT => [
                'name' => ConfigInterface::APP_ACCENT_COLOR_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_ACCENT_COLOR_DEFAULT,
                        'purple',
                    ),
                'description' => 'Default accent color for the UI (purple, blue, green, red, orange, pink, teal, yellow, white, violet, cyan, lime, amber, rose, slate)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'purple',
                'validation' => 'required|string|max:255',
                'options' => [
                    'purple',
                    'blue',
                    'green',
                    'red',
                    'orange',
                    'pink',
                    'teal',
                    'yellow',
                    'white',
                    'violet',
                    'cyan',
                    'lime',
                    'amber',
                    'rose',
                    'slate',
                ],
                'category' => 'app',
            ],
            ConfigInterface::APP_ACCENT_COLOR_LOCK => [
                'name' => ConfigInterface::APP_ACCENT_COLOR_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_ACCENT_COLOR_LOCK,
                        'false',
                    ),
                'description' => 'Force the configured accent color for all users (disables per-user accent selection)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_THEME_DEFAULT => [
                'name' => ConfigInterface::APP_THEME_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_THEME_DEFAULT, 'dark'),
                'description' => 'Default theme (light or dark)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'dark',
                'validation' => 'required|string|max:255',
                'options' => ['light', 'dark'],
                'category' => 'app',
            ],
            ConfigInterface::APP_THEME_LOCK => [
                'name' => ConfigInterface::APP_THEME_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_THEME_LOCK, 'false'),
                'description' => 'Force the configured theme (light/dark) for all users (disables per-user theme toggle)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_THEME_PACK_DEFAULT => [
                'name' => ConfigInterface::APP_THEME_PACK_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_THEME_PACK_DEFAULT, 'default'),
                'description' => 'Default plugin theme pack id (default or pluginId:themeId)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'default',
                'validation' => 'nullable|string|max:255',
                'category' => 'app',
            ],
            ConfigInterface::APP_THEME_PACK_LOCK => [
                'name' => ConfigInterface::APP_THEME_PACK_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_THEME_PACK_LOCK, 'false'),
                'description' => 'Force the configured theme pack for all users',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_UI_PACK_DEFAULT => [
                'name' => ConfigInterface::APP_UI_PACK_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_UI_PACK_DEFAULT, ''),
                'description' => 'Active UI pack id for layout takeovers (empty = none, or pluginId:packId)',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'nullable|string|max:255',
                'category' => 'app',
            ],
            ConfigInterface::APP_UI_PACK_LOCK => [
                'name' => ConfigInterface::APP_UI_PACK_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_UI_PACK_LOCK, 'false'),
                'description' => 'Force the configured UI pack for all users',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKGROUND_TYPE_DEFAULT => [
                'name' => ConfigInterface::APP_BACKGROUND_TYPE_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKGROUND_TYPE_DEFAULT,
                        'pattern',
                    ),
                'description' => 'Default background type (aurora, gradient, solid, image, pattern) used when no user preference is stored',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'pattern',
                'validation' => 'required|string|max:255',
                'options' => [
                    'aurora',
                    'gradient',
                    'solid',
                    'image',
                    'pattern',
                ],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKGROUND_TYPE_LOCK => [
                'name' => ConfigInterface::APP_BACKGROUND_TYPE_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKGROUND_TYPE_LOCK,
                        'false',
                    ),
                'description' => 'Force the configured background type for all users (disables per-user background mode selection)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKDROP_BLUR_DEFAULT => [
                'name' => ConfigInterface::APP_BACKDROP_BLUR_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKDROP_BLUR_DEFAULT,
                        '0',
                    ),
                'description' => 'Default backdrop blur in pixels (0, 4, 8, 12, 16, 24)',
                'type' => 'number',
                'required' => true,
                'placeholder' => '0',
                'validation' => 'required|integer|min:0|max:24',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKDROP_BLUR_LOCK => [
                'name' => ConfigInterface::APP_BACKDROP_BLUR_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKDROP_BLUR_LOCK,
                        'false',
                    ),
                'description' => 'Force the configured backdrop blur value for all users',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKDROP_DARKEN_DEFAULT => [
                'name' => ConfigInterface::APP_BACKDROP_DARKEN_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKDROP_DARKEN_DEFAULT,
                        '0',
                    ),
                'description' => 'Default backdrop darken overlay in percent (0-100)',
                'type' => 'number',
                'required' => true,
                'placeholder' => '0',
                'validation' => 'required|integer|min:0|max:100',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKDROP_DARKEN_LOCK => [
                'name' => ConfigInterface::APP_BACKDROP_DARKEN_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKDROP_DARKEN_LOCK,
                        'false',
                    ),
                'description' => 'Force the configured backdrop darken value for all users',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKGROUND_IMAGE_FIT_DEFAULT => [
                'name' => ConfigInterface::APP_BACKGROUND_IMAGE_FIT_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKGROUND_IMAGE_FIT_DEFAULT,
                        'cover',
                    ),
                'description' => 'Default background image fit (cover, contain, fill)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'cover',
                'validation' => 'required|string|max:255',
                'options' => ['cover', 'contain', 'fill'],
                'category' => 'app',
            ],
            ConfigInterface::APP_BACKGROUND_IMAGE_FIT_LOCK => [
                'name' => ConfigInterface::APP_BACKGROUND_IMAGE_FIT_LOCK,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_BACKGROUND_IMAGE_FIT_LOCK,
                        'false',
                    ),
                'description' => 'Force the configured background image fit for all users',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::APP_SUPPORT_URL => [
                'name' => ConfigInterface::APP_SUPPORT_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_SUPPORT_URL,
                        'https://mythical.systems',
                    ),
                'description' => 'The support URL of the application',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'https://mythical.systems',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::DISCORD_URL => [
                'name' => ConfigInterface::DISCORD_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::DISCORD_URL, ''),
                'description' => 'Discord invite or community server URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://discord.gg/example',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::LINKEDIN_URL => [
                'name' => ConfigInterface::LINKEDIN_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::LINKEDIN_URL, ''),
                'description' => 'LinkedIn profile or page URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://linkedin.com/company/example',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::TELEGRAM_URL => [
                'name' => ConfigInterface::TELEGRAM_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TELEGRAM_URL, ''),
                'description' => 'Telegram channel or group URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://t.me/example',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::TIKTOK_URL => [
                'name' => ConfigInterface::TIKTOK_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TIKTOK_URL, ''),
                'description' => 'TikTok profile URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://tiktok.com/@example',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::TWITTER_URL => [
                'name' => ConfigInterface::TWITTER_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TWITTER_URL, ''),
                'description' => 'Twitter/X profile URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://twitter.com/example',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::WHATSAPP_URL => [
                'name' => ConfigInterface::WHATSAPP_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::WHATSAPP_URL, ''),
                'description' => 'WhatsApp contact or group URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://wa.me/1234567890',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::YOUTUBE_URL => [
                'name' => ConfigInterface::YOUTUBE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::YOUTUBE_URL, ''),
                'description' => 'YouTube channel URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://youtube.com/@example',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::WEBSITE_URL => [
                'name' => ConfigInterface::WEBSITE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::WEBSITE_URL, ''),
                'description' => 'Main website URL',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://example.com',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::STATUS_PAGE_URL => [
                'name' => ConfigInterface::STATUS_PAGE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::STATUS_PAGE_URL, ''),
                'description' => 'Status page URL (e.g., status.example.com)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://status.example.com',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'app',
            ],
            ConfigInterface::SMTP_ENABLED => [
                'name' => ConfigInterface::SMTP_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                'description' => 'Enable outbound panel email (SMTP or HTTP API providers)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'email',
            ],
            ConfigInterface::MAIL_PROVIDER_PRESET => [
                'name' => ConfigInterface::MAIL_PROVIDER_PRESET,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::MAIL_PROVIDER_PRESET, 'custom'),
                'description' => 'UI provider preset (autofills transport and SMTP defaults; not used by the mail runner)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'custom',
                'validation' => 'required|string|max:64',
                'options' => [
                    'custom',
                    'resend',
                    'resend_smtp',
                    'brevo',
                    'brevo_smtp',
                    'sendgrid',
                    'sendgrid_smtp',
                    'mailgun',
                    'mailgun_smtp',
                    'postmark',
                    'postmark_smtp',
                    'mailersend',
                    'mailersend_smtp',
                    'sparkpost',
                    'sparkpost_smtp',
                    'ses',
                    'ses_smtp',
                    'mailkube',
                    'mailkube_smtp',
                    'gmail',
                    'outlook',
                    'mailtrap',
                    'smtp2go',
                ],
                'category' => 'email',
            ],
            ConfigInterface::MAIL_TRANSPORT => [
                'name' => ConfigInterface::MAIL_TRANSPORT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::MAIL_TRANSPORT, 'smtp'),
                'description' => 'Delivery method: smtp (lettre) or an HTTP API provider',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'smtp',
                'validation' => 'required|string|in:smtp,resend,sendgrid,mailgun,postmark,brevo,mailersend,sparkpost,ses,mailkube',
                'options' => [
                    'smtp',
                    'resend',
                    'sendgrid',
                    'mailgun',
                    'postmark',
                    'brevo',
                    'mailersend',
                    'sparkpost',
                    'ses',
                    'mailkube',
                ],
                'category' => 'email',
            ],
            ConfigInterface::SMTP_HOST => [
                'name' => ConfigInterface::SMTP_HOST,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SMTP_HOST, 'localhost'),
                'description' => 'SMTP hostname (used when mail transport is smtp)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'localhost',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'email',
            ],
            ConfigInterface::SMTP_PORT => [
                'name' => ConfigInterface::SMTP_PORT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SMTP_PORT, '587'),
                'description' => 'SMTP port (used when mail transport is smtp)',
                'type' => 'number',
                'required' => false,
                'placeholder' => '587',
                'validation' => 'integer|min:1|max:65535',
                'options' => [],
                'category' => 'email',
            ],
            ConfigInterface::SMTP_USER => [
                'name' => ConfigInterface::SMTP_USER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SMTP_USER,
                        'example@example.com',
                    ),
                'description' => 'SMTP username (used when mail transport is smtp)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'example@example.com',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'email',
            ],
            ConfigInterface::SMTP_PASS => [
                'name' => ConfigInterface::SMTP_PASS,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::SMTP_PASS,
                    'password',
                ),
                'description' => 'SMTP password or app password (used when mail transport is smtp)',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter password to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'email',
                'sensitive' => true,
            ],
            ConfigInterface::SMTP_FROM => [
                'name' => ConfigInterface::SMTP_FROM,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SMTP_FROM,
                        'noreply@featherpanel.com',
                    ),
                'description' => 'From address for all outbound panel mail (must be verified with your provider)',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'noreply@featherpanel.com',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'email',
            ],
            ConfigInterface::SMTP_ENCRYPTION => [
                'name' => ConfigInterface::SMTP_ENCRYPTION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SMTP_ENCRYPTION, 'tls'),
                'description' => 'SMTP encryption: starttls/tls for port 587, ssl for port 465 SMTPS, none for plain SMTP',
                'type' => 'select',
                'required' => false,
                'placeholder' => 'starttls',
                'validation' => 'string|in:starttls,tls,ssl,none',
                'options' => ['starttls', 'tls', 'ssl', 'none'],
                'category' => 'email',
            ],
            ConfigInterface::MAIL_API_KEY => [
                'name' => ConfigInterface::MAIL_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::MAIL_API_KEY,
                    '',
                ),
                'description' => 'API key for HTTP mail providers. For Amazon SES use ACCESS_KEY:SECRET_KEY',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'validation' => 'string|max:512',
                'options' => [],
                'category' => 'email',
                'sensitive' => true,
                'max_length' => 512,
            ],
            ConfigInterface::MAIL_API_DOMAIN => [
                'name' => ConfigInterface::MAIL_API_DOMAIN,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::MAIL_API_DOMAIN, ''),
                'description' => 'Mailgun sending domain (required for Mailgun API)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'mg.example.com',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'email',
            ],
            ConfigInterface::MAIL_API_REGION => [
                'name' => ConfigInterface::MAIL_API_REGION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::MAIL_API_REGION, 'us'),
                'description' => 'Provider region: us/eu (Mailgun, SparkPost), or AWS SES region (e.g. us-east-1)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'us',
                'validation' => 'string|max:64',
                'options' => [],
                'category' => 'email',
            ],
            ConfigInterface::CAPTCHA_PROVIDER => [
                'name' => ConfigInterface::CAPTCHA_PROVIDER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CAPTCHA_PROVIDER, 'turnstile'),
                'description' => 'Captcha service provider (Turnstile, hCaptcha, Google reCAPTCHA, or Friendly Captcha)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'turnstile',
                'validation' => 'required|string|max:255',
                'options' => [
                    'turnstile',
                    'hcaptcha',
                    'recaptcha',
                    'friendlycaptcha',
                ],
                'category' => 'security',
            ],
            ConfigInterface::TURNSTILE_ENABLED => [
                'name' => ConfigInterface::TURNSTILE_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false'),
                'description' => 'The Turnstile enabled of the application',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::TURNSTILE_KEY_PUB => [
                'name' => ConfigInterface::TURNSTILE_KEY_PUB,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TURNSTILE_KEY_PUB, ''),
                'description' => 'The Turnstile key pub of the application',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::TURNSTILE_KEY_PRIV => [
                'name' => ConfigInterface::TURNSTILE_KEY_PRIV,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::TURNSTILE_KEY_PRIV,
                    '',
                ),
                'description' => 'The Turnstile private key of the application',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter private key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::HCAPTCHA_SITE_KEY => [
                'name' => ConfigInterface::HCAPTCHA_SITE_KEY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::HCAPTCHA_SITE_KEY, ''),
                'description' => 'The hCaptcha site key of the application',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::HCAPTCHA_SECRET_KEY => [
                'name' => ConfigInterface::HCAPTCHA_SECRET_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::HCAPTCHA_SECRET_KEY,
                    '',
                ),
                'description' => 'The hCaptcha secret key of the application',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter secret key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::RECAPTCHA_SITE_KEY => [
                'name' => ConfigInterface::RECAPTCHA_SITE_KEY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::RECAPTCHA_SITE_KEY, ''),
                'description' => 'The reCAPTCHA site key of the application',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::RECAPTCHA_SECRET_KEY => [
                'name' => ConfigInterface::RECAPTCHA_SECRET_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::RECAPTCHA_SECRET_KEY,
                    '',
                ),
                'description' => 'The reCAPTCHA secret key of the application',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter secret key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::RECAPTCHA_VERSION => [
                'name' => ConfigInterface::RECAPTCHA_VERSION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::RECAPTCHA_VERSION, 'v2'),
                'description' => 'Use reCAPTCHA v2 (checkbox) or v3 (invisible score). Keys must match the version in Google Admin.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'v2',
                'validation' => 'required|string|max:10',
                'options' => ['v2', 'v3'],
                'category' => 'security',
            ],
            ConfigInterface::RECAPTCHA_V3_MIN_SCORE => [
                'name' => ConfigInterface::RECAPTCHA_V3_MIN_SCORE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::RECAPTCHA_V3_MIN_SCORE, '0.5'),
                'description' => 'Minimum v3 score (0.0-1.0). Higher is stricter. Ignored when version is v2.',
                'type' => 'text',
                'required' => true,
                'placeholder' => '0.5',
                'validation' => 'required|string|max:10',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::RECAPTCHA_V3_ACTION => [
                'name' => ConfigInterface::RECAPTCHA_V3_ACTION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::RECAPTCHA_V3_ACTION, 'submit'),
                'description' => 'reCAPTCHA v3 action name (must match what the frontend sends). Use letters, numbers, underscores, and slashes only.',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'submit',
                'validation' => 'required|string|max:100',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::FRIENDLY_CAPTCHA_SITE_KEY => [
                'name' => ConfigInterface::FRIENDLY_CAPTCHA_SITE_KEY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::FRIENDLY_CAPTCHA_SITE_KEY, ''),
                'description' => 'The Friendly Captcha site key of the application',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::FRIENDLY_CAPTCHA_SECRET_KEY => [
                'name' => ConfigInterface::FRIENDLY_CAPTCHA_SECRET_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::FRIENDLY_CAPTCHA_SECRET_KEY,
                    '',
                ),
                'description' => 'The Friendly Captcha secret key of the application',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter secret key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::EMAIL_LOGIN_ENABLED => [
                'name' => ConfigInterface::EMAIL_LOGIN_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::EMAIL_LOGIN_ENABLED, 'false'),
                'description' => 'Enable passwordless email login with 6-digit OTP codes sent to user email addresses (requires SMTP to be configured)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::OIDC_ALLOW_UNVERIFIED_ID_TOKEN => [
                'name' => ConfigInterface::OIDC_ALLOW_UNVERIFIED_ID_TOKEN,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::OIDC_ALLOW_UNVERIFIED_ID_TOKEN, 'false') === 'true' ? 'true' : 'false',
                'description' => 'Accept an OIDC id_token whose signature cannot be checked (provider without a usable JWKS). Off by default; invalid tokens are always rejected.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'auth_page',
            ],
            ConfigInterface::LOGIN_DEFAULT_METHOD => [
                'name' => ConfigInterface::LOGIN_DEFAULT_METHOD,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::LOGIN_DEFAULT_METHOD, 'local'),
                'description' => 'Default sign-in panel on the login page (local, ldap, email_code, discord, or oidc). Falls back to the first available method if the choice is hidden or unavailable.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'local',
                'validation' => 'required|string|max:64',
                'options' => ['local', 'ldap', 'email_code', 'discord', 'oidc'],
                'category' => 'auth_page',
            ],
            ConfigInterface::LOGIN_METHODS_ORDER => [
                'name' => ConfigInterface::LOGIN_METHODS_ORDER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::LOGIN_METHODS_ORDER, 'local,passkey,ldap,email_code,discord,oidc'),
                'description' => 'Comma-separated order of login methods on the page. Valid ids: local, passkey, ldap, email_code, discord, oidc',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'local,passkey,ldap,email_code,discord,oidc',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::LOGIN_HIDDEN_METHODS => [
                'name' => ConfigInterface::LOGIN_HIDDEN_METHODS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::LOGIN_HIDDEN_METHODS, ''),
                'description' => 'Comma-separated login method ids to hide on the login page (e.g. passkey, local, ldap, email_code, discord, oidc). Leave empty to show all configured methods.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'passkey',
                'validation' => 'nullable|string|max:255',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_SHELL_TAGLINE => [
                'name' => ConfigInterface::AUTH_SHELL_TAGLINE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_SHELL_TAGLINE, ''),
                'description' => 'Short marketing line under the brand on the auth left panel. This is auth-only copy - it does NOT use SEO description. Leave empty for the default translated tagline.',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => 'Manage your game servers from anywhere.',
                'validation' => 'nullable|string|max:500',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_ASIDE_TITLE => [
                'name' => ConfigInterface::AUTH_ASIDE_TITLE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_ASIDE_TITLE, ''),
                'description' => 'Optional bold heading under the brand name on the marketing panel (e.g. “Welcome to our panel”). Leave empty to hide.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Welcome',
                'validation' => 'nullable|string|max:120',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_LOGIN_HEADLINE => [
                'name' => ConfigInterface::AUTH_LOGIN_HEADLINE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_LOGIN_HEADLINE, ''),
                'description' => 'Override the login form title (default: Welcome back). Leave empty for the translated default.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Welcome back',
                'validation' => 'nullable|string|max:120',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_LOGIN_SUBHEADLINE => [
                'name' => ConfigInterface::AUTH_LOGIN_SUBHEADLINE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_LOGIN_SUBHEADLINE, ''),
                'description' => 'Override the login form subtitle. Leave empty for the translated default.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Enter your credentials to access your account',
                'validation' => 'nullable|string|max:240',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_REGISTER_HEADLINE => [
                'name' => ConfigInterface::AUTH_REGISTER_HEADLINE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_REGISTER_HEADLINE, ''),
                'description' => 'Override the register page title. Leave empty for the translated default.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Create an account',
                'validation' => 'nullable|string|max:120',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_REGISTER_SUBHEADLINE => [
                'name' => ConfigInterface::AUTH_REGISTER_SUBHEADLINE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_REGISTER_SUBHEADLINE, ''),
                'description' => 'Override the register page subtitle. Leave empty for the translated default.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Get started with us today',
                'validation' => 'nullable|string|max:240',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_SSO_HEADLINE => [
                'name' => ConfigInterface::AUTH_SSO_HEADLINE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_SSO_HEADLINE, ''),
                'description' => 'Headline when Discord/OIDC is the primary login panel (third-party SSO portal). Leave empty for the default “Continue with SSO” style copy.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Sign in with your organization',
                'validation' => 'nullable|string|max:120',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_SSO_SUBHEADLINE => [
                'name' => ConfigInterface::AUTH_SSO_SUBHEADLINE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_SSO_SUBHEADLINE, ''),
                'description' => 'Supporting text under the SSO portal headline. Leave empty for the translated default.',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Use your company or Discord account to continue.',
                'validation' => 'nullable|string|max:240',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_SHOW_MARKETING_PANEL => [
                'name' => ConfigInterface::AUTH_SHOW_MARKETING_PANEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_SHOW_MARKETING_PANEL, 'true'),
                'description' => 'Show the full-bleed left marketing column on large screens (brand, tagline, QR). When false, auth pages use a centered form column only.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:16',
                'options' => ['true', 'false'],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_ASIDE_IMAGE_URL => [
                'name' => ConfigInterface::AUTH_ASIDE_IMAGE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_ASIDE_IMAGE_URL, ''),
                'description' => 'Optional hero image for the auth marketing panel (shown behind brand/QR). Leave empty for gradient atmosphere only.',
                'type' => 'image',
                'required' => false,
                'placeholder' => 'https://example.com/auth-hero.jpg',
                'validation' => 'nullable|string|max:2048',
                'options' => [],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_TEMPLATE => [
                'name' => ConfigInterface::AUTH_TEMPLATE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_TEMPLATE, 'split'),
                'description' => 'Choose the login page template: split (form plus marketing panel), centered (focused form), or spotlight (form with a compact brand panel).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'split',
                'validation' => 'required|string|max:32',
                'options' => ['split', 'centered', 'spotlight'],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_VISUAL_PRESET => [
                'name' => ConfigInterface::AUTH_VISUAL_PRESET,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_VISUAL_PRESET, 'aurora'),
                'description' => 'Choose the visual treatment for auth backgrounds and surfaces: aurora, glass, minimal, or contrast.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'aurora',
                'validation' => 'required|string|max:32',
                'options' => ['aurora', 'glass', 'minimal', 'contrast'],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_SHOW_QR_LOGIN => [
                'name' => ConfigInterface::AUTH_SHOW_QR_LOGIN,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_SHOW_QR_LOGIN, 'true'),
                'description' => 'Enable Discord-style QR code login (phone already signed in approves the desktop session).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:16',
                'options' => ['true', 'false'],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_FORM_DENSITY => [
                'name' => ConfigInterface::AUTH_FORM_DENSITY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_FORM_DENSITY, 'compact'),
                'description' => 'Vertical spacing on auth forms: comfortable (roomy), compact (default), or dense (minimal scroll).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'compact',
                'validation' => 'required|string|max:32',
                'options' => ['comfortable', 'compact', 'dense'],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_SECONDARY_LAYOUT => [
                'name' => ConfigInterface::AUTH_SECONDARY_LAYOUT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_SECONDARY_LAYOUT, 'chips'),
                'description' => 'How alternate login methods appear: chips (compact wrap), stack (full-width rows), or collapsed (hidden behind “More ways to sign in”).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'chips',
                'validation' => 'required|string|max:32',
                'options' => ['chips', 'stack', 'collapsed'],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_SHOW_THEME_CUSTOMIZER => [
                'name' => ConfigInterface::AUTH_SHOW_THEME_CUSTOMIZER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_SHOW_THEME_CUSTOMIZER, 'true'),
                'description' => 'Show the theme/appearance button on auth pages (top-right).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:16',
                'options' => ['true', 'false'],
                'category' => 'auth_page',
            ],
            ConfigInterface::AUTH_FOOTER_STYLE => [
                'name' => ConfigInterface::AUTH_FOOTER_STYLE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AUTH_FOOTER_STYLE, 'full'),
                'description' => 'Auth footer under the form: full (links + powered-by), minimal (links only), or hidden.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'full',
                'validation' => 'required|string|max:32',
                'options' => ['full', 'minimal', 'hidden'],
                'category' => 'auth_page',
            ],
            ConfigInterface::LEGAL_TOS => [
                'name' => ConfigInterface::LEGAL_TOS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::LEGAL_TOS, '/tos'),
                'description' => 'The legal TOS of the application',
                'type' => 'text',
                'required' => true,
                'placeholder' => '/tos',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::LEGAL_PRIVACY => [
                'name' => ConfigInterface::LEGAL_PRIVACY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::LEGAL_PRIVACY, '/privacy'),
                'description' => 'The legal privacy of the application',
                'type' => 'text',
                'required' => true,
                'placeholder' => '/privacy',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'links',
            ],
            ConfigInterface::REGISTRATION_ENABLED => [
                'name' => ConfigInterface::REGISTRATION_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::REGISTRATION_ENABLED, 'true'),
                'description' => 'Can users register themselves?',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::REGISTRATION_REQUIRE_EMAIL_VERIFICATION => [
                'name' => ConfigInterface::REGISTRATION_REQUIRE_EMAIL_VERIFICATION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::REGISTRATION_REQUIRE_EMAIL_VERIFICATION,
                        'false',
                    ),
                'description' => 'Require users to verify their email before they can log in after registration.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::REGISTRATION_DEVICE_LIMIT_ENABLED => [
                'name' => ConfigInterface::REGISTRATION_DEVICE_LIMIT_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::REGISTRATION_DEVICE_LIMIT_ENABLED, 'false'),
                'description' => 'Block new registrations when a browser/device already has the maximum number of panel accounts.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::REGISTRATION_DEVICE_MAX_ACCOUNTS => [
                'name' => ConfigInterface::REGISTRATION_DEVICE_MAX_ACCOUNTS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::REGISTRATION_DEVICE_MAX_ACCOUNTS, '1'),
                'description' => 'Maximum number of accounts allowed per browser/device before registration is blocked (main account is the oldest account seen on that device).',
                'type' => 'number',
                'required' => true,
                'placeholder' => '1',
                'validation' => 'required|integer|min:1|max:10',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::EMAIL_DOMAIN_BLOCKING_ENABLED => [
                'name' => ConfigInterface::EMAIL_DOMAIN_BLOCKING_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::EMAIL_DOMAIN_BLOCKING_ENABLED,
                        'false',
                    ),
                'description' => 'When enabled, registration and email changes are rejected if the address domain matches a row in Admin → Blocked email domains (suffix match). Manage the list on that page.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::ABUSEIPDB_ENABLED => [
                'name' => ConfigInterface::ABUSEIPDB_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::ABUSEIPDB_ENABLED, 'false'),
                'description' => 'Enable AbuseIPDB integration for registration checks, user IP scanning, and optional reporting when banning users. Get an API key at https://www.abuseipdb.com/.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::ABUSEIPDB_API_KEY => [
                'name' => ConfigInterface::ABUSEIPDB_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::ABUSEIPDB_API_KEY,
                    '',
                ),
                'description' => 'AbuseIPDB API key (stored encrypted). Required when AbuseIPDB is enabled.',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::ABUSEIPDB_CHECK_ON_REGISTER => [
                'name' => ConfigInterface::ABUSEIPDB_CHECK_ON_REGISTER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::ABUSEIPDB_CHECK_ON_REGISTER, 'false'),
                'description' => 'Check a registering user\'s IP against AbuseIPDB before creating the account.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::ABUSEIPDB_MIN_CONFIDENCE_SCORE => [
                'name' => ConfigInterface::ABUSEIPDB_MIN_CONFIDENCE_SCORE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::ABUSEIPDB_MIN_CONFIDENCE_SCORE, '75'),
                'description' => 'Minimum AbuseIPDB abuse confidence score (0-100) to treat an IP as reported. AbuseIPDB recommends 75-100 for blocking.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '75',
                'validation' => 'required|integer|min:0|max:100',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::ABUSEIPDB_MAX_AGE_DAYS => [
                'name' => ConfigInterface::ABUSEIPDB_MAX_AGE_DAYS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::ABUSEIPDB_MAX_AGE_DAYS, '90'),
                'description' => 'Only consider AbuseIPDB reports from the last N days when checking an IP (1-365).',
                'type' => 'number',
                'required' => true,
                'placeholder' => '90',
                'validation' => 'required|integer|min:1|max:365',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::ABUSEIPDB_REGISTER_ACTION => [
                'name' => ConfigInterface::ABUSEIPDB_REGISTER_ACTION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::ABUSEIPDB_REGISTER_ACTION, 'block'),
                'description' => 'What to do when a registering IP meets the confidence score threshold.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'block',
                'validation' => 'required|string|max:32',
                'options' => ['block', 'log', 'auto_ban'],
                'category' => 'security',
            ],
            ConfigInterface::VPN_DETECTION_ENABLED => [
                'name' => ConfigInterface::VPN_DETECTION_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::VPN_DETECTION_ENABLED, 'false'),
                'description' => 'Block VPN, proxy and Tor addresses. The IP address of users who register or sign in is checked with the selected detection service. Full administrators can always sign in.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::VPN_DETECTION_PROVIDER => [
                'name' => ConfigInterface::VPN_DETECTION_PROVIDER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::VPN_DETECTION_PROVIDER, VpnGuard::PROVIDER_PROXYCHECK),
                'description' => 'Service that checks the addresses. proxycheck.io, VPNDetection and IP2Location.io receive the IP address of users, the IP2Proxy database works offline and needs the automatic download or a .BIN file (PX2 or higher) in storage/data/ip2proxy.',
                'type' => 'select',
                'required' => true,
                'placeholder' => VpnGuard::PROVIDER_PROXYCHECK,
                'validation' => 'required|string|max:32',
                'options' => [VpnGuard::PROVIDER_PROXYCHECK, VpnGuard::PROVIDER_VPNDETECTION, VpnGuard::PROVIDER_IP2LOCATION, VpnGuard::PROVIDER_IP2PROXY],
                'category' => 'security',
            ],
            ConfigInterface::VPN_DETECTION_API_KEY => [
                'name' => ConfigInterface::VPN_DETECTION_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::VPN_DETECTION_API_KEY,
                    '',
                ),
                'description' => 'proxycheck.io API key (stored encrypted). Optional: without a key only 100 addresses can be checked per day.',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::VPN_DETECTION_VPNDETECTION_API_KEY => [
                'name' => ConfigInterface::VPN_DETECTION_VPNDETECTION_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::VPN_DETECTION_VPNDETECTION_API_KEY,
                    '',
                ),
                'description' => 'VPNDetection API key (stored encrypted). Only needed for that service, a free one is enough to check for VPNs.',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::VPN_DETECTION_IP2LOCATION_API_KEY => [
                'name' => ConfigInterface::VPN_DETECTION_IP2LOCATION_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::VPN_DETECTION_IP2LOCATION_API_KEY,
                    '',
                ),
                'description' => 'IP2Location.io API key (stored encrypted). Optional: without a key only 1,000 addresses can be checked per day.',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::VPN_DETECTION_IP2PROXY_DOWNLOAD => [
                'name' => ConfigInterface::VPN_DETECTION_IP2PROXY_DOWNLOAD,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::VPN_DETECTION_IP2PROXY_DOWNLOAD, Ip2ProxyDatabaseUpdater::OFF),
                'description' => 'Download this IP2Proxy database once a day. Needs a download token. PX2LITEBIN is free, the others need a license.',
                'type' => 'select',
                'required' => true,
                'placeholder' => Ip2ProxyDatabaseUpdater::OFF,
                'validation' => 'required|string|max:32',
                'options' => [Ip2ProxyDatabaseUpdater::OFF, ...Ip2ProxyDatabaseUpdater::DATABASES],
                'category' => 'security',
            ],
            ConfigInterface::VPN_DETECTION_IP2PROXY_TOKEN => [
                'name' => ConfigInterface::VPN_DETECTION_IP2PROXY_TOKEN,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::VPN_DETECTION_IP2PROXY_TOKEN,
                    '',
                ),
                'description' => 'Download token from the ip2location.com account area (stored encrypted). Only used to download the IP2Proxy database.',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter token to change',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'security',
                'sensitive' => true,
            ],
            ConfigInterface::VPN_DETECTION_SCOPE => [
                'name' => ConfigInterface::VPN_DETECTION_SCOPE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::VPN_DETECTION_SCOPE, 'register_and_login'),
                'description' => 'Whether VPN and proxy users are blocked from registering only, or from signing in too.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'register_and_login',
                'validation' => 'required|string|max:32',
                'options' => ['register_and_login', 'register'],
                'category' => 'security',
            ],
            ConfigInterface::VPN_DETECTION_ALLOWED_IPS => [
                'name' => ConfigInterface::VPN_DETECTION_ALLOWED_IPS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::VPN_DETECTION_ALLOWED_IPS, ''),
                'description' => 'IP addresses and CIDR ranges that are never blocked, one per line.',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => '203.0.113.0/24',
                'validation' => 'nullable|string|max:8000',
                'max_length' => IpAddressMatcher::MAX_ALLOWED_IPS_LENGTH,
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::APP_DEVELOPER_MODE => [
                'name' => ConfigInterface::APP_DEVELOPER_MODE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_DEVELOPER_MODE, 'false'),
                'description' => 'Is the application in developer mode?',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'app',
            ],
            ConfigInterface::AVATAR_PROVIDER => [
                'name' => ConfigInterface::AVATAR_PROVIDER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AVATAR_PROVIDER, 'gravatar'),
                'description' => 'Default avatar provider for users without a custom profile picture',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'gravatar',
                'validation' => 'required|string|max:255',
                'options' => [
                    'gravatar',
                    'panel_logo',
                    'ui_avatars',
                    'robohash',
                    'dicebear',
                    'custom',
                ],
                'category' => 'security',
            ],
            ConfigInterface::AVATAR_CUSTOM_URL => [
                'name' => ConfigInterface::AVATAR_CUSTOM_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::AVATAR_CUSTOM_URL, ''),
                'description' => 'Custom avatar URL template (only used when avatar provider is custom). Placeholders: {email}, {username}, {name}, {hash}, {app_url}',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://example.com/avatar/{hash}',
                'validation' => 'nullable|string|max:2048',
                'category' => 'security',
            ],
            ConfigInterface::USER_ALLOW_AVATAR_CHANGE => [
                'name' => ConfigInterface::USER_ALLOW_AVATAR_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ALLOW_AVATAR_CHANGE,
                        'true',
                    ),
                'description' => 'Allow users to change their avatar',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ALLOW_USERNAME_CHANGE => [
                'name' => ConfigInterface::USER_ALLOW_USERNAME_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ALLOW_USERNAME_CHANGE,
                        'true',
                    ),
                'description' => 'Allow users to change their username',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ALLOW_EMAIL_CHANGE => [
                'name' => ConfigInterface::USER_ALLOW_EMAIL_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ALLOW_EMAIL_CHANGE,
                        'true',
                    ),
                'description' => 'Allow users to change their email address',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ALLOW_FIRST_NAME_CHANGE => [
                'name' => ConfigInterface::USER_ALLOW_FIRST_NAME_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ALLOW_FIRST_NAME_CHANGE,
                        'true',
                    ),
                'description' => 'Allow users to change their first name',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ALLOW_LAST_NAME_CHANGE => [
                'name' => ConfigInterface::USER_ALLOW_LAST_NAME_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ALLOW_LAST_NAME_CHANGE,
                        'true',
                    ),
                'description' => 'Allow users to change their last name',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ALLOW_API_KEYS_CREATE => [
                'name' => ConfigInterface::USER_ALLOW_API_KEYS_CREATE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ALLOW_API_KEYS_CREATE,
                        'true',
                    ),
                'description' => 'Allow users to create API keys',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ALLOW_ACCOUNT_DELETION => [
                'name' => ConfigInterface::USER_ALLOW_ACCOUNT_DELETION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ALLOW_ACCOUNT_DELETION,
                        'false',
                    ),
                'description' => 'Allow users to permanently delete their own account',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ACCOUNT_DELETION_MODE => [
                'name' => ConfigInterface::USER_ACCOUNT_DELETION_MODE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ACCOUNT_DELETION_MODE,
                        'instant',
                    ),
                'description' => 'How account deletions are processed: instant, delayed, or after active services expire',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'instant',
                'validation' => 'required|string|max:64',
                'options' => ['instant', 'delayed', 'after_services'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ACCOUNT_DELETION_DELAY_DAYS => [
                'name' => ConfigInterface::USER_ACCOUNT_DELETION_DELAY_DAYS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ACCOUNT_DELETION_DELAY_DAYS,
                        '7',
                    ),
                'description' => 'Days to wait before hard-deleting when mode is delayed (1-365)',
                'type' => 'text',
                'required' => true,
                'placeholder' => '7',
                'validation' => 'required|string|max:10',
                'options' => [],
                'category' => 'security',
            ],
            ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_2FA => [
                'name' => ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_2FA,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_2FA,
                        'true',
                    ),
                'description' => 'Require two-factor authentication to confirm account deletion',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_EMAIL_OTP => [
                'name' => ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_EMAIL_OTP,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::USER_ACCOUNT_DELETION_VERIFY_EMAIL_OTP,
                        'true',
                    ),
                'description' => 'Require email one-time password to confirm account deletion',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::REQUIRE_TWO_FA_ADMINS => [
                'name' => ConfigInterface::REQUIRE_TWO_FA_ADMINS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::REQUIRE_TWO_FA_ADMINS,
                        'false',
                    ),
                'description' => 'Require two-factor authentication for admins',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'security',
            ],
            ConfigInterface::DISCORD_OAUTH_ENABLED => [
                'name' => ConfigInterface::DISCORD_OAUTH_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::DISCORD_OAUTH_ENABLED,
                        'false',
                    ),
                'description' => 'The Discord OAuth enabled of the application Callback URL: ' .
                    $this->app
                        ->getConfig()
                        ->getSetting(
                            ConfigInterface::APP_URL,
                            'https://featherpanel.mythical.systems',
                        ) .
                    '/api/user/auth/discord/callback',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'oauth',
            ],
            ConfigInterface::DISCORD_OAUTH_CLIENT_ID => [
                'name' => ConfigInterface::DISCORD_OAUTH_CLIENT_ID,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::DISCORD_OAUTH_CLIENT_ID, ''),
                'description' => 'The Discord OAuth client ID of the application',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'oauth',
            ],
            ConfigInterface::DISCORD_OAUTH_CLIENT_SECRET => [
                'name' => ConfigInterface::DISCORD_OAUTH_CLIENT_SECRET,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::DISCORD_OAUTH_CLIENT_SECRET,
                    '',
                ),
                'description' => 'The Discord OAuth client secret of the application',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter client secret to change',
                'sensitive' => true,
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_GOOGLE_ENABLED => [
                'name' => ConfigInterface::SSO_GOOGLE_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SSO_GOOGLE_ENABLED, 'false'),
                'description' => 'Enable sign in with Google. Callback URL: ' . $this->app->getConfig()->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems') . '/api/user/auth/sso/google/callback',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_GOOGLE_CLIENT_ID => [
                'name' => ConfigInterface::SSO_GOOGLE_CLIENT_ID,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SSO_GOOGLE_CLIENT_ID, ''),
                'description' => 'The Google OAuth client ID',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'string|max:2048',
                'options' => [],
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_GOOGLE_CLIENT_SECRET => [
                'name' => ConfigInterface::SSO_GOOGLE_CLIENT_SECRET,
                'value' => $this->maskSensitiveSetting(ConfigInterface::SSO_GOOGLE_CLIENT_SECRET, ''),
                'description' => 'The Google OAuth client secret',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter client secret to change',
                'sensitive' => true,
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_GITHUB_ENABLED => [
                'name' => ConfigInterface::SSO_GITHUB_ENABLED,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SSO_GITHUB_ENABLED, 'false'),
                'description' => 'Enable sign in with GitHub. Callback URL: ' . $this->app->getConfig()->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems') . '/api/user/auth/sso/github/callback',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_GITHUB_CLIENT_ID => [
                'name' => ConfigInterface::SSO_GITHUB_CLIENT_ID,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SSO_GITHUB_CLIENT_ID, ''),
                'description' => 'The GitHub OAuth app client ID',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'string|max:2048',
                'options' => [],
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_GITHUB_CLIENT_SECRET => [
                'name' => ConfigInterface::SSO_GITHUB_CLIENT_SECRET,
                'value' => $this->maskSensitiveSetting(ConfigInterface::SSO_GITHUB_CLIENT_SECRET, ''),
                'description' => 'The GitHub OAuth app client secret',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter client secret to change',
                'sensitive' => true,
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_ALLOWED_EMAIL_DOMAINS => [
                'name' => ConfigInterface::SSO_ALLOWED_EMAIL_DOMAINS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SSO_ALLOWED_EMAIL_DOMAINS, ''),
                'description' => 'Comma separated email domains allowed to sign in or register through Google, GitHub or OIDC (for example example.com, corp.example.org). Leave empty to allow any domain.',
                'type' => 'text',
                'required' => false,
                'placeholder' => '',
                'validation' => 'string|max:2048',
                'options' => [],
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_ALLOW_REGISTRATION => [
                'name' => ConfigInterface::SSO_ALLOW_REGISTRATION,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SSO_ALLOW_REGISTRATION, 'false'),
                'description' => 'Create a new panel account when someone signs in with Google or GitHub and no account is linked yet. Also requires registration to be enabled.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'oauth',
            ],
            ConfigInterface::SSO_AUTO_LINK_VERIFIED_EMAIL => [
                'name' => ConfigInterface::SSO_AUTO_LINK_VERIFIED_EMAIL,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::SSO_AUTO_LINK_VERIFIED_EMAIL, 'false'),
                'description' => 'Link a Google, GitHub or OIDC sign-in to an existing account with the same verified email. Off by default: users link providers from their account settings instead.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'oauth',
            ],
            ConfigInterface::WEB_ALLOW_WEBPLATE_CHANGE => [
                'name' => ConfigInterface::WEB_ALLOW_WEBPLATE_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::WEB_ALLOW_WEBPLATE_CHANGE,
                        'true',
                    ),
                'description' => 'Allow users to switch their WebSpace to another WebPlate with the same runtime, for example a newer PHP version',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'web',
            ],
            ConfigInterface::WEB_ALLOW_STARTUP_CHANGE => [
                'name' => ConfigInterface::WEB_ALLOW_STARTUP_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::WEB_ALLOW_STARTUP_CHANGE,
                        'false',
                    ),
                'description' => 'Allow users to set their own startup command on WebSpaces whose WebPlate has one (Node.js, Python and similar)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'web',
            ],
            ConfigInterface::SERVER_ALLOW_EGG_CHANGE => [
                'name' => ConfigInterface::SERVER_ALLOW_EGG_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_EGG_CHANGE,
                        'false',
                    ),
                'description' => 'Allow users to change the server spells/eggs',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_CROSS_REALM_SPELL_CHANGE => [
                'name' => ConfigInterface::SERVER_ALLOW_CROSS_REALM_SPELL_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_CROSS_REALM_SPELL_CHANGE,
                        'false',
                    ),
                'description' => 'Allow users to change server spells/eggs across different realms. When disabled, users can only select spells from the same realm as their server.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_SUBUSERS => [
                'name' => ConfigInterface::SERVER_ALLOW_SUBUSERS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_SUBUSERS,
                        'true',
                    ),
                'description' => 'Allow users to add subusers to their servers',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_USER_SERVER_DELETION => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_SERVER_DELETION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_SERVER_DELETION,
                        'false',
                    ),
                'description' => 'Allow users to delete their servers. When disabled, users can only delete their servers via the admin panel.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_STARTUP_CHANGE => [
                'name' => ConfigInterface::SERVER_ALLOW_STARTUP_CHANGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_STARTUP_CHANGE,
                        'false',
                    ),
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'description' => 'Allow users to change the server startup',
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_CUSTOM_DOCKER_IMAGE => [
                'name' => ConfigInterface::SERVER_ALLOW_CUSTOM_DOCKER_IMAGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_CUSTOM_DOCKER_IMAGE,
                        'false',
                    ),
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'description' => 'Allow users to enter a custom Docker image on the startup page. When disabled, users may only select images configured on the spell.',
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_SCHEDULES => [
                'name' => ConfigInterface::SERVER_ALLOW_SCHEDULES,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_SCHEDULES,
                        'true',
                    ),
                'description' => 'Allow users to create and manage schedules for their servers',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_LIFECYCLE_HOOKS_ENABLED => [
                'name' => ConfigInterface::SERVER_LIFECYCLE_HOOKS_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_LIFECYCLE_HOOKS_ENABLED,
                        'false',
                    ),
                'description' => 'Show the Lifecycle Hooks page in server navigation and allow configuration. Uses the same schedule permissions as tasks (schedule.read / schedule.update). When disabled, the menu entry is hidden, hooks do not run on power actions or server crashes, and API changes are rejected. Independent of schedules: you can enable hooks without enabling cron schedules.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_LIFECYCLE_HOOKS_CONTAINER_SHELL_ENABLED => [
                'name' => ConfigInterface::SERVER_LIFECYCLE_HOOKS_CONTAINER_SHELL_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_LIFECYCLE_HOOKS_CONTAINER_SHELL_ENABLED,
                        'false',
                    ),
                'description' => 'Allow Container Shell lifecycle hook steps and Container Shell schedule tasks (docker exec /bin/sh -c inside the server container). This is a security-sensitive capability: users with schedule.update (and control.console for schedule tasks) can run arbitrary shell commands in running containers when hooks fire or schedules run. Default off. Lifecycle hook steps additionally require Lifecycle Hooks Enabled; schedule tasks additionally require Schedules to be allowed. Existing Container Shell steps and tasks will not execute while this is disabled.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_RUN_SCRIPT_ENABLED => [
                'name' => ConfigInterface::SERVER_RUN_SCRIPT_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_RUN_SCRIPT_ENABLED,
                        'false',
                    ),
                'description' => 'Allow the "run a custom container script" endpoint, which runs an arbitrary script inside a spell-allowed Docker image. Separate from the lifecycle Container Shell setting. Security-sensitive capability, default off.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_BACKUP_RETENTION_MODE => [
                'name' => ConfigInterface::SERVER_BACKUP_RETENTION_MODE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_BACKUP_RETENTION_MODE,
                        'hard_limit',
                    ),
                'description' => 'Default backup retention when limit is reached (servers/VMs can override per entity). Hard limit blocks new backups. FIFO rolling removes the oldest eligible backup to make room.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'hard_limit',
                'validation' => 'required|string|max:255',
                'options' => ['hard_limit', 'fifo_rolling'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_USER_BACKUP_POLICY_EDIT => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_BACKUP_POLICY_EDIT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_BACKUP_POLICY_EDIT,
                        'true',
                    ),
                'description' => 'Allow server owners to change backup retention mode (inherit / hard limit / FIFO) from the panel and user API. Backup slot count (backup limit) is admin-only. Admins can always edit servers and VM instances.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            /**
             * FastDL is implemented in Wings, but we have some CVE's that are not fixed yet.
             */
            ConfigInterface::SERVER_ALLOW_USER_MADE_FASTDL => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_MADE_FASTDL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_MADE_FASTDL,
                        'false',
                    ),
                'description' => 'Allow users to create and manage their own FastDL configurations',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_ALLOCATION_SELECT => [
                'name' => ConfigInterface::SERVER_ALLOW_ALLOCATION_SELECT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_ALLOCATION_SELECT,
                        'false',
                    ),
                'description' => 'Allow users to select which allocation to assign when auto-allocating',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_AUTO_NODE_ENABLED => [
                'name' => ConfigInterface::SERVER_AUTO_NODE_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_AUTO_NODE_ENABLED,
                        'true',
                    ),
                'description' => 'Allow "auto" as the node when creating a server (admin form, Application API, billing modules). The least loaded node that has room, a free allocation and is not in maintenance is chosen. Servers created with a node ID are not affected.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_AUTO_NODE_DEFAULT => [
                'name' => ConfigInterface::SERVER_AUTO_NODE_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_AUTO_NODE_DEFAULT,
                        'false',
                    ),
                'description' => 'Make automatic node selection the default: "Auto (least loaded)" is preselected in the create form, and API callers that send no node get one chosen. Needs automatic node selection to be enabled.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE => [
                'name' => ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE,
                        '300',
                    ),
                'description' => 'Seconds a node health reading (CPU, RAM, disk) stays usable for automatic node selection. An older reading triggers a live check. If that check finds the node offline the node is skipped; if no reading can be obtained the node is ranked by its allocated share instead.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '300',
                'validation' => 'required|integer|min:30|max:3600',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_USER_MADE_FIREWALL => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_MADE_FIREWALL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_MADE_FIREWALL,
                        'false',
                    ),
                'description' => 'Allow users to create and manage their own server firewall rules',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_USER_MADE_PROXY => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_MADE_PROXY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_MADE_PROXY,
                        'false',
                    ),
                'description' => 'Allow users to create and manage their own server reverse proxy configurations',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_PROXY_MAX_PER_SERVER => [
                'name' => ConfigInterface::SERVER_PROXY_MAX_PER_SERVER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_PROXY_MAX_PER_SERVER,
                        '5',
                    ),
                'description' => 'Maximum number of reverse proxy configurations per server',
                'type' => 'number',
                'required' => true,
                'placeholder' => '5',
                'validation' => 'required|integer|min:1|max:10',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_UPLOAD_CHUNK_SIZE_MB => [
                'name' => ConfigInterface::SERVER_UPLOAD_CHUNK_SIZE_MB,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_UPLOAD_CHUNK_SIZE_MB,
                        '50',
                    ),
                'description' => 'Part size in MB for chunked file uploads to FeatherWings nodes. Keep it below your proxy\'s request limit (Cloudflare allows 100 MB). Files larger than this are sent in parts and can resume after a reload.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '50',
                'validation' => 'required|integer|min:5|max:90',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_USER_MADE_IMPORT => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_MADE_IMPORT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_MADE_IMPORT,
                        'false',
                    ),
                'description' => 'Allow users to import server files from remote SFTP or FTP servers. The server must be offline for imports to work.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_USER_MADE_SUBDOMAINS => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_MADE_SUBDOMAINS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_MADE_SUBDOMAINS,
                        'false',
                    ),
                'description' => 'Allow users to create and manage server subdomains',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_REQUIRE_SUBDOMAIN => [
                'name' => ConfigInterface::SERVER_REQUIRE_SUBDOMAIN,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_REQUIRE_SUBDOMAIN,
                        'false',
                    ),
                'description' => 'Require users to create a panel subdomain before starting a server. Hides allocation IPs until a subdomain exists. Enable "Allow user-made subdomains" first. Roles with user.servers.bypass_subdomain_requirement are exempt.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_AUTO_START_ON_NODE_RECONNECT => [
                'name' => ConfigInterface::SERVER_AUTO_START_ON_NODE_RECONNECT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_AUTO_START_ON_NODE_RECONNECT,
                        'true',
                    ),
                'description' => 'When a game node reconnects after reboot or downtime, automatically start servers that have Auto Start enabled (skips manually stopped and suspended servers). Configure stagger delays below instead of Wings YAML.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_AUTO_START_STAGGER_SECONDS => [
                'name' => ConfigInterface::SERVER_AUTO_START_STAGGER_SECONDS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_AUTO_START_STAGGER_SECONDS,
                        '5',
                    ),
                'description' => 'Seconds between each auto-started server on the same node after reconnect. Prevents starting every server at once.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '5',
                'validation' => 'required|integer|min:0|max:300',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_AUTO_START_INITIAL_DELAY_SECONDS => [
                'name' => ConfigInterface::SERVER_AUTO_START_INITIAL_DELAY_SECONDS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_AUTO_START_INITIAL_DELAY_SECONDS,
                        '15',
                    ),
                'description' => 'Seconds to wait after Wings reconnects before starting the first auto-start server (gives Docker time to settle).',
                'type' => 'number',
                'required' => true,
                'placeholder' => '15',
                'validation' => 'required|integer|min:0|max:600',
                'options' => [],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_ALLOW_USER_AUTO_START => [
                'name' => ConfigInterface::SERVER_ALLOW_USER_AUTO_START,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::SERVER_ALLOW_USER_AUTO_START,
                        'false',
                    ),
                'description' => 'Allow server owners to toggle Auto Start after node reboot from the server settings page. Admins can always configure this per server.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_HIDE_IPS => [
                'name' => ConfigInterface::SERVER_HIDE_IPS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SERVER_HIDE_IPS, 'false'),
                'description' => 'Default for privacy mode. When true, IP addresses are masked in activity logs, and privacy mode (hides IPs, hosts, emails, keys and credentials in the panel) starts on for users who have not chosen a value. Each user can still switch it from the top bar.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::NODE_VIEWER_ENABLED => [
                'name' => ConfigInterface::NODE_VIEWER_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::NODE_VIEWER_ENABLED, 'true'),
                'description' => 'Show the node viewer tabs (utilization, Docker disk usage and system information) in the admin node pages. When off, the tabs are hidden and their endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::NODE_DAEMON_HEALTH_ENABLED => [
                'name' => ConfigInterface::NODE_DAEMON_HEALTH_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::NODE_DAEMON_HEALTH_ENABLED, 'true'),
                'description' => 'Show the node daemon health panel and live metrics for game and web nodes. When off, the panel and badges are hidden and their endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::NODE_DIAGNOSTICS_ENABLED => [
                'name' => ConfigInterface::NODE_DIAGNOSTICS_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::NODE_DIAGNOSTICS_ENABLED, 'true'),
                'description' => 'Show the node diagnostics report for game and web nodes. When off, the tab and the diagnostics endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::NODE_SYSTEM_LOGS_ENABLED => [
                'name' => ConfigInterface::NODE_SYSTEM_LOGS_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::NODE_SYSTEM_LOGS_ENABLED, 'true'),
                'description' => 'Show the node system log viewer for game and web nodes. When off, the log viewer is hidden and its endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED => [
                'name' => ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED, 'true'),
                'description' => 'Let users browse and edit the tables and rows of their server databases from the panel. When off, the browser is hidden and its endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_FILE_HISTORY_ENABLED => [
                'name' => ConfigInterface::SERVER_FILE_HISTORY_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SERVER_FILE_HISTORY_ENABLED, 'true'),
                'description' => 'Show file history (saved revisions, diff and restore) in the server file editor. When off, the history panel is hidden and its endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_FILE_COLLABORATION_ENABLED => [
                'name' => ConfigInterface::SERVER_FILE_COLLABORATION_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SERVER_FILE_COLLABORATION_ENABLED, 'true'),
                'description' => 'Allow live collaborative editing (shared cursors and presence) in the server file editor. When off, the editor always works on its own.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::USER_NODE_VIEWER_ENABLED => [
                'name' => ConfigInterface::USER_NODE_VIEWER_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::USER_NODE_VIEWER_ENABLED, 'true'),
                'description' => 'Show the node status page (node health, load usage and map) to users and visitors. When off, the status menu entry and page are hidden and the status endpoints answer FEATURE_DISABLED. The page still needs the status page switch above to be on.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_COMMAND_SNIPPETS_ENABLED => [
                'name' => ConfigInterface::SERVER_COMMAND_SNIPPETS_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SERVER_COMMAND_SNIPPETS_ENABLED, 'true'),
                'description' => 'Show the saved command snippets bar in the server console. When off, the bar is hidden and the command snippet endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_CRASH_HISTORY_ENABLED => [
                'name' => ConfigInterface::SERVER_CRASH_HISTORY_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SERVER_CRASH_HISTORY_ENABLED, 'true'),
                'description' => 'Show the crash history of servers (recorded crashes and their details). When off, the viewer is hidden and its endpoints answer FEATURE_DISABLED. Crash alerts and auto restart keep working.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::TEAMS_ENABLED => [
                'name' => ConfigInterface::TEAMS_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::TEAMS_ENABLED, 'true'),
                'description' => 'Let users create and manage teams. When off, the teams pages are hidden and the team management endpoints answer FEATURE_DISABLED. Access already granted through existing teams is not removed.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::SERVER_GROUPS_ENABLED => [
                'name' => ConfigInterface::SERVER_GROUPS_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::SERVER_GROUPS_ENABLED, 'true'),
                'description' => 'Let users organize their servers into groups on the dashboard. When off, the group bar is hidden and the server group endpoints answer FEATURE_DISABLED.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::FILE_TRASH_ENABLED => [
                'name' => ConfigInterface::FILE_TRASH_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::FILE_TRASH_ENABLED, 'false'),
                'description' => 'Enable a trash bin for server file deletions. Deleted files are moved to trash instead of being permanently removed, and users can restore or empty trash from the file manager.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'servers',
            ],
            ConfigInterface::FILE_TRASH_MAX_SIZE_MB => [
                'name' => ConfigInterface::FILE_TRASH_MAX_SIZE_MB,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::FILE_TRASH_MAX_SIZE_MB, '512'),
                'description' => 'Maximum total size of trashed files per server, in megabytes. When exceeded, the oldest trashed items are permanently deleted. Use 0 for no size limit.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '512',
                'validation' => 'required|integer|min:0',
                'category' => 'servers',
            ],
            ConfigInterface::FILE_TRASH_RETENTION_DAYS => [
                'name' => ConfigInterface::FILE_TRASH_RETENTION_DAYS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::FILE_TRASH_RETENTION_DAYS, '30'),
                'description' => 'Automatically purge trashed files older than this many days. Use 0 to keep items until manually deleted or the size limit is reached.',
                'type' => 'number',
                'required' => true,
                'placeholder' => '30',
                'validation' => 'required|integer|min:0',
                'category' => 'servers',
            ],
            ConfigInterface::CHATBOT_ENABLED => [
                'name' => ConfigInterface::CHATBOT_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_ENABLED, 'false'),
                'description' => 'Enable the AI chatbot',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_EDITOR_HELPER_ENABLED => [
                'name' => ConfigInterface::CHATBOT_EDITOR_HELPER_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_EDITOR_HELPER_ENABLED, 'true'),
                'description' => 'Enable the optional AI helper in the server file editor and crash console (explains errors and suggests a diff; never auto-writes files). Requires the chatbot to be enabled with a real AI provider.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'chatbot',
            ],
            // SEO Settings
            ConfigInterface::APP_SEO_TITLE => [
                'name' => ConfigInterface::APP_SEO_TITLE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_SEO_TITLE,
                        'FeatherPanel',
                    ),
                'description' => 'The default title for the application pages',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'FeatherPanel',
                'validation' => 'required|string|max:255',
                'options' => [],
                'category' => 'seo',
            ],
            ConfigInterface::APP_SEO_DESCRIPTION => [
                'name' => ConfigInterface::APP_SEO_DESCRIPTION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_SEO_DESCRIPTION,
                        'A powerful game server management panel.',
                    ),
                'description' => 'The default description for the application pages',
                'type' => 'textarea',
                'required' => true,
                'placeholder' => 'A powerful game server management panel.',
                'validation' => 'required|string|max:500',
                'options' => [],
                'category' => 'seo',
            ],
            ConfigInterface::APP_SEO_KEYWORDS => [
                'name' => ConfigInterface::APP_SEO_KEYWORDS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_SEO_KEYWORDS,
                        'game, server, management, panel, hosting',
                    ),
                'description' => 'Comma-separated keywords for SEO',
                'type' => 'textarea',
                'required' => true,
                'placeholder' => 'game, server, management, panel, hosting',
                'validation' => 'required|string|max:500',
                'options' => [],
                'category' => 'seo',
            ],
            ConfigInterface::APP_SEO_INDEXING => [
                'name' => ConfigInterface::APP_SEO_INDEXING,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_SEO_INDEXING, 'false'),
                'description' => 'Allow search engines to index this panel (when disabled, we send noindex,nofollow).',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'seo',
            ],
            // PWA Settings
            ConfigInterface::APP_PWA_ENABLED => [
                'name' => ConfigInterface::APP_PWA_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_PWA_ENABLED, 'false'),
                'description' => 'Allow users to install the panel as an app on desktop, Android, and iOS',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'pwa',
            ],
            ConfigInterface::APP_PWA_SHORT_NAME => [
                'name' => ConfigInterface::APP_PWA_SHORT_NAME,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_PWA_SHORT_NAME,
                        '',
                    ),
                'description' => 'Short name under the home-screen icon (falls back to app name)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'My Panel',
                'validation' => 'nullable|string|max:12',
                'options' => [],
                'category' => 'pwa',
            ],
            ConfigInterface::APP_PWA_DESCRIPTION => [
                'name' => ConfigInterface::APP_PWA_DESCRIPTION,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_PWA_DESCRIPTION,
                        '',
                    ),
                'description' => 'PWA description (falls back to SEO description, then app name)',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => 'Manage your servers on the go.',
                'validation' => 'nullable|string|max:500',
                'options' => [],
                'category' => 'pwa',
            ],
            ConfigInterface::APP_PWA_THEME_COLOR => [
                'name' => ConfigInterface::APP_PWA_THEME_COLOR,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::APP_PWA_THEME_COLOR,
                        '#000000',
                    ),
                'description' => 'Theme color for the PWA browser bar',
                'type' => 'text',
                'required' => true,
                'placeholder' => '#000000',
                'validation' => 'required|string|max:7',
                'options' => [],
                'category' => 'pwa',
            ],
            ConfigInterface::APP_PWA_BG_COLOR => [
                'name' => ConfigInterface::APP_PWA_BG_COLOR,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_PWA_BG_COLOR, '#ffffff'),
                'description' => 'Background color for the PWA splash screen',
                'type' => 'text',
                'required' => true,
                'placeholder' => '#ffffff',
                'validation' => 'required|string|max:7',
                'options' => [],
                'category' => 'pwa',
            ],
            ConfigInterface::APP_PWA_PUSH_ENABLED => [
                'name' => ConfigInterface::APP_PWA_PUSH_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_PWA_PUSH_ENABLED, 'false'),
                'description' => 'Allow users to enable Web Push notifications (requires PWA on; VAPID keys are generated automatically)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'pwa',
            ],
            ConfigInterface::APP_PWA_VAPID_SUBJECT => [
                'name' => ConfigInterface::APP_PWA_VAPID_SUBJECT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_PWA_VAPID_SUBJECT, ''),
                'description' => 'VAPID contact (mailto:you@example.com or https://your.panel). Leave blank to use mailto:noreply@APP_URL host',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'mailto:admin@example.com',
                'validation' => 'nullable|string|max:255',
                'options' => [],
                'category' => 'pwa',
            ],
            ConfigInterface::APP_PWA_VAPID_PUBLIC => [
                'name' => ConfigInterface::APP_PWA_VAPID_PUBLIC,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::APP_PWA_VAPID_PUBLIC, ''),
                'description' => 'VAPID public key (auto-generated when Web Push is enabled; read-only)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Generated automatically',
                'validation' => 'nullable|string|max:255',
                'options' => [],
                'category' => 'pwa',
            ],

            ConfigInterface::CHATBOT_AI_PROVIDER => [
                'name' => ConfigInterface::CHATBOT_AI_PROVIDER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_AI_PROVIDER, 'basic'),
                'description' => 'AI provider for the chatbot',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'basic',
                'validation' => 'required|string|max:255',
                'options' => [
                    'basic',
                    'google_gemini',
                    'openrouter',
                    'openai',
                    'ollama',
                    'grok',
                    'perplexity',
                ],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_TEMPERATURE => [
                'name' => ConfigInterface::CHATBOT_TEMPERATURE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_TEMPERATURE, '0.7'),
                'description' => 'Temperature for AI responses (0.0-1.0). Lower = more focused, Higher = more creative',
                'type' => 'number',
                'required' => false,
                'placeholder' => '0.7',
                'validation' => 'numeric|min:0|max:1',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_MAX_TOKENS => [
                'name' => ConfigInterface::CHATBOT_MAX_TOKENS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_MAX_TOKENS, '2048'),
                'description' => 'Maximum number of tokens in AI responses',
                'type' => 'number',
                'required' => false,
                'placeholder' => '2048',
                'validation' => 'integer|min:1|max:8192',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_MAX_HISTORY => [
                'name' => ConfigInterface::CHATBOT_MAX_HISTORY,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_MAX_HISTORY, '10'),
                'description' => 'Maximum number of previous messages to include in context',
                'type' => 'number',
                'required' => false,
                'placeholder' => '10',
                'validation' => 'integer|min:1|max:50',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_GOOGLE_AI_API_KEY => [
                'name' => ConfigInterface::CHATBOT_GOOGLE_AI_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::CHATBOT_GOOGLE_AI_API_KEY,
                    '',
                ),
                'description' => 'Google AI Studio API key for Gemini',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'sensitive' => true,
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_GOOGLE_AI_MODEL => [
                'name' => ConfigInterface::CHATBOT_GOOGLE_AI_MODEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_GOOGLE_AI_MODEL,
                        'gemini-2.5-flash',
                    ),
                'description' => 'Google Gemini model to use (e.g., gemini-2.5-flash, gemini-2.5-pro)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'gemini-2.5-flash',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_OPENROUTER_API_KEY => [
                'name' => ConfigInterface::CHATBOT_OPENROUTER_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::CHATBOT_OPENROUTER_API_KEY,
                    '',
                ),
                'description' => 'OpenRouter API key',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'sensitive' => true,
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_OPENROUTER_MODEL => [
                'name' => ConfigInterface::CHATBOT_OPENROUTER_MODEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_OPENROUTER_MODEL,
                        'openai/gpt-4o-mini',
                    ),
                'description' => 'OpenRouter model to use (e.g., openai/gpt-4o-mini, anthropic/claude-3-haiku)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'openai/gpt-4o-mini',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_OPENAI_API_KEY => [
                'name' => ConfigInterface::CHATBOT_OPENAI_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::CHATBOT_OPENAI_API_KEY,
                    '',
                ),
                'description' => 'OpenAI API key',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'sensitive' => true,
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_OPENAI_MODEL => [
                'name' => ConfigInterface::CHATBOT_OPENAI_MODEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_OPENAI_MODEL,
                        'gpt-4o-mini',
                    ),
                'description' => 'OpenAI model to use (e.g., gpt-4o-mini, gpt-4o, gpt-3.5-turbo)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'gpt-4o-mini',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_OPENAI_BASE_URL => [
                'name' => ConfigInterface::CHATBOT_OPENAI_BASE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_OPENAI_BASE_URL,
                        'https://api.openai.com',
                    ),
                'description' => 'OpenAI base URL (e.g., https://api.openai.com)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://api.openai.com',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_PERPLEXITY_API_KEY => [
                'name' => ConfigInterface::CHATBOT_PERPLEXITY_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::CHATBOT_PERPLEXITY_API_KEY,
                    '',
                ),
                'description' => 'Perplexity API key',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'Enter API key to change',
                'validation' => 'string|max:255',
                'options' => [],
                'sensitive' => true,
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_PERPLEXITY_MODEL => [
                'name' => ConfigInterface::CHATBOT_PERPLEXITY_MODEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_PERPLEXITY_MODEL,
                        'sonar-pro',
                    ),
                'description' => 'Perplexity model to use (e.g., sonar-pro, sonar-small-chat)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'sonar-pro',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_PERPLEXITY_BASE_URL => [
                'name' => ConfigInterface::CHATBOT_PERPLEXITY_BASE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_PERPLEXITY_BASE_URL,
                        'https://api.perplexity.ai',
                    ),
                'description' => 'Perplexity base URL (e.g., https://api.perplexity.ai)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'https://api.perplexity.ai',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_SYSTEM_PROMPT => [
                'name' => ConfigInterface::CHATBOT_SYSTEM_PROMPT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_SYSTEM_PROMPT, ''),
                'description' => 'System prompt to prepend to all messages (optional)',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => 'You are a helpful assistant for FeatherPanel...',
                'validation' => 'string|max:1000',
                'max_length' => 1000,
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_USER_PROMPT => [
                'name' => ConfigInterface::CHATBOT_USER_PROMPT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CHATBOT_USER_PROMPT, ''),
                'description' => 'User context prompt to append to all messages (optional)',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => 'User is an admin with full access...',
                'validation' => 'string|max:1000',
                'max_length' => 1000,
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_OLLAMA_BASE_URL => [
                'name' => ConfigInterface::CHATBOT_OLLAMA_BASE_URL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_OLLAMA_BASE_URL,
                        'http://localhost:11434',
                    ),
                'description' => 'Ollama server base URL (e.g., http://localhost:11434)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'http://localhost:11434',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_OLLAMA_MODEL => [
                'name' => ConfigInterface::CHATBOT_OLLAMA_MODEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_OLLAMA_MODEL,
                        'llama3.2',
                    ),
                'description' => 'Ollama model to use (e.g., llama3.2, mistral, codellama)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'llama3.2',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_GROK_API_KEY => [
                'name' => ConfigInterface::CHATBOT_GROK_API_KEY,
                'value' => $this->maskSensitiveSetting(
                    ConfigInterface::CHATBOT_GROK_API_KEY,
                    '',
                ),
                'description' => 'xAI (Grok) API key',
                'type' => 'password',
                'required' => false,
                'placeholder' => 'xai-...',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::CHATBOT_GROK_MODEL => [
                'name' => ConfigInterface::CHATBOT_GROK_MODEL,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CHATBOT_GROK_MODEL,
                        'grok-2-1212',
                    ),
                'description' => 'xAI (Grok) model to use (e.g., grok-2-1212, grok-beta, grok-vision-beta)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'grok-2-1212',
                'validation' => 'string|max:255',
                'options' => [],
                'category' => 'chatbot',
            ],
            ConfigInterface::STATUS_PAGE_ENABLED => [
                'name' => ConfigInterface::STATUS_PAGE_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::STATUS_PAGE_ENABLED, 'false'),
                'description' => 'Enable the user-facing status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::MAINTENANCE_MODE_ENABLED => [
                'name' => ConfigInterface::MAINTENANCE_MODE_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::MAINTENANCE_MODE_ENABLED, 'false'),
                'description' => 'Maintenance mode: only staff with admin dashboard access can use the panel. Everyone else sees the maintenance notice and the status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::MAINTENANCE_MODE_MESSAGE => [
                'name' => ConfigInterface::MAINTENANCE_MODE_MESSAGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::MAINTENANCE_MODE_MESSAGE, ''),
                'description' => 'Message shown to users during maintenance (optional)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'We are upgrading the panel and will be back shortly.',
                'validation' => 'nullable|string|max:1000',
                'options' => [],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_PUBLIC_ENABLED => [
                'name' => ConfigInterface::STATUS_PAGE_PUBLIC_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_PUBLIC_ENABLED,
                        'true',
                    ),
                'description' => 'Allow unauthenticated users to access /status and /api/status publicly',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_NODE_STATUS => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_NODE_STATUS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_SHOW_NODE_STATUS,
                        'true',
                    ),
                'description' => 'Show node status (healthy/unhealthy counts) on status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_LOAD_USAGE => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_LOAD_USAGE,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_SHOW_LOAD_USAGE,
                        'true',
                    ),
                'description' => 'Show CPU, memory, and disk usage on status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_TOTAL_SERVERS => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_TOTAL_SERVERS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_SHOW_TOTAL_SERVERS,
                        'true',
                    ),
                'description' => 'Show total server count on status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_INDIVIDUAL_NODES => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_INDIVIDUAL_NODES,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_SHOW_INDIVIDUAL_NODES,
                        'false',
                    ),
                'description' => 'Show individual node details on status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_ALLOW_IFRAME => [
                'name' => ConfigInterface::STATUS_PAGE_ALLOW_IFRAME,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_ALLOW_IFRAME,
                        'false',
                    ),
                'description' => 'Allow the status page to be embedded in an iframe (disables X-Frame-Options: SAMEORIGIN)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_RAW_VALUES => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_RAW_VALUES,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_SHOW_RAW_VALUES,
                        'false',
                    ),
                'description' => 'Show raw resource values (CPU core count, RAM in GB, disk in GB) alongside percentage values on the status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_PLAYER_COUNT => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_PLAYER_COUNT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_SHOW_PLAYER_COUNT,
                        'false',
                    ),
                'description' => 'Show total online player count per node (sum of all players on all servers of that node)',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'false',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SERVERS_VISIBLE_BY_DEFAULT => [
                'name' => ConfigInterface::STATUS_PAGE_SERVERS_VISIBLE_BY_DEFAULT,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::STATUS_PAGE_SERVERS_VISIBLE_BY_DEFAULT,
                        'true',
                    ),
                'description' => 'Default "Show on Status Page" value for newly created servers. Existing servers are unchanged; set false to hide new servers from the public status page unless explicitly opted in.',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_WEB_NODES => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_WEB_NODES,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::STATUS_PAGE_SHOW_WEB_NODES, 'true'),
                'description' => 'Show web hosting (FeatherQuilld) node health on the public status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_VDS_NODES => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_VDS_NODES,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::STATUS_PAGE_SHOW_VDS_NODES, 'true'),
                'description' => 'Show VDS / Proxmox node health on the public status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_INCIDENTS => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_INCIDENTS,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::STATUS_PAGE_SHOW_INCIDENTS, 'true'),
                'description' => 'Show sanitized open node incidents (node down / disk full) on the status page',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::STATUS_PAGE_SHOW_MAP => [
                'name' => ConfigInterface::STATUS_PAGE_SHOW_MAP,
                'value' => $this->app->getConfig()->getSetting(ConfigInterface::STATUS_PAGE_SHOW_MAP, 'true'),
                'description' => 'Show a location map of game, web and VDS nodes that have coordinates',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'status_page',
            ],
            ConfigInterface::KNOWLEDGEBASE_ENABLED => [
                'name' => ConfigInterface::KNOWLEDGEBASE_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::KNOWLEDGEBASE_ENABLED,
                        'true',
                    ),
                'description' => 'Enable the knowledgebase feature for users',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'knowledgebase',
            ],
            ConfigInterface::KNOWLEDGEBASE_PUBLIC_ENABLED => [
                'name' => ConfigInterface::KNOWLEDGEBASE_PUBLIC_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::KNOWLEDGEBASE_PUBLIC_ENABLED,
                        'true',
                    ),
                'description' => 'Allow unauthenticated users to access /knowledgebase and /api/knowledgebase/* publicly',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'knowledgebase',
            ],
            ConfigInterface::KNOWLEDGEBASE_SHOW_CATEGORIES => [
                'name' => ConfigInterface::KNOWLEDGEBASE_SHOW_CATEGORIES,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::KNOWLEDGEBASE_SHOW_CATEGORIES,
                        'true',
                    ),
                'description' => 'Show category listings in knowledgebase',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'knowledgebase',
            ],
            ConfigInterface::KNOWLEDGEBASE_SHOW_ARTICLES => [
                'name' => ConfigInterface::KNOWLEDGEBASE_SHOW_ARTICLES,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::KNOWLEDGEBASE_SHOW_ARTICLES,
                        'true',
                    ),
                'description' => 'Show article listings in knowledgebase',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'knowledgebase',
            ],
            ConfigInterface::KNOWLEDGEBASE_SHOW_ATTACHMENTS => [
                'name' => ConfigInterface::KNOWLEDGEBASE_SHOW_ATTACHMENTS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::KNOWLEDGEBASE_SHOW_ATTACHMENTS,
                        'true',
                    ),
                'description' => 'Show downloadable attachments in articles',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'knowledgebase',
            ],
            ConfigInterface::KNOWLEDGEBASE_SHOW_TAGS => [
                'name' => ConfigInterface::KNOWLEDGEBASE_SHOW_TAGS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::KNOWLEDGEBASE_SHOW_TAGS,
                        'true',
                    ),
                'description' => 'Show article tags in knowledgebase',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'knowledgebase',
            ],
            ConfigInterface::TICKET_SYSTEM_ENABLED => [
                'name' => ConfigInterface::TICKET_SYSTEM_ENABLED,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::TICKET_SYSTEM_ENABLED,
                        'true',
                    ),
                'description' => 'Enable or disable the ticket system feature',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'ticket_system',
            ],
            ConfigInterface::TICKET_SYSTEM_ALLOW_ATTACHMENTS => [
                'name' => ConfigInterface::TICKET_SYSTEM_ALLOW_ATTACHMENTS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::TICKET_SYSTEM_ALLOW_ATTACHMENTS,
                        'true',
                    ),
                'description' => 'Allow users to attach files to tickets',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'true',
                'validation' => 'required|string|max:255',
                'options' => ['true', 'false'],
                'category' => 'ticket_system',
            ],
            ConfigInterface::TICKET_SYSTEM_MAX_OPEN_TICKETS => [
                'name' => ConfigInterface::TICKET_SYSTEM_MAX_OPEN_TICKETS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::TICKET_SYSTEM_MAX_OPEN_TICKETS,
                        '10',
                    ),
                'description' => 'Maximum number of open tickets a user can have at once (0 = unlimited)',
                'type' => 'number',
                'required' => true,
                'placeholder' => '10',
                'validation' => 'required|integer|min:0|max:1000',
                'options' => [],
                'category' => 'ticket_system',
            ],
            ConfigInterface::CUSTOM_JS => [
                'name' => ConfigInterface::CUSTOM_JS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CUSTOM_JS,
                        '// dummy script - does nothing',
                    ),
                'description' => 'Custom JavaScript to inject into the page',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => '// dummy script - does nothing',
                'validation' => 'string',
                'options' => [],
                'category' => 'other',
            ],
            ConfigInterface::CUSTOM_CSS => [
                'name' => ConfigInterface::CUSTOM_CSS,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(
                        ConfigInterface::CUSTOM_CSS,
                        '/* dummy css - does nothing */',
                    ),
                'description' => 'Custom CSS to inject into the page',
                'type' => 'textarea',
                'required' => false,
                'placeholder' => '/* dummy css - does nothing */',
                'validation' => 'string',
                'options' => [],
                'category' => 'other',
            ],
            ConfigInterface::CACHE_DRIVER => [
                'name' => ConfigInterface::CACHE_DRIVER,
                'value' => $this->app
                    ->getConfig()
                    ->getSetting(ConfigInterface::CACHE_DRIVER, 'file'),
                'description' => 'Cache driver to use (file, redis) (redis is recommended for production) but redis can be unstable in some cases',
                'type' => 'select',
                'required' => true,
                'placeholder' => 'file',
                'validation' => 'required|string|max:255',
                'options' => ['file', 'redis'],
                'category' => 'other',
            ],
        ];
        $this->settings = array_merge($this->settings, \App\Services\Storage\StorageSettings::definitions(fn (string $k, string $d): string => $this->maskSensitiveSetting($k, $d)));
    }

    public function telemetryStatus(Request $request): Response
    {
        $options = UmamiTelemetry::configuration($this->app->getConfig());
        try {
            $state = (new UmamiTelemetryState(Database::getPdoConnection()))->status();
            $ready = true;
        } catch (\Throwable) {
            $state = ['last_attempt' => null, 'last_success' => null, 'last_result' => null, 'next_attempt' => null];
            $ready = false;
        }

        return ApiResponse::success([
            ...$state,
            'enabled' => $options['enabled'], 'configured' => $options['configured'],
            'environment_disabled' => $options['environment_disabled'], 'storage_ready' => $ready,
        ]);
    }

    #[OA\Get(
        path: '/api/admin/settings',
        summary: 'Get all settings',
        description: 'Retrieve all application settings organized by category. Can optionally filter by category using query parameter.',
        tags: ['Admin - Settings'],
        parameters: [
            new OA\Parameter(
                name: 'category',
                in: 'query',
                description: 'Filter settings by category',
                required: false,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['app', 'security', 'email', 'other'],
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Settings retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'settings',
                            type: 'object',
                            additionalProperties: new OA\AdditionalProperties(
                                ref: '#/components/schemas/Setting',
                            ),
                            description: 'All settings',
                        ),
                        new OA\Property(
                            property: 'categories',
                            type: 'object',
                            additionalProperties: new OA\AdditionalProperties(
                                type: 'object',
                            ),
                            description: 'Settings categories',
                        ),
                        new OA\Property(
                            property: 'organized_settings',
                            ref: '#/components/schemas/OrganizedSettings',
                            description: 'Settings organized by category',
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Insufficient permissions',
            ),
        ],
    ),]
    public function index(Request $request): Response
    {
        $category = $request->query->get('category');

        if ($category) {
            return $this->getSettingsByCategory($category);
        }

        $organizedSettings = $this->organizeSettingsByCategory();

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(SettingsEvent::onSettingsRetrieved(), [
                'settings' => $this->settings,
                'categories' => $this->settingsCategories,
                'organized_settings' => $organizedSettings,
            ]);
        }

        return ApiResponse::success(
            [
                'settings' => $this->settings,
                'categories' => $this->settingsCategories,
                'organized_settings' => $organizedSettings,
            ],
            'Settings fetched successfully',
            200,
        );
    }

    #[OA\Get(
        path: '/api/admin/settings/categories',
        summary: 'Get settings categories',
        description: 'Retrieve all available settings categories with their metadata.',
        tags: ['Admin - Settings'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Categories retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'categories',
                            type: 'object',
                            additionalProperties: new OA\AdditionalProperties(
                                ref: '#/components/schemas/SettingCategory',
                            ),
                            description: 'Settings categories',
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Insufficient permissions',
            ),
        ],
    ),]
    public function categories(Request $request): Response
    {
        $categories = [];

        foreach ($this->settingsCategories as $key => $category) {
            $categories[$key] = [
                'id' => $key,
                'name' => $category['name'],
                'description' => $category['description'],
                'icon' => $category['icon'],
                'settings_count' => count($category['settings']),
            ];
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SettingsEvent::onSettingsByCategoryRetrieved(),
                [
                    'categories' => $categories,
                ],
            );
        }

        return ApiResponse::success(
            ['categories' => $categories],
            'Categories fetched successfully',
            200,
        );
    }

    #[OA\Get(
        path: '/api/admin/settings/category/{category}',
        summary: 'Get settings by category',
        description: 'Retrieve all settings belonging to a specific category.',
        tags: ['Admin - Settings'],
        parameters: [
            new OA\Parameter(
                name: 'category',
                in: 'path',
                description: 'Category name',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['app', 'security', 'email', 'other'],
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Category settings retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'category',
                            type: 'object',
                            description: 'Category information',
                        ),
                        new OA\Property(
                            property: 'settings',
                            type: 'object',
                            additionalProperties: new OA\AdditionalProperties(
                                ref: '#/components/schemas/Setting',
                            ),
                            description: 'Settings in this category',
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Insufficient permissions',
            ),
            new OA\Response(
                response: 404,
                description: 'Category not found',
            ),
        ],
    ),]
    public function getSettingsByCategory(string $category): Response
    {
        if (!isset($this->settingsCategories[$category])) {
            return ApiResponse::error('Category not found', 'NOT_FOUND', 404);
        }

        $categorySettings = [];
        $categoryConfig = $this->settingsCategories[$category];

        foreach ($categoryConfig['settings'] as $settingKey) {
            if (isset($this->settings[$settingKey])) {
                $categorySettings[$settingKey] = $this->settings[$settingKey];
            }
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SettingsEvent::onSettingsByCategoryRetrieved(),
                [
                    'category' => $category,
                    'category_config' => $categoryConfig,
                    'settings' => $categorySettings,
                ],
            );
        }

        return ApiResponse::success(
            [
                'category' => $categoryConfig,
                'settings' => $categorySettings,
            ],
            'Category settings fetched successfully',
            200,
        );
    }

    #[OA\Get(
        path: '/api/admin/settings/{setting}',
        summary: 'Get specific setting',
        description: 'Retrieve a specific setting by its name/key.',
        tags: ['Admin - Settings'],
        parameters: [
            new OA\Parameter(
                name: 'setting',
                in: 'path',
                description: 'Setting name/key',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Setting retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'setting',
                            ref: '#/components/schemas/Setting',
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Insufficient permissions',
            ),
            new OA\Response(
                response: 404,
                description: 'Setting not found',
            ),
        ],
    ),]
    public function show(Request $request, string $setting): Response
    {
        if (!isset($this->settings[$setting])) {
            return ApiResponse::error('Setting not found', 'NOT_FOUND', 404);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(SettingsEvent::onSettingRetrieved(), [
                'setting_name' => $setting,
                'setting_data' => $this->settings[$setting],
            ]);
        }

        return ApiResponse::success(
            ['setting' => $this->settings[$setting]],
            'Setting fetched successfully',
            200,
        );
    }

    #[OA\Patch(
        path: '/api/admin/settings',
        summary: 'Update settings',
        description: 'Update multiple application settings with validation and activity logging.',
        tags: ['Admin - Settings'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                ref: '#/components/schemas/SettingsUpdate',
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Settings updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'message',
                            type: 'string',
                            description: 'Success message',
                        ),
                        new OA\Property(
                            property: 'updated_settings',
                            type: 'array',
                            items: new OA\Items(type: 'string'),
                            description: 'List of updated setting names',
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 400,
                description: 'Bad request - Invalid setting name, required field empty, or value too long',
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Insufficient permissions',
            ),
            new OA\Response(
                response: 500,
                description: 'Internal server error - Failed to update setting',
            ),
        ],
    ),]
    public function update(Request $request): Response
    {
        // Demo panels may change settings - periodic wipe / reset restores defaults.

        $raw = $request->getContent();
        $data = json_decode($raw ?? '', true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid JSON body', 'INVALID_JSON', 400);
        }

        // The collector destination is fixed; reject legacy overrides before saving anything.
        foreach (['umami_endpoint', 'umami_website_id'] as $key) {
            if (array_key_exists($key, $data)) {
                return ApiResponse::error('The telemetry destination cannot be changed', 'INVALID_SETTING', 400);
            }
        }

        $app = App::getInstance(true);
        $updatedSettings = [];

        $mailValidationError = $this->validateMailSettingsBeforeUpdate($data);
        if ($mailValidationError !== null) {
            return $mailValidationError;
        }

        // Custom JavaScript runs in every visitor's browser: changing it needs a confirmed session.
        if (array_key_exists(ConfigInterface::CUSTOM_JS, $data) && isset($this->settings[ConfigInterface::CUSTOM_JS])) {
            $normalizeJs = static fn (string $js): string => trim(str_replace("\r\n", "\n", $js));
            $incomingJs = $this->normalizeSettingValueForStorage($this->settings[ConfigInterface::CUSTOM_JS], $data[ConfigInterface::CUSTOM_JS]);
            $currentJs = (string) ($this->settings[ConfigInterface::CUSTOM_JS]['value'] ?? '');
            if ($normalizeJs((string) $incomingJs) !== $normalizeJs($currentJs)) {
                $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_CUSTOM_JS);
                if ($reauth !== null) {
                    return $reauth;
                }
            }
        }

        // Validate every setting first and save nothing until all of them are valid.
        $valuesToSave = [];
        foreach ($data as $setting => $value) {
            if (!is_string($setting) || !isset($this->settings[$setting])) {
                return ApiResponse::error(
                    'Invalid or unknown setting key',
                    'INVALID_SETTING',
                    400,
                );
            }

            $settingConfig = $this->settings[$setting];

            // VAPID keys are generated by the panel; ignore client writes to them.
            if (
                $setting === ConfigInterface::APP_PWA_VAPID_PUBLIC
                || $setting === ConfigInterface::APP_PWA_VAPID_PRIVATE
            ) {
                continue;
            }

            // Handle sensitive settings - only update if value is not masked
            if ($this->isSensitiveSetting($setting)) {
                // If the value is the masked value (••••••••), skip updating
                if ($value === '••••••••' || $value === '' || $value === null) {
                    $app->getLogger()->debug(
                        "Skipping sensitive setting update for {$setting} - value not changed",
                    );
                    continue;
                }
            }

            $stringValue = $this->normalizeSettingValueForStorage(
                $settingConfig,
                $value,
            );

            if ($setting === ConfigInterface::TELEMETRY && !in_array($stringValue, ['true', 'false'], true)) {
                return ApiResponse::error('Telemetry must be enabled or disabled', 'INVALID_SETTING_VALUE', 400);
            }

            // Module and importer switches only accept their listed options.
            if (
                in_array($setting, self::STRICT_OPTION_SETTINGS, true)
                && !in_array($stringValue, $settingConfig['options'] ?? [], true)
            ) {
                return ApiResponse::error("Invalid value for {$setting}", 'INVALID_SETTING_VALUE', 400);
            }

            // Without a working database the check would let everyone through unnoticed.
            if ($setting === ConfigInterface::VPN_DETECTION_PROVIDER && $stringValue === VpnGuard::PROVIDER_IP2PROXY) {
                $databaseProblem = (new Ip2ProxyDatabaseService())->problem();
                if ($databaseProblem !== null) {
                    $downloadError = (new Ip2ProxyDatabaseUpdater())->lastError();
                    $databaseProblem .= $downloadError !== null
                        ? '. Last automatic download: ' . $downloadError
                        : '. Add a file, or turn on the automatic download and wait a few minutes for it to finish.';

                    return ApiResponse::error($databaseProblem, 'VPN_DATABASE_UNAVAILABLE', 400);
                }
            }

            if ($setting === ConfigInterface::VPN_DETECTION_ALLOWED_IPS) {
                $allowedIpsError = IpAddressMatcher::validateAllowedIpsInput($stringValue);
                if ($allowedIpsError !== null) {
                    return ApiResponse::error($allowedIpsError, 'INVALID_SETTING_VALUE', 400);
                }
                $stringValue = IpAddressMatcher::normalizeAllowedIpsInput($stringValue);
            }

            // The reader clamps this to 30..3600, so a value outside that range would not be what is used.
            if (
                $setting === ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE
                && (preg_match('/^\d+$/', $stringValue) !== 1 || (int) $stringValue < 30 || (int) $stringValue > 3600)
            ) {
                return ApiResponse::error("{$setting} must be a whole number of seconds between 30 and 3600", 'INVALID_SETTING_VALUE', 400);
            }

            // The bandwidth reader clamps these, so a value outside the range would silently become another one.
            // The submitted value is checked as sent, because numeric normalization would round or
            // underflow values such as "0.99999999999999999" or "-1e-400" into accepted ones.
            $bandwidthRange = self::SERVER_BANDWIDTH_RANGES[$setting] ?? null;
            if ($bandwidthRange !== null) {
                $whole = self::wholeNumberFromRequest($value);
                if ($whole === null || $whole < $bandwidthRange[0] || $whole > $bandwidthRange[1]) {
                    return ApiResponse::error("{$setting} must be a whole number from {$bandwidthRange[0]} to {$bandwidthRange[1]}", 'INVALID_SETTING_VALUE', 400);
                }
                $stringValue = (string) $whole;
            }

            // Basic validation (use normalized string so 0 / "false" are handled correctly)
            if ($settingConfig['required'] && $stringValue === '') {
                return ApiResponse::error(
                    "Setting {$setting} is required",
                    'BAD_REQUEST',
                    400,
                );
            }

            // Match UI "max length" as Unicode characters, not raw bytes (strlen breaks UTF-8 prompts)
            $maxLength = $settingConfig['max_length'] ?? 255;
            if (
                $stringValue !== ''
                && $this->settingValueTextLength($stringValue) > $maxLength
            ) {
                return ApiResponse::error(
                    "Setting {$setting} value is too long (max {$maxLength} characters)",
                    'BAD_REQUEST',
                    400,
                );
            }

            $valuesToSave[$setting] = $stringValue;
        }

        // Every submitted value is valid: save them only now, so that a rejected
        // request leaves all settings as they were.
        foreach ($valuesToSave as $setting => $stringValue) {
            $app->getLogger()->debug(
                "Updating setting: {$setting} with value: " .
                    ($this->isSensitiveSetting($setting)
                        ? '[MASKED]'
                        : $stringValue),
            );

            if ($app->getConfig()->setSetting($setting, $stringValue)) {
                $updatedSettings[] = $setting;
            } else {
                return ApiResponse::error(
                    "Failed to update setting: {$setting}",
                    'INTERNAL_SERVER_ERROR',
                    500,
                );
            }
        }

        // Log the activity
        if (!empty($updatedSettings)) {
            if (
                in_array(ConfigInterface::APP_PWA_PUSH_ENABLED, $updatedSettings, true)
                && $app->getConfig()->getSetting(ConfigInterface::APP_PWA_PUSH_ENABLED, 'false') === 'true'
            ) {
                \App\Services\Notifications\WebPushNotifier::ensureVapidKeys();
            }

            if (
                in_array(ConfigInterface::CUSTOM_CSS, $updatedSettings, true)
                || in_array(ConfigInterface::CUSTOM_JS, $updatedSettings, true)
            ) {
                \App\Cache\Cache::forget('plugin_css_bundle');
                \App\Cache\Cache::forget('plugin_js_bundle');
            }

            Activity::createActivity([
                'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
                'name' => 'update_settings',
                'context' => 'Updated settings: ' . implode(', ', $updatedSettings),
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            // Emit event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(SettingsEvent::onSettingsUpdated(), [
                    'updated_settings' => $updatedSettings,
                    'settings_data' => $data,
                    'user' => $request->attributes->get('user'),
                ]);
            }

            // Publish a Redis notification so other services can reload settings
            try {
                $redis = $app->getRedisConnection();
                if ($redis !== null) {
                    $redis->publish(
                        'featherpanel:settings:reload',
                        json_encode(['reason' => 'settings_updated']),
                    );
                    $app->getLogger()->debug(
                        'Published settings reload notification to Redis channel featherpanel:settings:reload',
                    );
                }
            } catch (\Throwable $e) {
                $app->getLogger()->error(
                    'Failed to publish settings reload notification to Redis: ' .
                        $e->getMessage(),
                );
            }
        }

        return ApiResponse::success(
            [
                'message' => 'Settings updated successfully',
                'updated_settings' => $updatedSettings,
            ],
            'Settings updated successfully',
            200,
        );
    }

    /**
     * Get the AI system prompt from the system-prompt.txt file.
     *
     * @param Request $request The HTTP request
     *
     * @return Response The HTTP response
     */
    #[OA\Get(
        path: '/api/admin/settings/chatbot/system-prompt',
        summary: 'Get AI system prompt',
        description: 'Retrieve the AI system prompt from the system-prompt.txt file.',
        tags: ['Admin - Settings'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'System prompt retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'system_prompt',
                            type: 'string',
                            description: 'The system prompt content',
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 401,
                description: 'Unauthorized - User not authenticated',
            ),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Admin access required',
            ),
            new OA\Response(
                response: 404,
                description: 'Not found - System prompt file not found',
            ),
            new OA\Response(
                response: 500,
                description: 'Internal server error - Failed to read system prompt',
            ),
        ],
    ),]
    public function getSystemPrompt(Request $request): Response
    {
        // Path relative to app directory: app/Services/Chatbot/system-prompt.txt
        // From app/Controllers/Admin/ we need to go up 2 levels to app/, then into Services/Chatbot/
        $systemPromptPath =
            __DIR__ . '/../../Services/Chatbot/system-prompt.txt';

        if (!file_exists($systemPromptPath)) {
            return ApiResponse::error(
                'System prompt file not found',
                'FILE_NOT_FOUND',
                404,
            );
        }

        $systemPrompt = file_get_contents($systemPromptPath);

        if ($systemPrompt === false) {
            return ApiResponse::error(
                'Failed to read system prompt file',
                'READ_ERROR',
                500,
            );
        }

        return ApiResponse::success([
            'system_prompt' => $systemPrompt,
        ]);
    }

    #[OA\Post(
        path: '/api/admin/settings/upload-image',
        summary: 'Upload an image attachment for settings fields',
        description: 'Upload a JPG/PNG/GIF/WebP image (max 5MB) into /attachments/settings and return its public URL.',
        tags: ['Admin - Settings'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    required: ['image'],
                    properties: [
                        new OA\Property(property: 'image', type: 'string', format: 'binary'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Image uploaded successfully'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 500, description: 'Failed to save file'),
        ]
    )]
    public function uploadImage(Request $request): Response
    {
        if (!$request->files->has('image')) {
            return ApiResponse::error('No image file provided', 'NO_FILE_PROVIDED', 400);
        }

        $file = $request->files->get('image');
        if (!$file || !$file->isValid()) {
            return ApiResponse::error('Invalid file upload', 'INVALID_FILE', 400);
        }

        if ($file->getSize() > 5 * 1024 * 1024) {
            return ApiResponse::error('File size too large. Maximum size is 5MB', 'FILE_TOO_LARGE', 400);
        }

        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (!in_array($file->getMimeType(), $allowedTypes, true)) {
            return ApiResponse::error('Invalid file type. Allowed types: JPG, PNG, GIF, WebP', 'INVALID_FILE_TYPE', 400);
        }

        $attachmentsDir = APP_PUBLIC . '/attachments/settings/';
        if (!is_dir($attachmentsDir) && !mkdir($attachmentsDir, 0755, true) && !is_dir($attachmentsDir)) {
            return ApiResponse::error('Failed to create attachments directory', 'SAVE_FAILED', 500);
        }

        $extension = $file->guessExtension() ?: 'png';
        $filename = uniqid('settings_', true) . '.' . $extension;
        $filePath = $attachmentsDir . $filename;

        try {
            $file->move($attachmentsDir, $filename);
            @chmod($filePath, 0644);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to save file: ' . $e->getMessage(), 'SAVE_FAILED', 500);
        }

        $baseUrl = $this->app->getConfig()->getSetting(
            ConfigInterface::APP_URL,
            'https://featherpanel.mythical.systems'
        );
        $url = rtrim((string) $baseUrl, '/') . '/attachments/settings/' . $filename;

        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'upload_settings_image',
            'context' => 'Uploaded settings image: ' . $filename,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([
            'url' => $url,
            'filename' => $filename,
        ], 'Image uploaded successfully', 201);
    }

    #[OA\Post(
        path: '/api/admin/settings/email/test',
        summary: 'Send test email to current user',
        description: 'Send a test email to the currently authenticated user to verify email configuration (SMTP or HTTP API providers).',
        tags: ['Admin - Settings'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Test email queued successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'message',
                            type: 'string',
                            description: 'Success message',
                        ),
                        new OA\Property(
                            property: 'queue_id',
                            type: 'integer',
                            description: 'Mail queue ID',
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 400,
                description: 'Bad request - email not enabled or user has no email',
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Insufficient permissions',
            ),
            new OA\Response(
                response: 500,
                description: 'Internal server error - Failed to queue test email',
            ),
        ],
    ),]
    public function sendTestEmail(Request $request): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        $user = $request->attributes->get('user');
        if (!$user || empty($user['email'])) {
            return ApiResponse::error(
                'User email not found',
                'USER_EMAIL_NOT_FOUND',
                400,
            );
        }

        // Check if outbound mail is enabled
        $smtpEnabled = $this->app
            ->getConfig()
            ->getSetting(ConfigInterface::SMTP_ENABLED, 'false');
        if ($smtpEnabled !== 'true') {
            return ApiResponse::error(
                'Email is not enabled. Please enable and configure email settings first.',
                'SMTP_NOT_ENABLED',
                400,
            );
        }

        $appName = $this->app
            ->getConfig()
            ->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel');
        $appUrl = $this->app
            ->getConfig()
            ->getSetting(
                ConfigInterface::APP_URL,
                'https://featherpanel.mythical.systems',
            );

        // Create test email content
        $sentAt = date('Y-m-d H:i:s');
        $subject = '[TEST] Email Configuration Test from ' . $appName;
        $mailUser = [
            'username' => MailTemplateRenderer::escape($user['username'] ?? ''),
            'email' => MailTemplateRenderer::escape($user['email'] ?? ''),
        ];
        $mailAppName = MailTemplateRenderer::escape($appName);
        $mailAppUrl = MailTemplateRenderer::escape($appUrl);
        $body = <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Test Email</title>
        </head>
        <body style="margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; background-color: #f5f5f5;">
            <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f5f5f5; padding: 40px 20px;">
                <tr>
                    <td align="center">
                        <table width="600" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1);">
                            <tr>
                                <td style="padding: 40px 40px 30px 40px; text-align: center; border-bottom: 3px solid #8b5cf6;">
                                    <h1 style="margin: 0; color: #1f2937; font-size: 28px; font-weight: 600;">✉️ Test Email</h1>
                                </td>
                            </tr>
                            <tr>
                                <td style="padding: 40px;">
                                    <p style="margin: 0 0 20px 0; color: #374151; font-size: 16px; line-height: 1.6;">
                                        Hello <strong>{$mailUser['username']}</strong>,
                                    </p>
                                    <p style="margin: 0 0 20px 0; color: #374151; font-size: 16px; line-height: 1.6;">
                                        This is a test email from <strong>{$mailAppName}</strong> to verify that your email configuration is working correctly.
                                    </p>
                                    <div style="background-color: #f0fdf4; border-left: 4px solid #10b981; padding: 16px; margin: 20px 0; border-radius: 4px;">
                                        <p style="margin: 0; color: #065f46; font-size: 14px; line-height: 1.5;">
                                            <strong>✓ Success!</strong> If you're reading this, your email settings are configured correctly and emails are being delivered successfully.
                                        </p>
                                    </div>
                                    <p style="margin: 20px 0 0 0; color: #6b7280; font-size: 14px; line-height: 1.6;">
                                        <strong>Email Details:</strong><br>
                                        • Recipient: {$mailUser['email']}<br>
                                        • Sent at: {$sentAt}<br>
                                        • From: {$mailAppName}
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <td style="padding: 30px 40px; background-color: #f9fafb; border-top: 1px solid #e5e7eb; border-radius: 0 0 8px 8px;">
                                    <p style="margin: 0 0 10px 0; color: #6b7280; font-size: 13px; text-align: center;">
                                        This is an automated test email from {$mailAppName}
                                    </p>
                                    <p style="margin: 0; color: #9ca3af; font-size: 12px; text-align: center;">
                                        <a href="{$mailAppUrl}" style="color: #8b5cf6; text-decoration: none;">{$mailAppUrl}</a>
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </body>
        </html>
        HTML;

        // Create mail queue entry
        $queueData = [
            'user_uuid' => $user['uuid'],
            'subject' => $subject,
            'body' => $body,
            'status' => 'pending',
            'locked' => 'false',
            'created_at' => date('Y-m-d H:i:s'),
            'deleted' => 'false',
        ];

        $queueId = \App\Chat\MailQueue::create($queueData);

        if ($queueId === true) {
            return ApiResponse::error(
                'Email disabled skipping enqueue/send',
                'SMTP_DISABLED',
                400,
            );
        }
        if ($queueId === false) {
            return ApiResponse::error(
                'Failed to queue test email',
                'FAILED_TO_QUEUE_EMAIL',
                500,
            );
        }

        // Create mail list entry
        $listData = [
            'queue_id' => $queueId,
            'user_uuid' => $user['uuid'],
            'created_at' => date('Y-m-d H:i:s'),
            'deleted' => 'false',
        ];

        if (!\App\Chat\MailList::create($listData)) {
            return ApiResponse::error(
                'Failed to create mail list entry',
                'FAILED_TO_CREATE_MAIL_LIST',
                500,
            );
        }

        // Log activity
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'send_test_email_settings',
            'context' => 'Sent test email from settings page to: ' . $user['email'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success(
            [
                'queue_id' => $queueId,
            ],
            'Test email queued successfully. Please check your inbox at ' .
                $user['email'],
            200,
        );
    }

    #[OA\Post(
        path: '/api/admin/settings/docker/update',
        summary: 'Trigger Docker panel update',
        description: 'Docker-only action that asks the local updater service to pull latest images and recreate containers.',
        tags: ['Admin - Settings'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Docker update started successfully',
            ),
            new OA\Response(
                response: 400,
                description: 'Bad request - not a Docker deployment',
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(
                response: 403,
                description: 'Forbidden - Insufficient permissions',
            ),
            new OA\Response(
                response: 500,
                description: 'Internal server error - updater service unavailable or misconfigured',
            ),
        ],
    ),]
    public function triggerDockerUpdate(Request $request): Response
    {
        if (!$this->isDockerDeployment()) {
            return ApiResponse::error(
                'Docker updates are available only for Docker deployments.',
                'DOCKER_DEPLOYMENT_REQUIRED',
                400,
            );
        }

        $input = json_decode((string) $request->getContent(), true);
        $input = is_array($input) ? $input : [];

        $channel = isset($input['channel']) ? strtolower(trim((string) $input['channel'])) : '';
        if ($channel !== '' && !in_array($channel, ['stable', 'dev'], true)) {
            return ApiResponse::error('Channel must be "stable" or "dev".', 'DOCKER_UPDATE_INVALID_CHANNEL', 400);
        }
        $branch = isset($input['branch']) ? trim((string) $input['branch']) : '';
        if ($branch !== '' && preg_match('/^[A-Za-z0-9._\/-]{1,100}$/', $branch) !== 1) {
            return ApiResponse::error('Invalid branch name.', 'DOCKER_UPDATE_INVALID_BRANCH', 400);
        }
        $sha = isset($input['sha']) ? trim((string) $input['sha']) : '';
        if ($sha !== '' && preg_match('/^[0-9a-fA-F]{7,40}$/', $sha) !== 1) {
            return ApiResponse::error('Commit SHA must be 7-40 hex characters.', 'DOCKER_UPDATE_INVALID_SHA', 400);
        }

        $user = $request->attributes->get('user');
        $payload = [
            'requested_by' => [
                'uuid' => $user['uuid'] ?? null,
                'username' => $user['username'] ?? null,
                'email' => $user['email'] ?? null,
            ],
            'requested_at' => date('c'),
        ];
        if ($channel !== '') {
            $payload['channel'] = $channel;
        }
        if ($channel === 'dev' && $branch !== '') {
            $payload['branch'] = $branch;
        }
        if ($channel === 'dev' && $sha !== '') {
            $payload['sha'] = $sha;
        }
        if (array_key_exists('backup', $input)) {
            $payload['backup'] = (bool) $input['backup'];
        }

        // The FeatherCLI updater answers right away (202) and runs the update in the background.
        // The legacy socat updater answers only when done, so keep a long timeout for it.
        [$statusCode, $decodedResponse, $error] = $this->callDockerUpdater('POST', '/update', $payload, 600);
        if ($error !== null) {
            return $error;
        }

        if ($statusCode >= 200 && $statusCode < 300 && is_array($decodedResponse) && ($decodedResponse['success'] ?? false) === true) {
            Activity::createActivity([
                'user_uuid' => $user['uuid'] ?? null,
                'name' => 'trigger_docker_panel_update',
                'context' => 'Triggered Docker panel update from admin settings'
                    . ($channel !== '' ? ' (channel: ' . $channel . ($branch !== '' ? ', branch: ' . $branch : '') . ($sha !== '' ? ', sha: ' . $sha : '') . ')' : ''),
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            return ApiResponse::success(
                [
                    'updater' => $decodedResponse['data'] ?? null,
                    'async' => $statusCode === 202,
                ],
                (string) ($decodedResponse['message'] ?? 'Docker update started successfully.'),
                200,
            );
        }

        return $this->dockerUpdaterError($statusCode, $decodedResponse, 'Failed to trigger Docker update.', 'DOCKER_UPDATE_FAILED');
    }

    #[OA\Get(
        path: '/api/admin/settings/docker/updater',
        summary: 'Docker updater status',
        description: 'Release channel, branch, images and the latest update job, as reported by the host updater.',
        tags: ['Admin - Settings'],
        responses: [
            new OA\Response(response: 200, description: 'Updater status'),
            new OA\Response(response: 501, description: 'The host updater is too old for this feature'),
        ],
    )]
    public function getDockerUpdaterStatus(Request $request): Response
    {
        return $this->proxyDockerUpdaterGet('/status', 'Updater status');
    }

    #[OA\Get(
        path: '/api/admin/settings/docker/updater/job',
        summary: 'Docker update progress',
        description: 'Latest (or given) update job with its log. Pass since=<log_next> to receive only new lines.',
        tags: ['Admin - Settings'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'since', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Update job')],
    )]
    public function getDockerUpdateJob(Request $request): Response
    {
        $query = [];
        $id = (string) $request->query->get('id', '');
        if ($id !== '' && preg_match('/^[a-z0-9-]{1,40}$/', $id) === 1) {
            $query['id'] = $id;
        }
        $query['since'] = max(0, (int) $request->query->get('since', 0));

        return $this->proxyDockerUpdaterGet('/job?' . http_build_query($query), 'Update job');
    }

    #[OA\Get(
        path: '/api/admin/settings/docker/updater/branches',
        summary: 'Branches available for development builds',
        tags: ['Admin - Settings'],
        responses: [new OA\Response(response: 200, description: 'Branches')],
    )]
    public function getDockerUpdaterBranches(Request $request): Response
    {
        return $this->proxyDockerUpdaterGet('/branches', 'Branches');
    }

    private function proxyDockerUpdaterGet(string $path, string $label): Response
    {
        if (!$this->isDockerDeployment()) {
            return ApiResponse::error('Available only for Docker deployments.', 'DOCKER_DEPLOYMENT_REQUIRED', 400);
        }
        [$statusCode, $decoded, $error] = $this->callDockerUpdater('GET', $path, null, 15);
        if ($error !== null) {
            return $error;
        }
        if ($statusCode === 200 && is_array($decoded) && ($decoded['success'] ?? false) === true) {
            return ApiResponse::success($decoded['data'] ?? null, $label, 200);
        }
        // The socat updater from older installers only knows POST /update.
        if ($statusCode === 404 && !is_array($decoded['data'] ?? null) && ($decoded['message'] ?? '') === 'Not found') {
            return ApiResponse::error(
                'The host updater is too old for this. Run "feathercli install updater setup" on the server.',
                'DOCKER_UPDATER_OUTDATED',
                501,
            );
        }

        return $this->dockerUpdaterError($statusCode, $decoded, $label . ' unavailable.', 'DOCKER_UPDATER_ERROR');
    }

    /**
     * @param array<string,mixed>|null $body
     *
     * @return array{0:int,1:array<string,mixed>|null,2:Response|null}
     */
    private function callDockerUpdater(string $method, string $path, ?array $body, int $timeout): array
    {
        $updaterUrl = trim((string) App::env('DOCKER_UPDATER_URL', ''));
        $updaterToken = trim((string) App::env('DOCKER_UPDATER_TOKEN', ''));
        if ($updaterUrl === '' || $updaterToken === '') {
            return [0, null, ApiResponse::error(
                'Docker updater is not configured. Missing DOCKER_UPDATER_URL or DOCKER_UPDATER_TOKEN.',
                'DOCKER_UPDATER_NOT_CONFIGURED',
                500,
            )];
        }

        // DOCKER_UPDATER_URL points at /update; the other endpoints live next to it.
        $base = preg_replace('#/update/?$#', '', rtrim($updaterUrl, '/'));
        $content = $body === null ? null : json_encode($body);
        if ($body !== null && $content === false) {
            return [0, null, ApiResponse::error('Failed to build updater request payload.', 'DOCKER_UPDATER_PAYLOAD_ERROR', 500)];
        }

        $http = [
            'method' => $method,
            'header' => implode("\r\n", array_filter([
                $content !== null ? 'Content-Type: application/json' : null,
                'X-Featherpanel-Update-Token: ' . $updaterToken,
            ])),
            'timeout' => $timeout,
            'ignore_errors' => true,
        ];
        if ($content !== null) {
            $http['content'] = $content;
        }

        $responseBody = @file_get_contents($base . $path, false, stream_context_create(['http' => $http]));
        // PHP 8.4+: http_get_last_response_headers() replaces the magic $http_response_header.
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        if ($responseBody === false && empty($headers)) {
            $this->app->getLogger()->error('Docker updater request failed: ' . $method . ' ' . $path);

            return [0, null, ApiResponse::error(
                'The host updater is not reachable. Check "systemctl status featherpanel-docker-updater" on the server.',
                'DOCKER_UPDATER_REQUEST_FAILED',
                502,
            )];
        }

        $decoded = null;
        if (is_string($responseBody) && $responseBody !== '') {
            $json = json_decode($responseBody, true);
            if (is_array($json)) {
                $decoded = $json;
            }
        }

        return [$this->extractStatusCodeFromHttpHeaders($headers), $decoded, null];
    }

    /**
     * @param array<string,mixed>|null $decoded
     */
    private function dockerUpdaterError(int $statusCode, ?array $decoded, string $fallback, string $code): Response
    {
        $message = is_array($decoded) && isset($decoded['message']) && is_string($decoded['message']) ? $decoded['message'] : $fallback;

        return ApiResponse::error(
            $message,
            $statusCode === 409 ? 'DOCKER_UPDATE_RUNNING' : $code,
            $statusCode >= 400 ? $statusCode : 500,
            [
                'updater_status' => $statusCode,
                'updater_response' => $decoded,
            ],
        );
    }

    /**
     * Locale codes offered for app_locale_default (from mapping.json + installed files).
     *
     * @return list<string>
     */
    private function getAvailableLocaleOptions(): array
    {
        $codes = ['en'];
        $publicRoot = defined('APP_PUBLIC') ? \APP_PUBLIC : dirname(__DIR__, 3) . '/public';
        $translationsDir = $publicRoot . '/translations';
        $mappingPath = $translationsDir . '/mapping.json';

        if (is_file($mappingPath)) {
            $raw = file_get_contents($mappingPath);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                foreach (array_keys($decoded) as $code) {
                    $normalized = strtolower(str_replace('_', '-', (string) $code));
                    if ($normalized !== '' && !in_array($normalized, $codes, true)) {
                        $codes[] = $normalized;
                    }
                }
            }
        }

        if (is_dir($translationsDir)) {
            foreach (scandir($translationsDir) ?: [] as $file) {
                if (!preg_match('/^([a-z]{2}(?:[-_][a-z]{2})?)\.json$/i', $file, $matches)) {
                    continue;
                }
                $normalized = strtolower(str_replace('_', '-', $matches[1]));
                if ($normalized !== '' && !in_array($normalized, $codes, true)) {
                    $codes[] = $normalized;
                }
            }
        }

        sort($codes);
        // Keep English first for admin UX.
        $codes = array_values(array_unique(array_merge(['en'], array_diff($codes, ['en']))));

        return $codes;
    }

    private function isDockerDeployment(): bool
    {
        $flag = strtolower(trim((string) App::env('PANEL_DOCKER_DEPLOYMENT', 'false')));

        return in_array($flag, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param array<int,string> $headers
     */
    private function extractStatusCodeFromHttpHeaders(array $headers): int
    {
        if (empty($headers)) {
            return 0;
        }

        $statusLine = $headers[0];
        if (preg_match('/\s(\d{3})\s/', $statusLine, $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }

    private function organizeSettingsByCategory(): array
    {
        $organized = [];

        foreach ($this->settingsCategories as $categoryKey => $categoryConfig) {
            $organized[$categoryKey] = [
                'category' => $categoryConfig,
                'settings' => [],
            ];

            foreach ($categoryConfig['settings'] as $settingKey) {
                if (isset($this->settings[$settingKey])) {
                    $organized[$categoryKey]['settings'][$settingKey] =
                        $this->settings[$settingKey];
                }
            }
        }

        return $organized;
    }

    /**
     * Validate outbound mail settings using the merged request + existing config before writes.
     *
     * @param array<string,mixed> $data Keys submitted in this request
     */
    private function validateMailSettingsBeforeUpdate(array $data): ?Response
    {
        $mailKeys = [
            ConfigInterface::SMTP_ENABLED,
            ConfigInterface::MAIL_TRANSPORT,
            ConfigInterface::SMTP_HOST,
            ConfigInterface::SMTP_PORT,
            ConfigInterface::SMTP_USER,
            ConfigInterface::SMTP_FROM,
            ConfigInterface::MAIL_API_KEY,
            ConfigInterface::MAIL_API_DOMAIN,
            ConfigInterface::MAIL_API_REGION,
        ];
        $touchedMail = false;
        foreach ($mailKeys as $key) {
            if (array_key_exists($key, $data)) {
                $touchedMail = true;
                break;
            }
        }
        if (!$touchedMail) {
            return null;
        }

        $config = $this->app->getConfig();
        $resolve = function (string $key, string $default = '') use ($data, $config): string {
            if (!array_key_exists($key, $data)) {
                return (string) $config->getSetting($key, $default);
            }
            $value = $data[$key];
            if ($this->isSensitiveSetting($key) && ($value === '••••••••' || $value === '' || $value === null)) {
                return (string) $config->getSetting($key, $default);
            }
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }
            if (is_array($value) || is_object($value)) {
                return $default;
            }

            return trim((string) $value);
        };

        $enabled = $resolve(ConfigInterface::SMTP_ENABLED, 'false') === 'true';
        if (!$enabled) {
            return null;
        }

        $transport = strtolower($resolve(ConfigInterface::MAIL_TRANSPORT, 'smtp'));
        $from = $resolve(ConfigInterface::SMTP_FROM, '');
        if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::error(
                'A valid From address (smtp_from) is required when email is enabled',
                'MAIL_FROM_REQUIRED',
                400,
            );
        }

        $apiTransports = [
            'resend',
            'sendgrid',
            'mailgun',
            'postmark',
            'brevo',
            'mailersend',
            'sparkpost',
            'ses',
            'mailkube',
        ];

        if ($transport === 'smtp') {
            $host = $resolve(ConfigInterface::SMTP_HOST, '');
            if ($host === '') {
                return ApiResponse::error(
                    'SMTP host is required when mail transport is smtp',
                    'MAIL_SMTP_HOST_REQUIRED',
                    400,
                );
            }

            return null;
        }

        if (!in_array($transport, $apiTransports, true)) {
            return ApiResponse::error(
                'Invalid mail_transport value',
                'INVALID_MAIL_TRANSPORT',
                400,
            );
        }

        $apiKey = $resolve(ConfigInterface::MAIL_API_KEY, '');
        if ($apiKey === '') {
            return ApiResponse::error(
                'API key (mail_api_key) is required for HTTP mail providers',
                'MAIL_API_KEY_REQUIRED',
                400,
            );
        }

        if ($transport === 'mailgun') {
            $domain = $resolve(ConfigInterface::MAIL_API_DOMAIN, '');
            if ($domain === '') {
                return ApiResponse::error(
                    'Mailgun sending domain (mail_api_domain) is required',
                    'MAIL_API_DOMAIN_REQUIRED',
                    400,
                );
            }
        }

        if ($transport === 'ses') {
            $region = $resolve(ConfigInterface::MAIL_API_REGION, '');
            if ($region === '') {
                return ApiResponse::error(
                    'AWS SES region (mail_api_region) is required (e.g. us-east-1)',
                    'MAIL_API_REGION_REQUIRED',
                    400,
                );
            }
            if (!str_contains($apiKey, ':')) {
                return ApiResponse::error(
                    'Amazon SES API key must be ACCESS_KEY:SECRET_KEY',
                    'MAIL_SES_KEY_FORMAT',
                    400,
                );
            }
        }

        return null;
    }

    /**
     * Normalize an incoming setting value to the string stored in the database.
     *
     * @param array<string,mixed> $settingConfig
     */
    private function normalizeSettingValueForStorage(
        array $settingConfig,
        mixed $value,
    ): string {
        if ($value === null) {
            return '';
        }
        if (is_array($value) || is_object($value)) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        $type = $settingConfig['type'] ?? 'text';
        if ($type === 'number') {
            if ($value === '' || !is_numeric($value)) {
                return '';
            }

            return (string) ($value + 0);
        }

        return (string) $value;
    }

    /**
     * A whole number as submitted: an integer, or a string of digits only.
     * Anything else (a float, a sign, an exponent, a decimal point) gives null.
     */
    private static function wholeNumberFromRequest(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,18}\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function settingValueTextLength(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    /**
     * Mask sensitive setting values for frontend display.
     */
    private function maskSensitiveSetting(
        string $settingKey,
        string $defaultValue = '',
    ): string {
        $actualValue = $this->app
            ->getConfig()
            ->getSetting($settingKey, $defaultValue);

        // If the setting has a value, mask it
        if (!empty($actualValue)) {
            return '••••••••'; // Masked value
        }

        return ''; // Empty value remains empty
    }

    /**
     * Check if a setting is sensitive.
     */
    private function isSensitiveSetting(string $settingKey): bool
    {
        return in_array($settingKey, $this->sensitiveSettings);
    }
}
