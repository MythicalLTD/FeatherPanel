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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Helpers\MailDeliverabilityChecker;

/**
 * DKIM accept published keys even when the mail-host row still holds another domain's value.
 */
class MailDeliverabilityDkimPublishedPureTest extends TestCase
{
    public function testHasDkimKeyRequiresVDkim1AndNonEmptyP(): void
    {
        $m = new ReflectionMethod(MailDeliverabilityChecker::class, 'hasDkimKey');
        $fqdn = 'dkim._domainkey.example.com';

        $this->assertFalse($m->invoke(null, [], $fqdn));
        $this->assertFalse($m->invoke(null, [
            ['type' => 'TXT', 'name' => $fqdn, 'content' => 'v=spf1 mx -all'],
        ], $fqdn));
        $this->assertFalse($m->invoke(null, [
            ['type' => 'TXT', 'name' => $fqdn, 'content' => 'v=DKIM1; k=rsa; p='],
        ], $fqdn));
        $this->assertTrue($m->invoke(null, [
            ['type' => 'TXT', 'name' => $fqdn . '.', 'content' => '"v=DKIM1; k=rsa; p=ABC123+/="'],
        ], $fqdn));
    }

    public function testAssessDomainPassesDkimWhenPublishedKeyDiffersFromHostRow(): void
    {
        $mailHost = [
            'mx_host' => 'mail.example.com',
            'hostname' => 'mail.example.com',
            'spf_record' => 'v=spf1 mx -all',
            'dkim_selector' => 'dkim',
            'dkim_record' => 'v=DKIM1; k=rsa; p=OTHERDOMAINKEY',
        ];
        $zone = [
            ['type' => 'MX', 'name' => 'example.com', 'content' => 'mail.example.com'],
            ['type' => 'TXT', 'name' => 'example.com', 'content' => 'v=spf1 mx -all'],
            ['type' => 'TXT', 'name' => 'dkim._domainkey.example.com', 'content' => 'v=DKIM1; k=rsa; p=THISDOMAINKEY'],
            ['type' => 'TXT', 'name' => '_dmarc.example.com', 'content' => 'v=DMARC1; p=none'],
        ];

        $result = MailDeliverabilityChecker::assessDomain([], 'example.com', $mailHost, $zone);
        $dkim = null;
        foreach ($result['checks'] as $check) {
            if ($check['id'] === 'dkim') {
                $dkim = $check;
                break;
            }
        }
        $this->assertNotNull($dkim);
        $this->assertSame('pass', $dkim['status']);
    }
}
