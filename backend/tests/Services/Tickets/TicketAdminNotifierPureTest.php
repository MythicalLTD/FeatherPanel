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

namespace App\Tests\Services\Tickets;

use PHPUnit\Framework\TestCase;
use App\Services\Tickets\TicketAdminNotifier;

class TicketAdminNotifierPureTest extends TestCase
{
    public function testSupportedEvents(): void
    {
        $this->assertTrue(TicketAdminNotifier::isSupportedEvent('new_ticket'));
        $this->assertTrue(TicketAdminNotifier::isSupportedEvent('user_reply'));
        $this->assertFalse(TicketAdminNotifier::isSupportedEvent('closed'));
        $this->assertSame(['new_ticket', 'user_reply'], TicketAdminNotifier::SUPPORTED_EVENTS);
    }

    public function testFormatAlertFieldsWithOwner(): void
    {
        $fields = TicketAdminNotifier::formatAlertFields(
            ['title' => 'Billing', 'uuid' => 'abc-123'],
            'https://panel.example/',
            ['username' => 'alice', 'email' => 'a@example.com']
        );

        $this->assertSame('Billing', $fields['ticket_title']);
        $this->assertSame('abc-123', $fields['ticket_uuid']);
        $this->assertSame('https://panel.example/admin/tickets/abc-123', $fields['ticket_url']);
        $this->assertSame('alice (a@example.com)', $fields['ticket_owner']);
    }

    public function testFormatAlertFieldsDefaults(): void
    {
        $fields = TicketAdminNotifier::formatAlertFields([], 'https://panel.example');

        $this->assertSame('Support ticket', $fields['ticket_title']);
        $this->assertSame('', $fields['ticket_uuid']);
        $this->assertSame('https://panel.example/admin/tickets/', $fields['ticket_url']);
        $this->assertSame('Unknown user', $fields['ticket_owner']);
    }
}
