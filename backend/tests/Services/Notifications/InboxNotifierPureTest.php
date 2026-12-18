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

namespace App\Tests\Services\Notifications;

use PHPUnit\Framework\TestCase;
use App\Services\Notifications\InboxNotifier;

class InboxNotifierPureTest extends TestCase
{
    public function testCooldownConstants(): void
    {
        $this->assertSame(6 * 3600, InboxNotifier::RESOURCE_ALERT_COOLDOWN);
        $this->assertSame(30 * 60, InboxNotifier::CRASH_ALERT_COOLDOWN);
        $this->assertSame('inbox.updated', InboxNotifier::REALTIME_TYPE);
    }

    public function testWebspaceLimitResources(): void
    {
        $this->assertSame(['disk', 'bandwidth', 'memory'], InboxNotifier::webspaceLimitResources());
        $this->assertTrue(InboxNotifier::isWebspaceLimitResource('disk'));
        $this->assertFalse(InboxNotifier::isWebspaceLimitResource('cpu'));
    }

    public function testWebspaceLimitPercent(): void
    {
        $this->assertSame(0, InboxNotifier::webspaceLimitPercent(50, 0));
        $this->assertSame(50, InboxNotifier::webspaceLimitPercent(50, 100));
        $this->assertSame(100, InboxNotifier::webspaceLimitPercent(250, 100));
        $this->assertSame(88, InboxNotifier::webspaceLimitPercent(88, 100));
    }
}
