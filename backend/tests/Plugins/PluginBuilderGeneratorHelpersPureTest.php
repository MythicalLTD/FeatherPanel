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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderGenerator;

/**
 * Private codegen helpers: method names, SQL columns, indent, mail keys.
 */
class PluginBuilderGeneratorHelpersPureTest extends TestCase
{
    public function testMethodNameFromId(): void
    {
        $m = new ReflectionMethod(PluginBuilderGenerator::class, 'methodName');
        $this->assertSame('helloWorld', $m->invoke(null, 'hello-world'));
        $this->assertSame('listPlayers', $m->invoke(null, 'list_players'));
        $this->assertSame('handle', $m->invoke(null, '---'));
        $this->assertSame('plugin123', $m->invoke(null, '123'));
    }

    public function testColumnSqlMapsTypesAndDefaults(): void
    {
        $m = new ReflectionMethod(PluginBuilderGenerator::class, 'columnSql');
        $this->assertSame(
            '`count` INT NOT NULL DEFAULT 0',
            $m->invoke(null, ['name' => 'count', 'type' => 'int', 'nullable' => false, 'default' => '0', 'length' => 0])
        );
        $this->assertSame(
            '`note` TEXT NULL',
            $m->invoke(null, ['name' => 'note', 'type' => 'text', 'nullable' => true, 'default' => 'ignored', 'length' => 0])
        );
        $this->assertStringContainsString(
            "DEFAULT 'O''Reilly'",
            $m->invoke(null, ['name' => 'label', 'type' => 'string', 'nullable' => false, 'default' => "O'Reilly", 'length' => 64])
        );
        $this->assertStringContainsString(
            'VARCHAR(32)',
            $m->invoke(null, ['name' => 'code', 'type' => 'string', 'nullable' => false, 'default' => '', 'length' => 32])
        );
        $this->assertStringContainsString(
            'TINYINT(1)',
            $m->invoke(null, ['name' => 'on', 'type' => 'boolean', 'nullable' => false, 'default' => '1', 'length' => 0])
        );
    }

    public function testIndentPadsNonEmptyLines(): void
    {
        $m = new ReflectionMethod(PluginBuilderGenerator::class, 'indent');
        $this->assertSame("    a\n\n    b", $m->invoke(null, "a\n\nb", 4));
        $this->assertSame('', $m->invoke(null, "  \n  ", 2));
    }

    public function testMailTemplateKeyPrefixesIdentifier(): void
    {
        $m = new ReflectionMethod(PluginBuilderGenerator::class, 'mailTemplateKey');
        $this->assertSame('demo_template', $m->invoke(null, 'demo', ''));
        $this->assertSame('demo_welcome', $m->invoke(null, 'demo', 'welcome'));
        $this->assertSame('demo_welcome', $m->invoke(null, 'demo', 'demo_welcome'));
        $this->assertSame('demo_hi', $m->invoke(null, 'demo', '  hi  '));
    }

    public function testClassNameAndPhpErrorsEdgeCases(): void
    {
        $this->assertSame('', PluginBuilderGenerator::className('---'));
        $this->assertSame('Plugin123abc', PluginBuilderGenerator::className('123 abc'));
        $this->assertNotEmpty(PluginBuilderGenerator::phpErrors('<?php echo "', 'x'));
        $this->assertSame([], PluginBuilderGenerator::phpErrors("<?php\n\$x = 1;\n", 'ok'));
        $this->assertNotEmpty(PluginBuilderGenerator::snippetErrors('?>', 'snip'));
        $this->assertNotEmpty(PluginBuilderGenerator::snippetErrors("__halt_compiler();", 'snip'));
    }
}
