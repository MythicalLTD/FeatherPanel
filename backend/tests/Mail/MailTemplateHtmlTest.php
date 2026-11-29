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
            ['type' => 'component', 'slug' => 'support_box'],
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
        $this->assertStringContainsString('{component:support_box}', $html);

        $spec = MailTemplateHtml::parseSpec($html);
        $this->assertNotNull($spec);
        $this->assertSame('Welcome to {app_name}', $spec['options']['title']);
        $this->assertCount(count($blocks), $spec['blocks']);
        $this->assertSame('heading', $spec['blocks'][1]['type']);
        $this->assertSame('Welcome to {app_name}', $spec['blocks'][1]['text']);
        $this->assertSame('support_box', $spec['blocks'][10]['slug']);
        $this->assertFalse($spec['fragment']);
    }

    public function testCompiledHtmlIsMonochrome(): void
    {
        $html = MailTemplateHtml::compile([
            ['type' => 'header'],
            ['type' => 'heading', 'text' => 'Hello'],
            ['type' => 'text', 'text' => 'Body'],
            ['type' => 'button', 'text' => 'Open', 'url' => '{dashboard_url}'],
            ['type' => 'alert', 'tone' => 'warning', 'text' => 'Careful.'],
            ['type' => 'alert', 'tone' => 'danger', 'text' => 'Stop.'],
            ['type' => 'alert', 'tone' => 'success', 'text' => 'Done.'],
            ['type' => 'alert', 'tone' => 'info', 'text' => 'Note.'],
            ['type' => 'footer'],
        ], ['title' => 'Hello']);

        foreach (MailTemplateHtml::ACCENT_HEXES as $hex) {
            $this->assertStringNotContainsString($hex, $html, $hex . ' should not appear in compiled mail HTML');
            $this->assertStringNotContainsString(strtoupper($hex), $html);
        }
        $this->assertStringContainsString(MailTemplateHtml::PAGE_BG, $html);
        $this->assertStringContainsString(MailTemplateHtml::TEXT, $html);
        $this->assertStringContainsString('Warning', $html);
        $this->assertStringContainsString('Important', $html);
        $this->assertStringContainsString('Notice', $html);
        $this->assertStringContainsString('text-decoration:underline', $html);
    }

    public function testCompileFragmentRoundTrips(): void
    {
        $blocks = [
            ['type' => 'text', 'text' => 'Need help?'],
            ['type' => 'button', 'text' => 'Contact support', 'url' => '{support_url}'],
        ];
        $html = MailTemplateHtml::compileFragment($blocks);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $html);
        $this->assertTrue(MailTemplateHtml::matchesSpec($html));
        $spec = MailTemplateHtml::parseSpec($html);
        $this->assertNotNull($spec);
        $this->assertTrue($spec['fragment']);
        $this->assertCount(2, $spec['blocks']);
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

    public function testExtractComponentSlugs(): void
    {
        $html = 'Start {component:default_header} and {{ component:support_box }} end';
        $this->assertSame(['default_header', 'support_box'], MailTemplateHtml::extractComponentSlugs($html));
    }
}
