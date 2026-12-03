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

namespace App\Services\Placement;

/**
 * A database advisory lock (GET_LOCK) held until {@see release()} or until the object is destroyed,
 * so an early return in the caller cannot leave it held.
 */
final class PlacementLock
{
    private bool $held = true;

    private function __construct(
        private \PDO $pdo,
        private string $name,
    ) {
    }

    public function __destruct()
    {
        $this->release();
    }

    /**
     * @return ?self null when the lock could not be taken within the wait time
     */
    public static function acquire(\PDO $pdo, string $name, int $waitSeconds = 10): ?self
    {
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(:name, :wait)');
            $stmt->execute(['name' => $name, 'wait' => max(0, $waitSeconds)]);
            if ((int) $stmt->fetchColumn() !== 1) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return new self($pdo, $name);
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $this->held = false;
        try {
            $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $stmt->execute(['name' => $this->name]);
        } catch (\Throwable) {
            // The lock disappears with the connection anyway.
        }
    }
}
