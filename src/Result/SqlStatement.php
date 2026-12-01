<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Result;

/**
 * Immutable summary of a parsed SQL statement and its normalized actions.
 *
 * @api
 */
final readonly class SqlStatement
{
    /**
     * @param list<SqlAction> $actions
     */
    public function __construct(
        public string $rawSql,
        public string $normalizedSql,
        public string $method,
        public int $startLine,
        public int $endLine,
        public int $statementIndex,
        public bool $isDdl,
        public array $actions = [],
        public bool $isAlterTable = false,
        public ?string $tableName = null,
        public ?string $normalizedTableName = null,
        public ?string $algorithm = null,
        public ?string $lock = null,
    ) {
    }

    /**
     * @return list<int>
     */
    public function coveredLines(): array
    {
        return range($this->startLine, max($this->startLine, $this->endLine));
    }
}
