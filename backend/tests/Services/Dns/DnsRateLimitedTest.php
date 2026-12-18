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
use App\Services\Dns\Providers\DnsRateLimited;

class DnsRateLimitedTest extends TestCase
{
    public function testStoresRetrySecondsAndMessage(): void
    {
        $e = new DnsRateLimited(42, 'rate limited by provider');

        $this->assertSame(42, $e->seconds);
        $this->assertSame('rate limited by provider', $e->getMessage());
        $this->assertInstanceOf(\RuntimeException::class, $e);
    }

    public function testZeroSecondsIsAllowed(): void
    {
        $e = new DnsRateLimited(0, 'wait');

        $this->assertSame(0, $e->seconds);
    }

    public function testReadonlySecondsProperty(): void
    {
        $e = new DnsRateLimited(3, 'throttled');
        $this->assertSame(3, $e->seconds);
        $this->assertSame('throttled', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }
}
