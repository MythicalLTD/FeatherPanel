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

class ServerUnbanned
{
    public const NAME = 'server_unsuspended';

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
        MailTemplateSupport::queue(self::NAME, $data, self::extras($data));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function extras(array $data): array
    {
        $dashboard = rtrim((string) ($data['app_url'] ?? ''), '/') !== '' ? rtrim((string) $data['app_url'], '/') . '/dashboard' : '';
        $panelUrl = (string) ($data['panel_url'] ?? $dashboard);

        return [
            'server_name' => (string) ($data['server_name'] ?? ''),
            'unsuspend_time' => (string) ($data['unsuspend_time'] ?? $data['unsuspension_time'] ?? ''),
            'unsuspension_time' => (string) ($data['unsuspension_time'] ?? $data['unsuspend_time'] ?? ''),
            'panel_url' => $panelUrl,
            'server_url' => (string) ($data['server_url'] ?? $panelUrl),
        ];
    }
}
