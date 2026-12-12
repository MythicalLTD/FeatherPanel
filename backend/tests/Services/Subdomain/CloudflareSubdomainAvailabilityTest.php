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

namespace App\Tests\Services\Subdomain;

use PHPUnit\Framework\TestCase;
use App\Services\Subdomain\CloudflareSubdomainService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Constructor / availability gates when Cloudflare credentials are incomplete (no API).
 */
class CloudflareSubdomainAvailabilityTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?string, ?string}>
     */
    public static function incompleteCredentialCases(): iterable
    {
        yield 'all null' => [null, null, null];
        yield 'all empty' => ['', '', ''];
        yield 'whitespace only' => ['  ', "\t", '  '];
        yield 'missing email' => ['', 'api-key', 'account'];
        yield 'missing api key' => ['user@example.com', '', 'account'];
        yield 'missing account' => ['user@example.com', 'api-key', ''];
        yield 'null email' => [null, 'api-key', 'account'];
        yield 'null api key' => ['user@example.com', null, 'account'];
        yield 'null account' => ['user@example.com', 'api-key', null];
    }

    #[DataProvider('incompleteCredentialCases')]
    public function testIsUnavailableWithoutFullCredentials(?string $email, ?string $apiKey, ?string $accountId): void
    {
        $service = new CloudflareSubdomainService($email, $apiKey, $accountId);
        $this->assertFalse($service->isAvailable());
    }

    public function testUnavailableServiceRejectsMutationsWithoutApi(): void
    {
        $service = new CloudflareSubdomainService('', '', '');
        $this->assertNull($service->resolveZoneId('example.com'));
        $this->assertFalse($service->ensureRecordDoesNotExist('zone', 'A', 'name'));
        $this->assertNull($service->createCnameRecord('zone', 'a.b', 'target'));
        $this->assertNull($service->createAddressRecord('zone', 'a.b', '203.0.113.1'));
        $this->assertNull($service->createSrvRecord('zone', '_m', 'tcp', 's', 'd.com', 't', 1));
        $this->assertFalse($service->deleteRecord('zone', 'rec'));
        $this->assertFalse($service->deleteRecordByName('zone', 'A', 'name'));
    }
}
