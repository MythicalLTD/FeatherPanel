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

use App\Chat\Database;
use App\Chat\TicketAttachment;
use PHPUnit\Framework\TestCase;
use App\Helpers\TicketAttachmentAccess;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\User\TicketDownloadController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class TicketAttachmentSecurityTest extends TestCase
{
    public function testOwnerCanDownloadPublicMessageAndUnattachedFiles(): void
    {
        $user = ['uuid' => 'owner'];
        $ticket = ['id' => 10, 'user_uuid' => 'owner'];
        $attachment = ['ticket_id' => 10, 'user_downloadable' => '1'];
        self::assertTrue(TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, null));
        $attachment['message_id'] = 20;
        $message = ['id' => 20, 'ticket_id' => 10, 'is_internal' => '0'];
        self::assertTrue(TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, $message));
        $attachment['ticket_id'] = null;
        self::assertTrue(TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, $message));
    }

    public function testCrossAccountInternalAndNonDownloadableFilesAreDenied(): void
    {
        $user = ['uuid' => 'owner'];
        $ticket = ['id' => 10, 'user_uuid' => 'owner'];
        $attachment = ['ticket_id' => 10, 'message_id' => 20, 'user_downloadable' => 1];
        $message = ['id' => 20, 'ticket_id' => 10, 'is_internal' => 0];
        self::assertFalse(TicketAttachmentAccess::allowsOwner(['uuid' => 'other'], $ticket, $attachment, $message));
        self::assertFalse(TicketAttachmentAccess::allowsOwner([], $ticket, $attachment, $message));
        self::assertFalse(TicketAttachmentAccess::allowsOwner($user, $ticket, array_replace($attachment, ['ticket_id' => 11]), $message));
        self::assertFalse(TicketAttachmentAccess::allowsOwner($user, $ticket, array_replace($attachment, ['user_downloadable' => 0]), $message));
        self::assertFalse(TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, array_replace($message, ['is_internal' => 1])));
        self::assertFalse(TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, array_replace($message, ['ticket_id' => 11])));
        self::assertFalse(TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, array_replace($message, ['id' => 21])));
        self::assertFalse(TicketAttachmentAccess::allowsOwner($user, $ticket, $attachment, null));
    }

    public function testPrivatePathRejectsTraversalAndInvalidNames(): void
    {
        foreach (['ticket-attachments/../config/.env', 'ticket-attachments/..', 'ticket-attachments/', "ticket-attachments/x\0.txt", 'ticket-attachments/sub/file.txt', 'ticket-attachments/sub\\file.txt', 'config/.env'] as $path) {
            self::assertNull(TicketAttachment::sanitizeAndResolveFilePath($path));
        }
    }

    public function testPrivateFileResolutionRejectsSymlinkEscape(): void
    {
        $directory = TicketAttachment::storageDirectory();
        if (!is_dir($directory)) {
            mkdir($directory, 0750, true);
        }
        $name = 'security-test-' . bin2hex(random_bytes(8));
        $outside = tempnam(sys_get_temp_dir(), 'fp-attachment-');
        file_put_contents($directory . $name, 'fixture');
        symlink($outside, $directory . $name . '-link');
        try {
            self::assertSame(realpath($directory . $name), TicketAttachment::sanitizeAndResolveFilePath('ticket-attachments/' . $name));
            self::assertNull(TicketAttachment::sanitizeAndResolveFilePath('ticket-attachments/' . $name . '-link'));
        } finally {
            unlink($directory . $name);
            unlink($directory . $name . '-link');
            unlink($outside);
        }
    }

    public function testDownloadControllerEnforcesOwnershipAndPrivateHeaders(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE featherpanel_tickets (id INTEGER, user_uuid TEXT)');
        $pdo->exec('CREATE TABLE featherpanel_ticket_messages (id INTEGER, ticket_id INTEGER, is_internal INTEGER)');
        $pdo->exec('CREATE TABLE featherpanel_ticket_attachments (id INTEGER, ticket_id INTEGER, message_id INTEGER, user_downloadable INTEGER, file_path TEXT, file_name TEXT, file_type TEXT)');
        $pdo->exec("INSERT INTO featherpanel_tickets VALUES (10, 'owner')");
        $pdo->exec('INSERT INTO featherpanel_ticket_messages VALUES (20, 10, 0)');
        $directory = TicketAttachment::storageDirectory();
        if (!is_dir($directory)) {
            mkdir($directory, 0750, true);
        }
        $name = 'security-test-' . bin2hex(random_bytes(8)) . '.txt';
        file_put_contents($directory . $name, 'fixture');
        $pdo->prepare('INSERT INTO featherpanel_ticket_attachments VALUES (1, 10, 20, 1, ?, ?, ?)')
            ->execute(['ticket-attachments/' . $name, 'report.txt', 'text/plain']);
        $property = new \ReflectionProperty(Database::class, 'sharedPdo');
        $previous = $property->getValue();
        $property->setValue(null, $pdo);
        try {
            $controller = new TicketDownloadController();
            $request = Request::create('/api/user/ticket-attachments/1/download');
            self::assertSame(401, $controller->download($request, 1)->getStatusCode());
            $request->attributes->set('user', ['uuid' => 'other']);
            self::assertSame(404, $controller->download($request, 1)->getStatusCode());
            $request->attributes->set('user', ['uuid' => 'owner']);
            $response = $controller->download($request, 1);
            self::assertInstanceOf(BinaryFileResponse::class, $response);
            self::assertSame(200, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('private'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            self::assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
            ob_start();
            $response->sendContent();
            self::assertSame('fixture', ob_get_clean());
            $pdo->exec('UPDATE featherpanel_ticket_messages SET is_internal = 1');
            self::assertSame(404, $controller->download($request, 1)->getStatusCode());
            $pdo->exec('UPDATE featherpanel_ticket_messages SET is_internal = 0');
            $pdo->exec('UPDATE featherpanel_ticket_attachments SET user_downloadable = 0');
            self::assertSame(404, $controller->download($request, 1)->getStatusCode());
        } finally {
            $property->setValue(null, $previous);
            unlink($directory . $name);
        }
    }
}
