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

use PHPUnit\Framework\TestCase;
use App\Mail\MailTemplateSupport;

class MailTemplateSupportTest extends TestCase
{
    public function testJoinUrlAndNormalizeAvoidDoubleSlashes(): void
    {
        $this->assertSame('https://panel.example.com/dashboard', MailTemplateSupport::joinUrl('https://panel.example.com/', '/dashboard'));
        $this->assertSame(
            'https://panel.example.com/dashboard',
            MailTemplateSupport::normalizeUrl('https://panel.example.com//dashboard')
        );
        $this->assertSame(
            'https://panel.example.com/server/abcd1234',
            MailTemplateSupport::serverUrl('https://panel.example.com/', 'abcd1234')
        );
        $this->assertSame(
            'https://panel.example.com/dashboard',
            MailTemplateSupport::serverUrl('https://panel.example.com/', '')
        );
        $this->assertSame(
            'https://support.example/help?return=https://panel.example/dashboard',
            MailTemplateSupport::normalizeUrl('https://support.example/help?return=https://panel.example/dashboard')
        );
    }
}
