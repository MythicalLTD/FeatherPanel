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

namespace App\Tests\Mail;

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Mail\templates\Welcome;
use App\Mail\templates\UserWarning;
use App\Mail\templates\ServerCreated;
use App\Mail\templates\ServerBanned;
use App\Mail\templates\ServerUnbanned;
use App\Mail\templates\AccountUnBanned;
use App\Mail\templates\TicketAdminAlert;
use App\Mail\templates\AccountDeletionOtp;
use App\Mail\templates\EmailLoginCode;

class MailTemplateExtrasPureTest extends TestCase
{
    public function testWelcomeAndOtpDefaults(): void
    {
        $this->assertSame(['password' => ''], $this->extras(Welcome::class, []));
        $this->assertSame(
            ['otp_code' => '999111', 'expires_minutes' => '10'],
            $this->extras(AccountDeletionOtp::class, ['otp_code' => '999111'])
        );
        $this->assertSame(
            ['login_code' => '42', 'expires_minutes' => '5'],
            $this->extras(EmailLoginCode::class, ['login_code' => 42, 'expires_minutes' => 5])
        );
    }

    public function testAccountUnBannedAliasesEitherTimeKey(): void
    {
        $fromUnsuspend = $this->extras(AccountUnBanned::class, ['unsuspend_time' => 'tomorrow']);
        $this->assertSame('tomorrow', $fromUnsuspend['unsuspend_time']);
        $this->assertSame('tomorrow', $fromUnsuspend['unsuspension_time']);

        $fromUnsuspension = $this->extras(AccountUnBanned::class, ['unsuspension_time' => 'next week']);
        $this->assertSame('next week', $fromUnsuspension['unsuspend_time']);
        $this->assertSame('next week', $fromUnsuspension['unsuspension_time']);
    }

    public function testServerCreatedDerivesPanelAndServerUrls(): void
    {
        $extras = $this->extras(ServerCreated::class, [
            'app_url' => 'https://panel.example/',
            'server_name' => 'Alpha',
            'server_ip' => '10.0.0.1',
        ]);

        $this->assertSame('Alpha', $extras['server_name']);
        $this->assertSame('10.0.0.1', $extras['server_ip']);
        $this->assertSame('https://panel.example/dashboard', $extras['panel_url']);
        $this->assertSame('https://panel.example/dashboard', $extras['server_url']);

        $explicit = $this->extras(ServerCreated::class, [
            'panel_url' => 'https://panel.example/p',
            'server_url' => 'https://panel.example/s/1',
        ]);
        $this->assertSame('https://panel.example/p', $explicit['panel_url']);
        $this->assertSame('https://panel.example/s/1', $explicit['server_url']);
    }

    public function testServerBannedAndUnbannedUrlFallbacks(): void
    {
        $banned = $this->extras(ServerBanned::class, [
            'app_url' => 'https://panel.example',
            'server_name' => 'Beta',
            'suspension_reason' => 'Abuse',
        ]);
        $this->assertSame('https://panel.example/dashboard', $banned['server_url']);
        $this->assertSame('Abuse', $banned['suspension_reason']);

        $unbanned = $this->extras(ServerUnbanned::class, [
            'app_url' => 'https://panel.example/',
            'unsuspend_time' => 'now',
        ]);
        $this->assertSame('now', $unbanned['unsuspension_time']);
        $this->assertSame('https://panel.example/dashboard', $unbanned['panel_url']);
        $this->assertSame('https://panel.example/dashboard', $unbanned['server_url']);
    }

    public function testTicketAdminAlertEventLabels(): void
    {
        $opened = $this->extras(TicketAdminAlert::class, [
            'ticket_title' => 'Help',
            'ticket_url' => 'https://panel.example/t/1',
        ]);
        $this->assertSame('A new support ticket was opened', $opened['event_label']);
        $this->assertSame('0', $opened['open_tickets_count']);

        $reply = $this->extras(TicketAdminAlert::class, [
            'event' => 'user_reply',
            'ticket_title' => 'Help',
            'ticket_url' => 'https://panel.example/t/1',
        ]);
        $this->assertSame('A user replied to a support ticket', $reply['event_label']);

        $custom = $this->extras(TicketAdminAlert::class, [
            'event' => 'user_reply',
            'event_label' => 'Custom label',
            'open_tickets_count' => 3,
        ]);
        $this->assertSame('Custom label', $custom['event_label']);
        $this->assertSame('3', $custom['open_tickets_count']);
    }

    public function testUserWarningBuildsClauseAndActionUrl(): void
    {
        $extras = $this->extras(UserWarning::class, [
            'warning_title' => 'Notice',
            'warning_message' => 'Be kind',
            'server_name' => 'Alpha & Co',
            'app_url' => 'https://panel.example/',
        ]);

        $this->assertSame(' / server <b>Alpha &amp; Co</b>', $extras['server_name_clause']);
        $this->assertSame('https://panel.example/dashboard', $extras['action_url']);

        $override = $this->extras(UserWarning::class, [
            'server_name' => 'Alpha',
            'server_name_clause' => ' already set',
            'action_url' => 'https://panel.example/warnings/1',
        ]);
        $this->assertSame(' already set', $override['server_name_clause']);
        $this->assertSame('https://panel.example/warnings/1', $override['action_url']);
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function extras(string $class, array $data): array
    {
        $method = new ReflectionMethod($class, 'extras');

        return $method->invoke(null, $data);
    }
}
