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

class MailTemplateSupportPureTest extends TestCase
{
    public function testLogoHtmlRequiresHttpUrlAndEscapes(): void
    {
        $this->assertSame('', MailTemplateSupport::logoHtml('', 'Panel'));
        $this->assertSame('', MailTemplateSupport::logoHtml('/relative.png', 'Panel'));
        $this->assertSame('', MailTemplateSupport::logoHtml('javascript:alert(1)', 'Panel'));

        $html = MailTemplateSupport::logoHtml('https://cdn.example/logo.png?x="y"', 'Ada & Co');
        $this->assertStringContainsString('src="https://cdn.example/logo.png?x=&quot;y&quot;"', $html);
        $this->assertStringContainsString('alt="Ada &amp; Co"', $html);
        $this->assertStringStartsWith('<img ', $html);
    }

    public function testJoinUrlEdgeCases(): void
    {
        $this->assertSame('', MailTemplateSupport::joinUrl('', ''));
        $this->assertSame('/dashboard', MailTemplateSupport::joinUrl('', 'dashboard'));
        $this->assertSame('https://panel.example', MailTemplateSupport::joinUrl('https://panel.example/', ''));
        $this->assertSame(
            'https://panel.example/server/ab12',
            MailTemplateSupport::joinUrl('https://panel.example', 'server/ab12')
        );
    }

    public function testNormalizeUrlLeavesNonHttpUnchanged(): void
    {
        $this->assertSame('', MailTemplateSupport::normalizeUrl('  '));
        $this->assertSame('/local/path', MailTemplateSupport::normalizeUrl('/local/path'));
        $this->assertSame(
            'https://a.example/b/c?x=1#frag',
            MailTemplateSupport::normalizeUrl('https://a.example//b///c?x=1#frag')
        );
    }

    public function testValuesMergesExtrasAndFillsDashboard(): void
    {
        $values = MailTemplateSupport::values(
            [
                'app_name' => 'Demo',
                'app_url' => 'https://panel.example/',
                'app_support_url' => 'https://support.example/help',
                'first_name' => 'Ada',
                'email' => 'ada@example.com',
            ],
            ['ticket_id' => '42']
        );

        $this->assertSame('Demo', $values['app_name']);
        $this->assertSame('https://panel.example', $values['app_url']);
        $this->assertSame('https://panel.example/dashboard', $values['dashboard_url']);
        $this->assertSame('https://support.example/help', $values['support_url']);
        $this->assertSame('Ada', $values['first_name']);
        $this->assertSame('42', $values['ticket_id']);
        $this->assertArrayHasKey('year', $values);
        $this->assertArrayHasKey('app_logo_html', $values);
    }

    public function testServerUrlEncodesShortUuid(): void
    {
        $this->assertSame(
            'https://panel.example/server/ab%2Fcd',
            MailTemplateSupport::serverUrl('https://panel.example/', 'ab/cd')
        );
    }
}
