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

namespace App\Tests\Services\Chatbot\Tools;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Chatbot\Tools\SearchKnowledgebaseTool;
use App\Services\Chatbot\Tools\GetKnowledgebaseArticleTool;
use App\Services\Chatbot\Tools\ListKnowledgebaseCategoriesTool;

final class KnowledgebaseToolsSchemaTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string, 1: list<string>, 2: string}>
     */
    public static function tools(): array
    {
        return [
            'search' => [SearchKnowledgebaseTool::class, ['query', 'category_id', 'limit'], 'knowledge'],
            'article' => [GetKnowledgebaseArticleTool::class, ['article_id'], 'article'],
            'categories' => [ListKnowledgebaseCategoriesTool::class, ['query', 'limit'], 'categor'],
        ];
    }

    /**
     * @param class-string $fqcn
     * @param list<string> $keys
     */
    #[DataProvider('tools')]
    public function testSchema(string $fqcn, array $keys, string $needle): void
    {
        $tool = (new \ReflectionClass($fqcn))->newInstanceWithoutConstructor();
        $this->assertStringContainsStringIgnoringCase($needle, $tool->getDescription());
        $this->assertSame($keys, array_keys($tool->getParameters()));
    }
}
