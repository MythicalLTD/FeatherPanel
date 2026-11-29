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
        $previousEnv = getenv('DATABASE_ENCRYPTION_KEY');
        $hadEnv = array_key_exists('DATABASE_ENCRYPTION_KEY', $_ENV);
        $previousArray = $hadEnv ? $_ENV['DATABASE_ENCRYPTION_KEY'] : null;
        $key = base64_encode(hash('sha256', 'fp-plugin-settings-test-key', true));
        putenv('DATABASE_ENCRYPTION_KEY=' . $key);
        $_ENV['DATABASE_ENCRYPTION_KEY'] = $key;
        try {
            $cipher = PluginSettingCrypto::encrypt('hello-secret');
            if ($cipher === null) {
                $this->markTestSkipped('Encryption helper is not available in this environment');
            }
            $this->assertTrue(str_starts_with((string) $cipher, PluginSettingCrypto::PREFIX));
            $this->assertSame('hello-secret', PluginSettingCrypto::decryptValue((string) $cipher));
            $this->assertSame(PluginSettingCrypto::MASK, PluginSettingCrypto::maskValue((string) $cipher));
        } finally {
            if ($previousEnv === false) {
                putenv('DATABASE_ENCRYPTION_KEY');
            } else {
                putenv('DATABASE_ENCRYPTION_KEY=' . $previousEnv);
            }
            if ($hadEnv) {
                $_ENV['DATABASE_ENCRYPTION_KEY'] = $previousArray;
            } else {
                unset($_ENV['DATABASE_ENCRYPTION_KEY']);
            }
        }
    }
}
