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
use App\Helpers\ModerationReasonHelper;

class VmSuspended
{
    public const NAME = 'vm_suspended';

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
        MailTemplateSupport::queue(self::NAME, $data, self::extras($data), ['required' => ['vm_hostname']]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function extras(array $data): array
    {
        return [
            'vm_hostname' => (string) ($data['vm_hostname'] ?? ''),
            'suspension_reason' => (string) ($data['suspension_reason'] ?? ''),
            'suspension_expires' => (string) ($data['suspension_expires'] ?? ModerationReasonHelper::expiryLabel(null)),
        ];
    }
}
