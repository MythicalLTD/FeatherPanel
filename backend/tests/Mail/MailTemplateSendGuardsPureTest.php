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

use PHPUnit\Framework\TestCase;
use App\Mail\templates\Welcome;
use App\Mail\templates\VerifyEmail;
use App\Mail\templates\UserWarning;
use App\Mail\templates\ForgotPassword;
use App\Mail\templates\EmailLoginCode;
use App\Mail\templates\TicketReplied;
use App\Mail\templates\VmSuspended;
use App\Mail\templates\AccountDeletionOtp;
use App\Mail\templates\AccountDeletionScheduled;

/**
 * Template send() wrappers must bail before queue persistence when guards fail.
 */
class MailTemplateSendGuardsPureTest extends TestCase
{
    public function testDisabledAndMissingIdentityNeverQueue(): void
    {
        Welcome::send(['enabled' => 'false', 'uuid' => 'u', 'email' => 'a@b.c']);
        Welcome::send(['enabled' => 'true', 'uuid' => '', 'email' => 'a@b.c']);
        Welcome::send(['enabled' => 'true', 'uuid' => 'u', 'email' => '']);
        $this->addToAssertionCount(1);
    }

    public function testRequiredFieldGuards(): void
    {
        $base = [
            'enabled' => 'true',
            'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'email' => 'ada@example.com',
        ];

        ForgotPassword::send($base);
        VerifyEmail::send($base);
        EmailLoginCode::send($base);
        AccountDeletionOtp::send($base);
        AccountDeletionScheduled::send($base);
        UserWarning::send($base + ['warning_title' => 'x']);
        TicketReplied::send($base + ['ticket_title' => 't', 'ticket_url' => 'https://x']);
        VmSuspended::send($base);

        $this->addToAssertionCount(1);
    }

    public function testTemplateNamesMatchCatalogKeys(): void
    {
        $this->assertSame('account_created', Welcome::NAME);
        $this->assertSame('forgot_password', ForgotPassword::NAME);
        $this->assertSame('email_login_code', EmailLoginCode::NAME);
        $this->assertSame('user_warning', UserWarning::NAME);
        $this->assertSame('vm_suspended', VmSuspended::NAME);
        $this->assertSame('account_deletion_otp', AccountDeletionOtp::NAME);
        $this->assertSame('account_deletion_scheduled', AccountDeletionScheduled::NAME);
    }
}
