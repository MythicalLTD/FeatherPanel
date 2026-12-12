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

namespace App\Tests\Services\Tickets;

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\Tickets\TicketNotificationService;

class TicketNotificationServicePureTest extends TestCase
{
    public function testFormatReplierNameFallbacks(): void
    {
        $method = new ReflectionMethod(TicketNotificationService::class, 'formatReplierName');

        $this->assertSame('Support Team', $method->invoke(null, null));
        $this->assertSame('Ada Lovelace', $method->invoke(null, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'username' => 'ada',
        ]));
        $this->assertSame('ada', $method->invoke(null, [
            'first_name' => '  ',
            'last_name' => '',
            'username' => 'ada',
        ]));
        $this->assertSame('Support Team', $method->invoke(null, [
            'first_name' => '',
            'last_name' => '',
            'username' => '',
        ]));
    }

    public function testBuildMessagePreviewStripsSignatureAndEscapes(): void
    {
        $method = new ReflectionMethod(TicketNotificationService::class, 'buildMessagePreview');

        $this->assertSame('', $method->invoke(null, '   '));

        $withSig = "Hello <b>world</b>\n\n---\nSignature";
        $out = $method->invoke(null, $withSig);
        $this->assertStringContainsString('Hello &lt;b&gt;world&lt;/b&gt;', $out);
        $this->assertStringNotContainsString('Signature', $out);

        $long = str_repeat('a', 510);
        $truncated = $method->invoke(null, $long);
        $this->assertStringEndsWith('...', $truncated);
        $this->assertStringStartsWith(str_repeat('a', 497), strip_tags($truncated));
    }
}
