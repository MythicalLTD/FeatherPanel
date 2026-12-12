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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Mail\MailTemplateRenderer;

/**
 * Private tokenKey / stringify helpers used by the placeholder engine.
 */
class MailTemplateRendererTokenKeyPureTest extends TestCase
{
    public function testTokenKeyPrefersNamedCapturesThenNumeric(): void
    {
        $m = new ReflectionMethod(MailTemplateRenderer::class, 'tokenKey');
        $this->assertSame('first_name', $m->invoke(null, ['double' => 'First_Name', 'single' => 'x']));
        $this->assertSame('last_name', $m->invoke(null, ['double' => '', 'single' => 'Last_Name']));
        $this->assertSame('app_name', $m->invoke(null, [1 => 'App_Name', 2 => '']));
        $this->assertSame('year', $m->invoke(null, [1 => '', 2 => 'Year']));
        $this->assertSame('', $m->invoke(null, []));
    }

    public function testStringifyHandlesScalarsObjectsAndNull(): void
    {
        $m = new ReflectionMethod(MailTemplateRenderer::class, 'stringify');
        $this->assertSame('', $m->invoke(null, null));
        $this->assertSame('', $m->invoke(null, ['a' => 1]));
        $this->assertSame('', $m->invoke(null, new \stdClass()));
        $this->assertSame('true', $m->invoke(null, true));
        $this->assertSame('false', $m->invoke(null, false));
        $this->assertSame('42', $m->invoke(null, 42));
        $this->assertSame('hi', $m->invoke(null, 'hi'));

        $obj = new class {
            public function __toString(): string
            {
                return 'casted';
            }
        };
        $this->assertSame('casted', $m->invoke(null, $obj));
    }
}
