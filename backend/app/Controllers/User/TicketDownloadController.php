<?php

namespace App\Controllers\User;

use App\Chat\Ticket;
use App\Chat\TicketAttachment;
use App\Chat\TicketMessage;
use App\Helpers\ApiResponse;
use App\Helpers\TicketAttachmentAccess;
use App\Helpers\UploadedFileType;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class TicketDownloadController
{
    // The admin route enforces ADMIN_TICKET_ATTACHMENTS_VIEW before calling this method.
    public function download(Request $request, int $id, bool $admin = false): Response
    {
        $user = $request->attributes->get('user');
        if (!is_array($user) || empty($user['uuid'])) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }
        $attachment = TicketAttachment::getById($id);
        $message = !empty($attachment['message_id']) ? TicketMessage::getById((int) $attachment['message_id']) : null;
        $ticket = $attachment ? Ticket::getById((int) ($attachment['ticket_id'] ?? $message['ticket_id'] ?? 0)) : null;
        if (!$attachment || !$ticket) {
            return ApiResponse::error('Attachment not found', 'NOT_FOUND', 404);
        }
        if (!$admin && !TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, $message)) {
            return ApiResponse::error('Attachment not found', 'NOT_FOUND', 404);
        }
        $path = TicketAttachment::sanitizeAndResolveFilePath((string) $attachment['file_path']);
        if ($path === null) {
            return ApiResponse::error('Attachment not found', 'NOT_FOUND', 404);
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Content-Type', $attachment['file_type'] ?: 'application/octet-stream');
        $filename = basename(str_replace('\\', '/', (string) $attachment['file_name']));
        $filename = preg_replace('/[\x00-\x1f\x7f]/', '_', $filename) ?: 'attachment';
        $inline = UploadedFileType::isInlineImage(pathinfo($path, PATHINFO_EXTENSION));
        $response->setContentDisposition(
            $inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $filename,
            'attachment.' . pathinfo($path, PATHINFO_EXTENSION),
        );

        return $response->prepare($request);
    }
}
