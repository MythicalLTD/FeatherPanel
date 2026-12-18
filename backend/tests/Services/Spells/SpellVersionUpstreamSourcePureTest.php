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

namespace App\Tests\Services\Spells;

use PHPUnit\Framework\TestCase;
use App\Services\Spells\SpellVersionService;

/**
 * Upstream source resolution + public revision shaping (no fetch/DB).
 */
class SpellVersionUpstreamSourcePureTest extends TestCase
{
    public function testUpstreamSourcePrefersFeatherCloudIdentifier(): void
    {
        $source = SpellVersionService::upstreamSource([
            'upstream_identifier' => '  egg-abc  ',
            'update_url' => 'https://example.com/egg.json',
        ]);
        $this->assertSame([
            'type' => SpellVersionService::SOURCE_FEATHERCLOUD,
            'identifier' => 'egg-abc',
        ], $source);
    }

    public function testUpstreamSourceFallsBackToHttpUrl(): void
    {
        $this->assertSame(
            ['type' => SpellVersionService::SOURCE_URL, 'identifier' => 'https://cdn.example/egg.json'],
            SpellVersionService::upstreamSource(['update_url' => '  https://cdn.example/egg.json  '])
        );
        $this->assertNull(SpellVersionService::upstreamSource(['update_url' => 'ftp://cdn.example/egg.json']));
        $this->assertNull(SpellVersionService::upstreamSource([]));
        $this->assertNull(SpellVersionService::upstreamSource(['upstream_identifier' => '   ']));
    }

    public function testPublicRevisionOptionallyStripsSnapshot(): void
    {
        $revision = [
            'id' => 7,
            'reason' => 'baseline',
            'snapshot' => ['spell' => ['name' => 'x'], 'variables' => []],
        ];
        $without = SpellVersionService::publicRevision($revision, false);
        $this->assertArrayNotHasKey('snapshot', $without);
        $this->assertSame(7, $without['id']);
        $this->assertSame('baseline', $without['reason']);

        $with = SpellVersionService::publicRevision($revision, true);
        $this->assertSame($revision['snapshot'], $with['snapshot']);
    }
}
