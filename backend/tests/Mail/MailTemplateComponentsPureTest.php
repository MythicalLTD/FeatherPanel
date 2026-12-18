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
use App\Mail\MailTemplateComponents;

class MailTemplateComponentsPureTest extends TestCase
{
    public function testBuiltinsContainHeaderFooterAndSupportBox(): void
    {
        $builtins = MailTemplateComponents::builtins();

        $this->assertArrayHasKey('default_header', $builtins);
        $this->assertArrayHasKey('default_footer', $builtins);
        $this->assertArrayHasKey('support_box', $builtins);
        $this->assertSame('header', $builtins['default_header']['blocks'][0]['type']);
        $this->assertSame('footer', $builtins['default_footer']['blocks'][0]['type']);
        $this->assertSame('button', $builtins['support_box']['blocks'][1]['type']);
        $this->assertSame('{support_url}', $builtins['support_box']['blocks'][1]['url']);
    }

    public function testIsBuiltinAndSlugFromName(): void
    {
        $this->assertTrue(MailTemplateComponents::isBuiltin('default_header'));
        $this->assertTrue(MailTemplateComponents::isBuiltin('Default Header'));
        $this->assertFalse(MailTemplateComponents::isBuiltin('custom_box'));
        $this->assertFalse(MailTemplateComponents::isBuiltin(''));

        $this->assertSame('support_box', MailTemplateComponents::slugFromName('Support Box'));
        $this->assertSame('default_footer', MailTemplateComponents::slugFromName('default-footer'));
        $this->assertSame('', MailTemplateComponents::slugFromName('!!!'));
    }

    public function testNormalizeSlugRejectsInvalidShapes(): void
    {
        // Leading underscores are stripped, leaving a valid slug.
        $this->assertSame('leading', MailTemplateComponents::normalizeSlug('_leading'));
        $this->assertSame('', MailTemplateComponents::normalizeSlug('9starts-with-digit'));
        $this->assertSame('', MailTemplateComponents::normalizeSlug(str_repeat('a', 65)));
        $this->assertSame('a_b_c', MailTemplateComponents::normalizeSlug('A B C'));
    }
}
