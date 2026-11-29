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

class UserWarning
{
    public const NAME = 'user_warning';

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
        MailTemplateSupport::queue(self::NAME, $data, self::extras($data), ['required' => ['warning_title', 'warning_message']]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function extras(array $data): array
    {
        $serverName = (string) ($data['server_name'] ?? '');
        $clause = (string) ($data['server_name_clause'] ?? '');
        if ($clause === '' && $serverName !== '') {
            $clause = ' / server <b>' . htmlspecialchars($serverName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b>';
        }
        $appUrl = rtrim((string) ($data['app_url'] ?? ''), '/');

        return [
            'warning_title' => (string) ($data['warning_title'] ?? ''),
            'warning_message' => (string) ($data['warning_message'] ?? ''),
            'action_url' => (string) ($data['action_url'] ?? ($appUrl !== '' ? $appUrl . '/dashboard' : '')),
            'server_name' => $serverName,
            'server_name_clause' => $clause,
        ];
    }
}
