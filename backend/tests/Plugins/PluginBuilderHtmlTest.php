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

use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderHtml;

class PluginBuilderHtmlTest extends TestCase
{
    public function testMarkdownEmptyAndBasicFormatting(): void
    {
        $this->assertSame('', PluginBuilderHtml::markdown(''));
        $this->assertSame('', PluginBuilderHtml::markdown("  \n"));

        $html = PluginBuilderHtml::markdown("Hello **bold** and *italic* and `code`");
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<em>italic</em>', $html);
        $this->assertStringContainsString('<code>code</code>', $html);
        $this->assertStringStartsWith('<p>', $html);
    }

    public function testMarkdownEscapesHtmlAndRejectsJavascriptLinks(): void
    {
        $html = PluginBuilderHtml::markdown('Say <script>alert(1)</script>');
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        $bad = PluginBuilderHtml::markdown('[x](javascript:alert(1))');
        $this->assertStringNotContainsString('href="javascript:', $bad);
    }

    public function testMarkdownAllowsSafeHttpAndInternalLinks(): void
    {
        $http = PluginBuilderHtml::markdown('[docs](https://example.com/a)');
        $this->assertStringContainsString('href="https://example.com/a"', $http);
        $this->assertStringContainsString('rel="noopener noreferrer"', $http);

        $internal = PluginBuilderHtml::markdown('[home](/admin/plugins)');
        $this->assertStringContainsString('href="/admin/plugins"', $internal);
        $this->assertStringContainsString('target="_top"', $internal);
    }

    public function testRenderProducesPreviewDocumentWithSdkAndEscapedTitle(): void
    {
        $html = PluginBuilderHtml::render(
            'htmlplug',
            '<Evil Title>',
            'admin',
            [],
            [],
            false
        );

        $this->assertStringContainsString(PluginBuilderHtml::PREVIEW_MARKER, $html);
        $this->assertStringContainsString('/components/_sdk/featherpanel-plugin.js', $html);
        $this->assertStringContainsString('&lt;Evil Title&gt;', $html);
        $this->assertStringNotContainsString('<Evil Title>', $html);
        $this->assertStringContainsString('fpb-page', $html);
        $this->assertStringContainsString('This page has no content yet.', $html);
        $this->assertStringContainsString('id="fpb-config"', $html);
        $this->assertStringContainsString('"plugin":"htmlplug"', $html);
    }

    public function testRenderWidgetWrapperAndHeadingBlock(): void
    {
        $html = PluginBuilderHtml::render(
            'htmlplug',
            'Widget',
            'server',
            [
                [
                    'id' => 'b1',
                    'type' => 'heading',
                    'props' => ['text' => 'Hello & World', 'level' => 2],
                    'children' => [],
                ],
            ],
            ['r1' => ['area' => 'server', 'method' => 'GET', 'path' => '/ping']],
            true
        );

        $this->assertStringContainsString('fpb-widget', $html);
        $this->assertStringContainsString('Hello &amp; World', $html);
        $this->assertStringContainsString('"routes":{"r1"', $html);
    }
}
