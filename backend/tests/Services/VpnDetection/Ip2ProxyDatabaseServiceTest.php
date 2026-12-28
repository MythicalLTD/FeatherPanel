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

namespace App\Tests\Services\VpnDetection;

use IP2Proxy\Database;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\VpnDetection\Ip2ProxyDatabaseService;

class Ip2ProxyDatabaseServiceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ip2proxy_' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public static function types(): array
    {
        return [
            'clean' => ['-', null],
            'tor' => ['TOR', 'tor'],
            'vpn' => ['VPN', 'vpn'],
            'public proxy' => ['PUB', 'proxy'],
            'web proxy' => ['WEB', 'proxy'],
            'data center' => ['DCH', null],
            'enterprise network' => ['EPN', null],
        ];
    }

    #[DataProvider('types')]
    public function testDetections(string $type, ?string $expected): void
    {
        touch($this->directory . '/PX2.BIN');

        $this->assertSame(['success' => true, 'detection' => $expected, 'error' => null], $this->service($type)->check('203.0.113.7'));
    }

    public function testLibraryMessagesAreFailures(): void
    {
        touch($this->directory . '/PX1.BIN');

        foreach ([Database::FIELD_NOT_SUPPORTED, Database::INVALID_IP_ADDRESS, '', false] as $answer) {
            $result = $this->service($answer)->check('203.0.113.7');
            $this->assertFalse($result['success']);
            $this->assertNull($result['detection']);
        }
    }

    public function testNewestDatabaseIsUsed(): void
    {
        touch($this->directory . '/a-new.bin', 2000);
        touch($this->directory . '/b-old.BIN', 1000);
        touch($this->directory . '/readme.txt', 3000);

        $service = $this->service('-');
        $service->check('203.0.113.7');

        $this->assertSame('a-new.bin', basename($service->file));
    }

    public function testMissingAndCorruptDatabasesAreReported(): void
    {
        $service = new Ip2ProxyDatabaseService($this->directory);
        $this->assertStringContainsString('No readable IP2Proxy .BIN file', (string) $service->problem());

        file_put_contents($this->directory . '/broken.BIN', str_repeat('x', 256));
        $this->assertStringContainsString('could not be read', (string) $service->problem());
    }

    public function testReadsARealDatabase(): void
    {
        $sample = dirname(new \ReflectionClass(Database::class)->getFileName(), 2) . '/data/PX12.SAMPLE.BIN';
        if (!is_file($sample)) {
            $this->markTestSkipped('The library no longer ships a sample database');
        }
        copy($sample, $this->directory . '/sample.BIN');

        $service = new Ip2ProxyDatabaseService($this->directory);
        $this->assertNull($service->problem());
        $this->assertTrue($service->check('2001:4860:4860::8888')['success']);
    }

    private function service(mixed $answer): Ip2ProxyDatabaseService
    {
        return new class ($this->directory, $answer) extends Ip2ProxyDatabaseService {
            public string $file = '';

            public function __construct(string $directory, private mixed $answer)
            {
                parent::__construct($directory);
            }

            protected function readProxyType(string $file, string $ip): mixed
            {
                $this->file = $file;

                return $this->answer;
            }
        };
    }
}
