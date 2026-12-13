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
use App\Mail\MailTemplateCatalog;

/**
 * Catalog label humanization and placeholder merge for known templates.
 */
class MailTemplateCatalogHumanizePureTest extends TestCase
{
    public function testHumanizeTurnsSnakeCaseIntoSentence(): void
    {
        $m = new \ReflectionMethod(MailTemplateCatalog::class, 'humanize');
        $this->assertSame('Account created', $m->invoke(null, 'account_created'));
        $this->assertSame('Forgot password', $m->invoke(null, 'forgot_password'));
        $this->assertSame('Custom template', $m->invoke(null, '   '));
        $this->assertSame('Custom template', $m->invoke(null, ''));
    }

    public function testPlaceholdersForMergesGlobalsWithTemplateSpecific(): void
    {
        $keys = array_column(MailTemplateCatalog::placeholdersFor('email_login_code'), 'key');
        $this->assertContains('app_name', $keys);
        $this->assertContains('login_code', $keys);
        $this->assertSame($keys, array_values(array_unique($keys)));
    }

    public function testPlaceholdersForUnknownTemplateStillReturnsGlobals(): void
    {
        $keys = array_column(MailTemplateCatalog::placeholdersFor('totally_unknown_x'), 'key');
        $this->assertContains('app_name', $keys);
        $this->assertContains('first_name', $keys);
        $this->assertNotContains('login_code', $keys);
    }

    public function testDefaultBlocksAndBodyExistForBuiltins(): void
    {
        $blocks = MailTemplateCatalog::defaultBlocks('account_created');
        $this->assertIsArray($blocks);
        $this->assertNotEmpty($blocks);
        $this->assertNotNull(MailTemplateCatalog::defaultBody('account_created'));
        $this->assertNotNull(MailTemplateCatalog::defaultSubject('account_created'));
        $this->assertNull(MailTemplateCatalog::defaultBlocks('nope_template'));
    }
}
