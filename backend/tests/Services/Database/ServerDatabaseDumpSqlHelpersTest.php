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

namespace App\Tests\Services\Database;

use PHPUnit\Framework\TestCase;
use App\Services\Database\ServerDatabaseDumpService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure SQL quote / split / danger-check helpers (no PDO import/export).
 */
class ServerDatabaseDumpSqlHelpersTest extends TestCase
{
    public function testQuoteIdentifierMySQLEscapesBackticks(): void
    {
        $this->assertSame('`users`', ServerDatabaseDumpService::quoteIdentifierMySQL('users'));
        $this->assertSame('`weird``name`', ServerDatabaseDumpService::quoteIdentifierMySQL('weird`name'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function dangerousCases(): iterable
    {
        yield 'load data' => ['LOAD DATA INFILE "/tmp/x"', true];
        yield 'load_file' => ["SELECT LOAD_FILE('/etc/passwd')", true];
        yield 'outfile' => ['SELECT * INTO OUTFILE "/tmp/o"', true];
        yield 'dumpfile' => ['SELECT 1 INTO DUMPFILE "/tmp/d"', true];
        yield 'whitespace folded' => ["load   data  infile 'x'", true];
        yield 'safe insert' => ['INSERT INTO t VALUES (1)', false];
        yield 'create table' => ['CREATE TABLE t (id INT)', false];
    }

    #[DataProvider('dangerousCases')]
    public function testIsDangerousStatement(string $sql, bool $dangerous): void
    {
        $this->assertSame($dangerous, ServerDatabaseDumpService::isDangerousStatement($sql));
    }

    public function testSplitSqlStatementsBasic(): void
    {
        $stmts = ServerDatabaseDumpService::splitSqlStatements(
            "INSERT INTO a VALUES (1);\nUPDATE b SET x=2;"
        );
        $this->assertSame(['INSERT INTO a VALUES (1)', 'UPDATE b SET x=2'], $stmts);
    }

    public function testSplitSqlStatementsIgnoresCommentsAndKeepsQuotedSemicolons(): void
    {
        $sql = <<<'SQL'
-- line comment
/* block
comment */
INSERT INTO t VALUES ('a;b');
# hash comment
INSERT INTO t VALUES ("c;d");
INSERT INTO t VALUES ('it''s');
SQL;
        $stmts = ServerDatabaseDumpService::splitSqlStatements($sql);
        $this->assertCount(3, $stmts);
        $this->assertSame("INSERT INTO t VALUES ('a;b')", $stmts[0]);
        $this->assertSame('INSERT INTO t VALUES ("c;d")', $stmts[1]);
        // Escaped SQL quotes are collapsed to a single quote while scanning.
        $this->assertSame("INSERT INTO t VALUES ('it's')", $stmts[2]);
    }

    public function testSplitSqlStatementsTrailingWithoutSemicolon(): void
    {
        $stmts = ServerDatabaseDumpService::splitSqlStatements('SELECT 1');
        $this->assertSame(['SELECT 1'], $stmts);
    }
}
