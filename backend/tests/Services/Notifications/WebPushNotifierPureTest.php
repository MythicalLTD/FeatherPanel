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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Chat\UserNotification;
use App\Services\Notifications\WebPushNotifier;
use App\Services\Notifications\ExternalNotifier;

class WebPushNotifierPureTest extends TestCase
{
    public function testPrefKeyMatchesExternalNotifier(): void
    {
        $this->assertSame(ExternalNotifier::PREF_KEY, WebPushNotifier::PREF_KEY);
    }

    public function testEventForMapsKnownKinds(): void
    {
        $method = new ReflectionMethod(WebPushNotifier::class, 'eventFor');

        $this->assertSame('server_crashed', $method->invoke(null, UserNotification::KIND_SERVER_CRASHED));
        $this->assertSame('file_transfer', $method->invoke(null, UserNotification::KIND_FILE_TRANSFER_FAILED));
        $this->assertNull($method->invoke(null, 'ticket_reply'));
        $this->assertNull($method->invoke(null, 'unknown'));
    }

    public function testTitleForKnownAndFallback(): void
    {
        $method = new ReflectionMethod(WebPushNotifier::class, 'titleFor');

        $this->assertSame('Server crashed · Panel', $method->invoke(null, 'server_crashed', 'Panel'));
        $this->assertSame('Notification · Panel', $method->invoke(null, 'custom_kind', 'Panel'));
        $this->assertLessThanOrEqual(100, mb_strlen($method->invoke(null, 'server_crashed', str_repeat('A', 200))));
    }

    public function testBodyForUsesDescribeThenFallbacks(): void
    {
        $method = new ReflectionMethod(WebPushNotifier::class, 'bodyFor');

        $fromDescribe = $method->invoke(null, UserNotification::KIND_RESOURCE_LIMIT, [
            'server_name' => 'Lobby',
            'metric' => 'cpu',
            'percent' => 90,
        ]);
        $this->assertStringContainsString('Lobby', $fromDescribe);
        $this->assertStringContainsString('CPU', $fromDescribe);

        $fallback = $method->invoke(null, 'ticket_reply', ['ticket_title' => 'Help please']);
        $this->assertSame('Help please', $fallback);

        $default = $method->invoke(null, 'mystery', []);
        $this->assertSame('Open the panel for details.', $default);
    }
}
