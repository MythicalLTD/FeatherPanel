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

namespace App\Helpers;

use App\Chat\WebPlate;

/**
 * WebPlate switches and custom startup commands of an existing WebSpace.
 *
 * FeatherQuilld sets two limits: it refuses to change the runtime of a site, and it keeps
 * the previous startup command when the panel sends an empty one.
 */
final class WebSpaceRuntimeChange
{
    public const MAX_STARTUP_LENGTH = 2048;

    /**
     * Whether the request asks for a different WebPlate than the current one.
     *
     * @param array<string, mixed> $space
     * @param array<string, mixed> $content
     */
    public static function changesPlate(array $space, array $content): bool
    {
        return array_key_exists('webplate_id', $content)
            && (int) $content['webplate_id'] !== (int) ($space['webplate_id'] ?? 0);
    }

    /**
     * Whether the request asks for a different startup command than the current one.
     *
     * @param array<string, mixed> $space
     * @param array<string, mixed> $content
     */
    public static function changesStartup(array $space, array $content): bool
    {
        if (!array_key_exists('startup', $content)) {
            return false;
        }

        return !is_scalar($content['startup'] ?? '')
            || trim((string) $content['startup']) !== trim((string) ($space['startup'] ?? ''));
    }

    /**
     * Validate the change and work out the columns to update.
     *
     * @param array<string, mixed> $space current WebSpace
     * @param array<string, mixed> $content request body, reads webplate_id and startup
     * @param array<string, mixed> $fields columns the request already updates
     * @param array<string, mixed> $currentPlate
     * @param array<string, mixed>|null $newPlate the requested WebPlate, null when the request has no webplate_id
     *
     * @return array{fields: array<string, mixed>, error: ?string, code: string}
     */
    public static function apply(array $space, array $content, array $fields, array $currentPlate, ?array $newPlate): array
    {
        $plate = $newPlate ?? $currentPlate;
        $plateStartup = trim((string) ($plate['startup'] ?? ''));

        if ($newPlate !== null) {
            $fields['webplate_id'] = (int) $newPlate['id'];
            $fields['image'] = (string) ($newPlate['docker_image'] ?? '');
        }

        if (self::changesPlate($space, $content)) {
            if (self::runtime($currentPlate) !== self::runtime($plate)) {
                return self::error(
                    'The WebPlate must use the same runtime as the WebSpace (e.g. php → php only)',
                    'RUNTIME_FAMILY_MISMATCH',
                );
            }
            $running = trim((string) ($space['startup'] ?? '')) ?: trim((string) ($currentPlate['startup'] ?? ''));
            if ($plateStartup === '' && $running !== '' && self::runtime($plate) !== 'static') {
                return self::error(
                    'This WebPlate has no startup command, and the node cannot remove the one the WebSpace uses now',
                    'WEBPLATE_STARTUP_REQUIRED',
                );
            }

            // A command written for the old template rarely fits the new one.
            if (($space['startup'] ?? null) !== null) {
                $fields['startup'] = null;
            }

            // Follow the template's document root unless the site has its own.
            $oldRoot = WebPlate::normalizeDocumentRoot($currentPlate['document_root'] ?? '');
            $root = WebPlate::normalizeDocumentRoot($fields['document_root'] ?? $space['document_root'] ?? '');
            $newRoot = WebPlate::normalizeDocumentRoot($plate['document_root'] ?? '');
            if ($root === $oldRoot && $newRoot !== $oldRoot) {
                $fields['document_root'] = $newRoot;
            }
        }

        $explicit = self::changesPlate($space, $content) && array_key_exists('startup', $content);
        if ($explicit || self::changesStartup($space, $content)) {
            $startup = $content['startup'] ?? '';
            if (!is_string($startup) || mb_strlen($startup) > self::MAX_STARTUP_LENGTH || preg_match('/[\x00-\x1F\x7F]/', trim($startup)) === 1) {
                return self::error(
                    'The startup command must be a single line of at most ' . self::MAX_STARTUP_LENGTH . ' characters',
                    'WEBSPACE_STARTUP_INVALID',
                );
            }
            $startup = trim($startup);
            if ($startup !== '' && $plateStartup === '') {
                return self::error('This WebPlate does not use a startup command', 'STARTUP_NOT_SUPPORTED');
            }
            // Stored only when it differs, so later template updates still reach the site.
            $stored = $startup === '' || $startup === $plateStartup ? null : $startup;
            unset($fields['startup']);
            if ($stored !== ($space['startup'] ?? null)) {
                $fields['startup'] = $stored;
            }
        }

        return ['fields' => $fields, 'error' => null, 'code' => ''];
    }

    /** @param array<string, mixed> $plate */
    private static function runtime(array $plate): string
    {
        return strtolower(trim((string) ($plate['runtime'] ?? ''))) ?: 'static';
    }

    /** @return array{fields: array<string, mixed>, error: string, code: string} */
    private static function error(string $message, string $code): array
    {
        return ['fields' => [], 'error' => $message, 'code' => $code];
    }
}
