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

use Symfony\Component\HttpFoundation\Response;

/**
 * Whether an account is banned right now, and what its owner is told about it.
 */
class AccountBan
{
    /**
     * A temporary ban stops counting at its end date, even before the cron job clears it.
     *
     * @param array<string, mixed> $user
     */
    public static function isActive(array $user): bool
    {
        if (($user['banned'] ?? 'false') !== 'true') {
            return false;
        }
        $expiresAt = trim((string) ($user['ban_expires_at'] ?? ''));

        return $expiresAt === '' || $expiresAt > gmdate('Y-m-d H:i:s');
    }

    /**
     * Only for callers that have proven who they are: the reason must not be readable
     * by someone who merely knows the username.
     *
     * @param array<string, mixed> $user
     */
    public static function response(array $user, int $status = 400): Response
    {
        return ApiResponse::error('User is banned', 'USER_BANNED', $status, [
            'reason' => $user['ban_reason'] ?? null,
            'banned_at' => TimeHelper::toIso8601($user['banned_at'] ?? null),
            'expires_at' => TimeHelper::toIso8601($user['ban_expires_at'] ?? null),
        ]);
    }
}
