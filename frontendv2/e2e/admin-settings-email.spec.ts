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

import { test, expect, ok } from './support/fixtures';

function setting(name: string, value: string, type = 'text', options: string[] = []) {
    return {
        name,
        value,
        description: '',
        type,
        required: false,
        placeholder: '',
        validation: '',
        category: 'email',
        options,
    };
}

// The page only updates keys the API returned and only offers the options it lists.
const emailSettings = {
    smtp_enabled: setting('smtp_enabled', 'true', 'select', ['true', 'false']),
    mail_provider_preset: setting('mail_provider_preset', 'custom', 'select', [
        'custom',
        'mailgun',
        'mailkube',
        'mailkube_smtp',
    ]),
    mail_transport: setting('mail_transport', 'smtp', 'select', ['smtp', 'mailgun', 'mailkube']),
    smtp_from: setting('smtp_from', 'noreply@example.com'),
    smtp_host: setting('smtp_host', 'mail.example.com'),
    smtp_port: setting('smtp_port', '465'),
    smtp_user: setting('smtp_user', 'panel@example.com'),
    smtp_encryption: setting('smtp_encryption', 'ssl', 'select', ['starttls', 'tls', 'ssl', 'none']),
    mail_api_key: setting('mail_api_key', '', 'password'),
    mail_api_domain: setting('mail_api_domain', ''),
    mail_api_region: setting('mail_api_region', ''),
};

const settingsResponse = ok({
    settings: emailSettings,
    categories: {},
    organized_settings: {
        email: {
            category: {
                name: 'Email',
                description: 'Outbound panel mail',
                icon: 'mail',
                settings: Object.keys(emailSettings),
            },
            settings: emailSettings,
        },
    },
});

test.beforeEach(async ({ page, api, signIn }) => {
    api.get('/api/system/plugin-widgets', ok({ widgets: [] })).get('/api/admin/settings', settingsResponse);
    await signIn();
    await page.goto('/admin/settings?category=email');
    await expect(page.getByLabel('Email provider', { exact: true })).toBeVisible();
});

test('the Mailkube SMTP preset fills the SMTP connection and keeps the username', async ({ page }) => {
    await page.getByLabel('Email provider', { exact: true }).selectOption('mailkube_smtp');
    await page.getByRole('button', { name: 'SMTP host, port, credentials and encryption' }).click();

    await expect(page.getByLabel('Mail transport', { exact: true })).toHaveValue('smtp');
    await expect(page.getByLabel('SMTP host', { exact: true })).toHaveValue('smtp.mailkube.com');
    await expect(page.getByLabel('SMTP port', { exact: true })).toHaveValue('587');
    await expect(page.getByLabel('SMTP encryption', { exact: true })).toHaveValue('starttls');
    await expect(page.getByLabel('SMTP username', { exact: true })).toHaveValue('panel@example.com');
    await expect(page.getByText("SMTP username is your credential's username plus @ and its domain")).toBeVisible();
});

test('the Mailkube API preset switches to the mailkube transport and asks only for an API key', async ({ page }) => {
    await page.getByLabel('Email provider', { exact: true }).selectOption('mailkube');

    await expect(page.getByLabel('Mail transport', { exact: true })).toHaveValue('mailkube');
    await expect(page.getByText('Paste your Mailkube API key')).toBeVisible();
    await page.getByRole('button', { name: 'API key, domain and region' }).click();

    await expect(page.getByLabel('API key', { exact: true })).toBeVisible();
    await expect(page.getByLabel('SMTP host', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('API domain', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('API region', { exact: true })).toHaveCount(0);
});
