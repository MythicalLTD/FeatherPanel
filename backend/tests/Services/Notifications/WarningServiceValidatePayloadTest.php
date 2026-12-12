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

use App\Chat\Notification;
use PHPUnit\Framework\TestCase;
use App\Services\Notifications\WarningService;

class WarningServiceValidatePayloadTest extends TestCase
{
    public function testRequiresTitleAndMessage(): void
    {
        $this->assertSame(
            'title and message_markdown are required',
            WarningService::validatePayload([])
        );
        $this->assertSame(
            'title and message_markdown are required',
            WarningService::validatePayload(['title' => 'x', 'message_markdown' => '  '])
        );
    }

    public function testRejectsInvalidTypeAndOverlongFields(): void
    {
        $this->assertSame(
            'invalid type nope',
            WarningService::validatePayload([
                'title' => 't',
                'message_markdown' => 'm',
                'type' => 'nope',
            ])
        );

        $this->assertSame(
            'title exceeds maximum length',
            WarningService::validatePayload([
                'title' => str_repeat('t', Notification::TITLE_MAX_LENGTH + 1),
                'message_markdown' => 'm',
            ])
        );
    }

    public function testNormalizesValidPayloadAndNullsNonPositiveIds(): void
    {
        $out = WarningService::validatePayload([
            'title' => '  Hello  ',
            'message_markdown' => '  Body  ',
            'type' => 'danger',
            'user_id' => 0,
            'server_id' => -5,
            'send_email' => 1,
            'is_dismissible' => false,
            'is_sticky' => true,
        ]);

        $this->assertIsArray($out);
        $this->assertSame('Hello', $out['title']);
        $this->assertSame('Body', $out['message_markdown']);
        $this->assertSame('danger', $out['type']);
        $this->assertNull($out['user_id']);
        $this->assertNull($out['server_id']);
        $this->assertTrue($out['send_email']);
        $this->assertFalse($out['is_dismissible']);
        $this->assertTrue($out['is_sticky']);
    }

    public function testDefaultsTypeAndFlags(): void
    {
        $out = WarningService::validatePayload([
            'title' => 't',
            'message_markdown' => 'm',
            'user_id' => 9,
            'server_id' => 3,
        ]);

        $this->assertIsArray($out);
        $this->assertSame('warning', $out['type']);
        $this->assertSame(9, $out['user_id']);
        $this->assertSame(3, $out['server_id']);
        $this->assertFalse($out['send_email']);
        $this->assertTrue($out['is_dismissible']);
        $this->assertFalse($out['is_sticky']);
        $this->assertContains('warning', WarningService::VALID_TYPES);
    }
}
