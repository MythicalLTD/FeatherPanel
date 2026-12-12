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

namespace App\Tests\Services\NodeBackup;

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\NodeBackup\SftpDestinationClient;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure credential validation + path helpers (no sftp/sshpass process).
 */
class SftpDestinationClientPureTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCredentials(): iterable
    {
        yield 'empty' => [[]];
        yield 'host only' => [['host' => 'sftp.example']];
        yield 'user only' => [['username' => 'backup']];
        yield 'blank host' => [['host' => '  ', 'username' => 'backup']];
        yield 'blank user' => [['host' => 'sftp.example', 'username' => '']];
    }

    /**
     * @param array<string, mixed> $credentials
     */
    #[DataProvider('invalidCredentials')]
    public function testConstructorRequiresHostAndUsername(array $credentials): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SFTP destination requires host and username');
        new SftpDestinationClient($credentials);
    }

    public function testDefaultsPortAndTrimsBasePath(): void
    {
        $client = new SftpDestinationClient([
            'host' => ' sftp.example ',
            'username' => ' backup ',
            'base_path' => '/var/backups/',
            'port' => 0,
        ]);

        $ref = new ReflectionClass($client);
        $this->assertSame('sftp.example', $ref->getProperty('host')->getValue($client));
        $this->assertSame(22, $ref->getProperty('port')->getValue($client));
        $this->assertSame('backup', $ref->getProperty('username')->getValue($client));
        $this->assertSame('/var/backups', $ref->getProperty('basePath')->getValue($client));
    }

    public function testCustomPortPreservedWhenPositive(): void
    {
        $client = new SftpDestinationClient([
            'host' => 'sftp.example',
            'username' => 'u',
            'port' => 2222,
        ]);
        $this->assertSame(2222, (new ReflectionClass($client))->getProperty('port')->getValue($client));
    }

    public function testJoinRemoteWithAndWithoutBasePath(): void
    {
        $rooted = new SftpDestinationClient([
            'host' => 'h',
            'username' => 'u',
            'base_path' => '/data/fp',
        ]);
        $this->assertSame('/data/fp/wings/n/a.tar.gz', $this->invoke($rooted, 'joinRemote', '/wings\\n/a.tar.gz'));

        $bare = new SftpDestinationClient([
            'host' => 'h',
            'username' => 'u',
        ]);
        $this->assertSame('wings/n/a.tar.gz', $this->invoke($bare, 'joinRemote', '/wings/n/a.tar.gz'));
    }

    public function testEscapeSftpPathQuotesAndEscapesQuotes(): void
    {
        $client = new SftpDestinationClient(['host' => 'h', 'username' => 'u']);
        $this->assertSame('"/tmp/a.tar.gz"', $this->invoke($client, 'escapeSftpPath', '/tmp/a.tar.gz'));
        $this->assertSame('"say \\"hi\\""', $this->invoke($client, 'escapeSftpPath', 'say "hi"'));
    }

    public function testUploadRejectsMissingLocalFileWithoutSpawningSftp(): void
    {
        $client = new SftpDestinationClient(['host' => 'h', 'username' => 'u']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Local file missing:');
        $client->upload('/tmp/definitely-missing-fp-node-backup-' . uniqid('', true), 'wings/x.tar.gz');
    }

    private function invoke(object $client, string $method, mixed ...$args): mixed
    {
        return (new ReflectionClass($client))->getMethod($method)->invoke($client, ...$args);
    }
}
