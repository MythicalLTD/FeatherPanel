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

namespace App\Tests\Mail;

use PHPUnit\Framework\TestCase;
use App\Helpers\MailDeliverabilityChecker;

class MailDeliverabilityCheckerPureTest extends TestCase
{
    public function testAssessDomainFailsWhenZoneIsEmpty(): void
    {
        $result = MailDeliverabilityChecker::assessDomain([], 'Example.COM ', null, []);

        $this->assertSame('example.com', $result['domain']);
        $this->assertSame('fail', $result['overall']);
        $this->assertSame(['mx', 'spf', 'dkim', 'dmarc'], array_column($result['checks'], 'id'));
        $this->assertSame('warn', $this->statusOf($result, 'dkim'));
        $this->assertSame('fail', $this->statusOf($result, 'mx'));
        $this->assertSame('fail', $this->statusOf($result, 'spf'));
        $this->assertSame('fail', $this->statusOf($result, 'dmarc'));
    }

    public function testAssessDomainPassesWithFullZoneAndDaemon(): void
    {
        $mailHost = [
            'mx_host' => 'mail.example.com',
            'hostname' => 'mail.example.com',
            'spf_record' => 'v=spf1 mx a:mail.example.com -all',
            'dkim_selector' => 'dkim',
            'dkim_record' => 'v=DKIM1; k=rsa; p=ABC123',
        ];
        $zone = [
            ['type' => 'MX', 'name' => 'example.com', 'content' => 'mail.example.com.'],
            ['type' => 'TXT', 'name' => 'example.com', 'content' => 'v=spf1 mx a:mail.example.com -all'],
            ['type' => 'TXT', 'name' => 'dkim._domainkey.example.com', 'content' => 'v=DKIM1; k=rsa; p=ABC123'],
            ['type' => 'TXT', 'name' => '_dmarc.example.com', 'content' => 'v=DMARC1; p=none; rua=mailto:postmaster@example.com'],
        ];
        $daemon = [
            'ports' => ['smtp_25' => true, 'submission' => true, 'imap' => true],
            'ptr' => ['status' => 'pass', 'detail' => 'PTR matches mail.example.com'],
        ];

        $result = MailDeliverabilityChecker::assessDomain([], 'example.com', $mailHost, $zone, $daemon);

        $this->assertSame('pass', $result['overall']);
        $this->assertSame('pass', $this->statusOf($result, 'mail_ports'));
        $this->assertSame('pass', $this->statusOf($result, 'ptr'));
        $this->assertSame('PTR matches mail.example.com', $this->check($result, 'ptr')['detail']);
    }

    public function testDaemonPortAndPtrWarningsDoNotFailOverallWhenDnsPasses(): void
    {
        $mailHost = [
            'mx_host' => 'mail.example.com',
            'hostname' => 'mail.example.com',
            'spf_record' => 'v=spf1 mx -all',
            'dkim_selector' => 'dkim',
            'dkim_record' => 'v=DKIM1;p=KEY',
        ];
        $zone = [
            ['type' => 'MX', 'name' => 'example.com', 'content' => 'mail.example.com'],
            ['type' => 'TXT', 'name' => 'example.com', 'content' => '"v=spf1 mx -all"'],
            ['type' => 'TXT', 'name' => 'dkim._domainkey.example.com', 'content' => 'v=DKIM1;p=KEY'],
            ['type' => 'TXT', 'name' => '_dmarc.example.com', 'content' => 'v=DMARC1; p=quarantine'],
        ];
        $daemon = [
            'ports' => ['smtp_25' => true, 'submission' => false, 'imap' => true],
            'ptr' => ['status' => 'fail', 'detail' => 'No PTR'],
        ];

        $result = MailDeliverabilityChecker::assessDomain([], 'example.com', $mailHost, $zone, $daemon);

        $this->assertSame('fail', $this->statusOf($result, 'mail_ports'));
        $this->assertSame('warn', $this->statusOf($result, 'ptr'));
        $this->assertSame('No PTR', $this->check($result, 'ptr')['detail']);
        $this->assertSame('fail', $result['overall']);
    }

    public function testDefaultsWithoutMailHostExpectMailDotDomain(): void
    {
        $zone = [
            ['type' => 'MX', 'name' => 'shop.example.com', 'content' => 'mail.shop.example.com'],
            ['type' => 'TXT', 'name' => 'shop.example.com', 'content' => 'v=spf1 mx a:mail.shop.example.com -all'],
            ['type' => 'TXT', 'name' => '_dmarc.shop.example.com', 'content' => 'v=DMARC1; p=none'],
        ];

        $result = MailDeliverabilityChecker::assessDomain([], 'shop.example.com', null, $zone);

        $this->assertSame('pass', $this->statusOf($result, 'mx'));
        $this->assertSame('pass', $this->statusOf($result, 'spf'));
        $this->assertSame('warn', $this->statusOf($result, 'dkim'));
        $this->assertSame('warn', $result['overall']);
        $this->assertCount(4, $result['checks']);
    }

    public function testIgnoresNonArrayZoneRowsAndUsesHostnameFallback(): void
    {
        $mailHost = [
            'mx_host' => '',
            'hostname' => 'relay.example.com',
            'dkim_selector' => '',
            'dkim_record' => '',
        ];
        $zone = [
            'garbage',
            ['type' => 'A', 'name' => 'example.com', 'content' => '1.2.3.4'],
            ['type' => 'MX', 'name' => 'example.com', 'content' => 'relay.example.com'],
            ['type' => 'TXT', 'name' => 'example.com', 'content' => 'v=spf1 a:relay.example.com -all'],
            ['type' => 'TXT', 'name' => '_dmarc.example.com', 'content' => 'v=DMARC1; p=none; rua=mailto:postmaster@example.com'],
        ];

        $result = MailDeliverabilityChecker::assessDomain([], 'example.com', $mailHost, $zone);

        $this->assertSame('pass', $this->statusOf($result, 'mx'));
        $this->assertSame('pass', $this->statusOf($result, 'spf'));
        $this->assertSame('warn', $this->statusOf($result, 'dkim'));
    }

    /**
     * @param array{checks: list<array{id: string, status: string, detail?: string|null}>} $result
     *
     * @return array{id: string, status: string, detail?: string|null}
     */
    private function check(array $result, string $id): array
    {
        foreach ($result['checks'] as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }

        $this->fail('Missing check id: ' . $id);
    }

    /**
     * @param array{checks: list<array{id: string, status: string}>} $result
     */
    private function statusOf(array $result, string $id): string
    {
        return $this->check($result, $id)['status'];
    }
}
