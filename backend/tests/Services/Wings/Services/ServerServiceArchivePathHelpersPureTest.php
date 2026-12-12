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

namespace App\Tests\Services\Wings\Services;

use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsConnection;
use App\Services\Wings\Services\ServerService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure archive/path/search helpers on ServerService (mocked connection, no HTTP).
 */
class ServerServiceArchivePathHelpersPureTest extends TestCase
{
    private ServerService $service;

    protected function setUp(): void
    {
        $this->service = new ServerService($this->createMock(WingsConnection::class));
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod(ServerService::class, $method))->invoke($this->service, ...$args);
    }

    #[DataProvider('compressExtensionProvider')]
    public function testMapCompressExtensionToCalagopusFormat(string $ext, ?string $expected): void
    {
        $this->assertSame($expected, $this->invoke('mapCompressExtensionToCalagopusFormat', $ext));
    }

    public static function compressExtensionProvider(): array
    {
        return [
            'zip' => ['.ZIP', 'zip'],
            '7z' => ['7z', 'seven_zip'],
            'tgz' => ['tgz', 'tar_gz'],
            'txz' => ['txz', 'tar_xz'],
            'unknown' => ['rar', null],
        ];
    }

    #[DataProvider('calagopusFormatProvider')]
    public function testMapCalagopusFormatToCompressExtension(string $format, string $expected): void
    {
        $this->assertSame($expected, $this->invoke('mapCalagopusFormatToCompressExtension', $format));
    }

    public static function calagopusFormatProvider(): array
    {
        return [
            'seven zip' => ['seven_zip', '7z'],
            'tar gz' => ['tar_gz', 'tar.gz'],
            'tar zstd' => ['tar_zstd', 'tar.zst'],
            'passthrough' => ['zip', 'zip'],
        ];
    }

    public function testResolveFileOperationPath(): void
    {
        $this->assertSame('/abs/file.txt', $this->invoke('resolveFileOperationPath', '/root', '/abs/file.txt'));
        $this->assertSame('/data/world/level.dat', $this->invoke('resolveFileOperationPath', 'data/world', 'level.dat'));
        // Absolute paths ignore root and only normalize the leading slash.
        $this->assertSame('/a', $this->invoke('resolveFileOperationPath', '/root/', '/a'));
        $this->assertSame('/root/nested/file', $this->invoke('resolveFileOperationPath', '/root/', 'nested/file'));
    }

    public function testSkippedFileEntryAndInstallLogsNormalize(): void
    {
        $this->assertSame([
            'name' => 'a.txt',
            'file' => true,
            'directory' => false,
            'path' => '/tmp/a.txt',
        ], $this->invoke('skippedFileEntry', '/tmp/a.txt'));

        $this->assertSame(['logs' => 'hello'], $this->invoke('normalizeInstallLogsResponse', 'hello'));
        $this->assertSame(['logs' => 'x'], $this->invoke('normalizeInstallLogsResponse', ['logs' => 'x']));
        $this->assertSame(['logs' => 'from-data'], $this->invoke('normalizeInstallLogsResponse', ['data' => 'from-data']));
        $this->assertSame(['logs' => 'from-content'], $this->invoke('normalizeInstallLogsResponse', ['content' => 'from-content']));
        $this->assertSame(['weird' => 1], $this->invoke('normalizeInstallLogsResponse', ['weird' => 1]));
    }

    public function testMapSearchFiltersAndNormalizeResults(): void
    {
        $payload = $this->invoke('mapSearchFiltersToCalagopusPayload', [
            'directory' => '/plugins',
            'include' => '*.jar',
            'exclude' => 'cache/**',
            'content' => 'onEnable',
            'min_size' => 10,
            'max_size' => 0,
        ]);
        $this->assertSame('/plugins', $payload['root']);
        $this->assertSame(['*.jar'], $payload['path_filter']['include']);
        $this->assertSame(['cache/**'], $payload['path_filter']['exclude']);
        $this->assertSame('onEnable', $payload['content_filter']['query']);
        $this->assertSame(10, $payload['size_filter']['min']);
        $this->assertSame(PHP_INT_MAX, $payload['size_filter']['max']);

        $default = $this->invoke('mapSearchFiltersToCalagopusPayload', []);
        $this->assertSame(['*'], $default['path_filter']['include']);

        $this->assertSame([], $this->invoke('normalizeSearchResults', 'nope'));
        $this->assertSame([['a' => 1]], $this->invoke('normalizeSearchResults', ['results' => [['a' => 1]]]));
        $this->assertSame([1, 2], $this->invoke('normalizeSearchResults', [1, 2]));
        $this->assertSame([], $this->invoke('normalizeSearchResults', ['keyed' => true]));
    }
}
