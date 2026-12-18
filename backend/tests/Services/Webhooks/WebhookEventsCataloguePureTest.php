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
use App\Services\Webhooks\WebhookEvents;

/**
 * Catalogue integrity and subscription routing edges.
 */
class WebhookEventsCataloguePureTest extends TestCase
{
    public function testTestEventIsNotInCatalogue(): void
    {
        $this->assertSame('webhook.test', WebhookEvents::TEST);
        $this->assertArrayNotHasKey(WebhookEvents::TEST, WebhookEvents::EVENTS);
        $this->assertFalse(WebhookEvents::isKnown(WebhookEvents::TEST));
        // Wildcard would match TEST, but dispatch gates on isKnown first.
        $this->assertTrue(WebhookEvents::matches(['*'], WebhookEvents::TEST));
        $this->assertSame([], WebhookEvents::normalize([WebhookEvents::TEST]));
    }

    public function testEveryKnownEventIsMatchableExactly(): void
    {
        foreach (array_keys(WebhookEvents::EVENTS) as $event) {
            $this->assertTrue(WebhookEvents::isKnown($event));
            $this->assertTrue(WebhookEvents::matches([$event], $event));
            $this->assertFalse(WebhookEvents::matches([$event], $event . '.x'));
        }
    }

    public function testNormalizeEmptyAndScalarInputs(): void
    {
        $this->assertSame([], WebhookEvents::normalize(''));
        $this->assertSame([], WebhookEvents::normalize(0));
        $this->assertSame([], WebhookEvents::normalize([]));
        $this->assertSame(['*'], WebhookEvents::normalize(['*', '*', 'server.created']));
    }

    public function testCatalogueStableOrderMatchesEventsMap(): void
    {
        $events = array_keys(WebhookEvents::EVENTS);
        $this->assertSame($events, array_column(WebhookEvents::catalogue(), 'event'));
        $this->assertContains('server.reinstalled', $events);
        $this->assertContains('backup.completed', $events);
        $this->assertContains('vds.unsuspended', $events);
        $this->assertContains('webspace.unsuspended', $events);
    }
}
