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

namespace App\Plugins;

use App\Helpers\XChaCha20;

/**
 * Encrypt plugin password/secret settings at rest, with plaintext backward compatibility.
 */
class PluginSettingCrypto
{
    public const PREFIX = 'enc:v1:';
    public const MASK = '********';

    /**
     * @var list<string>
     */
    public const SENSITIVE_TYPES = ['password', 'secret'];

    public static function isSensitiveType(?string $type): bool
    {
        return in_array(strtolower((string) $type), self::SENSITIVE_TYPES, true);
    }

    public static function fieldType(string $identifier, string $key): string
    {
        $config = PluginHelper::getPluginConfig($identifier);
        $fields = PluginSettingsSchema::fields($config['config'] ?? []);
        $type = $fields[$key]['type'] ?? 'text';

        return is_string($type) ? strtolower($type) : 'text';
    }

    public static function encryptIfSensitive(string $identifier, string $key, string $value): string
    {
        if ($value === '' || $value === self::MASK || !self::isSensitiveType(self::fieldType($identifier, $key))) {
            return $value;
        }
        if (str_starts_with($value, self::PREFIX)) {
            $existing = self::decrypt(substr($value, strlen(self::PREFIX)));
            if ($existing !== null) {
                return $value;
            }
        }

        $cipher = self::encrypt($value);
        if ($cipher !== null) {
            return $cipher;
        }
        if (self::key() === null) {
            return $value;
        }

        throw new \RuntimeException('Could not store this setting.');
    }

    public static function decryptValue(string $value): string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            return $value;
        }
        $plain = self::decrypt(substr($value, strlen(self::PREFIX)));

        return $plain ?? '';
    }

    public static function maskValue(string $value): string
    {
        $plain = self::decryptValue($value);

        return $plain === '' ? '' : self::MASK;
    }

    /**
     * @param array<string, string> $settings
     *
     * @return array<string, string>
     */
    public static function maskSettings(string $identifier, array $settings): array
    {
        foreach ($settings as $key => $value) {
            if (self::isSensitiveType(self::fieldType($identifier, (string) $key))) {
                $settings[$key] = self::maskValue((string) $value);
            } else {
                $settings[$key] = self::decryptValue((string) $value);
            }
        }

        return $settings;
    }

    public static function encrypt(string $plain): ?string
    {
        $key = self::key();
        if ($key === null || $plain === '') {
            return null;
        }
        try {
            $cipher = XChaCha20::encrypt($plain, $key, true);
            if (!is_string($cipher) || $cipher === '') {
                return null;
            }

            return self::PREFIX . $cipher;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function decrypt(string $cipher): ?string
    {
        $key = self::key();
        if ($key === null || $cipher === '') {
            return null;
        }
        try {
            $plain = XChaCha20::decrypt($cipher, $key, true);

            return is_string($plain) ? $plain : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function key(): ?string
    {
        foreach (['DATABASE_ENCRYPTION_KEY'] as $name) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
