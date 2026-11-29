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

const PAGE_BG = '#f7f7f8';
const TEXT = '#111827';
const MUTED = '#6b7280';
const BORDER = '#e5e7eb';

const builtinComponents: Record<string, string> = {
    default_header: `<tr><td style="padding:28px 32px 24px 32px;background-color:#ffffff;border-bottom:1px solid ${BORDER};text-align:center;"><div style="font-size:20px;font-weight:700;color:${TEXT};">FeatherPanel</div></td></tr>`,
    default_footer: `<tr><td style="padding:28px 32px 32px 32px;background-color:#ffffff;border-top:1px solid ${BORDER};text-align:center;"><p style="margin:0 0 8px 0;color:${MUTED};font-size:13px;">This email was sent to <strong>ada@example.com</strong>.</p><p style="margin:0;font-size:13px;"><a href="https://panel.example.com/support" style="color:${TEXT};text-decoration:underline;">Contact support</a></p></td></tr>`,
    support_box: `<tr><td style="padding:16px 32px 0 32px;"><p style="margin:0;font-size:15px;color:#4b5563;">Need help? Our support team is ready to assist you.</p></td></tr><tr><td style="padding:24px 32px 8px 32px;text-align:center;"><a href="https://panel.example.com/support" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:600;color:#ffffff;background-color:${TEXT};border-radius:6px;text-decoration:none;">Contact support</a></td></tr>`,
};

function monochromeEmail(innerRows: string, title = 'FeatherPanel'): string {
    return `<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>${title}</title></head><body style="margin:0;padding:0;background-color:${PAGE_BG};"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:${PAGE_BG};width:100%;"><tr><td align="center" style="padding:32px 16px;"><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid ${BORDER};border-radius:8px;overflow:hidden;">${innerRows}</table></td></tr></table></body></html>`;
}

function renderBlock(block: { type: string; text?: string; url?: string; slug?: string }): string {
    switch (block.type) {
        case 'component':
            return builtinComponents[block.slug ?? ''] ?? '';
        case 'heading':
            return `<tr><td style="padding:28px 32px 0 32px;"><h1 style="margin:0;font-size:22px;font-weight:700;color:${TEXT};">${block.text ?? ''}</h1></td></tr>`;
        case 'text':
            return `<tr><td style="padding:16px 32px 0 32px;"><p style="margin:0;font-size:15px;line-height:1.7;color:#4b5563;">${block.text ?? ''}</p></td></tr>`;
        case 'button':
            return `<tr><td style="padding:24px 32px 8px 32px;text-align:center;"><a href="${block.url ?? 'https://panel.example.com/dashboard'}" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:600;color:#ffffff;background-color:${TEXT};border-radius:6px;text-decoration:none;">${block.text ?? 'Open dashboard'}</a></td></tr>`;
        case 'header':
            return builtinComponents.default_header;
        case 'footer':
            return builtinComponents.default_footer;
        default:
            return '';
    }
}

function applyValues(input: string): string {
    return input
        .replaceAll('{app_name}', 'FeatherPanel')
        .replaceAll('{first_name}', 'Ada')
        .replaceAll('{email}', 'ada@example.com')
        .replaceAll('{dashboard_url}', 'https://panel.example.com/dashboard')
        .replaceAll('{support_url}', 'https://panel.example.com/support');
}

const seededComponents = [
    {
        id: 1,
        name: 'Default header',
        slug: 'default_header',
        description: 'Logo and app name at the top of every default email.',
        body: '',
        blocks: [{ type: 'header', show_logo: true, align: 'center' }],
        locked: true,
        builtin: true,
        used_by: [{ id: 1, name: 'account_created', kind: 'template' }],
        used_by_count: 1,
        created_at: '2026-01-01 00:00:00',
        updated_at: '2026-01-01 00:00:00',
    },
    {
        id: 2,
        name: 'Default footer',
        slug: 'default_footer',
        description: 'Support link and copyright at the bottom of every default email.',
        body: '',
        blocks: [{ type: 'footer' }],
        locked: true,
        builtin: true,
        used_by: [{ id: 1, name: 'account_created', kind: 'template' }],
        used_by_count: 1,
        created_at: '2026-01-01 00:00:00',
        updated_at: '2026-01-01 00:00:00',
    },
    {
        id: 3,
        name: 'Support box',
        slug: 'support_box',
        description: 'A short note that points the recipient to support.',
        body: '',
        blocks: [
            { type: 'text', text: 'Need help? Our support team is ready to assist you.', align: 'left' },
            { type: 'button', text: 'Contact support', url: '{support_url}' },
        ],
        locked: true,
        builtin: true,
        used_by: [],
        used_by_count: 0,
        created_at: '2026-01-01 00:00:00',
        updated_at: '2026-01-01 00:00:00',
    },
];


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

function renderPreview(subject: string, body: string, blocks?: Array<{ type: string; text?: string; url?: string; slug?: string }>) {
    const source = blocks?.length ? blocks.map((block) => renderBlock(block)).join('') : body;
    const document = blocks?.length ? monochromeEmail(source, subject) : monochromeEmail(`<tr><td style="padding:28px 32px;">${source}</td></tr>`, subject);
    const plain = blocks?.length
        ? blocks
              .map((block) => (block.type === 'text' || block.type === 'heading' ? (block.text ?? '') : ''))
              .filter(Boolean)
              .join('\n')
        : 'Hello {first_name}, welcome to {app_name}.';
    return ok({
        subject: applyValues(subject),
        html: applyValues(document),
        text: applyValues(plain),
        source_html: blocks?.length ? body || document : body,
        source_subject: subject,
        builder_supported: !!blocks,
        blocks: blocks ?? null,
        options: { title: subject, preheader: '' },
        placeholders: ['app_name', 'first_name'],
        unknown: [],
        missing: [],
        missing_components: [],
        component_cycles: [],
        values: {
            app_name: 'FeatherPanel',
            first_name: 'Ada',
            dashboard_url: 'https://panel.example.com/dashboard',
        },
    });
}

test('admin can edit a mail template in the visual builder and see a live preview', async ({ page, api, signIn }) => {
    let savedBody = welcome.body;
    api.get('/api/system/plugin-widgets', ok({ widgets: [] }))
        .get('/api/admin/mail-components', ok({ components: seededComponents }))
        .post('/api/admin/mail-components/preview', (request) => {
            const body = (request.postData() && JSON.parse(request.postData()!)) || {};
            const blocks = body.blocks ?? [];
            const html = applyValues(monochromeEmail(blocks.map((block: { type: string; text?: string; slug?: string; url?: string }) => renderBlock(block)).join('')));
            return ok({ html, text: 'preview', source_html: html, builder_supported: true, blocks, missing_components: [], component_cycles: [] });
        })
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


test('admin can reuse a mail component and see a monochrome live preview', async ({ page, api, signIn }) => {
    const welcomeWithComponents = {
        ...welcome,
        builder_supported: true,
        body: monochromeEmail(
            renderBlock({ type: 'component', slug: 'default_header' }) +
                renderBlock({ type: 'heading', text: 'Welcome to {app_name}' }) +
                renderBlock({ type: 'text', text: 'Hello {first_name}, your {app_name} account is ready.' }) +
                renderBlock({ type: 'button', text: 'Open dashboard', url: '{dashboard_url}' }) +
                renderBlock({ type: 'component', slug: 'support_box' }) +
                renderBlock({ type: 'component', slug: 'default_footer' }),
        ),
    };

    let supportCopy = 'Need help? Our support team is ready to assist you.';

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
                    { type: 'heading', label: 'Heading' },
                    { type: 'text', label: 'Text' },
                    { type: 'button', label: 'Button' },
                    { type: 'component', label: 'Reusable component' },
                    { type: 'footer', label: 'Footer' },
                ],
            }),
        )
        .get('/api/admin/mail-templates', ok({ templates: [welcomeWithComponents], categories, pagination }))
        .get('/api/admin/mail-components', ok({ components: seededComponents }))
        .post('/api/admin/mail-components/preview', (request) => {
            const body = (request.postData() && JSON.parse(request.postData()!)) || {};
            const blocks = body.blocks ?? [{ type: 'text', text: supportCopy }];
            const html = applyValues(monochromeEmail(blocks.map((block: { type: string; text?: string; slug?: string; url?: string }) => renderBlock(block)).join('')));
            return ok({ html, text: supportCopy, source_html: html, builder_supported: true, blocks, missing_components: [], component_cycles: [] });
        })
        .patch('/api/admin/mail-components/:id', (request) => {
            const body = (request.postData() && JSON.parse(request.postData()!)) || {};
            const textBlock = Array.isArray(body.blocks) ? body.blocks.find((block: { type: string; text?: string }) => block.type === 'text') : null;
            if (textBlock?.text) supportCopy = textBlock.text;
            const updated = {
                ...seededComponents[2],
                blocks: body.blocks ?? seededComponents[2].blocks,
                name: body.name ?? seededComponents[2].name,
            };
            return ok({ component: updated }, 'Updated');
        })
        .post('/api/admin/mail-templates/preview', (request) => {
            const body = (request.postData() && JSON.parse(request.postData()!)) || {};
            const blocks = body.blocks ?? [
                { type: 'component', slug: 'default_header' },
                { type: 'heading', text: 'Welcome to {app_name}' },
                { type: 'text', text: 'Hello {first_name}, your {app_name} account is ready.' },
                { type: 'button', text: 'Open dashboard', url: '{dashboard_url}' },
                { type: 'component', slug: 'support_box' },
                { type: 'component', slug: 'default_footer' },
            ];
            const rendered = blocks.map((block: { type: string; slug?: string; text?: string; url?: string }) => {
                if (block.type === 'component' && block.slug === 'support_box') {
                    return renderBlock({ type: 'text', text: supportCopy }) + renderBlock({ type: 'button', text: 'Contact support', url: '{support_url}' });
                }
                return renderBlock(block);
            });
            return ok({
                subject: applyValues(body.subject || welcome.subject),
                html: applyValues(monochromeEmail(rendered.join(''), body.subject || welcome.subject)),
                text: applyValues(`Hello {first_name}, your {app_name} account is ready.\n${supportCopy}`),
                source_html: welcomeWithComponents.body,
                source_subject: body.subject || welcome.subject,
                builder_supported: true,
                blocks,
                options: { title: body.subject || welcome.subject, preheader: '' },
                placeholders: ['app_name', 'first_name'],
                unknown: [],
                missing: [],
                missing_components: [],
                component_cycles: [],
            });
        });

    await signIn();
    await page.goto('/admin/mail-templates');
    await expect(page.getByRole('button', { name: 'Components' })).toBeVisible();

    await page.getByTitle('Edit').first().click();
    const sheet = page.getByRole('dialog');
    await expect(sheet.getByRole('heading', { name: 'Edit Template' })).toBeVisible();
    await expect(sheet.getByText('Reusable component').first()).toBeVisible();
    await expect(sheet.locator('iframe').contentFrame().getByText('FeatherPanel').first()).toBeVisible({ timeout: 10_000 });
    await expect(sheet.locator('iframe').contentFrame().getByRole('link', { name: 'Open dashboard' })).toBeVisible();
    await sheet.getByLabel('Subject').click();
    await scrollSheetTop(sheet);
    await shot(page, '04-monochrome-email-preview.png');
    await shot(page, '06-builder-with-component.png');

    await page.keyboard.press('Escape');
    await expect(sheet).toHaveCount(0);

    await page.getByRole('button', { name: 'Components' }).click();
    await expect(page.getByText('Default header').first()).toBeVisible();
    await expect(page.getByText('Used in 1').first()).toBeVisible();
    await expect(page.getByText('Support box').first()).toBeVisible();
    await shot(page, '05-reusable-components-list.png');
});
