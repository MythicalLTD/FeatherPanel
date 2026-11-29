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

use App\Mail\MailTemplateHtml;
use PHPUnit\Framework\TestCase;

class MailTemplateHtmlTest extends TestCase
{
    public function testCompileRoundTripsBlocks(): void
    {
        $blocks = [
            ['type' => 'header'],
            ['type' => 'heading', 'text' => 'Welcome to {app_name}'],
            ['type' => 'text', 'text' => "Hello {first_name},\nThanks for joining."],
            ['type' => 'button', 'text' => 'Open dashboard', 'url' => '{dashboard_url}'],
            ['type' => 'info', 'rows' => [
                ['label' => 'Email', 'value' => '{email}'],
            ]],
            ['type' => 'code', 'label' => 'Code', 'value' => '{login_code}'],
            ['type' => 'alert', 'tone' => 'warning', 'text' => 'Keep this private.'],
            ['type' => 'divider'],
            ['type' => 'spacer', 'height' => 16],
            ['type' => 'footer'],
        ];

        $html = MailTemplateHtml::compile($blocks, [
            'title' => 'Welcome to {app_name}',
            'preheader' => 'Your account is ready',
        ]);

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('Welcome to {app_name}', $html);
        $this->assertStringContainsString('href="{dashboard_url}"', $html);
        $this->assertStringContainsString('{login_code}', $html);
        $this->assertStringContainsString('role="presentation"', $html);

        $spec = MailTemplateHtml::parseSpec($html);
        $this->assertNotNull($spec);
        $this->assertSame('Welcome to {app_name}', $spec['options']['title']);
        $this->assertCount(count($blocks), $spec['blocks']);
        $this->assertSame('heading', $spec['blocks'][1]['type']);
        $this->assertSame('Welcome to {app_name}', $spec['blocks'][1]['text']);
    }

    public function testBlockTextIsEncodedButPlaceholdersRemain(): void
    {
        $html = MailTemplateHtml::compile([
            ['type' => 'text', 'text' => 'Hello <script>x</script> {first_name}'],
        ]);

        $this->assertStringContainsString('Hello &lt;script&gt;x&lt;/script&gt; {first_name}', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    public function testMatchesSpecDetectsDivergedHtml(): void
    {
        $html = MailTemplateHtml::compile([
            ['type' => 'text', 'text' => 'Hello {first_name}'],
        ], ['title' => 'Hello']);

        $this->assertTrue(MailTemplateHtml::hasSpec($html));
        $this->assertTrue(MailTemplateHtml::matchesSpec($html));

        $edited = str_replace('Hello {first_name}', 'Goodbye {first_name}', $html);
        $this->assertFalse(MailTemplateHtml::matchesSpec($edited));
        $this->assertSame(MailTemplateHtml::stripSpec($edited), MailTemplateHtml::sanitizeStoredBody($edited));
        $this->assertStringNotContainsString('fp-mail-builder:1:', MailTemplateHtml::sanitizeStoredBody($edited));
        $this->assertSame($html, MailTemplateHtml::sanitizeStoredBody($html));
    }
}
