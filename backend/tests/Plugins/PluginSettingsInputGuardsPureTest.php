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

use ReflectionMethod;
use App\Plugins\PluginSettings;
use PHPUnit\Framework\TestCase;

/**
 * Private input validation / sanitization used before settings DB writes.
 */
class PluginSettingsInputGuardsPureTest extends TestCase
{
    public function testValidateInputRejectsEmptyAndOverlong(): void
    {
        $m = new ReflectionMethod(PluginSettings::class, 'validateInput');
        $m->invoke(null, 'ok-id', 'ok-key');

        $this->expectException(\InvalidArgumentException::class);
        $m->invoke(null, '', 'key');
    }

    public function testValidateInputRejectsEmptyKeyWhenProvided(): void
    {
        $m = new ReflectionMethod(PluginSettings::class, 'validateInput');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid key');
        $m->invoke(null, 'plugin', '');
    }

    public function testValidateInputRejectsOverlongIdentifier(): void
    {
        $m = new ReflectionMethod(PluginSettings::class, 'validateInput');
        $this->expectException(\InvalidArgumentException::class);
        $m->invoke(null, str_repeat('a', 256), null);
    }

    public function testSanitizeInputStripsTagsAndEscapes(): void
    {
        $m = new ReflectionMethod(PluginSettings::class, 'sanitizeInput');
        $this->assertSame('plain', $m->invoke(null, 'plain'));
        $this->assertSame('alert(1)', $m->invoke(null, '<script>alert(1)</script>'));
        $this->assertSame('a &amp; b', $m->invoke(null, 'a & b'));
        $this->assertSame('&quot;q&quot;', $m->invoke(null, '"q"'));
    }

    public function testIsRecordChangedErrorDetectsMysql1020(): void
    {
        $m = new ReflectionMethod(PluginSettings::class, 'isRecordChangedError');
        $hit = new \PDOException('Record changed');
        $hit->errorInfo = ['HY000', 1020, 'Record has changed since last read'];
        $this->assertTrue($m->invoke(null, $hit));

        $miss = new \PDOException('Other');
        $miss->errorInfo = ['HY000', 1062, 'Duplicate'];
        $this->assertFalse($m->invoke(null, $miss));

        $empty = new \PDOException('No info');
        $this->assertFalse($m->invoke(null, $empty));
    }
}
