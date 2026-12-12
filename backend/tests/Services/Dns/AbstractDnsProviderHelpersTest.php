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

namespace App\Tests\Services\Dns;

use PHPUnit\Framework\TestCase;
use App\Services\Dns\Providers\AbstractApiDnsProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure helpers on AbstractApiDnsProvider via a concrete test double (no HTTP).
 */
class AbstractDnsProviderHelpersTest extends TestCase
{
    private PureDnsProviderDouble $provider;

    protected function setUp(): void
    {
        $this->provider = new PureDnsProviderDouble('super-secret-token');
    }

    #[DataProvider('txtTagCases')]
    public function testTxtTag(string $value, ?string $expected): void
    {
        $this->assertSame($expected, AbstractApiDnsProvider::txtTag($value));
    }

    public static function txtTagCases(): array
    {
        return [
            'spf' => ['v=spf1 mx ~all', 'spf1'],
            'dmarc' => ['  v=DMARC1; p=none', 'dmarc1'],
            'dkim with v' => ['v=DKIM1; k=rsa; p=ABC', 'dkim1'],
            'dkim without v' => ['k=rsa; p=OLDKEY', 'dkim1'],
            'plain txt' => ['google-site-verification=abc', null],
            'empty' => ['', null],
        ];
    }

    public function testParseRetryAfterSecondsAndHttpDate(): void
    {
        $now = 1_700_000_000;
        $this->assertSame(5, AbstractApiDnsProvider::parseRetryAfter('5', $now));
        $this->assertSame(0, AbstractApiDnsProvider::parseRetryAfter('0', $now));
        $this->assertSame(7, AbstractApiDnsProvider::parseRetryAfter(gmdate('D, d M Y H:i:s', $now + 7) . ' GMT', $now));
        $this->assertSame(0, AbstractApiDnsProvider::parseRetryAfter(gmdate('D, d M Y H:i:s', $now - 60) . ' GMT', $now));
        $this->assertNull(AbstractApiDnsProvider::parseRetryAfter('', $now));
        $this->assertNull(AbstractApiDnsProvider::parseRetryAfter('soon', $now));
    }

    public function testFqdnAndRelative(): void
    {
        $p = $this->provider;
        $this->assertSame('example.com', $p->pubFqdn('@', 'example.com'));
        $this->assertSame('example.com', $p->pubFqdn('', 'example.com'));
        $this->assertSame('example.com', $p->pubFqdn('example.com', 'example.com'));
        $this->assertSame('www.example.com', $p->pubFqdn('www', 'example.com'));
        $this->assertSame('mail.example.com', $p->pubFqdn('mail.example.com', 'example.com'));
        $this->assertSame('www.example.com', $p->pubFqdn('WWW.EXAMPLE.COM.', 'example.com'));

        $this->assertSame('@', $p->pubRelative('example.com', 'example.com'));
        $this->assertSame('www', $p->pubRelative('www.example.com', 'example.com'));
        $this->assertSame('_dmarc', $p->pubRelative('_dmarc.example.com', 'example.com'));
    }

    public function testQuoteUnquoteRoundTripAndEscapes(): void
    {
        $p = $this->provider;
        $this->assertSame('""', $p->pubQuoteTxt(''));
        $value = str_repeat('a', 254) . '"\\' . str_repeat('b', 300);
        $wire = $p->pubQuoteTxt($value);
        $this->assertSame($value, $p->pubUnquoteTxt($wire));
        $this->assertSame('verification=ABC', $p->pubUnquoteTxt('"verification=\\065BC"'));
        $this->assertSame('say "hi" \\ ok', $p->pubUnquoteTxt('"say \\"hi\\" \\\\ ok"'));
        $this->assertSame('plain', $p->pubUnquoteTxt('plain'));
    }

    public function testErrorTextAndCleanScrubToken(): void
    {
        $p = $this->provider;
        $this->assertStringContainsString('denied', $p->pubErrorText(['detail' => 'denied for super-secret-token']));
        $this->assertStringNotContainsString('super-secret-token', $p->pubErrorText(['detail' => 'denied for super-secret-token']));
        $this->assertStringContainsString('***', $p->pubErrorText(['message' => 'tok=super-secret-token']));
        $this->assertSame('hello', $p->pubErrorText('hello'));
        $this->assertStringNotContainsString('super-secret-token', $p->pubClean('leak super-secret-token here'));
        $this->assertLessThanOrEqual(400, strlen($p->pubClean(str_repeat('x', 500) . 'super-secret-token')));
    }

    public function testUnsupportedSingleRecordApisThrow(): void
    {
        $this->expectException(\BadMethodCallException::class);
        $this->provider->createRecord('z', []);
    }

    public function testListRecordsWithoutTypeThrows(): void
    {
        $this->expectException(\BadMethodCallException::class);
        $this->provider->listRecords('z');
    }

    public function testZoneNameUnknownThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown zone');
        $this->provider->pubZoneName('missing');
    }

    public function testZonesCacheNormalizesNames(): void
    {
        $p = new PureDnsProviderDouble('t', [
            ['id' => '1', 'name' => 'Example.COM.'],
            ['id' => '2', 'name' => ''],
            ['id' => '3', 'name' => 'Sub.Example.com'],
        ]);
        $this->assertSame(
            [
                ['id' => '1', 'name' => 'example.com', 'status' => 'active'],
                ['id' => '3', 'name' => 'sub.example.com', 'status' => 'active'],
            ],
            $p->listZones()
        );
        $this->assertSame('1', $p->resolveZoneId('example.com'));
        $this->assertNull($p->resolveZoneId('missing.org'));
        $this->assertSame(['id' => '3', 'name' => 'sub.example.com'], $p->findZoneForDomain('mail.sub.example.com'));
    }
}

/**
 * Minimal AbstractApiDnsProvider that never talks to the network.
 */
final class PureDnsProviderDouble extends AbstractApiDnsProvider
{
    /**
     * @param list<array{id: string, name: string}> $zones
     */
    public function __construct(string $token, private array $zones = [])
    {
        parent::__construct($token, static fn (): array => ['status' => 200, 'body' => []]);
    }

    public static function id(): string
    {
        return 'pure-test';
    }

    public static function label(): string
    {
        return 'Pure Test';
    }

    public static function help(): string
    {
        return 'test double';
    }

    public function pubFqdn(string $name, string $zoneName): string
    {
        return $this->fqdn($name, $zoneName);
    }

    public function pubRelative(string $fqdn, string $zoneName): string
    {
        return $this->relative($fqdn, $zoneName);
    }

    public function pubQuoteTxt(string $value): string
    {
        return $this->quoteTxt($value);
    }

    public function pubUnquoteTxt(string $value): string
    {
        return $this->unquoteTxt($value);
    }

    public function pubErrorText(mixed $body): string
    {
        return $this->errorText($body);
    }

    public function pubClean(string $message): string
    {
        return $this->clean($message);
    }

    public function pubZoneName(string $zoneId): string
    {
        return $this->zoneName($zoneId);
    }

    protected function authHeaders(): array
    {
        return [];
    }

    protected function fetchZones(): array
    {
        return $this->zones;
    }

    protected function fetchRrset(string $zoneId, string $zoneName, string $type, string $fqdn): array
    {
        return ['ttl' => 300, 'records' => []];
    }

    protected function storeRrset(string $zoneId, string $zoneName, string $type, string $fqdn, array $desired, int $ttl, array $existing): void
    {
    }
}
