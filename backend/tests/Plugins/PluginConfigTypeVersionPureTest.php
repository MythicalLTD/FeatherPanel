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
use App\Plugins\PluginConfig;
use PHPUnit\Framework\TestCase;

/**
 * Pure type / semver validators and optional-field catalog.
 */
class PluginConfigTypeVersionPureTest extends TestCase
{
    public function testGetOptionalListsKnownKeys(): void
    {
        $optional = PluginConfig::getOptional();
        $this->assertArrayHasKey('plugin_cloud_id', $optional);
        $this->assertArrayHasKey('minimum_panel_version', $optional);
        $this->assertArrayHasKey('maximum_panel_version', $optional);
        $this->assertSame(['string', 'integer'], $optional['plugin_cloud_id']);
    }

    public function testValidateConfigValueRespectsNullableAndTypes(): void
    {
        $this->assertFalse(PluginConfig::validateConfigValue(['type' => 'string'], null));
        $this->assertTrue(PluginConfig::validateConfigValue(['type' => 'string', 'nullable' => true], null));
        $this->assertTrue(PluginConfig::validateConfigValue(['type' => 'string'], 'ok'));
        $this->assertFalse(PluginConfig::validateConfigValue(['type' => 'string'], 1));
        $this->assertTrue(PluginConfig::validateConfigValue(['type' => 'integer'], 7));
        $this->assertTrue(PluginConfig::validateConfigValue(['type' => 'int'], 7));
        $this->assertFalse(PluginConfig::validateConfigValue(['type' => 'integer'], '7'));
        $this->assertTrue(PluginConfig::validateConfigValue(['type' => 'float'], 1.5));
        $this->assertTrue(PluginConfig::validateConfigValue(['type' => 'boolean'], false));
        $this->assertTrue(PluginConfig::validateConfigValue(['type' => 'array'], []));
        $this->assertFalse(PluginConfig::validateConfigValue(['type' => 'mystery'], 'x'));
    }

    public function testValidateTypeMatchTable(): void
    {
        $m = new ReflectionMethod(PluginConfig::class, 'validateType');
        $this->assertTrue($m->invoke(null, 's', 'string'));
        $this->assertTrue($m->invoke(null, 1, 'int'));
        $this->assertTrue($m->invoke(null, 1.2, 'double'));
        $this->assertTrue($m->invoke(null, true, 'bool'));
        $this->assertTrue($m->invoke(null, [], 'array'));
        $this->assertFalse($m->invoke(null, 's', 'integer'));
        $this->assertFalse($m->invoke(null, 's', 'unknown'));
    }

    public function testIsValidVersionFormat(): void
    {
        $m = new ReflectionMethod(PluginConfig::class, 'isValidVersionFormat');
        $this->assertTrue($m->invoke(null, '1.0.0'));
        $this->assertTrue($m->invoke(null, '2.1.0-beta'));
        $this->assertTrue($m->invoke(null, '2.0.0-alpha.1'));
        $this->assertFalse($m->invoke(null, '1.0'));
        $this->assertFalse($m->invoke(null, 'v1.0.0'));
        $this->assertFalse($m->invoke(null, ''));
        $this->assertFalse($m->invoke(null, 'latest'));
    }
}
