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
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginSettingsSchema;

/**
 * Field-type checkers and empty/stored-string helpers for settings schemas.
 */
class PluginSettingsSchemaTypeChecksPureTest extends TestCase
{
    public function testIsEmptyTreatsNullAndWhitespaceAsEmpty(): void
    {
        $this->assertTrue(PluginSettingsSchema::isEmpty(null));
        $this->assertTrue(PluginSettingsSchema::isEmpty(''));
        $this->assertTrue(PluginSettingsSchema::isEmpty('   '));
        $this->assertFalse(PluginSettingsSchema::isEmpty('0'));
        $this->assertFalse(PluginSettingsSchema::isEmpty(0));
        $this->assertFalse(PluginSettingsSchema::isEmpty(false));
    }

    public function testToStoredStringConversion(): void
    {
        $m = new ReflectionMethod(PluginSettingsSchema::class, 'toStoredString');
        $this->assertNull($m->invoke(null, null));
        $this->assertNull($m->invoke(null, ['a']));
        $this->assertSame('true', $m->invoke(null, true));
        $this->assertSame('false', $m->invoke(null, false));
        $this->assertSame('12', $m->invoke(null, 12));
        $this->assertSame('hi', $m->invoke(null, 'hi'));
    }

    public function testCheckFieldTypeForNumberBooleanEmailUrl(): void
    {
        $m = new ReflectionMethod(PluginSettingsSchema::class, 'checkFieldType');
        $this->assertNull($m->invoke(null, 'number', '3.5', 'N'));
        $this->assertSame('N must be a number.', $m->invoke(null, 'number', 'nope', 'N'));
        $this->assertNull($m->invoke(null, 'boolean', 'true', 'B'));
        $this->assertNull($m->invoke(null, 'boolean', '0', 'B'));
        $this->assertNotNull($m->invoke(null, 'boolean', 'yes', 'B'));
        $this->assertNull($m->invoke(null, 'email', 'a@b.co', 'E'));
        $this->assertNotNull($m->invoke(null, 'email', 'not-email', 'E'));
        $this->assertNull($m->invoke(null, 'url', 'https://example.com', 'U'));
        $this->assertNotNull($m->invoke(null, 'url', 'ftp://example.com', 'U'));
        $this->assertNull($m->invoke(null, 'text', 'anything', 'T'));
    }

    public function testCheckValueTypeIntegerAndUrlRules(): void
    {
        $m = new ReflectionMethod(PluginSettingsSchema::class, 'checkValueType');
        $this->assertNull($m->invoke(null, 'integer', '-4', 'I'));
        $this->assertNotNull($m->invoke(null, 'integer', '1.5', 'I'));
        $this->assertNull($m->invoke(null, 'number', '1.5', 'N'));
        $this->assertNotNull($m->invoke(null, 'url', 'javascript:alert(1)', 'U'));
        $this->assertNull($m->invoke(null, 'mystery', 'x', 'X'));
    }

    public function testValidateValueSurfacesTypeErrors(): void
    {
        $errors = PluginSettingsSchema::validateValue(
            ['name' => 'limit', 'display_name' => 'Limit', 'type' => 'number'],
            'abc'
        );
        $this->assertSame(['Limit must be a number.'], $errors);

        $ok = PluginSettingsSchema::validateValue(
            ['name' => 'limit', 'display_name' => 'Limit', 'type' => 'number'],
            '10'
        );
        $this->assertSame([], $ok);
    }
}
