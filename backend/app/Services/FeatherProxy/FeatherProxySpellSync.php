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

namespace App\Services\FeatherProxy;

use App\App;
use App\Chat\NodeMeshKey;
use App\Chat\PrivateNetwork;

/**
 * Applies the spell configuration rules of private networks to one server when Wings fetches
 * its configuration. Never fails the caller: a problem here must not stop a server from booting.
 */
final class FeatherProxySpellSync
{
    public static function sync(array $server, ?array $node): void
    {
        try {
            if (!NodeMeshKey::isActive((int) $server['node_id'])) {
                return;
            }
            $networks = PrivateNetwork::listAutomatic();
            if ($networks === [] || !FeatherProxyService::syncAutomatic($server, $node, $networks)) {
                return;
            }
            FeatherProxyService::pushQuietly();
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Private network sync failed for server ' . ($server['uuid'] ?? '?') . ': ' . $e->getMessage());
        }
    }
}
