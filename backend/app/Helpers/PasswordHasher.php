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

use App\App;
use App\Chat\Database;

/**
 * Account password hashing. New hashes use Argon2id when PHP provides it and fall back to
 * PHP's default algorithm otherwise. Existing hashes (bcrypt and anything else password_verify
 * understands) keep verifying, and are upgraded in place after a successful login.
 */
class PasswordHasher
{
    /**
     * The algorithm used for new password hashes.
     */
    public static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    /**
     * A fixed hash of a random value, made by the current algorithm. Verifying against it when an
     * account does not exist keeps the response time close to a real password check.
     */
    public static function timingDummyHash(): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return '$argon2id$v=19$m=65536,t=4,p=1$lzjRVU5HYoum80DFyKQ8Ww$T3hA73QkhgCFs0hNRTtejWo6lZ45uo59R+Odn+spnMc';
        }

        return '$2y$12$hKs6swAiRf/kPjRDC6xEWun.GMew67fz3jytWTurlD/p4Ag7xyCf6';
    }

    /**
     * Hash a plain text password with the current algorithm.
     */
    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    /**
     * Verify a plain text password against a stored hash of any supported algorithm.
     */
    public static function verify(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            return false;
        }

        return password_verify($password, $hash);
    }

    /**
     * Whether a stored hash should be replaced with one made by the current algorithm.
     */
    public static function needsRehash(string $hash): bool
    {
        if ($hash === '') {
            return false;
        }

        return password_needs_rehash($hash, self::algorithm());
    }

    /**
     * After a successful password check, upgrade the stored hash to the current algorithm.
     * Only the password column changes: sessions, remember tokens and timestamps stay as they
     * are. Returns true when the stored hash was upgraded. Never throws: a failed upgrade just
     * leaves the old (still valid) hash in place.
     *
     * @param array<string, mixed> $user user row with at least id and password
     */
    public static function upgradeAfterLogin(array $user, string $password): bool
    {
        $userId = (int) ($user['id'] ?? 0);
        $storedHash = (string) ($user['password'] ?? '');
        if ($userId <= 0 || $storedHash === '' || !self::needsRehash($storedHash)) {
            return false;
        }

        try {
            $newHash = self::hash($password);
            $stmt = Database::getPdoConnection()->prepare(
                'UPDATE featherpanel_users SET password = :new_hash WHERE id = :id AND password = :old_hash'
            );
            $stmt->execute(['new_hash' => $newHash, 'id' => $userId, 'old_hash' => $storedHash]);

            return $stmt->rowCount() === 1;
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not upgrade password hash for user ' . $userId . ': ' . $e->getMessage());

            return false;
        }
    }
}
