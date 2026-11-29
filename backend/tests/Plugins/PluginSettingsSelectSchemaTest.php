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
use App\Plugins\PluginSettingsSchema;

class PluginSettingsSelectSchemaTest extends TestCase
{
    public function testSelectOptionsAndValidation(): void
    {
        $field = [
            'name' => 'region',
            'type' => 'select',
            'options' => [
                ['value' => 'eu', 'label' => 'Europe'],
                'us',
            ],
        ];
        $options = PluginSettingsSchema::selectOptions($field);
        $this->assertSame('eu', $options[0]['value']);
        $this->assertSame('Europe', $options[0]['label']);
        $this->assertSame('us', $options[1]['value']);
        $this->assertSame([], PluginSettingsSchema::validateValue($field, 'eu'));
        $errors = PluginSettingsSchema::validateValue($field, 'asia');
        $this->assertNotSame([], $errors);
    }

    public function testServerScopeDetection(): void
    {
        $this->assertTrue(PluginSettingsSchema::isServerScope(['name' => 'foo', 'scope' => 'server']));
        $this->assertFalse(PluginSettingsSchema::isServerScope(['name' => 'foo']));
    }
}
