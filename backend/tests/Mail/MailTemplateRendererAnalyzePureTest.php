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
use App\Mail\MailTemplateRenderer;

class MailTemplateRendererAnalyzePureTest extends TestCase
{
    public function testEscapeAndStringifyEdgeCases(): void
    {
        $this->assertSame('', MailTemplateRenderer::escape(null));
        $this->assertSame('', MailTemplateRenderer::escape(['a' => 1]));
        $this->assertSame('true', MailTemplateRenderer::escape(true));
        $this->assertSame('false', MailTemplateRenderer::escape(false));
        $this->assertSame('0', MailTemplateRenderer::escape(0));
        $this->assertSame('A &amp; B', MailTemplateRenderer::escape('A & B'));
    }

    public function testExtractPlaceholdersDedupesAndOrders(): void
    {
        $this->assertSame([], MailTemplateRenderer::extractPlaceholders(''));
        $this->assertSame(
            ['first_name', 'app_name'],
            MailTemplateRenderer::extractPlaceholders('Hi {first_name} / {{ First_Name }} from {app_name}')
        );
    }

    public function testAnalyzeSeparatesUnknownAndMissing(): void
    {
        $analysis = MailTemplateRenderer::analyze(
            'Hi {first_name} {last_name} {typo_key}',
            ['first_name' => 'Ada'],
            ['last_name', 'app_name']
        );

        $this->assertSame(['first_name', 'last_name', 'typo_key'], $analysis['placeholders']);
        $this->assertSame(['typo_key'], $analysis['unknown']);
        $this->assertSame(['last_name', 'typo_key'], $analysis['missing']);
    }

    public function testRenderIsCaseInsensitiveOnKeys(): void
    {
        $html = MailTemplateRenderer::renderHtml('Hello {First_Name}!', ['FIRST_NAME' => 'Ada']);
        $this->assertSame('Hello Ada!', $html);

        $text = MailTemplateRenderer::renderText('Code {{ login_code }}', ['Login_Code' => '123456']);
        $this->assertSame('Code 123456', $text);
    }

    public function testNullValueClearsTokenButUnknownStays(): void
    {
        $out = MailTemplateRenderer::renderHtml('{a}/{b}', ['a' => null]);
        $this->assertSame('/{b}', $out);
    }
}
