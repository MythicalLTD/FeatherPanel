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

use App\Mail\VmLifecycleMail;
use PHPUnit\Framework\TestCase;

class VmLifecycleMailPureTest extends TestCase
{
    public function testSendReturnsWhenUserUuidMissing(): void
    {
        VmLifecycleMail::send('vm_created', []);
        VmLifecycleMail::send('vm_deleted', ['hostname' => 'vds-1'], []);
        VmLifecycleMail::send('vm_reinstall_completed', ['user_uuid' => ''], ['vm_password' => 'x']);
        $this->addToAssertionCount(1);
    }

    public function testUnknownTemplateIsANoOpWhenUuidMissing(): void
    {
        // Still exits before User lookup; unknown templates are ignored later too.
        VmLifecycleMail::send('not_a_real_template', ['user_uuid' => '']);
        $this->addToAssertionCount(1);
    }
}
