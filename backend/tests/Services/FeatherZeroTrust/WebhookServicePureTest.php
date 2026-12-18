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

namespace App\Tests\Services\FeatherZeroTrust;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherZeroTrust\Configuration;
use App\Services\FeatherZeroTrust\WebhookService;

/**
 * Early routing returns for ZeroTrust Discord webhooks — no HTTP.
 */
class WebhookServicePureTest extends TestCase
{
    public function testDetectionWebhookSkippedWhenDisabledOrEmptyUrlOrClean(): void
    {
        $disabled = $this->service(['webhook_enabled' => false, 'webhook_url' => 'https://example.com/h']);
        $this->assertFalse($disabled->sendDetectionWebhook('u', 'Srv', [['file_path' => 'a']], 1));

        $emptyUrl = $this->service(['webhook_enabled' => true, 'webhook_url' => '']);
        $this->assertFalse($emptyUrl->sendDetectionWebhook('u', 'Srv', [['file_path' => 'a']], 1));

        $clean = $this->service(['webhook_enabled' => true, 'webhook_url' => 'https://example.com/h']);
        $this->assertFalse($clean->sendDetectionWebhook('u', 'Srv', [], 42));
    }

    public function testBatchWebhookSkippedWhenDisabledOrEmptyUrlOrClean(): void
    {
        $disabled = $this->service(['webhook_enabled' => false, 'webhook_url' => 'https://example.com/h']);
        $this->assertFalse($disabled->sendBatchScanWebhook([['detections' => [1]]], 1, 1));

        $emptyUrl = $this->service(['webhook_enabled' => true, 'webhook_url' => '']);
        $this->assertFalse($emptyUrl->sendBatchScanWebhook([['detections' => [1]]], 1, 1));

        $clean = $this->service(['webhook_enabled' => true, 'webhook_url' => 'https://example.com/h']);
        $this->assertFalse($clean->sendBatchScanWebhook([], 3, 0));
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function service(array $cfg): WebhookService
    {
        $config = new class ($cfg) extends Configuration {
            /** @param array<string, mixed> $all */
            public function __construct(private array $all)
            {
                // Skip App boot — getAll is overridden.
            }

            public function getAll(): array
            {
                return $this->all;
            }
        };

        return new WebhookService($config);
    }
}
