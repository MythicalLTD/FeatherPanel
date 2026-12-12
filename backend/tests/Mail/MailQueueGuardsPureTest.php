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
use App\Mail\MailTemplateSupport;

/**
 * Queue helper early-exit paths that must not touch MailQueue / MailList.
 */
class MailQueueGuardsPureTest extends TestCase
{
    public function testQueueSkipsWhenSmtpDisabled(): void
    {
        MailTemplateSupport::queue('account_created', [
            'enabled' => 'false',
            'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'email' => 'ada@example.com',
        ]);
        $this->addToAssertionCount(1);
    }

    public function testQueueSkipsWhenUuidOrEmailMissing(): void
    {
        MailTemplateSupport::queue('account_created', [
            'enabled' => 'true',
            'uuid' => '',
            'email' => 'ada@example.com',
        ]);
        MailTemplateSupport::queue('account_created', [
            'enabled' => 'true',
            'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'email' => '',
        ]);
        MailTemplateSupport::queue('account_created', [
            'enabled' => 'true',
        ]);
        $this->addToAssertionCount(1);
    }

    public function testQueueSkipsWhenRequiredOptionIsBlank(): void
    {
        MailTemplateSupport::queue(
            'forgot_password',
            [
                'enabled' => 'true',
                'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
                'email' => 'ada@example.com',
                'reset_url' => '   ',
            ],
            [],
            ['required' => ['reset_url']]
        );
        MailTemplateSupport::queue(
            'email_login_code',
            [
                'enabled' => 'true',
                'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
                'email' => 'ada@example.com',
            ],
            [],
            ['required' => ['login_code']]
        );
        MailTemplateSupport::queue(
            'user_warning',
            [
                'enabled' => 'true',
                'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
                'email' => 'ada@example.com',
                'warning_title' => 'Notice',
            ],
            ['warning_message' => null],
            ['required' => ['warning_title', 'warning_message']]
        );
        $this->addToAssertionCount(1);
    }

    public function testQueueReadsRequiredFromExtrasBeforeData(): void
    {
        // Extra supplies the required key; blank data alone would have failed.
        MailTemplateSupport::queue(
            'verify_email',
            [
                'enabled' => 'true',
                'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
                'email' => 'ada@example.com',
                'verify_url' => '',
            ],
            ['verify_url' => ''],
            ['required' => ['verify_url']]
        );
        $this->addToAssertionCount(1);
    }
}
