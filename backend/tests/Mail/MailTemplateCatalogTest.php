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

use App\Mail\MailTemplateHtml;
use PHPUnit\Framework\TestCase;
use App\Mail\MailTemplateCatalog;
use App\Mail\MailTemplateSupport;
use App\Mail\MailTemplateRenderer;
use App\Mail\MailTemplateComponents;

class MailTemplateCatalogTest extends TestCase
{
    public function testEveryBuiltInTemplateIsCatalogued(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/app/Mail/templates/*.php') ?: [];
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $class = 'App\\Mail\\templates\\' . basename($file, '.php');
            $this->assertTrue(defined($class . '::NAME'), $class . ' defines NAME');
            $name = $class::NAME;
            $this->assertTrue(MailTemplateCatalog::exists($name), $name . ' is in the catalog');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function catalogNames(): iterable
    {
        foreach (MailTemplateCatalog::all() as $template) {
            yield $template['name'] => [$template['name']];
        }
    }

    #[PHPUnit\Framework\Attributes\DataProvider('catalogNames')]
    public function testDefaultSubjectAndBodyParseCompletely(string $name): void
    {
        $subject = MailTemplateCatalog::defaultSubject($name);
        $body = MailTemplateCatalog::defaultBody($name);
        $this->assertNotNull($subject);
        $this->assertNotNull($body);
        $this->assertNotSame('', $subject);
        $this->assertNotSame('', $body);
        $this->assertNotFalse(MailTemplateHtml::hasSpec((string) $body));

        $values = MailTemplateCatalog::sampleValues($name);
        $raw = MailTemplateCatalog::rawHtmlKeys($name);
        $expanded = MailTemplateComponents::expand((string) $body);
        $renderedSubject = MailTemplateRenderer::renderText((string) $subject, $values, $raw);
        $renderedBody = MailTemplateRenderer::renderHtml($expanded, $values, $raw);

        $this->assertSame([], MailTemplateRenderer::extractPlaceholders($renderedSubject), $name . ' subject still has tokens');
        $this->assertSame([], MailTemplateRenderer::extractPlaceholders($renderedBody), $name . ' body still has tokens');
        $this->assertStringNotContainsString('{{', $renderedBody);
    }

    public function testUnknownPlaceholderIsReported(): void
    {
        $analysis = MailTemplateRenderer::analyze('Hello {first_name} {not_a_real_key}', [
            'first_name' => 'Ada',
        ], MailTemplateCatalog::placeholderKeysFor('account_created'));

        $this->assertSame(['not_a_real_key'], $analysis['unknown']);
    }

    public function testPreviewMatchesRenderer(): void
    {
        $body = 'Hi {first_name}, welcome to {app_name}.';
        $preview = MailTemplateSupport::preview('Hello {first_name}', $body, [
            'first_name' => 'Ada',
            'app_name' => 'FeatherPanel',
        ]);

        $this->assertSame('Hello Ada', $preview['subject']);
        $this->assertSame('Hi Ada, welcome to FeatherPanel.', $preview['html']);
        $this->assertSame([], $preview['unknown']);
    }
}
