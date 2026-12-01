<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Result;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;

/**
 * Immutable migration context passed to built-in and custom migration safety rules.
 *
 * @api
 */
final readonly class MigrationContext
{
    /** @var list<SqlAction> */
    private array $actions;

    /**
     * @param list<SqlStatement> $statements
     */
    public function __construct(
        public string $filePath,
        public string $className,
        public int $classLine,
        public int $upMethodLine,
        public Dialect $dialect,
        public ?bool $isTransactional,
        public bool $isTransactionalOverridden,
        public array $statements,
    ) {
        $flattened = [];
        foreach ($statements as $statement) {
            foreach ($statement->actions as $action) {
                $flattened[] = $action;
            }
        }
        $this->actions = $flattened;
    }

    /**
     * @return list<SqlStatement>
     */
    public function sqlStatements(): array
    {
        return $this->statements;
    }

    /**
     * @return list<SqlAction>
     */
    public function actions(): array
    {
        return $this->actions;
    }

    public function wasTableCreatedBefore(string $tableName, int $statementIndex): bool
    {
        $normalizedTarget = self::normalizeTableName($tableName);
        if ('' === $normalizedTarget) {
            return false;
        }

        foreach ($this->actions as $action) {
            if ($action->statementIndex >= $statementIndex) {
                break;
            }

            if (
                SqlActionType::CreateTable === $action->type
                && $action->normalizedTableName === $normalizedTarget
            ) {
                return true;
            }
        }

        return false;
    }

    public function hasPriorCheckNotNullConstraint(
        string $tableName,
        string $columnName,
        int $statementIndex,
        ?int $beforeActionIndex = null,
    ): bool {
        $normalizedTarget = self::normalizeTableName($tableName);
        $targetColumn = strtolower($columnName);

        foreach ($this->actions as $action) {
            if ($action->statementIndex > $statementIndex) {
                break;
            }

            if ($action->statementIndex === $statementIndex && null !== $beforeActionIndex && $action->actionIndex >= $beforeActionIndex) {
                continue;
            }

            if (
                SqlActionType::AddConstraint === $action->type
                && $action->normalizedTableName === $normalizedTarget
                && $action->isCheckNotNull
                && $action->checkedNotNullColumn === $targetColumn
            ) {
                return true;
            }
        }

        return false;
    }

    public static function normalizeTableName(string $name): string
    {
        $parts = array_map(
            static fn (string $part): string => strtolower(trim($part, " \t\n\r\"`")),
            explode('.', $name),
        );
        $normalized = implode('.', $parts);
        if (str_starts_with($normalized, 'public.')) {
            $normalized = substr($normalized, 7);
        }

        return $normalized;
    }
}
