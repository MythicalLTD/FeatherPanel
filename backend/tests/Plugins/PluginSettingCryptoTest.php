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
use App\Plugins\PluginSettingCrypto;
use App\Plugins\PluginSettingsSchema;

class PluginSettingCryptoTest extends TestCase
{
    public function testSensitiveTypes(): void
    {
        $this->assertTrue(PluginSettingCrypto::isSensitiveType('password'));
        $this->assertTrue(PluginSettingCrypto::isSensitiveType('SECRET'));
        $this->assertFalse(PluginSettingCrypto::isSensitiveType('text'));
    }

    public function testMaskAndPlaintextCompatibility(): void
    {
        $this->assertSame('', PluginSettingCrypto::maskValue(''));
        $this->assertSame(PluginSettingCrypto::MASK, PluginSettingCrypto::maskValue('super-secret'));
        $this->assertSame('plain', PluginSettingCrypto::decryptValue('plain'));
    }

    public function testEncryptDecryptRoundTripWhenKeyExists(): void
    {
        $previous = getenv('DATABASE_ENCRYPTION_KEY') ?: false;
        $key = hash('sha256', 'fp-plugin-settings-test-key');
        putenv('DATABASE_ENCRYPTION_KEY=' . $key);
        $_ENV['DATABASE_ENCRYPTION_KEY'] = $key;
        try {
            $cipher = PluginSettingCrypto::encrypt('hello-secret');
            if ($cipher === null) {
                $this->markTestSkipped('Encryption helper is not available in this environment');
            }
            $this->assertTrue(str_starts_with($cipher, PluginSettingCrypto::PREFIX));
            $this->assertSame('hello-secret', PluginSettingCrypto::decryptValue($cipher));
            $this->assertSame(PluginSettingCrypto::MASK, PluginSettingCrypto::maskValue($cipher));
        } finally {
            if ($previous === false) {
                putenv('DATABASE_ENCRYPTION_KEY');
                unset($_ENV['DATABASE_ENCRYPTION_KEY']);
            } else {
                putenv('DATABASE_ENCRYPTION_KEY=' . $previous);
                $_ENV['DATABASE_ENCRYPTION_KEY'] = $previous;
            }
        }
    }
}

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
