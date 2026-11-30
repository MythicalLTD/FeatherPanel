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
use Symfony\Component\Yaml\Yaml;
use App\Plugins\Builder\PluginBuilderSpec;
use App\Plugins\Builder\PluginBuilderCatalog;
use App\Plugins\Builder\PluginBuilderGenerator;
use App\Plugins\Builder\PluginBuilderInstaller;
use App\Plugins\Builder\PluginBuilderTemplates;

class PluginBuilderTemplatesTest extends TestCase
{
    public function testNormalizeFillsHookMailAndAssetDefaults(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'demo', 'name' => 'Demo'],
        ]);
        $this->assertSame([], $spec['hooks']);
        $this->assertSame([], $spec['mail_templates']);
        $this->assertSame(['css' => '', 'js' => ''], $spec['assets']);
    }

    public function testValidateRejectsBrokenHooksAndMail(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'demo', 'name' => 'Demo', 'version' => '1.0.0'],
            'hooks' => [
                ['id' => 'bad id', 'kind' => 'action', 'target' => ''],
                ['id' => 'ok', 'kind' => 'action', 'target' => 'fp:files:contextmenu', 'graph_id' => 'missing'],
            ],
            'mail_templates' => [
                ['name' => '', 'subject' => '', 'body' => ''],
            ],
        ]);
        $errors = implode("\n", PluginBuilderSpec::validate($spec));
        $this->assertStringContainsString('Hook #1', $errors);
        $this->assertStringContainsString('graph "missing" was not found', $errors);
        $this->assertStringContainsString('Mail template #1', $errors);
    }

    public function testGalleryTemplatesValidateGenerateAndLint(): void
    {
        $ids = array_keys(PluginBuilderTemplates::presets());
        $this->assertSame(['server_stats', 'ticket_form', 'webhook_notifier', 'player_list'], $ids);

        foreach (PluginBuilderTemplates::presets() as $id => $preset) {
            $spec = PluginBuilderSpec::normalize($preset['spec']);
            $this->assertSame([], PluginBuilderSpec::validate($spec), 'Template ' . $id . ' should validate: ' . implode('; ', PluginBuilderSpec::validate($spec)));
            $generated = PluginBuilderGenerator::generate($spec);
            $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']), 'Template ' . $id . ' lint failed');
            $this->assertArrayHasKey('builder.json', $generated['files']);
            $this->assertArrayHasKey('conf.yml', $generated['files']);
        }
    }

    public function testServerStatsEmitsWidgetAssetsAndHookManifest(): void
    {
        $generated = $this->generate('server_stats');
        $this->assertArrayHasKey('Frontend/widgets.json', $generated['files']);
        $this->assertArrayHasKey('Frontend/index.css', $generated['files']);
        $this->assertArrayHasKey('Frontend/hooks.json', $generated['files']);
        $this->assertStringContainsString('toolbar.server-console', $generated['files']['Frontend/hooks.json']);
        $this->assertArrayHasKey('Frontend/overrides.json', $generated['files']);
        $this->assertStringContainsString('toolbar.server-console', $generated['files']['Frontend/overrides.json']);
        $this->assertStringContainsString('getServerByUuidShort', $generated['files']['Controllers/BuilderController.php']);
        $this->assertStringNotContainsString('"cpu": 24', $generated['files']['Controllers/BuilderController.php']);
        $htmlFiles = array_filter(array_keys($generated['files']), static fn (string $path): bool => str_ends_with($path, 'stats_card.html'));
        $this->assertNotEmpty($htmlFiles);
        $this->assertStringContainsString('CPU', $generated['files'][array_values($htmlFiles)[0]]);
    }

    public function testTicketFormEmitsMigrationMailAndInstallHook(): void
    {
        $generated = $this->generate('ticket_form');
        $this->assertArrayHasKey('Migrations/001_schema.sql', $generated['files']);
        $this->assertStringContainsString('tickets', $generated['files']['Migrations/001_schema.sql']);
        $this->assertArrayHasKey('Mail/ticketform_received.html', $generated['files']);
        $this->assertArrayHasKey('Mail/templates.json', $generated['files']);
        $entry = $generated['files'][$generated['class_name'] . '.php'];
        $this->assertStringContainsString('syncMailTemplates', $entry);
        $this->assertStringContainsString('MailTemplate::create', $entry);
        $this->assertStringContainsString('ticketform_received', $entry);
        $this->assertStringContainsString("'deleted' => 'false'", $entry);
        $this->assertStringContainsString('We received your ticket', $generated['files']['Controllers/BuilderController.php']);
        $this->assertStringContainsString('Frontend/sidebar.json', implode(',', array_keys($generated['files'])));
    }

    public function testWebhookNotifierUsesSecretSettingsAndEvents(): void
    {
        $generated = $this->generate('webhook_notifier');
        $conf = Yaml::parse($generated['files']['conf.yml']);
        $types = array_column($conf['config'], 'type', 'name');
        $this->assertSame('url', $types['webhook_url']);
        $this->assertSame('secret', $types['webhook_secret']);
        $this->assertSame('global', array_column($conf['config'], 'scope', 'name')['webhook_url']);
        $this->assertStringContainsString('onAuthLoginSuccess', $generated['files'][$generated['class_name'] . '.php']);
        $this->assertNotEmpty(array_filter(array_keys($generated['files']), static fn (string $path): bool => str_starts_with($path, 'Cron/')));
        $controller = $generated['files']['Controllers/BuilderController.php'];
        $this->assertStringContainsString("'key' => 'enabled'", $controller);
        $this->assertStringContainsString("'key' => 'webhook_secret'", $controller);
    }

    public function testPlayerListEmitsActionHookJavascript(): void
    {
        $generated = $this->generate('player_list');
        $this->assertArrayHasKey('Frontend/index.js', $generated['files']);
        $this->assertStringContainsString('fp:files:contextmenu', $generated['files']['Frontend/index.js']);
        $this->assertStringContainsString('Online players', $generated['files']['Frontend/index.js']);
        $this->assertArrayHasKey('Frontend/hooks.json', $generated['files']);
        $this->assertArrayHasKey('Frontend/overrides.json', $generated['files']);
        $this->assertStringContainsString('presentHookResult', $generated['files']['Frontend/index.js']);
        $this->assertStringNotContainsString('Steve', $generated['files']['Controllers/BuilderController.php']);
        $this->assertStringContainsString('getServerByUuidShort', $generated['files']['Controllers/BuilderController.php']);
    }

    public function testGalleryTemplatesExportAsFpa(): void
    {
        $addons = sys_get_temp_dir() . '/fpb-gallery-' . bin2hex(random_bytes(4));
        mkdir($addons, 0755, true);
        $installer = new PluginBuilderInstaller($addons);
        try {
            foreach (['server_stats', 'ticket_form', 'webhook_notifier', 'player_list'] as $id) {
                $spec = PluginBuilderSpec::normalize(PluginBuilderCatalog::preset($id)['spec']);
                $staged = $installer->stage($spec, false);
                $this->assertDirectoryExists($staged['dir']);
                $export = $installer->export($spec);
                $this->assertSame($spec['meta']['identifier'] . '.fpa', $export['filename']);
                $this->assertNotSame('', $export['contents']);
                $this->assertContains('builder.json', $export['entries']);
                $this->assertContains('conf.yml', $export['entries']);
            }
        } finally {
            PluginBuilderInstaller::rrmdir($addons);
        }
    }

    /**
     * @return array{files: array<string, string>, class_name: string, identifier: string, managed: list<string>}
     */
    private function generate(string $id): array
    {
        $spec = PluginBuilderSpec::normalize(PluginBuilderTemplates::presets()[$id]['spec']);

        return PluginBuilderGenerator::generate($spec);
    }
}
