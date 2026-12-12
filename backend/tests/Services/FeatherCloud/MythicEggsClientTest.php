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

namespace App\Tests\Services\FeatherCloud;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherCloud\MythicEggsClient;

class MythicEggsClientTest extends TestCase
{
    public function testConstructorTrimsTrailingSlashFromInjectedBaseUrl(): void
    {
        $client = new MythicEggsClient('https://eggs.example.org/');
        $this->assertSame('https://eggs.example.org', $client->getBaseUrl());
    }

    public function testDefaultProdAndDevBaseUrlConstants(): void
    {
        $this->assertSame('https://eggs.mythicalsystems.org', MythicEggsClient::DEFAULT_PROD_BASE_URL);
        $this->assertSame('https://eggs-dev.mythicalsystems.org', MythicEggsClient::DEFAULT_DEV_BASE_URL);
    }

    public function testEggResourcePathEncodesIdAndSuffix(): void
    {
        $this->assertSame('eggs/42', MythicEggsClient::eggResourcePath(42));
        $this->assertSame('eggs/my%2Fegg', MythicEggsClient::eggResourcePath('my/egg'));
        $this->assertSame('eggs/42/download', MythicEggsClient::eggResourcePath(42, 'download'));
        $this->assertSame('eggs/abc/reviews', MythicEggsClient::eggResourcePath('abc', '/reviews'));
    }

    public function testPaginateCatalogListFiltersSortsAndPages(): void
    {
        $client = new MythicEggsClient('https://eggs.example.org');
        $method = new \ReflectionMethod(MythicEggsClient::class, 'paginateCatalogList');

        $eggs = [
            ['id' => 'a', 'name' => 'Alpha', 'category' => 'minecraft', 'channel' => 'stable', 'downloadCount' => 1, 'description' => ''],
            ['id' => 'b', 'name' => 'Beta', 'category' => 'minecraft', 'channel' => 'beta', 'downloadCount' => 50, 'description' => 'cool egg'],
            ['id' => 'c', 'name' => 'Charlie', 'category' => 'discord', 'channel' => 'stable', 'downloadCount' => 10, 'description' => ''],
        ];

        $page1 = $method->invoke($client, $eggs, ['category' => 'minecraft', 'per_page' => 1, 'page' => 1]);
        $this->assertSame(2, $page1['meta']['total']);
        $this->assertSame(1, $page1['meta']['page']);
        $this->assertSame(2, $page1['meta']['last_page']);
        $this->assertSame('eggs.json', $page1['meta']['source']);
        $this->assertCount(1, $page1['data']);
        $this->assertSame('b', $page1['data'][0]['id']);

        $page2 = $method->invoke($client, $eggs, ['category' => 'minecraft', 'per_page' => 1, 'page' => 2]);
        $this->assertSame('a', $page2['data'][0]['id']);

        $q = $method->invoke($client, $eggs, ['q' => 'cool']);
        $this->assertCount(1, $q['data']);
        $this->assertSame('b', $q['data'][0]['id']);

        $channel = $method->invoke($client, $eggs, ['channel' => 'stable']);
        $this->assertCount(2, $channel['data']);
    }

    public function testPaginateCatalogListClampsPerPageAndEmptyQuery(): void
    {
        $client = new MythicEggsClient('https://eggs.example.org');
        $method = new \ReflectionMethod(MythicEggsClient::class, 'paginateCatalogList');

        $eggs = [
            ['id' => '1', 'name' => 'One', 'downloadCount' => 0],
        ];
        $out = $method->invoke($client, $eggs, ['per_page' => 9999, 'page' => 0]);

        $this->assertSame(500, $out['meta']['per_page']);
        $this->assertSame(1, $out['meta']['page']);
        $this->assertCount(1, $out['data']);
    }
}
