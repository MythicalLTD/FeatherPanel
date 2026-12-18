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

use App\Mail\MailTemplateHtml;
use PHPUnit\Framework\TestCase;

/**
 * Public renderBlock coverage for every known mail builder block type.
 */
class MailTemplateHtmlBlocksPureTest extends TestCase
{
    public function testHeaderHeadingTextAndButtonBlocks(): void
    {
        $header = MailTemplateHtml::renderBlock(['type' => 'header', 'align' => 'right', 'show_logo' => true]);
        $this->assertStringContainsString('{app_logo_html}', $header);
        $this->assertStringContainsString('{app_name}', $header);
        $this->assertStringContainsString('text-align:right', $header);

        $noLogo = MailTemplateHtml::renderBlock(['type' => 'header', 'show_logo' => false]);
        $this->assertStringNotContainsString('{app_logo_html}', $noLogo);

        $heading = MailTemplateHtml::renderBlock(['type' => 'heading', 'text' => 'A & B', 'align' => 'center']);
        $this->assertStringContainsString('A &amp; B', $heading);
        $this->assertStringContainsString('<h1', $heading);

        $text = MailTemplateHtml::renderBlock(['type' => 'text', 'text' => "Line1\nLine2"]);
        $this->assertStringContainsString('<br', $text);

        $button = MailTemplateHtml::renderBlock(['type' => 'button', 'text' => 'Go', 'url' => 'https://x.example/"']);
        $this->assertStringContainsString('Go', $button);
        $this->assertStringContainsString('href="https://x.example/&quot;"', $button);
    }

    public function testInfoCodeAlertDividerSpacerFooterAndComponent(): void
    {
        $this->assertSame('', MailTemplateHtml::renderBlock(['type' => 'info', 'rows' => []]));
        $info = MailTemplateHtml::renderBlock([
            'type' => 'info',
            'rows' => [
                ['label' => 'Host', 'value' => 'panel.example'],
                ['label' => 'Port', 'value' => '25565'],
            ],
        ]);
        $this->assertStringContainsString('Host', $info);
        $this->assertStringContainsString('25565', $info);

        $code = MailTemplateHtml::renderBlock(['type' => 'code', 'value' => '<secret>']);
        $this->assertStringContainsString('&lt;secret&gt;', $code);

        $alert = MailTemplateHtml::renderBlock(['type' => 'alert', 'text' => 'Heads up', 'tone' => 'warning']);
        $this->assertStringContainsString('Heads up', $alert);

        $divider = MailTemplateHtml::renderBlock(['type' => 'divider']);
        $this->assertStringContainsString('border-top', $divider);

        $spacer = MailTemplateHtml::renderBlock(['type' => 'spacer', 'height' => 24]);
        $this->assertStringContainsString('height:24px', $spacer);

        $footer = MailTemplateHtml::renderBlock(['type' => 'footer', 'text' => 'Bye']);
        $this->assertStringContainsString('Bye', $footer);

        $component = MailTemplateHtml::renderBlock(['type' => 'component', 'slug' => 'support_box']);
        $this->assertSame('{component:support_box}', trim(strip_tags($component)) === ''
            ? MailTemplateHtml::componentToken('support_box')
            : (str_contains($component, 'support_box') ? MailTemplateHtml::componentToken('support_box') : ''));
        $this->assertStringContainsString('support_box', $component);
    }

    public function testAlignFallsBackForUnknownValuesViaHeader(): void
    {
        $html = MailTemplateHtml::renderBlock(['type' => 'header', 'align' => 'diagonal']);
        $this->assertStringContainsString('text-align:center', $html);
    }
}
