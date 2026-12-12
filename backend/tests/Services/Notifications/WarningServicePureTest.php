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
use App\Chat\Notification;
use App\Services\Notifications\WarningService;

class WarningServicePureTest extends TestCase
{
    public function testValidatePayloadRequiresTitleAndMessage(): void
    {
        $this->assertSame(
            'title and message_markdown are required',
            WarningService::validatePayload(['title' => '  ', 'message_markdown' => 'hi'])
        );
        $this->assertSame(
            'title and message_markdown are required',
            WarningService::validatePayload(['title' => 'hi', 'message_markdown' => ''])
        );
    }

    public function testValidatePayloadRejectsTooLongTitleAndMessage(): void
    {
        $this->assertSame(
            'title exceeds maximum length',
            WarningService::validatePayload([
                'title' => str_repeat('t', Notification::TITLE_MAX_LENGTH + 1),
                'message_markdown' => 'ok',
            ])
        );
        $this->assertSame(
            'message_markdown exceeds maximum length',
            WarningService::validatePayload([
                'title' => 'ok',
                'message_markdown' => str_repeat('m', Notification::MESSAGE_MAX_LENGTH + 1),
            ])
        );
    }

    public function testValidatePayloadRejectsInvalidType(): void
    {
        $this->assertSame(
            'invalid type nope',
            WarningService::validatePayload([
                'title' => 'Alert',
                'message_markdown' => 'Body',
                'type' => 'nope',
            ])
        );
    }

    public function testValidatePayloadNormalizesDefaultsAndIds(): void
    {
        $out = WarningService::validatePayload([
            'title' => '  Alert  ',
            'message_markdown' => "  Body\n",
            'send_email' => true,
            'user_id' => 0,
            'server_id' => -1,
        ]);

        $this->assertIsArray($out);
        $this->assertSame('Alert', $out['title']);
        $this->assertSame('Body', $out['message_markdown']);
        $this->assertSame('warning', $out['type']);
        $this->assertNull($out['user_id']);
        $this->assertNull($out['server_id']);
        $this->assertTrue($out['send_email']);
        $this->assertTrue($out['is_dismissible']);
        $this->assertFalse($out['is_sticky']);
    }

    public function testValidTypesConstant(): void
    {
        foreach (WarningService::VALID_TYPES as $type) {
            $out = WarningService::validatePayload([
                'title' => 't',
                'message_markdown' => 'm',
                'type' => $type,
                'is_dismissible' => false,
                'is_sticky' => true,
            ]);
            $this->assertIsArray($out);
            $this->assertSame($type, $out['type']);
            $this->assertFalse($out['is_dismissible']);
            $this->assertTrue($out['is_sticky']);
        }
    }
}
