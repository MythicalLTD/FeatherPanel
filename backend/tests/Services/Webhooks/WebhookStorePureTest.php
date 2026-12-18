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

/**
 * Row helpers and constants only — no Database / App.
 */
class WebhookStorePureTest extends TestCase
{
    public function testTableAndStatusConstants(): void
    {
        $this->assertSame('featherpanel_webhooks', WebhookStore::TABLE);
        $this->assertSame('featherpanel_webhook_deliveries', WebhookStore::DELIVERIES);
        $this->assertSame('pending', WebhookStore::STATUS_PENDING);
        $this->assertSame('sending', WebhookStore::STATUS_SENDING);
        $this->assertSame('delivered', WebhookStore::STATUS_DELIVERED);
        $this->assertSame('failed', WebhookStore::STATUS_FAILED);
    }

    public function testEventsOfDecodesJsonAndDropsNonStrings(): void
    {
        $this->assertSame(
            ['server.created', '*'],
            WebhookStore::eventsOf(['events' => json_encode(['server.created', 1, '*', null, ['x']])])
        );
        $this->assertSame([], WebhookStore::eventsOf(['events' => 'not-json']));
        $this->assertSame([], WebhookStore::eventsOf(['events' => 'null']));
        $this->assertSame([], WebhookStore::eventsOf([]));
        $this->assertSame([], WebhookStore::eventsOf(['events' => '']));
    }

    public function testFlushCacheIsIdempotentWithoutDatabase(): void
    {
        WebhookStore::flushCache();
        WebhookStore::flushCache();
        $this->assertTrue(true);
    }

    public function testSecretOfEmptyStoredReturnsEmptyWithoutDecrypt(): void
    {
        $this->assertSame('', WebhookStore::secretOf([]));
        $this->assertSame('', WebhookStore::secretOf(['secret' => '']));
        $this->assertSame('', WebhookStore::secretOf(['secret' => null]));
    }
}
