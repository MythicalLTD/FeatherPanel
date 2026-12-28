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

use GuzzleHttp\Client;
use IP2Proxy\Database;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Exception\ConnectException;
use App\Services\VpnDetection\Ip2ProxyDatabaseService;
use App\Services\VpnDetection\Ip2ProxyDatabaseUpdater;

class Ip2ProxyDatabaseUpdaterTest extends TestCase
{
    private const TOKEN = 'secret-token';
    private const CODE = 'PX2LITEBIN';

    private string $directory;

    private array $history = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ip2proxy_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (array_diff(@scandir($this->directory) ?: [], ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }
        @rmdir($this->directory);
    }

    public function testInstallsTheDatabaseAndWaitsADay(): void
    {
        $updater = $this->updater(new Response(200, [], $this->zip(['README.TXT' => 'hi', 'IP2PROXY-LITE.BIN' => $this->sample()])));

        $this->assertTrue($updater->isDue(self::TOKEN, self::CODE));
        $this->assertNull($updater->update(self::TOKEN, self::CODE));
        $this->assertNull($updater->lastError());
        $this->assertNull((new Ip2ProxyDatabaseService($this->directory))->problem());
        $this->assertSame(['.auto-update.json', 'auto-update.BIN'], $this->files());

        parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame(['token' => self::TOKEN, 'file' => self::CODE], $query);

        $this->assertFalse($updater->isDue(self::TOKEN, self::CODE, time() + 86000));
        $this->assertTrue($updater->isDue(self::TOKEN, self::CODE, time() + 86401));
        $this->assertTrue($updater->isDue('new-token', self::CODE));
        $this->assertTrue($updater->isDue(self::TOKEN, 'PX11BIN'));
    }

    public function testFailuresKeepTheCurrentDatabaseAndDelayTheRetry(): void
    {
        $updater = $this->updater(
            new Response(200, [], $this->zip(['a.BIN' => $this->sample()])),
            new Response(200, [], 'NO PERMISSION'),
            new Response(500, [], 'oops'),
            new Response(200, [], $this->zip(['README.TXT' => 'hi'])),
            new Response(200, [], $this->zip(['a.BIN' => str_repeat('x', 256)])),
            new Response(200, [], substr($this->zip(['a.BIN' => $this->sample()]), 0, 5000)),
            new ConnectException('failed for https://www.ip2location.com/download?token=' . self::TOKEN, new Request('GET', '/')),
        );
        $this->assertNull($updater->update(self::TOKEN, self::CODE));
        $installed = md5_file($this->directory . '/auto-update.BIN');

        foreach (['IP2Location answered: NO PERMISSION', 'HTTP 500', 'no .BIN file', 'could not be read', 'not a zip', 'failed for [url]'] as $expected) {
            $error = (string) $updater->update(self::TOKEN, self::CODE);
            $this->assertStringContainsString($expected, $error);
            $this->assertStringNotContainsString(self::TOKEN, $error);
            $this->assertSame($error, $updater->lastError());
            $this->assertSame($installed, md5_file($this->directory . '/auto-update.BIN'));
            $this->assertSame(['.auto-update.json', 'auto-update.BIN'], $this->files());
        }

        $this->assertFalse($updater->isDue(self::TOKEN, self::CODE, time() + 21000));
        $this->assertTrue($updater->isDue(self::TOKEN, self::CODE, time() + 21601));
        $this->assertStringNotContainsString(self::TOKEN, (string) file_get_contents($this->directory . '/.auto-update.json'));
    }

    private function files(): array
    {
        return array_values(array_diff(scandir($this->directory), ['.', '..']));
    }

    private function sample(): string
    {
        $sample = dirname(new \ReflectionClass(Database::class)->getFileName(), 2) . '/data/PX12.SAMPLE.BIN';
        if (!is_file($sample)) {
            $this->markTestSkipped('The library no longer ships a sample database');
        }

        return (string) file_get_contents($sample);
    }

    private function zip(array $files): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ip2proxy');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }

    private function updater(mixed ...$queue): Ip2ProxyDatabaseUpdater
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        return new Ip2ProxyDatabaseUpdater($this->directory, new Client(['handler' => $stack, 'http_errors' => false]));
    }
}
