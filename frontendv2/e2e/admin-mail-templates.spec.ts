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

const shotDir = process.env.MAIL_TEMPLATE_SHOTS;

async function shot(page: import('@playwright/test').Page, name: string) {
    if (!shotDir) return;
    await page.screenshot({ path: `${shotDir}/${name}` });
}

async function scrollSheetTop(sheet: import('@playwright/test').Locator) {
    await sheet
        .locator('.overflow-y-auto')
        .first()
        .evaluate((el) => {
            (el as HTMLElement).scrollTop = 0;
        });
}

const welcome = {
    id: 1,
    name: 'account_created',
    subject: 'Welcome to {app_name}',
    body: '<p>Hello {first_name}, welcome to {app_name}.</p>',
    created_at: '2026-01-01 00:00:00',
    updated_at: '2026-01-01 00:00:00',
    category: 'account',
    label: 'Account created',
    description: 'Welcome email sent when a new account is created.',
    has_default: true,
    builder_supported: false,
    placeholders: [
        { key: 'app_name', label: 'App name', category: 'global', sample: 'FeatherPanel', raw: false, description: '' },
        { key: 'first_name', label: 'First name', category: 'user', sample: 'Ada', raw: false, description: '' },
        {
            key: 'dashboard_url',
            label: 'Dashboard URL',
            category: 'global',
            sample: 'https://panel.example.com/dashboard',
            raw: false,
            description: '',
        },
    ],
    unknown_placeholders: [],
};

const categories = [
    { id: 'account', label: 'Account' },
    { id: 'auth', label: 'Sign-in' },
];

const pagination = {
    current_page: 1,
    per_page: 50,
    total_records: 1,
    total_pages: 1,
    has_next: false,
    has_prev: false,
    from: 1,
    to: 1,
};

function renderPreview(subject: string, body: string, blocks?: Array<{ type: string; text?: string }>) {
    const values: Record<string, string> = {
        app_name: 'FeatherPanel',
        first_name: 'Ada',
        dashboard_url: 'https://panel.example.com/dashboard',
    };
    const source = blocks?.length
        ? blocks
              .map((block) => (block.type === 'text' || block.type === 'heading' ? `<p>${block.text ?? ''}</p>` : ''))
              .join('')
        : body;
    const plain = blocks?.length
        ? blocks
              .map((block) => (block.type === 'text' || block.type === 'heading' ? (block.text ?? '') : ''))
              .filter(Boolean)
              .join('\n')
        : 'Hello {first_name}, welcome to {app_name}.';
    const apply = (input: string) =>
        Object.entries(values).reduce((html, [key, value]) => html.replaceAll(`{${key}}`, value), input);
    const html = apply(source);
    return ok({
        subject: apply(subject),
        html,
        text: apply(plain),
        source_html: source,
        source_subject: subject,
        builder_supported: !!blocks,
        blocks: blocks ?? null,
        options: { title: subject, preheader: '' },
        placeholders: ['app_name', 'first_name'],
        unknown: [],
        missing: [],
        values,
    });
}

test('admin can edit a mail template in the visual builder and see a live preview', async ({ page, api, signIn }) => {
    let savedBody = welcome.body;
    api.get('/api/system/plugin-widgets', ok({ widgets: [] }))
        .get(
            '/api/admin/mail-templates/meta',
            ok({
                templates: [
                    {
                        name: welcome.name,
                        label: welcome.label,
                        category: welcome.category,
                        description: welcome.description,
                        subject: welcome.subject,
                        placeholders: welcome.placeholders,
                        raw_html_keys: [],
                        has_default: true,
                    },
                ],
                globals: welcome.placeholders,
                categories,
                block_types: [
                    { type: 'header', label: 'Header' },
                    { type: 'heading', label: 'Heading' },
                    { type: 'text', label: 'Text' },
                    { type: 'button', label: 'Button' },
                    { type: 'footer', label: 'Footer' },
                ],
            }),
        )
        .get('/api/admin/mail-templates', ok({ templates: [welcome], categories, pagination }))
        .post('/api/admin/mail-templates/preview', (request) => {
            const body = (request.postData() && JSON.parse(request.postData()!)) || {};
            return renderPreview(body.subject || welcome.subject, body.body || savedBody, body.blocks);
        })
        .patch('/api/admin/mail-templates/:id', (request) => {
            const body = (request.postData() && JSON.parse(request.postData()!)) || {};
            savedBody = body.body || savedBody;
            return ok({ template: { ...welcome, subject: body.subject, body: savedBody } }, 'Updated');
        });

    await signIn();
    await page.goto('/admin/mail-templates');

    await expect(page.getByText('Account created').first()).toBeVisible();
    await expect(page.getByText('account', { exact: true }).first()).toBeVisible();
    await shot(page, '01-mail-templates-list.png');

    await page.getByTitle('Edit').first().click();
    const sheet = page.getByRole('dialog');
    await expect(sheet.getByRole('heading', { name: 'Edit Template' })).toBeVisible();

    page.once('dialog', (dialog) => dialog.accept());
    await sheet.getByRole('button', { name: 'Visual builder' }).click();
    await sheet.getByLabel('Add block').selectOption('text');
    const textBoxes = sheet.getByLabel('Content');
    await textBoxes.last().fill('Hello {first_name}, your {app_name} account is ready.');

    await sheet.getByRole('button', { name: 'Move block up' }).last().click();
    await sheet.getByLabel('Subject').click();
    await scrollSheetTop(sheet);
    await shot(page, '02-mail-templates-builder.png');
    await textBoxes.last().click();
    await sheet.getByText('{first_name}', { exact: true }).first().click();

    await expect(
        sheet.getByText('Hello Ada, welcome to FeatherPanel.').or(sheet.frameLocator('iframe').getByText('Ada')),
    ).toBeTruthy();
    await expect(sheet.locator('iframe').contentFrame().getByText('Ada').first()).toBeVisible({ timeout: 10_000 });
    await expect(sheet.locator('iframe').contentFrame().getByText('{first_name}')).toHaveCount(0);
    await sheet.getByLabel('Subject').click();
    await scrollSheetTop(sheet);
    await expect(sheet.locator('iframe').contentFrame().getByText('Ada').first()).toBeVisible();
    await shot(page, '03-mail-templates-preview.png');

    await sheet.getByRole('button', { name: 'HTML' }).click();
    await expect(sheet.getByText('HTML').first()).toBeVisible();

    const [saveResponse] = await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().includes('/api/admin/mail-templates/') && response.request().method() === 'PATCH',
        ),
        sheet.getByRole('button', { name: 'Update Template' }).click(),
    ]);
    expect(saveResponse.ok()).toBeTruthy();
    const payload = saveResponse.request().postDataJSON() as { body?: string; subject?: string };
    expect(payload.subject).toBeTruthy();
    expect(payload.body).toBeTruthy();
});
