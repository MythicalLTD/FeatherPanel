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

namespace App\Tests\Services\Webhooks;

use PHPUnit\Framework\TestCase;
use App\Services\Webhooks\WebhookStore;
use App\Services\Webhooks\WebhookEvents;

/**
 * eventsOf + matches filter used by enabledFor — no Database.
 */
class WebhookStoreRoutingPureTest extends TestCase
{
    public function testEventsOfPreservesOrderOfStringEntries(): void
    {
        $row = ['events' => json_encode(['user.created', 'server.created', 'user.created'])];
        $this->assertSame(
            ['user.created', 'server.created', 'user.created'],
            WebhookStore::eventsOf($row)
        );
    }

    public function testEventsOfAcceptsAlreadyDecodedMissingAsEmpty(): void
    {
        $this->assertSame([], WebhookStore::eventsOf(['events' => '[1,2,3]']));
        $this->assertSame(['*'], WebhookStore::eventsOf(['events' => '["*"]']));
        $this->assertSame([], WebhookStore::eventsOf(['events' => true]));
    }

    /**
     * Mirrors WebhookStore::enabledFor filter without hitting PDO.
     */
    public function testEnabledForFilterLogicWithEventsOf(): void
    {
        $cache = [
            ['id' => 1, 'events' => json_encode(['server.created'])],
            ['id' => 2, 'events' => json_encode(['*'])],
            ['id' => 3, 'events' => json_encode(['user.deleted'])],
            ['id' => 4, 'events' => 'bogus'],
            ['id' => 5, 'events' => json_encode([1, null, 'backup.failed'])],
        ];

        $match = static fn (string $event): array => array_values(array_filter(
            $cache,
            static fn (array $row): bool => WebhookEvents::matches(WebhookStore::eventsOf($row), $event)
        ));

        $this->assertSame([1, 2], array_column($match('server.created'), 'id'));
        $this->assertSame([2, 5], array_column($match('backup.failed'), 'id'));
        $this->assertSame([2], array_column($match('vds.created'), 'id'));
        $this->assertSame([2, 3], array_column($match('user.deleted'), 'id'));
    }
}
