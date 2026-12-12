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

namespace App\Tests\Mail;

use PHPUnit\Framework\TestCase;
use App\Mail\MailTemplateCatalog;

class MailTemplateCatalogMetaPureTest extends TestCase
{
    public function testExistsAndGetForKnownAndUnknown(): void
    {
        $this->assertTrue(MailTemplateCatalog::exists('account_created'));
        $this->assertFalse(MailTemplateCatalog::exists('not_a_template'));

        $meta = MailTemplateCatalog::get('forgot_password');
        $this->assertNotNull($meta);
        $this->assertSame('forgot_password', $meta['name']);
        $this->assertSame('auth', $meta['category']);
        $this->assertNull(MailTemplateCatalog::get('missing_template'));
    }

    public function testGlobalPlaceholdersIncludeAppIdentity(): void
    {
        $keys = array_column(MailTemplateCatalog::globalPlaceholders(), 'key');
        foreach (['app_name', 'app_url', 'dashboard_url', 'support_url', 'first_name', 'email', 'year'] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    public function testSampleValuesMergeOverridesAndBuildLogoHtml(): void
    {
        $values = MailTemplateCatalog::sampleValues('account_created', [
            'first_name' => 'Ada',
            'app_logo' => 'https://cdn.example/logo.png',
            'app_name' => 'Demo Panel',
        ]);

        $this->assertSame('Ada', $values['first_name']);
        $this->assertSame('Demo Panel', $values['app_name']);
        $this->assertStringContainsString('src="https://cdn.example/logo.png"', (string) $values['app_logo_html']);
        $this->assertStringContainsString('alt="Demo Panel"', (string) $values['app_logo_html']);
    }

    public function testRawHtmlKeysIncludeAppLogoHtml(): void
    {
        $raw = MailTemplateCatalog::rawHtmlKeys('account_created');
        $this->assertContains('app_logo_html', $raw);
    }

    public function testEnrichCustomTemplateFallsBackToGlobals(): void
    {
        $row = MailTemplateCatalog::enrich([
            'name' => 'custom_blast',
            'subject' => 'Hello {first_name}',
            'body' => '<p>Hi {first_name} from {app_name}</p>',
        ]);

        $this->assertSame('custom', $row['category']);
        $this->assertSame('Custom blast', $row['label']);
        $this->assertFalse($row['has_default']);
        $this->assertFalse($row['builder_supported']);
        $this->assertSame([], $row['unknown_placeholders']);
        $this->assertNotEmpty($row['placeholders']);
    }

    public function testEnrichKnownTemplateKeepsCatalogMeta(): void
    {
        $row = MailTemplateCatalog::enrich([
            'name' => 'email_login_code',
            'subject' => MailTemplateCatalog::defaultSubject('email_login_code'),
            'body' => (string) MailTemplateCatalog::defaultBody('email_login_code'),
        ]);

        $this->assertTrue($row['has_default']);
        $this->assertTrue($row['builder_supported']);
        $this->assertNotSame('custom', $row['category']);
        $this->assertContains('login_code', MailTemplateCatalog::placeholderKeysFor('email_login_code'));
    }

    public function testAllEntriesHaveUniqueNames(): void
    {
        $names = array_column(MailTemplateCatalog::all(), 'name');
        $this->assertSame($names, array_values(array_unique($names)));
        $this->assertNotEmpty($names);
    }
}
