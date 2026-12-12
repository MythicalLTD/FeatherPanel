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

namespace App\Tests\Services\NodeAlerts;

use PHPUnit\Framework\TestCase;
use App\Services\NodeAlerts\NodeAlertPolicy;

/**
 * Pure tests for NodeAlertPolicy defaults / normalize.
 * get(), forDisplay(), and save() need App config and are skipped.
 */
class NodeAlertPolicyTest extends TestCase
{
    public function testDefaultsPreferInboxOverWebhookEmail(): void
    {
        $d = NodeAlertPolicy::defaults();

        $this->assertTrue($d['enabled']);
        $this->assertTrue($d['node_down_enabled']);
        $this->assertSame(3, $d['node_down_after_checks']);
        $this->assertTrue($d['disk_enabled']);
        $this->assertSame(90, $d['disk_warning_percent']);
        $this->assertTrue($d['backup_failed_enabled']);
        $this->assertSame(60, $d['cooldown_minutes']);
        $this->assertTrue($d['notify_resolved']);
        $this->assertTrue($d['channel_inbox']);
        $this->assertFalse($d['channel_email']);
        $this->assertFalse($d['channel_webhook']);
        $this->assertSame('', $d['webhook_url']);
        $this->assertSame('', $d['webhook_secret']);
    }

    public function testNormalizeEmptyUsesDefaults(): void
    {
        $this->assertSame(NodeAlertPolicy::defaults(), NodeAlertPolicy::normalize([]));
    }

    public function testNormalizeClampsThresholds(): void
    {
        $low = NodeAlertPolicy::normalize([
            'node_down_after_checks' => 0,
            'disk_warning_percent' => 10,
            'cooldown_minutes' => 1,
        ]);
        $this->assertSame(1, $low['node_down_after_checks']);
        $this->assertSame(50, $low['disk_warning_percent']);
        $this->assertSame(5, $low['cooldown_minutes']);

        $high = NodeAlertPolicy::normalize([
            'node_down_after_checks' => 100,
            'disk_warning_percent' => 100,
            'cooldown_minutes' => 99999,
        ]);
        $this->assertSame(30, $high['node_down_after_checks']);
        $this->assertSame(99, $high['disk_warning_percent']);
        $this->assertSame(10080, $high['cooldown_minutes']);
    }

    public function testNormalizeCastsBooleansAndTruncatesWebhookFields(): void
    {
        $p = NodeAlertPolicy::normalize([
            'enabled' => 0,
            'channel_webhook' => 1,
            'webhook_url' => '  https://hooks.example/x  ',
            'webhook_secret' => str_repeat('s', 250),
        ]);

        $this->assertFalse($p['enabled']);
        $this->assertTrue($p['channel_webhook']);
        $this->assertSame('https://hooks.example/x', $p['webhook_url']);
        $this->assertSame(200, mb_strlen($p['webhook_secret']));
    }

    public function testNormalizeTruncatesWebhookUrlTo500(): void
    {
        $url = 'https://example.com/' . str_repeat('a', 600);
        $p = NodeAlertPolicy::normalize(['webhook_url' => $url]);
        $this->assertSame(500, mb_strlen($p['webhook_url']));
    }

    public function testSettingKey(): void
    {
        $this->assertSame('node_alerts_policy', NodeAlertPolicy::SETTING_KEY);
    }
}
