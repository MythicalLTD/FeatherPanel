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
use App\Mail\MailTemplateComponents;

class MailTemplateComponentsGraphPureTest extends TestCase
{
    public function testDirectAndHtmlSlugExtraction(): void
    {
        $html = 'Hi {{component:default_header}} and {component:support_box} again {component:support_box}';
        $this->assertSame(['default_header', 'support_box'], MailTemplateComponents::directSlugs($html));
        $this->assertSame(['default_header', 'support_box'], MailTemplateComponents::slugsInHtml($html));

        $fromBlocks = MailTemplateComponents::directSlugs('', [
            ['type' => 'text', 'text' => 'x'],
            ['type' => 'component', 'slug' => 'Default Footer'],
            ['type' => 'component', 'key' => 'support_box'],
            ['type' => 'component', 'slug' => '!!!'],
        ]);
        $this->assertSame(['default_footer', 'support_box'], $fromBlocks);
    }

    public function testWouldCycleSelfAndEmptySlugs(): void
    {
        $this->assertTrue(MailTemplateComponents::wouldCycle('support_box', 'support_box'));
        $this->assertFalse(MailTemplateComponents::wouldCycle('', 'support_box'));
        $this->assertFalse(MailTemplateComponents::wouldCycle('support_box', ''));
        $this->assertFalse(MailTemplateComponents::wouldCycle('default_header', 'support_box'));
    }

    public function testSourceFragmentAndBlocksForBuiltins(): void
    {
        $fragment = MailTemplateComponents::sourceFragment('default_header');
        $this->assertIsString($fragment);
        $this->assertNotSame('', trim((string) $fragment));
        $this->assertStringContainsString('{app_name}', (string) $fragment);

        $blocks = MailTemplateComponents::blocksFor('support_box');
        $this->assertIsArray($blocks);
        $this->assertSame('button', $blocks[1]['type'] ?? null);

        $this->assertNull(MailTemplateComponents::sourceFragment(''));
        $this->assertNull(MailTemplateComponents::blocksFor('not_a_real_component'));
    }

    public function testExpandLeavesPlainHtmlAndReportsMissing(): void
    {
        $this->assertSame('plain', MailTemplateComponents::expand('plain'));
        $this->assertSame('', MailTemplateComponents::expand(''));

        $missing = [];
        $sent = MailTemplateComponents::expand('{component:ghost_box}', false, [], $missing);
        $this->assertSame(['ghost_box'], $missing);
        $this->assertStringContainsString('missing mail component: ghost_box', $sent);

        $missing = [];
        $preview = MailTemplateComponents::expand('{component:ghost_box}', true, [], $missing);
        $this->assertStringContainsString('Missing component: ghost_box', $preview);
    }

    public function testExpandBuiltinSupportBoxProducesButton(): void
    {
        $token = MailTemplateHtml::componentToken('support_box');
        $expanded = MailTemplateComponents::expand($token);
        $this->assertStringNotContainsString('{component:', $expanded);
        $this->assertStringContainsString('Contact support', $expanded);
        $this->assertStringContainsString('{support_url}', $expanded);
    }

    public function testSlugsInBlocksStopsAtMaxDepth(): void
    {
        $this->assertSame([], MailTemplateComponents::slugsInBlocks([
            ['type' => 'component', 'slug' => 'support_box'],
        ], MailTemplateComponents::MAX_DEPTH + 1));
    }
}
