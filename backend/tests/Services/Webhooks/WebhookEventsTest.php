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
use PHPUnit\Framework\Attributes\DataProvider;

class WebhookEventsTest extends TestCase
{
    public function testIsKnownForCatalogueAndTestConstant(): void
    {
        $this->assertTrue(WebhookEvents::isKnown('server.created'));
        $this->assertTrue(WebhookEvents::isKnown('backup.failed'));
        $this->assertFalse(WebhookEvents::isKnown(WebhookEvents::TEST));
        $this->assertFalse(WebhookEvents::isKnown(''));
        $this->assertFalse(WebhookEvents::isKnown('server.create'));
    }

    public function testNormalizeWildcardWinsAndDropsNonStrings(): void
    {
        $this->assertSame(['*'], WebhookEvents::normalize(['*', 'server.created']));
        $this->assertSame(['*'], WebhookEvents::normalize([42, '*', null]));
        $this->assertSame([], WebhookEvents::normalize(null));
        $this->assertSame([], WebhookEvents::normalize(false));
        $this->assertSame([], WebhookEvents::normalize([1, true, ['nested']]));
    }

    public function testNormalizePreservesCatalogueOrderAndDedupes(): void
    {
        $wanted = ['webspace.deleted', 'server.created', 'server.created', 'nope', 'user.created'];
        $this->assertSame(
            ['server.created', 'user.created', 'webspace.deleted'],
            WebhookEvents::normalize($wanted)
        );
    }

    #[DataProvider('matchCases')]
    public function testMatches(array $subscribed, string $event, bool $expected): void
    {
        $this->assertSame($expected, WebhookEvents::matches($subscribed, $event));
    }

    public static function matchCases(): array
    {
        return [
            'wildcard' => [['*'], 'vds.created', true],
            'exact' => [['user.updated'], 'user.updated', true],
            'miss' => [['user.updated'], 'user.deleted', false],
            'empty' => [[], 'server.created', false],
            'among many' => [['a', 'backup.completed', 'b'], 'backup.completed', true],
        ];
    }

    public function testCataloguePairsEveryEventWithItsGroup(): void
    {
        $catalogue = WebhookEvents::catalogue();
        $this->assertCount(count(WebhookEvents::EVENTS), $catalogue);
        $this->assertSame(array_keys(WebhookEvents::EVENTS), array_column($catalogue, 'event'));
        foreach ($catalogue as $row) {
            $this->assertSame(WebhookEvents::EVENTS[$row['event']], $row['group']);
        }
        $groups = array_unique(array_column($catalogue, 'group'));
        sort($groups);
        $this->assertSame(['backups', 'servers', 'users', 'vds', 'webspaces'], $groups);
    }
}
