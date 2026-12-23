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

namespace App\Helpers;

final class TicketAttachmentAccess
{
    public static function allowsOwner(array $user, array $ticket, array $attachment, ?array $message): bool
    {
        if (
            empty($user['uuid']) || ($ticket['user_uuid'] ?? null) !== $user['uuid']
            || (isset($attachment['ticket_id']) && (int) $attachment['ticket_id'] !== (int) ($ticket['id'] ?? -1))
            || !in_array($attachment['user_downloadable'] ?? null, [true, 1, '1'], true)
        ) {
            return false;
        }
        if (!empty($attachment['message_id'])) {
            return $message !== null
                && (int) $message['id'] === (int) $attachment['message_id']
                && (int) $message['ticket_id'] === (int) $ticket['id']
                && in_array($message['is_internal'] ?? null, [false, 0, '0'], true);
        }

        return isset($attachment['ticket_id']);
    }
}
