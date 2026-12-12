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
use App\Mail\MailTemplateHtml;

class MailTemplateHtmlTokensPureTest extends TestCase
{
    public function testComponentTokenAndSlugExtraction(): void
    {
        $this->assertSame('{component:support_box}', MailTemplateHtml::componentToken('support_box'));
        $this->assertSame([], MailTemplateHtml::extractComponentSlugs(''));
        $this->assertSame(
            ['default_header', 'support_box'],
            MailTemplateHtml::extractComponentSlugs('{{component:default_header}} then {component:Support_Box}')
        );
    }

    public function testNamedMatchPrefersDoubleCapture(): void
    {
        $this->assertSame('alpha', MailTemplateHtml::namedMatch(['double' => 'alpha', 'single' => 'beta']));
        $this->assertSame('beta', MailTemplateHtml::namedMatch(['double' => '', 'single' => 'beta']));
        $this->assertSame('', MailTemplateHtml::namedMatch([]));
    }

    public function testCompileFragmentRoundTripsAndStripSpec(): void
    {
        $html = MailTemplateHtml::compileFragment([
            ['type' => 'text', 'text' => 'Hello'],
            ['type' => 'component', 'slug' => 'support_box'],
        ]);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $html);
        $spec = MailTemplateHtml::parseSpec($html);
        $this->assertNotNull($spec);
        $this->assertTrue($spec['fragment']);
        $this->assertTrue(MailTemplateHtml::hasSpec($html));
        $this->assertTrue(MailTemplateHtml::matchesSpec($html));

        $stripped = MailTemplateHtml::stripSpec($html);
        $this->assertStringNotContainsString(MailTemplateHtml::SPEC_PREFIX, $stripped);
        $this->assertStringContainsString('{component:support_box}', $stripped);
    }

    public function testSanitizeStoredBodyStripsTamperedSpec(): void
    {
        $valid = MailTemplateHtml::compile([['type' => 'heading', 'text' => 'Hi']], ['title' => 'Hi']);
        $this->assertSame($valid, MailTemplateHtml::sanitizeStoredBody($valid));

        $tampered = str_replace('Hi', 'HACKED', $valid, $count);
        $this->assertGreaterThan(0, $count);
        $sanitized = MailTemplateHtml::sanitizeStoredBody($tampered);
        $this->assertStringNotContainsString(MailTemplateHtml::SPEC_PREFIX, $sanitized);
        $this->assertStringContainsString('HACKED', $sanitized);
    }

    public function testWrapDocumentAndUnknownBlockType(): void
    {
        $doc = MailTemplateHtml::wrapDocument('<tr><td>x</td></tr>', ['title' => '', 'preheader' => 'Peek']);
        $this->assertStringContainsString('<!DOCTYPE html>', $doc);
        $this->assertStringContainsString('{app_name}', $doc);
        $this->assertStringContainsString('Peek', $doc);

        $this->assertSame('', MailTemplateHtml::renderBlock(['type' => 'not_a_block']));
        $this->assertSame('', MailTemplateHtml::renderBlocks([['no_type' => true]]));
    }

    public function testParseSpecRejectsGarbage(): void
    {
        $this->assertNull(MailTemplateHtml::parseSpec('no comment'));
        $this->assertNull(MailTemplateHtml::parseSpec('<!-- ' . MailTemplateHtml::SPEC_PREFIX . '@@@ -->'));
        $this->assertFalse(MailTemplateHtml::matchesSpec('plain'));
    }
}
