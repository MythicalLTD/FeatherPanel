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

namespace App\Tests\Observability;

use PHPUnit\Framework\TestCase;
use App\Observability\HealthProbe;

/**
 * Liveness probe only (no readiness / DB / Redis).
 */
class HealthProbeLivePureTest extends TestCase
{
    public function testLiveReturnsOkPhpCheck(): void
    {
        $response = HealthProbe::live();
        $this->assertSame(200, $response->getStatusCode());
        foreach (['no-store', 'no-cache', 'must-revalidate'] as $directive) {
            $this->assertTrue($response->headers->hasCacheControlDirective($directive), $directive);
        }
        $this->assertNotSame('', (string) $response->headers->get('X-Request-ID'));

        $payload = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertSame('ok', $payload['status']);
        $this->assertSame(['status' => 'ok'], $payload['checks']['php'] ?? null);
        $this->assertArrayHasKey('checked_at', $payload);
        $this->assertArrayHasKey('request_id', $payload);
        $this->assertArrayHasKey('php_mode', $payload);
    }
}
