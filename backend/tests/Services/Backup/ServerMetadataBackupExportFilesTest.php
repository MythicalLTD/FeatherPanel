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
 * Pure metadata pack formatting (buildExportFiles / escape / scalars).
 */
class ServerMetadataBackupExportFilesTest extends TestCase
{
    public function testMetadataDirectoryConstants(): void
    {
        $this->assertSame('/.featherpanel-backup', ServerMetadataBackupService::METADATA_DIRECTORY);
        $this->assertSame(ServerMetadataBackupService::METADATA_DIRECTORY, ServerMetadataBackupService::METADATA_PATH);
    }

    public function testBuildExportFilesEmitsRootAndSectionFormats(): void
    {
        $pack = [
            'version' => 3,
            'exported_at' => '2026-01-15T12:00:00+00:00',
            'server_uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'include_encrypted' => false,
            'data' => [
                'server' => [
                    'name' => 'Alpha',
                    'owner' => ['username' => 'admin', 'email' => 'a@b.c'],
                ],
                'allocations' => [['ip' => '1.2.3.4', 'port' => 25565]],
                'firewall_rules' => [],
                'proxies' => [],
                'schedules' => [],
                'lifecycle_hooks' => [],
                'subusers' => [],
                'spell_variables' => [],
                'custom_variables' => [],
                'databases' => [],
                'subdomains' => [],
                'activities' => [],
            ],
        ];

        $files = ServerMetadataBackupService::buildExportFiles($pack);

        foreach (['README.md', 'index.html', 'manifest.json', 'summary.txt', 'full-pack.json'] as $root) {
            $this->assertArrayHasKey($root, $files);
            $this->assertNotSame('', $files[$root]);
        }

        $this->assertStringContainsString('Alpha', $files['README.md']);
        $this->assertStringContainsString('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $files['summary.txt']);
        $this->assertStringContainsString('FeatherPanel metadata pack', $files['summary.txt']);

        $manifest = json_decode($files['manifest.json'], true);
        $this->assertIsArray($manifest);
        $this->assertSame('Alpha', $manifest['server_name']);
        $this->assertSame(['json', 'md', 'txt', 'html'], $manifest['formats']);
        $this->assertCount(12, $manifest['sections']);

        $this->assertArrayHasKey('server/server.json', $files);
        $this->assertArrayHasKey('allocations/allocations.html', $files);
        $this->assertStringContainsString('1.2.3.4', $files['allocations/allocations.md']);
        $this->assertStringContainsString('Item 1', $files['allocations/allocations.txt']);

        $full = json_decode($files['full-pack.json'], true);
        $this->assertSame(3, $full['version']);
        $this->assertSame('Alpha', $full['data']['server']['name']);
    }

    public function testBuildExportFilesEscapesHtmlInTitles(): void
    {
        $pack = [
            'version' => 3,
            'exported_at' => '2026-01-01T00:00:00Z',
            'server_uuid' => 'u',
            'include_encrypted' => false,
            'data' => [
                'server' => ['name' => '<script>x</script>'],
                'allocations' => [],
                'firewall_rules' => [],
                'proxies' => [],
                'schedules' => [],
                'lifecycle_hooks' => [],
                'subusers' => [],
                'spell_variables' => [],
                'custom_variables' => [],
                'databases' => [],
                'subdomains' => [],
                'activities' => [],
            ],
        ];

        $files = ServerMetadataBackupService::buildExportFiles($pack);
        $this->assertStringNotContainsString('<script>x</script>', $files['index.html']);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $files['index.html']);
    }

    public function testScalarToStringAndEscapeViaReflection(): void
    {
        $scalar = new ReflectionMethod(ServerMetadataBackupService::class, 'scalarToString');
        $this->assertSame('null', $scalar->invoke(null, null));
        $this->assertSame('true', $scalar->invoke(null, true));
        $this->assertSame('false', $scalar->invoke(null, false));
        $this->assertSame('42', $scalar->invoke(null, 42));
        $this->assertSame('{"a":1}', $scalar->invoke(null, ['a' => 1]));

        $e = new ReflectionMethod(ServerMetadataBackupService::class, 'e');
        $this->assertSame('a&amp;b', $e->invoke(null, 'a&b'));
        $this->assertSame('&quot;q&quot;', $e->invoke(null, '"q"'));
    }
}
