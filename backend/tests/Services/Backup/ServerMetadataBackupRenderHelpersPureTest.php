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

namespace App\Tests\Services\Backup;

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\Backup\ServerMetadataBackupService;

/**
 * Pure encodeJson / markdown / text key-value helpers (no Wings write).
 */
class ServerMetadataBackupRenderHelpersPureTest extends TestCase
{
    public function testEncodeJsonPrettyPrintsAndAppendsNewline(): void
    {
        $m = new ReflectionMethod(ServerMetadataBackupService::class, 'encodeJson');
        $json = $m->invoke(null, ['a' => 1, 'b' => ['c' => true]]);

        $this->assertStringEndsWith("\n", $json);
        $decoded = json_decode(rtrim($json), true);
        $this->assertSame(['a' => 1, 'b' => ['c' => true]], $decoded);
        $this->assertStringContainsString("\n", trim($json));
    }

    public function testMarkdownKeyValuesNestsArrays(): void
    {
        $m = new ReflectionMethod(ServerMetadataBackupService::class, 'markdownKeyValues');
        $lines = $m->invoke(null, [
            'name' => 'Alpha',
            'limits' => ['memory' => 1024, 'disk' => 0],
        ]);

        $this->assertContains('- **name**: `Alpha`', $lines);
        $this->assertContains('- **limits**', $lines);
        $this->assertContains('  - **memory**: `1024`', $lines);
        $this->assertContains('  - **disk**: `0`', $lines);
    }

    public function testTextKeyValuesFlattensPathsAndEmptyArrays(): void
    {
        $m = new ReflectionMethod(ServerMetadataBackupService::class, 'textKeyValues');
        $lines = $m->invoke(null, [
            'name' => 'Alpha',
            'tags' => [],
            'owner' => ['email' => 'a@b.c'],
        ]);

        $this->assertContains('name: Alpha', $lines);
        $this->assertContains('tags: []', $lines);
        $this->assertContains('owner.email: a@b.c', $lines);
    }

    public function testRenderTextSectionEmptyPayload(): void
    {
        $m = new ReflectionMethod(ServerMetadataBackupService::class, 'renderTextSection');
        $text = $m->invoke(null, 'Allocations', 'Network bindings', [], '2026-01-01T00:00:00Z', 'Srv');

        $this->assertStringContainsString('Allocations', $text);
        $this->assertStringContainsString('Network bindings', $text);
        $this->assertStringContainsString('Server: Srv', $text);
        $this->assertStringContainsString('(no data)', $text);
    }

    public function testRenderTextSectionListPayload(): void
    {
        $m = new ReflectionMethod(ServerMetadataBackupService::class, 'renderTextSection');
        $text = $m->invoke(
            null,
            'Allocations',
            'Network bindings',
            [['ip' => '1.2.3.4', 'port' => 25565]],
            '2026-01-01T00:00:00Z',
            'Srv'
        );

        $this->assertStringContainsString('--- Item 1 ---', $text);
        $this->assertStringContainsString('ip: 1.2.3.4', $text);
        $this->assertStringContainsString('port: 25565', $text);
    }
}
