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
use App\Mail\MailTemplateSupport;

class MailTemplateSupportPreviewPureTest extends TestCase
{
    public function testPreviewExpandsComponentsAndReportsMissing(): void
    {
        $preview = MailTemplateSupport::preview(
            'Hello {first_name}',
            'Body {component:ghost_box} {app_name}',
            ['first_name' => 'Ada', 'app_name' => 'Demo'],
            [],
            ['first_name', 'app_name'],
            true
        );

        $this->assertSame('Hello Ada', $preview['subject']);
        $this->assertStringContainsString('Demo', $preview['html']);
        $this->assertStringContainsString('Missing component: ghost_box', $preview['html']);
        $this->assertSame(['ghost_box'], $preview['missing_components']);
        $this->assertSame([], $preview['unknown']);
    }

    public function testPreviewKeepsUnknownPlaceholders(): void
    {
        $preview = MailTemplateSupport::preview(
            'Hi',
            'See {not_catalogued}',
            ['first_name' => 'Ada'],
            [],
            ['first_name']
        );

        $this->assertSame(['not_catalogued'], $preview['unknown']);
        $this->assertSame(['not_catalogued'], $preview['missing']);
        $this->assertStringContainsString('{not_catalogued}', $preview['html']);
    }

    public function testPersonalizeFillsGlobalsWithoutDatabaseTemplateRow(): void
    {
        $result = MailTemplateSupport::personalize(
            'Welcome {first_name}',
            '<p>Open {dashboard_url}</p>',
            [
                'first_name' => 'Ada',
                'app_name' => 'Demo',
                'app_url' => 'https://panel.example/',
            ]
        );

        $this->assertSame('Welcome Ada', $result['subject']);
        $this->assertStringContainsString('https://panel.example/dashboard', $result['body']);
        $this->assertSame([], $result['unknown']);
    }

    public function testServerUrlFallsBackToDashboard(): void
    {
        $this->assertSame(
            'https://panel.example/dashboard',
            MailTemplateSupport::serverUrl('https://panel.example/', null)
        );
        $this->assertSame(
            'https://panel.example/dashboard',
            MailTemplateSupport::serverUrl('https://panel.example/', '  ')
        );
    }

    public function testParseHtmlLeavesUnknownTokensAndEncodesValues(): void
    {
        $html = MailTemplateSupport::parseHtml(
            'account_created',
            '<p>Hi {first_name} {missing}</p>',
            ['first_name' => '<b>Ada</b>']
        );

        $this->assertSame('<p>Hi &lt;b&gt;Ada&lt;/b&gt; {missing}</p>', $html);
    }
}
