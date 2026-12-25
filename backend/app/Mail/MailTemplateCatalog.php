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

namespace App\Mail;

/**
 * Metadata, sample values, and default bodies for every built-in mail template.
 */
final class MailTemplateCatalog
{
    /**
     * @return list<array{key: string, label: string, category: string, sample: string, raw: bool, description: string}>
     */
    public static function globalPlaceholders(): array
    {
        return [
            self::placeholder('app_name', 'App name', 'global', 'FeatherPanel', 'The panel name from settings.'),
            self::placeholder('app_url', 'App URL', 'global', 'https://panel.example.com', 'The public panel URL.'),
            self::placeholder('app_logo', 'Logo URL', 'global', 'https://panel.example.com/logo.png', 'URL of the panel logo, if set.'),
            self::placeholder('app_logo_html', 'Logo HTML', 'global', '', 'Ready-to-use logo image markup. Empty when no logo is set.', true),
            self::placeholder('support_url', 'Support URL', 'global', 'https://panel.example.com/support', 'Support or contact URL.'),
            self::placeholder('dashboard_url', 'Dashboard URL', 'global', 'https://panel.example.com/dashboard', 'Link to the user dashboard.'),
            self::placeholder('year', 'Year', 'global', (string) date('Y'), 'The current calendar year.'),
            self::placeholder('current_date', 'Current date', 'global', date('Y-m-d'), 'The date the email is sent.'),
            self::placeholder('current_time', 'Current time', 'global', date('H:i'), 'The time the email is sent.'),
            self::placeholder('first_name', 'First name', 'user', 'Ada', 'The recipient first name.'),
            self::placeholder('last_name', 'Last name', 'user', 'Lovelace', 'The recipient last name.'),
            self::placeholder('email', 'Email', 'user', 'ada@example.com', 'The recipient email address.'),
            self::placeholder('username', 'Username', 'user', 'ada', 'The recipient username.'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $templates = [];
        foreach (self::definitions() as $name => $definition) {
            $templates[] = self::normalize($name, $definition);
        }

        return $templates;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $name): ?array
    {
        $definitions = self::definitions();
        if (!isset($definitions[$name])) {
            return null;
        }

        return self::normalize($name, $definitions[$name]);
    }

    public static function exists(string $name): bool
    {
        return isset(self::definitions()[$name]);
    }

    /**
     * @return list<array{key: string, label: string, category: string, sample: string, raw: bool, description: string}>
     */
    public static function placeholdersFor(string $name): array
    {
        $definition = self::definitions()[$name] ?? null;
        $specific = is_array($definition['placeholders'] ?? null) ? $definition['placeholders'] : [];

        $merged = [];
        foreach (array_merge(self::globalPlaceholders(), $specific) as $placeholder) {
            $key = $placeholder['key'];
            $merged[$key] = $placeholder;
        }

        return array_values($merged);
    }

    /**
     * @return list<string>
     */
    public static function placeholderKeysFor(string $name): array
    {
        $keys = [];
        foreach (self::placeholdersFor($name) as $placeholder) {
            $keys[] = $placeholder['key'];
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    public static function rawHtmlKeys(string $name): array
    {
        $keys = [];
        foreach (self::placeholdersFor($name) as $placeholder) {
            if (!empty($placeholder['raw'])) {
                $keys[] = $placeholder['key'];
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function sampleValues(string $name, array $overrides = []): array
    {
        $values = [];
        foreach (self::placeholdersFor($name) as $placeholder) {
            $values[$placeholder['key']] = $placeholder['sample'];
        }

        foreach ($overrides as $key => $value) {
            $values[$key] = $value;
        }

        if (($values['app_logo_html'] ?? '') === '' && ($values['app_logo'] ?? '') !== '') {
            $values['app_logo_html'] = MailTemplateSupport::logoHtml(
                (string) $values['app_logo'],
                (string) ($values['app_name'] ?? 'FeatherPanel')
            );
        }

        return $values;
    }

    public static function defaultSubject(string $name): ?string
    {
        $definition = self::definitions()[$name] ?? null;

        return is_array($definition) ? (string) $definition['subject'] : null;
    }

    public static function defaultBody(string $name): ?string
    {
        $definition = self::definitions()[$name] ?? null;
        if (!is_array($definition)) {
            return null;
        }

        return MailTemplateHtml::compile(
            $definition['blocks'],
            [
                'title' => $definition['title'] ?? $definition['subject'],
                'preheader' => $definition['preheader'] ?? '',
            ]
        );
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public static function defaultBlocks(string $name): ?array
    {
        $definition = self::definitions()[$name] ?? null;
        if (!is_array($definition) || !isset($definition['blocks']) || !is_array($definition['blocks'])) {
            return null;
        }

        return $definition['blocks'];
    }

    /**
     * Attach catalog metadata to a database row.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function enrich(array $row): array
    {
        $name = (string) ($row['name'] ?? '');
        $meta = self::get($name);
        $body = (string) ($row['body'] ?? '');
        $subject = (string) ($row['subject'] ?? '');
        $known = $meta !== null ? self::placeholderKeysFor($name) : array_map(
            static fn (array $placeholder): string => $placeholder['key'],
            self::globalPlaceholders()
        );
        $expanded = MailTemplateComponents::expand($body, false);
        $analysis = MailTemplateRenderer::analyze($subject . "\n" . $expanded, [], $known);

        $row['category'] = $meta['category'] ?? 'custom';
        $row['label'] = $meta['label'] ?? self::humanize($name);
        $row['description'] = $meta['description'] ?? 'Custom mail template.';
        $row['has_default'] = $meta !== null;
        $row['builder_supported'] = MailTemplateHtml::hasSpec($body) && MailTemplateHtml::matchesSpec($body);
        $row['placeholders'] = $meta !== null ? self::placeholdersFor($name) : self::globalPlaceholders();
        $row['unknown_placeholders'] = $analysis['unknown'];

        return $row;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function definitions(): array
    {
        $p = static fn (string $key, string $label, string $category, string $sample, string $description = '', bool $raw = false): array => self::placeholder($key, $label, $category, $sample, $description, $raw);

        return [
            'forgot_password' => [
                'label' => 'Password reset',
                'category' => 'auth',
                'description' => 'Sent when a user asks to reset their password.',
                'subject' => 'Reset your {app_name} password',
                'title' => 'Reset your password',
                'preheader' => 'Use this link to choose a new password.',
                'placeholders' => [
                    $p('reset_url', 'Reset URL', 'auth', 'https://panel.example.com/auth/reset?token=example', 'One-time password reset link.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Reset your password'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nWe received a request to reset the password for {username}. If this was you, use the button below. The link expires in 24 hours."],
                    ['type' => 'button', 'text' => 'Choose a new password', 'url' => '{reset_url}'],
                    ['type' => 'alert', 'tone' => 'warning', 'text' => 'If you did not ask for a password reset, you can ignore this email. Your password will stay the same.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'account_created' => [
                'label' => 'Account created',
                'category' => 'account',
                'description' => 'Welcome email sent when a new account is created.',
                'subject' => 'Welcome to {app_name}',
                'title' => 'Welcome to {app_name}',
                'preheader' => 'Your account is ready.',
                'placeholders' => [
                    $p('password', 'Password', 'account', '••••••••', 'Temporary password, when one was generated.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Welcome to {app_name}'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nYour account has been created. You can sign in with the details below."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Username', 'value' => '{username}'],
                        ['label' => 'Email', 'value' => '{email}'],
                        ['label' => 'Password', 'value' => '{password}'],
                    ]],
                    ['type' => 'button', 'text' => 'Open dashboard', 'url' => '{dashboard_url}'],
                    ['type' => 'text', 'text' => 'If a temporary password is shown, change it after you first sign in.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'account_deleted' => [
                'label' => 'Account deleted',
                'category' => 'account',
                'description' => 'Sent after an account has been deleted.',
                'subject' => 'Your {app_name} account has been deleted',
                'title' => 'Account deleted',
                'preheader' => 'Your account and its data have been removed.',
                'placeholders' => [],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your account has been deleted'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nYour {app_name} account has been deleted and the associated data has been removed."],
                    ['type' => 'alert', 'tone' => 'info', 'text' => 'If you did not expect this, contact support as soon as possible.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'account_suspended' => [
                'label' => 'Account suspended',
                'category' => 'account',
                'description' => 'Sent when an account is suspended.',
                'subject' => 'Your {app_name} account has been suspended',
                'title' => 'Account suspended',
                'preheader' => 'Your account access has been suspended.',
                'placeholders' => [
                    $p('suspension_time', 'Suspension time', 'account', date('Y-m-d H:i'), 'When the account was suspended.'),
                    $p('suspension_reason', 'Reason', 'account', 'Terms of service', 'Why the account was suspended.'),
                    $p('suspension_expires', 'End date', 'account', '2027-01-31 12:00:00 UTC', 'When the suspension ends by itself.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your account has been suspended'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nYour {app_name} account has been suspended and you will not be able to sign in until it is restored."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'When', 'value' => '{suspension_time}'],
                        ['label' => 'Reason', 'value' => '{suspension_reason}'],
                        ['label' => 'Ends', 'value' => '{suspension_expires}'],
                    ]],
                    ['type' => 'button', 'text' => 'Contact support', 'url' => '{support_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'account_unsuspended' => [
                'label' => 'Account unsuspended',
                'category' => 'account',
                'description' => 'Sent when an account suspension is lifted.',
                'subject' => 'Your {app_name} account has been restored',
                'title' => 'Account restored',
                'preheader' => 'You can sign in again.',
                'placeholders' => [
                    $p('unsuspend_time', 'Restore time', 'account', date('Y-m-d H:i'), 'When the account was restored.'),
                    $p('unsuspension_time', 'Restore time (alias)', 'account', date('Y-m-d H:i'), 'Same as unsuspend_time, kept for older templates.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your account has been restored'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe suspension on your {app_name} account was lifted at {unsuspend_time}. You can sign in again."],
                    ['type' => 'button', 'text' => 'Open dashboard', 'url' => '{dashboard_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'account_deletion_otp' => [
                'label' => 'Account deletion code',
                'category' => 'account',
                'description' => 'One-time code used to confirm account deletion.',
                'subject' => 'Your {app_name} account deletion code',
                'title' => 'Confirm account deletion',
                'preheader' => 'Use this code to confirm account deletion.',
                'placeholders' => [
                    $p('otp_code', 'Confirmation code', 'account', '847291', 'One-time confirmation code.'),
                    $p('expires_minutes', 'Expires in minutes', 'account', '10', 'How long the code stays valid.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Confirm account deletion'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nUse the code below to confirm that you want to delete your {app_name} account. It expires in {expires_minutes} minutes."],
                    ['type' => 'code', 'label' => 'Confirmation code', 'value' => '{otp_code}'],
                    ['type' => 'alert', 'tone' => 'danger', 'text' => 'If you did not ask to delete your account, change your password and contact support.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'account_deletion_scheduled' => [
                'label' => 'Account deletion scheduled',
                'category' => 'account',
                'description' => 'Sent when account deletion is scheduled for a later date.',
                'subject' => 'Your {app_name} account is scheduled for deletion',
                'title' => 'Account deletion scheduled',
                'preheader' => 'Your account is scheduled to be deleted.',
                'placeholders' => [
                    $p('scheduled_at', 'Scheduled time', 'account', date('Y-m-d H:i', time() + 7 * 86400), 'When the account will be deleted.'),
                    $p('deletion_mode_label', 'Deletion mode', 'account', 'after 7 days', 'How deletion is scheduled.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your account is scheduled for deletion'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nYour {app_name} account is scheduled to be deleted {deletion_mode_label}."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Scheduled for', 'value' => '{scheduled_at}'],
                        ['label' => 'Account', 'value' => '{username}'],
                    ]],
                    ['type' => 'button', 'text' => 'Review account', 'url' => '{dashboard_url}'],
                    ['type' => 'text', 'text' => 'If you change your mind, cancel the deletion from your account settings before that date.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'verify_email' => [
                'label' => 'Verify email',
                'category' => 'auth',
                'description' => 'Sent so a user can confirm their email address.',
                'subject' => 'Verify your email for {app_name}',
                'title' => 'Verify your email',
                'preheader' => 'Confirm your email address to finish setup.',
                'placeholders' => [
                    $p('verify_url', 'Verification URL', 'auth', 'https://panel.example.com/auth/verify?token=example', 'Email verification link.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Verify your email'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nPlease confirm this email address for your {app_name} account."],
                    ['type' => 'button', 'text' => 'Verify email', 'url' => '{verify_url}'],
                    ['type' => 'text', 'text' => 'If you did not create this account, you can ignore this email.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'email_login_code' => [
                'label' => 'Email login code',
                'category' => 'auth',
                'description' => 'One-time code used to sign in by email.',
                'subject' => 'Your {app_name} login code',
                'title' => 'Your login code',
                'preheader' => 'Use this code to sign in.',
                'placeholders' => [
                    $p('login_code', 'Login code', 'auth', '193847', 'One-time sign-in code.'),
                    $p('expires_minutes', 'Expires in minutes', 'auth', '10', 'How long the code stays valid.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your login code'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nUse this code to sign in to {app_name}. It expires in {expires_minutes} minutes."],
                    ['type' => 'code', 'label' => 'Login code', 'value' => '{login_code}'],
                    ['type' => 'alert', 'tone' => 'warning', 'text' => 'Never share this code with anyone. {app_name} will never ask you for it.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'server_created' => [
                'label' => 'Server created',
                'category' => 'server',
                'description' => 'Sent when a new game server is created for a user.',
                'subject' => 'Your server {server_name} is ready',
                'title' => 'Server created',
                'preheader' => 'Your new server is ready to use.',
                'placeholders' => [
                    $p('server_name', 'Server name', 'server', 'Survival', 'The server name.'),
                    $p('server_ip', 'Server address', 'server', '127.0.0.1:25565', 'IP and port of the server.'),
                    $p('panel_url', 'Panel URL', 'server', 'https://panel.example.com/dashboard', 'Dashboard or panel link.'),
                    $p('server_url', 'Server URL', 'server', 'https://panel.example.com/dashboard', 'Link to manage the server. Same as panel_url when a direct link is not available.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your server is ready'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nA new server has been created on {app_name}."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Server', 'value' => '{server_name}'],
                        ['label' => 'Address', 'value' => '{server_ip}'],
                    ]],
                    ['type' => 'button', 'text' => 'Manage server', 'url' => '{server_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'server_suspended' => [
                'label' => 'Server suspended',
                'category' => 'server',
                'description' => 'Sent when a game server is suspended.',
                'subject' => 'Your server {server_name} has been suspended',
                'title' => 'Server suspended',
                'preheader' => 'Your server has been suspended.',
                'placeholders' => [
                    $p('server_name', 'Server name', 'server', 'Survival', 'The server name.'),
                    $p('suspension_reason', 'Reason', 'server', 'Unpaid invoice', 'Why the server was suspended.'),
                    $p('suspension_expires', 'End date', 'server', '2027-01-31 12:00:00 UTC', 'When the suspension ends by itself.'),
                    $p('server_url', 'Server URL', 'server', 'https://panel.example.com/dashboard', 'Link to the server in the panel.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your server has been suspended'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe server {server_name} on {app_name} has been suspended and is no longer reachable."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Server', 'value' => '{server_name}'],
                        ['label' => 'Reason', 'value' => '{suspension_reason}'],
                        ['label' => 'Ends', 'value' => '{suspension_expires}'],
                    ]],
                    ['type' => 'button', 'text' => 'Contact support', 'url' => '{support_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'server_unsuspended' => [
                'label' => 'Server unsuspended',
                'category' => 'server',
                'description' => 'Sent when a game server is restored after a suspension.',
                'subject' => 'Your server {server_name} has been restored',
                'title' => 'Server restored',
                'preheader' => 'Your server is available again.',
                'placeholders' => [
                    $p('server_name', 'Server name', 'server', 'Survival', 'The server name.'),
                    $p('unsuspend_time', 'Restore time', 'server', date('Y-m-d H:i'), 'When the server was restored.'),
                    $p('server_url', 'Server URL', 'server', 'https://panel.example.com/dashboard', 'Link to the server in the panel.'),
                    $p('panel_url', 'Panel URL', 'server', 'https://panel.example.com/dashboard', 'Dashboard or panel link.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your server has been restored'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\n{server_name} is available again as of {unsuspend_time}."],
                    ['type' => 'button', 'text' => 'Open server', 'url' => '{server_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'server_deleted' => [
                'label' => 'Server deleted',
                'category' => 'server',
                'description' => 'Sent when a game server is deleted.',
                'subject' => 'Your server {server_name} has been deleted',
                'title' => 'Server deleted',
                'preheader' => 'Your server has been removed.',
                'placeholders' => [
                    $p('server_name', 'Server name', 'server', 'Survival', 'The server name.'),
                    $p('deletion_time', 'Deletion time', 'server', date('Y-m-d H:i'), 'When the server was deleted.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your server has been deleted'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe server {server_name} was deleted from {app_name} at {deletion_time}."],
                    ['type' => 'button', 'text' => 'Open dashboard', 'url' => '{dashboard_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'vm_created' => [
                'label' => 'VDS created',
                'category' => 'vds',
                'description' => 'Sent when a VDS instance is ready, including connection details.',
                'subject' => 'Your VDS {vm_hostname} is ready',
                'title' => 'VDS ready',
                'preheader' => 'Your new VDS is ready to use.',
                'placeholders' => [
                    $p('vm_hostname', 'Hostname', 'vds', 'vds-ada', 'The VDS hostname.'),
                    $p('vm_ip', 'IP address', 'vds', '203.0.113.10', 'The primary IP address.'),
                    $p('vm_password', 'Password', 'vds', '••••••••', 'Initial sign-in password, when one was set.'),
                    $p('dashboard_url', 'Dashboard URL', 'global', 'https://panel.example.com/dashboard', 'Link to the user dashboard.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your VDS is ready'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nYour VDS has been created on {app_name}."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Hostname', 'value' => '{vm_hostname}'],
                        ['label' => 'IP address', 'value' => '{vm_ip}'],
                        ['label' => 'Password', 'value' => '{vm_password}'],
                    ]],
                    ['type' => 'button', 'text' => 'Manage VDS', 'url' => '{dashboard_url}'],
                    ['type' => 'alert', 'tone' => 'warning', 'text' => 'Change the initial password after you first sign in.'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'vm_deleted' => [
                'label' => 'VDS deleted',
                'category' => 'vds',
                'description' => 'Sent when a VDS instance is deleted.',
                'subject' => 'Your VDS {vm_hostname} has been deleted',
                'title' => 'VDS deleted',
                'preheader' => 'Your VDS has been removed.',
                'placeholders' => [
                    $p('vm_hostname', 'Hostname', 'vds', 'vds-ada', 'The VDS hostname.'),
                    $p('vm_ip', 'IP address', 'vds', '203.0.113.10', 'The primary IP address, if known.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your VDS has been deleted'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe VDS {vm_hostname} has been deleted from {app_name}."],
                    ['type' => 'button', 'text' => 'Open dashboard', 'url' => '{dashboard_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'vm_reinstall_completed' => [
                'label' => 'VDS reinstall completed',
                'category' => 'vds',
                'description' => 'Sent when a VDS reinstall has finished.',
                'subject' => 'Your VDS {vm_hostname} was reinstalled',
                'title' => 'VDS reinstalled',
                'preheader' => 'Your VDS reinstall has finished.',
                'placeholders' => [
                    $p('vm_hostname', 'Hostname', 'vds', 'vds-ada', 'The VDS hostname.'),
                    $p('vm_ip', 'IP address', 'vds', '203.0.113.10', 'The primary IP address.'),
                    $p('vm_password', 'Password', 'vds', '••••••••', 'New sign-in password, when one was set.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your VDS was reinstalled'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe reinstall of {vm_hostname} has finished. Use the details below to connect."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Hostname', 'value' => '{vm_hostname}'],
                        ['label' => 'IP address', 'value' => '{vm_ip}'],
                        ['label' => 'Password', 'value' => '{vm_password}'],
                    ]],
                    ['type' => 'button', 'text' => 'Manage VDS', 'url' => '{dashboard_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'vm_suspended' => [
                'label' => 'VDS suspended',
                'category' => 'vds',
                'description' => 'Sent when a VDS instance is suspended.',
                'subject' => 'Your VDS {vm_hostname} has been suspended',
                'title' => 'VDS suspended',
                'preheader' => 'Your VDS has been suspended.',
                'placeholders' => [
                    $p('vm_hostname', 'Hostname', 'vds', 'vds-ada', 'The VDS hostname.'),
                    $p('suspension_reason', 'Reason', 'vds', 'Unpaid invoice', 'Why the VDS was suspended.'),
                    $p('suspension_expires', 'End date', 'vds', '2027-01-31 12:00:00 UTC', 'When the suspension ends by itself.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your VDS has been suspended'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe VDS {vm_hostname} has been suspended and is no longer reachable."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Hostname', 'value' => '{vm_hostname}'],
                        ['label' => 'Reason', 'value' => '{suspension_reason}'],
                        ['label' => 'Ends', 'value' => '{suspension_expires}'],
                    ]],
                    ['type' => 'button', 'text' => 'Contact support', 'url' => '{support_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'vm_unsuspended' => [
                'label' => 'VDS unsuspended',
                'category' => 'vds',
                'description' => 'Sent when a VDS instance is restored after a suspension.',
                'subject' => 'Your VDS {vm_hostname} has been restored',
                'title' => 'VDS restored',
                'preheader' => 'Your VDS is available again.',
                'placeholders' => [
                    $p('vm_hostname', 'Hostname', 'vds', 'vds-ada', 'The VDS hostname.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your VDS has been restored'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe VDS {vm_hostname} is available again."],
                    ['type' => 'button', 'text' => 'Manage VDS', 'url' => '{dashboard_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'ticket_replied' => [
                'label' => 'Ticket replied',
                'category' => 'ticket',
                'description' => 'Sent to the ticket owner when someone replies.',
                'subject' => 'New reply on {ticket_title}',
                'title' => 'New ticket reply',
                'preheader' => '{replier_name} replied to your ticket.',
                'placeholders' => [
                    $p('ticket_title', 'Ticket title', 'ticket', 'Cannot start server', 'The ticket subject.'),
                    $p('ticket_url', 'Ticket URL', 'ticket', 'https://panel.example.com/tickets/1', 'Link to the ticket.'),
                    $p('replier_name', 'Replier name', 'ticket', 'Taylor', 'Who wrote the reply.'),
                    $p('reply_preview', 'Reply preview', 'ticket', 'We looked at the crash and restarted the process.', 'Short preview of the reply. May contain basic line breaks.', true),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'New reply on your ticket'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\n{replier_name} replied to {ticket_title}."],
                    ['type' => 'alert', 'tone' => 'info', 'text' => '{reply_preview}'],
                    ['type' => 'button', 'text' => 'Open ticket', 'url' => '{ticket_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'ticket_closed' => [
                'label' => 'Ticket closed',
                'category' => 'ticket',
                'description' => 'Sent when a ticket is closed.',
                'subject' => 'Ticket closed: {ticket_title}',
                'title' => 'Ticket closed',
                'preheader' => 'Your ticket has been closed.',
                'placeholders' => [
                    $p('ticket_title', 'Ticket title', 'ticket', 'Cannot start server', 'The ticket subject.'),
                    $p('ticket_url', 'Ticket URL', 'ticket', 'https://panel.example.com/tickets/1', 'Link to the ticket.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your ticket was closed'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe ticket {ticket_title} has been marked as closed. You can reopen it from the panel if you still need help."],
                    ['type' => 'button', 'text' => 'View ticket', 'url' => '{ticket_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'ticket_reopened' => [
                'label' => 'Ticket reopened',
                'category' => 'ticket',
                'description' => 'Sent when a closed ticket is reopened.',
                'subject' => 'Ticket reopened: {ticket_title}',
                'title' => 'Ticket reopened',
                'preheader' => 'Your ticket has been reopened.',
                'placeholders' => [
                    $p('ticket_title', 'Ticket title', 'ticket', 'Cannot start server', 'The ticket subject.'),
                    $p('ticket_url', 'Ticket URL', 'ticket', 'https://panel.example.com/tickets/1', 'Link to the ticket.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Your ticket was reopened'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe ticket {ticket_title} has been reopened and is waiting for a reply."],
                    ['type' => 'button', 'text' => 'Open ticket', 'url' => '{ticket_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'ticket_admin_alert' => [
                'label' => 'Ticket admin alert',
                'category' => 'ticket',
                'description' => 'Sent to staff when a ticket needs attention.',
                'subject' => 'Ticket {event_label}: {ticket_title}',
                'title' => 'Ticket update',
                'preheader' => 'A ticket needs your attention.',
                'placeholders' => [
                    $p('ticket_title', 'Ticket title', 'ticket', 'Cannot start server', 'The ticket subject.'),
                    $p('ticket_url', 'Ticket URL', 'ticket', 'https://panel.example.com/admin/tickets/1', 'Link to the ticket in admin.'),
                    $p('ticket_owner', 'Ticket owner', 'ticket', 'ada', 'The user who opened the ticket.'),
                    $p('event_label', 'Event', 'ticket', 'new reply', 'What happened (new ticket, reply, and so on).'),
                    $p('open_tickets_count', 'Open tickets', 'ticket', '4', 'How many tickets are currently open.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'Ticket {event_label}'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nA ticket on {app_name} needs attention."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'Ticket', 'value' => '{ticket_title}'],
                        ['label' => 'Owner', 'value' => '{ticket_owner}'],
                        ['label' => 'Event', 'value' => '{event_label}'],
                        ['label' => 'Open tickets', 'value' => '{open_tickets_count}'],
                    ]],
                    ['type' => 'button', 'text' => 'Open ticket', 'url' => '{ticket_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'user_warning' => [
                'label' => 'User warning',
                'category' => 'account',
                'description' => 'Sent when staff issues a warning to a user.',
                'subject' => 'Warning from {app_name}: {warning_title}',
                'title' => 'Account warning',
                'preheader' => 'You received a warning from {app_name}.',
                'placeholders' => [
                    $p('warning_title', 'Warning title', 'account', 'Resource usage', 'Title of the warning.'),
                    $p('warning_message', 'Warning message', 'account', 'Please lower the CPU usage on your server.', 'The warning body.'),
                    $p('action_url', 'Action URL', 'account', 'https://panel.example.com/dashboard', 'Link related to the warning.'),
                    $p('server_name', 'Server name', 'server', 'Survival', 'Related server, if any.'),
                    $p('server_name_clause', 'Server name clause', 'server', ' / server Survival', 'Pre-built phrase used in older templates. Already encoded HTML.', true),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => '{warning_title}'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nThe staff at {app_name} sent you the following warning{server_name_clause}."],
                    ['type' => 'alert', 'tone' => 'warning', 'text' => '{warning_message}'],
                    ['type' => 'button', 'text' => 'Review details', 'url' => '{action_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
            'api_client_ip_blocked' => [
                'label' => 'API client IP blocked',
                'category' => 'security',
                'description' => 'Sent when an API client is used from a blocked IP address.',
                'subject' => 'API client blocked on {app_name}',
                'title' => 'API client blocked',
                'preheader' => 'An API request was blocked.',
                'placeholders' => [
                    $p('api_client_name', 'API client name', 'security', 'Billing sync', 'The API client that was blocked.'),
                    $p('api_client_id', 'API client ID', 'security', '18', 'The API client ID.'),
                    $p('blocked_ip', 'Blocked IP', 'security', '198.51.100.20', 'The IP address that was blocked.'),
                ],
                'blocks' => [
                    ['type' => 'component', 'slug' => 'default_header'],
                    ['type' => 'heading', 'text' => 'An API request was blocked'],
                    ['type' => 'text', 'text' => "Hello {first_name} {last_name},\n\nA request from one of your API clients was blocked because it came from an IP address that is not allowed."],
                    ['type' => 'info', 'rows' => [
                        ['label' => 'API client', 'value' => '{api_client_name}'],
                        ['label' => 'Client ID', 'value' => '{api_client_id}'],
                        ['label' => 'IP address', 'value' => '{blocked_ip}'],
                    ]],
                    ['type' => 'button', 'text' => 'Review API clients', 'url' => '{dashboard_url}'],
                    ['type' => 'component', 'slug' => 'default_footer'],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return array<string, mixed>
     */
    private static function normalize(string $name, array $definition): array
    {
        return [
            'name' => $name,
            'label' => $definition['label'],
            'category' => $definition['category'],
            'description' => $definition['description'],
            'subject' => $definition['subject'],
            'title' => $definition['title'] ?? $definition['subject'],
            'preheader' => $definition['preheader'] ?? '',
            'placeholders' => self::placeholdersFor($name),
            'raw_html_keys' => self::rawHtmlKeys($name),
            'has_default' => true,
        ];
    }

    /**
     * @return array{key: string, label: string, category: string, sample: string, raw: bool, description: string}
     */
    private static function placeholder(
        string $key,
        string $label,
        string $category,
        string $sample,
        string $description = '',
        bool $raw = false,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'category' => $category,
            'sample' => $sample,
            'raw' => $raw,
            'description' => $description,
        ];
    }

    private static function humanize(string $name): string
    {
        $label = trim(str_replace('_', ' ', $name));

        return $label !== '' ? ucfirst($label) : 'Custom template';
    }
}
