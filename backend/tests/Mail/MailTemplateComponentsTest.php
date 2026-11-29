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
use App\Mail\MailTemplateCatalog;
use App\Mail\MailTemplateRenderer;
use App\Mail\MailTemplateComponents;

class MailTemplateComponentsTest extends TestCase
{
    public function testExpandReplacesBuiltinComponents(): void
    {
        $html = MailTemplateHtml::compile([
            ['type' => 'component', 'slug' => 'default_header'],
            ['type' => 'heading', 'text' => 'Hello {first_name}'],
            ['type' => 'component', 'slug' => 'default_footer'],
        ], ['title' => 'Hello']);

        $expanded = MailTemplateComponents::expand($html);
        $this->assertStringNotContainsString('{component:', $expanded);
        $this->assertStringContainsString('{app_name}', $expanded);
        $this->assertStringContainsString('{support_url}', $expanded);
        $this->assertStringContainsString('Contact support', $expanded);
    }

    public function testMissingComponentIsHiddenInSendAndShownInPreview(): void
    {
        $missing = [];
        $sent = MailTemplateComponents::expand('Before {component:does_not_exist} after', false, [], $missing);
        $this->assertSame(['does_not_exist'], $missing);
        $this->assertStringContainsString('<!-- missing mail component: does_not_exist -->', $sent);
        $this->assertStringNotContainsString('Missing component', $sent);

        $missing = [];
        $preview = MailTemplateComponents::expand('Before {component:does_not_exist} after', true, [], $missing);
        $this->assertStringContainsString('Missing component: does_not_exist', $preview);
    }

    public function testCycleProtection(): void
    {
        $this->assertTrue(MailTemplateComponents::wouldCycle('alpha', 'alpha'));

        $missing = [];
        $cycles = [];
        $html = MailTemplateComponents::expand('{component:loop_a}', true, ['loop_a', 'loop_b'], $missing, $cycles);
        $this->assertNotSame([], $cycles);
        $this->assertStringContainsString('Component cycle', $html);
    }

    public function testNormalizeSlug(): void
    {
        $this->assertSame('default_header', MailTemplateComponents::normalizeSlug('Default Header'));
        $this->assertSame('support_box', MailTemplateComponents::normalizeSlug('support-box'));
        $this->assertSame('', MailTemplateComponents::normalizeSlug('123nope'));
        $this->assertSame('', MailTemplateComponents::normalizeSlug(''));
    }

    public function testDefaultTemplatesStayMonochromeAfterExpansion(): void
    {
        foreach (MailTemplateCatalog::all() as $template) {
            $name = $template['name'];
            $body = MailTemplateCatalog::defaultBody($name);
            $this->assertNotNull($body, $name);
            $expanded = MailTemplateComponents::expand((string) $body);
            $this->assertStringNotContainsString('{component:', $expanded, $name);
            foreach (MailTemplateHtml::ACCENT_HEXES as $hex) {
                $this->assertStringNotContainsString($hex, $expanded, $name . ' contains ' . $hex);
            }
            $values = MailTemplateCatalog::sampleValues($name);
            $raw = MailTemplateCatalog::rawHtmlKeys($name);
            $rendered = MailTemplateRenderer::renderHtml($expanded, $values, $raw);
            $this->assertSame([], MailTemplateRenderer::extractPlaceholders($rendered), $name . ' still has tokens');
        }
    }
}
