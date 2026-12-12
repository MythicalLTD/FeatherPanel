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

namespace App\Tests\Services\Webhooks;

use PHPUnit\Framework\TestCase;
use App\Services\Webhooks\WebhookDeliveryProcessor;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Retry backoff schedule only — processDue/attempt need the store.
 */
class WebhookDeliveryProcessorPureTest extends TestCase
{
    public function testBackoffConstantMatchesDocumentedSchedule(): void
    {
        $this->assertSame([60, 300, 1800, 7200, 21600], WebhookDeliveryProcessor::BACKOFF);
    }

    #[DataProvider('backoffCases')]
    public function testBackoffForClampsAttempts(int $attempts, int $expected): void
    {
        $this->assertSame($expected, WebhookDeliveryProcessor::backoffFor($attempts));
    }

    public static function backoffCases(): array
    {
        return [
            'zero maps to first' => [0, 60],
            'negative maps to first' => [-3, 60],
            'attempt 1' => [1, 60],
            'attempt 2' => [2, 300],
            'attempt 3' => [3, 1800],
            'attempt 4' => [4, 7200],
            'attempt 5' => [5, 21600],
            'beyond max clamps' => [99, 21600],
        ];
    }
}
