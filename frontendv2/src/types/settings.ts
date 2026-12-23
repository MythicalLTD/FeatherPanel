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

export interface AppSettings {
    app_developer_mode: string;
    /** When 'true', this panel is a public demo instance (wipes, limited features). */
    app_demo_yes?: string;
    app_name: string;
    app_timezone: string;
    cache_driver: string;
    chatbot_ai_provider: string;
    chatbot_enabled: string;
    /** Optional AI helper in file editor / crash console. Default true when chatbot is on. */
    chatbot_editor_helper_enabled?: string;
    knowledgebase_enabled: string;
    knowledgebase_public_enabled: string;
    /** Panel modules, 'false' turns a module off. Missing means enabled. */
    module_game_enabled?: string;
    module_web_enabled?: string;
    module_vds_enabled?: string;
    /** What users may change on their own WebSpaces. */
    web_allow_webplate_change?: string;
    web_allow_startup_change?: string;
    /** 'auto' (default), 'always' or 'hidden'. */
    pterodactyl_importer_visibility?: string;
    server_allow_allocation_select: string;
    server_allow_egg_change: string;
    server_allow_user_made_firewall: string;
    server_allow_user_made_import: string;
    server_allow_user_made_proxy: string;
    server_allow_user_made_fastdl: string;
    server_allow_user_made_subdomains: string;
    /** When true, users must set a panel subdomain before start/restart; IPs are redacted until then. */
    server_require_subdomain?: string;
    server_auto_start_on_node_reconnect?: string;
    server_auto_start_stagger_seconds?: string;
    server_auto_start_initial_delay_seconds?: string;
    server_allow_user_auto_start?: string;
    server_allow_user_server_deletion: string;
    server_hide_ips: string;
    smtp_enabled: string;
    status_page_enabled: string;
    maintenance_mode_enabled?: string;
    maintenance_mode_message?: string;
    status_page_public_enabled: string;
    status_page_allow_iframe?: string;
    status_page_show_raw_values?: string;
    status_page_show_player_count?: string;
    ticket_system_enabled: string;
    turnstile_enabled: string;
    turnstile_key_pub: string;
    captcha_provider: 'turnstile' | 'hcaptcha' | 'recaptcha' | 'friendlycaptcha';
    hcaptcha_site_key: string;
    recaptcha_site_key: string;
    /** Google reCAPTCHA: v2 (checkbox) or v3 (score). */
    recaptcha_version?: string;
    /** Minimum acceptable v3 score (0-1); server-enforced. */
    recaptcha_v3_min_score?: string;
    /** v3 action name; must match server setting. */
    recaptcha_v3_action?: string;
    friendly_captcha_site_key: string;
    app_url: string;
    branding_show_powered_by?: string;
    /** Premium: when false, hide the version badge in the sidebar */
    branding_show_version?: string;
    /** Premium: custom AI display name (empty = i18n default) */
    chatbot_display_name?: string;
    /** Premium: custom AI avatar URL (empty = panel logo) */
    chatbot_avatar_url?: string;
    /** Premium: JSON sidebar hide/order/custom links */
    sidebar_navigation_config?: string;
    app_logo_white: string;
    app_logo_dark: string;
    app_support_url: string;
    app_sso_redirect_path?: string;
    app_sso_token_lifetime_minutes?: string;
    api_clients_allow_public_key_auth?: string;
    linkedin_url: string;
    telegram_url: string;
    tiktok_url: string;
    twitter_url: string;
    whatsapp_url: string;
    youtube_url: string;
    discord_url: string;
    website_url: string;
    status_page_url: string;
    legal_tos: string;
    legal_privacy: string;
    registration_enabled: string;
    /** When true, email domain blocking uses featherpanel_blocked_email_domains */
    email_domain_blocking_enabled?: string;
    require_two_fa_admins: string;
    telemetry: string;
    discord_oauth_enabled: string;
    sso_google_enabled?: string;
    sso_github_enabled?: string;
    discord_oauth_client_id: string;
    oidc_enabled: string;
    oidc_provider_name?: string;
    server_allow_startup_change: string;
    server_allow_custom_docker_image: string;
    server_allow_subusers: string;
    server_allow_schedules: string;
    /** Admin-only: gates lifecycle hooks UI + execution (sidebar entry hidden when false). */
    server_lifecycle_hooks_enabled: string;
    /** Admin-only: gates Container Shell (docker exec) lifecycle steps. Default off (security). */
    server_lifecycle_hooks_container_shell_enabled: string;
    file_trash_enabled: string;
    /** Feature flags (on unless an admin switches them off). */
    node_viewer_enabled?: string;
    node_daemon_health_enabled?: string;
    node_diagnostics_enabled?: string;
    node_system_logs_enabled?: string;
    user_node_viewer_enabled?: string;
    server_database_browser_enabled?: string;
    server_file_history_enabled?: string;
    server_file_collaboration_enabled?: string;
    server_command_snippets_enabled?: string;
    server_crash_history_enabled?: string;
    teams_enabled?: string;
    server_groups_enabled?: string;
    file_trash_max_size_mb: string;
    file_trash_retention_days: string;
    /** Daily traffic stats and quotas per server (needs FeatherWings). */
    server_bandwidth_enabled?: string;
    server_proxy_max_per_server: string;
    server_allow_cross_realm_spell_change: string;
    avatar_provider: 'gravatar' | 'panel_logo' | 'ui_avatars' | 'robohash' | 'dicebear' | 'custom';
    avatar_custom_url?: string;
    user_allow_avatar_change: string;
    user_allow_username_change: string;
    user_allow_email_change: string;
    user_allow_first_name_change: string;
    user_allow_last_name_change: string;
    user_allow_api_keys_create: string;
    user_allow_account_deletion: string;
    user_account_deletion_mode: 'instant' | 'delayed' | 'after_services';
    user_account_deletion_delay_days: string;
    user_account_deletion_verify_2fa: string;
    user_account_deletion_verify_email_otp: string;
    chatbot_temperature: string;
    chatbot_max_tokens: string;
    chatbot_max_history: string;
    knowledgebase_show_categories: string;
    knowledgebase_show_articles: string;
    knowledgebase_show_attachments: string;
    knowledgebase_show_tags: string;
    ticket_system_allow_attachments: string;
    ticket_system_max_open_tickets: string;
    custom_js: string;
    custom_css: string;
    app_version: string;
    app_seo_title: string;
    app_seo_description: string;
    app_seo_keywords: string;
    app_seo_indexing?: string;
    app_pwa_enabled: string;
    app_pwa_short_name: string;
    app_pwa_description: string;
    app_pwa_theme_color: string;
    app_pwa_bg_color: string;
    app_pwa_push_enabled: string;
    app_pwa_vapid_public: string;
    /** Optional: default background image URL for all users (used as a starting point, users can still customize unless locked). */
    app_background_image_url?: string;
    /** Public source of the running code (AGPL-3.0 section 13). Empty means the upstream repository. */
    app_source_code_url?: string;
    /** When 'true', force the configured background image URL for all users. */
    app_background_lock?: string;
    /** Default UI locale for users who have not chosen a language (e.g. en, de). */
    app_locale_default?: string;
    /** When 'true', force the configured locale for all users. */
    app_locale_lock?: string;
    /** When 'true', show spell/egg banners on the server console header (legacy; prefer style). */
    app_server_spell_banner_enabled?: string;
    /** Header banner style: off | cover | strip | hero (default off). */
    app_server_spell_banner_style?: string;
    /** Server-page full panel background from spell banner: off | blend | replace (default off). Same layer as dashboard theme bg. */
    app_server_spell_banner_background?: string;
    /** Optional default accent color (purple, blue, etc.). */
    app_accent_color_default?: string;
    /** When 'true', force the configured accent color for all users. */
    app_accent_color_lock?: string;
    /** Optional default theme (light or dark). */
    app_theme_default?: string;
    /** When 'true', force the configured theme for all users. */
    app_theme_lock?: string;
    /** Default plugin theme pack id (`default` or `pluginId:themeId`). */
    app_theme_pack_default?: string;
    /** When 'true', force the configured theme pack for all users. */
    app_theme_pack_lock?: string;
    /** Active UI pack id (`pluginId:packId` or empty). */
    app_ui_pack_default?: string;
    /** When 'true', force the configured UI pack for all users. */
    app_ui_pack_lock?: string;
    /** Optional default background type (aurora, gradient, solid, image). */
    app_background_type_default?: string;
    /** When 'true', force the configured background type for all users. */
    app_background_type_lock?: string;
    /** Optional default backdrop blur in pixels (0-24). */
    app_backdrop_blur_default?: string;
    /** When 'true', force the configured backdrop blur for all users. */
    app_backdrop_blur_lock?: string;
    /** Optional default backdrop darken in percent (0-100). */
    app_backdrop_darken_default?: string;
    /** When 'true', force the configured backdrop darken for all users. */
    app_backdrop_darken_lock?: string;
    /** Optional default background image fit (cover, contain, fill). */
    app_background_image_fit_default?: string;
    /** When 'true', force the configured background image fit for all users. */
    app_background_image_fit_lock?: string;
    server_allow_user_backup_policy_edit: string;
    /** When 'true', enable passwordless email login with 6-digit OTP codes. */
    email_login_enabled?: string;
    /** Default login panel: local, ldap, email_code, discord, or oidc */
    login_default_method?: string;
    /** Comma-separated login method display order */
    login_methods_order?: string;
    /** Comma-separated login method ids to hide on the login page */
    login_hidden_methods?: string;
    oidc_allow_unverified_id_token?: string;
    /** Auth marketing tagline (auth-only; never falls back to SEO) */
    auth_shell_tagline?: string;
    /** Optional heading under brand on the marketing panel */
    auth_aside_title?: string;
    auth_login_headline?: string;
    auth_login_subheadline?: string;
    auth_register_headline?: string;
    auth_register_subheadline?: string;
    /** SSO / OIDC / Discord primary portal copy */
    auth_sso_headline?: string;
    auth_sso_subheadline?: string;
    /** When 'true', show Discord-style QR login */
    auth_show_qr_login?: string;
    /** When 'true', show left marketing panel on large screens */
    auth_show_marketing_panel?: string;
    /** Optional hero image for the auth marketing panel */
    auth_aside_image_url?: string;
    /** split | centered | spotlight */
    auth_template?: string;
    /** aurora | glass | minimal | contrast */
    auth_visual_preset?: string;
    /** comfortable | compact | dense */
    auth_form_density?: string;
    /** chips | stack | collapsed */
    auth_secondary_layout?: string;
    /** When 'true', show theme customizer on auth pages */
    auth_show_theme_customizer?: string;
    /** full | minimal | hidden */
    auth_footer_style?: string;
}

export interface CoreInfo {
    version: string;
    upstream: string;
    os: string;
    php_version: string;
    server_software: string;
    server_name: string;
    kernel: string;
    os_name: string;
    hostname: string;
    telemetry: boolean;
    startup: string;
    request_id: string;
}

export interface SettingsResponse {
    success: boolean;
    message: string;
    data: {
        settings: AppSettings;
        core: CoreInfo;
    };
    error: boolean;
    error_message: string | null;
    error_code: string | null;
}
