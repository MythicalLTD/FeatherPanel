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

namespace App\Mail\templates;

use App\Mail\MailTemplateSupport;

class TicketAdminAlert
{
    public const NAME = 'ticket_admin_alert';

    /**
     * @param array<string, mixed> $data
     */
    public static function getTemplate(array $data): string
    {
        return MailTemplateSupport::renderBody(self::NAME, $data, self::extras($data));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function parseTemplate(string $template, array $data): string
    {
        return MailTemplateSupport::parseHtml(self::NAME, $template, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function send(array $data): void
    {
        MailTemplateSupport::queue(self::NAME, $data, self::extras($data), ['required' => ['ticket_title', 'ticket_url'], 'fallback_subject' => (($data['event'] ?? '') === 'user_reply') ? '[' . (string) ($data['app_name'] ?? 'WorkBestGames') . '] New reply on support ticket' : '[' . (string) ($data['app_name'] ?? 'WorkBestGames') . '] New support ticket']);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function extras(array $data): array
    {
        $eventLabel = (string) ($data['event_label'] ?? '');
        if ($eventLabel === '') {
            $eventLabel = ($data['event'] ?? '') === 'user_reply'
                ? 'A user replied to a support ticket'
                : 'A new support ticket was opened';
        }

        return [
            'ticket_title' => (string) ($data['ticket_title'] ?? ''),
            'ticket_url' => (string) ($data['ticket_url'] ?? ''),
            'ticket_owner' => (string) ($data['ticket_owner'] ?? ''),
            'event_label' => $eventLabel,
            'open_tickets_count' => (string) ($data['open_tickets_count'] ?? '0'),
        ];
    }
}
