<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;

/**
 * Splits raw SQL from an addSql() call into normalized statements and multi-action clauses.
 *
 * @internal
 */
interface SqlSplitterInterface
{
    /**
     * @return list<SqlStatement>
     */
    public function split(
        string $sql,
        Dialect $dialect,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndexStart = 0,
    ): array;
}
