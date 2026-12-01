<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Result;

use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;

/**
 * Immutable representation of an individual normalized SQL action or ALTER TABLE clause.
 *
 * @api
 */
final readonly class SqlAction
{
    /**
     * @param list<string>                          $tableNames
     * @param list<array{from: string, to: string}> $renames
     */
    public function __construct(
        public SqlActionType $type,
        public int $actionIndex,
        public string $rawSql,
        public string $normalizedSql,
        public string $method,
        public int $startLine,
        public int $endLine,
        public int $statementIndex,
        public bool $isDdl,
        public bool $isAlterTableAction = false,
        public ?string $tableName = null,
        public ?string $normalizedTableName = null,
        public ?string $columnName = null,
        public ?string $newName = null,
        public ?string $constraintName = null,
        public ?string $indexName = null,
        public ?string $algorithm = null,
        public ?string $lock = null,
        public bool $isNotNull = false,
        public bool $hasDefault = false,
        public bool $isAutoIncrementOrGenerated = false,
        public bool $isForeignKey = false,
        public bool $isNotValid = false,
        public bool $isUnique = false,
        public bool $isCheckNotNull = false,
        public ?string $checkedNotNullColumn = null,
        public bool $hasInlineReferences = false,
        public bool $isConcurrently = false,
        public bool $containsConcurrently = false,
        public bool $isTemporary = false,
        public ?string $dmlOperation = null,
        public bool $hasTopLevelWhere = false,
        public bool $isValidLockTimeout = false,
        public array $tableNames = [],
        public array $renames = [],
    ) {
    }

    /**
     * @return list<int>
     */
    public function coveredLines(): array
    {
        return range($this->startLine, max($this->startLine, $this->endLine));
    }

    public function modifiesSchemaStructure(): bool
    {
        return !\in_array($this->type, [SqlActionType::TableOption, SqlActionType::ValidateConstraint], true);
    }
}
