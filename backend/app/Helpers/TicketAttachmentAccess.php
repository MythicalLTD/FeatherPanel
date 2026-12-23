<?php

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
