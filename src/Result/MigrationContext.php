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

    /** @var array<int, SqlStatement> */
    private array $statementsByIndex;

    /**
     * @param list<SqlStatement> $statements
     * @param list<int>          $conditionalStatementIndexes
     * @param list<int>          $unanalyzedStatementIndexes  Boundaries before known statements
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
        public array $conditionalStatementIndexes = [],
        public bool $hasUnanalyzedSql = false,
        public array $unanalyzedStatementIndexes = [],
    ) {
        $flattened = [];
        $indexed = [];
        foreach ($statements as $statement) {
            $indexed[$statement->statementIndex] = $statement;
            foreach ($statement->actions as $action) {
                $flattened[] = $action;
            }
        }
        $this->actions = $flattened;
        $this->statementsByIndex = $indexed;
    }

    public function statementAt(int $statementIndex): ?SqlStatement
    {
        return $this->statementsByIndex[$statementIndex] ?? null;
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

    public function isStatementConditional(int $statementIndex): bool
    {
        return \in_array($statementIndex, $this->conditionalStatementIndexes, true);
    }

    public function wasTableCreatedBefore(string $tableName, int $statementIndex): bool
    {
        $normalizedTarget = self::normalizeTableName($tableName, $this->dialect);
        if ($this->hasUnanalyzedSql || '' === $normalizedTarget) {
            return false;
        }

        $wasCreated = false;
        foreach ($this->actions as $action) {
            if ($action->statementIndex >= $statementIndex) {
                break;
            }

            // A rename can move an existing relation into an unqualified name.
            if (SqlActionType::RenameTable === $action->type) {
                $wasCreated = false;
                continue;
            }

            if (!$this->actionTargetsTable($action, $normalizedTarget)) {
                continue;
            }

            if (SqlActionType::CreateTable === $action->type) {
                if (!$action->isIfNotExists && !$this->isStatementConditional($action->statementIndex)) {
                    $wasCreated = true;
                }
            } elseif (SqlActionType::DropTable === $action->type) {
                // Conditional destructive operations also invalidate proof.
                $wasCreated = false;
            }
        }

        return $wasCreated;
    }

    public function wasEmptyTableCreatedBefore(string $tableName, int $statementIndex): bool
    {
        if (!$this->wasTableCreatedBefore($tableName, $statementIndex)) {
            return false;
        }

        $normalizedTarget = self::normalizeTableName($tableName, $this->dialect);
        $isEmpty = true;
        foreach ($this->actions as $action) {
            if ($action->statementIndex >= $statementIndex) {
                break;
            }

            if (SqlActionType::CreateTable === $action->type && $this->actionTargetsTable($action, $normalizedTarget)) {
                if (!$action->isIfNotExists && !$this->isStatementConditional($action->statementIndex)) {
                    $isEmpty = !$action->isPopulatedCreate;
                }
            } elseif (SqlActionType::Dml === $action->type && 'INSERT' === $action->dmlOperation && $this->actionMayTargetTable($action, $normalizedTarget)) {
                $isEmpty = false;
            } elseif (SqlActionType::AttachPartition === $action->type && $this->actionMayTargetTable($action, $normalizedTarget)) {
                if (null === $action->partitionName || !$this->wasEmptyTableCreatedBefore($action->partitionName, $action->statementIndex)) {
                    $isEmpty = false;
                }
            }
        }

        return $isEmpty;
    }

    public function hasPriorCheckNotNullConstraint(
        string $tableName,
        string $columnName,
        int $statementIndex,
        ?int $beforeActionIndex = null,
    ): bool {
        if ($this->hasUnanalyzedSql) {
            return false;
        }

        $normalizedTarget = self::normalizeTableName($tableName, $this->dialect);
        $targetColumn = self::normalizeTableName($columnName, $this->dialect);
        /** @var array<string, array{column: string, validated: bool}> $constraints */
        $constraints = [];

        foreach ($this->actions as $action) {
            if ($action->statementIndex > $statementIndex) {
                break;
            }

            if ($action->statementIndex === $statementIndex && null !== $beforeActionIndex && $action->actionIndex >= $beforeActionIndex) {
                // PostgreSQL cannot use a CHECK dropped in the same ALTER command,
                // even when its DROP clause appears after SET NOT NULL.
                if (SqlActionType::DropConstraint === $action->type && null !== $action->constraintName && $this->actionTargetsTable($action, $normalizedTarget)) {
                    unset($constraints[self::normalizeTableName($action->constraintName, $this->dialect)]);
                }
                continue;
            }

            if (SqlActionType::RenameTable === $action->type) {
                $constraints = [];
                continue;
            }

            if (!$this->actionTargetsTable($action, $normalizedTarget)) {
                continue;
            }

            if (\in_array($action->type, [SqlActionType::CreateTable, SqlActionType::DropTable, SqlActionType::DropColumn, SqlActionType::RenameColumn, SqlActionType::AlterColumnType], true)) {
                $constraints = [];
                continue;
            }

            if (null === $action->constraintName) {
                continue;
            }

            $constraintName = self::normalizeTableName($action->constraintName, $this->dialect);
            if (SqlActionType::DropConstraint === $action->type || SqlActionType::AddConstraint === $action->type) {
                unset($constraints[$constraintName]);
            }

            if ($this->isStatementConditional($action->statementIndex)) {
                continue;
            }

            // Validation in this ALTER command scans under the SET NOT NULL lock.
            // Only a CHECK already validated before the command can justify exemption.
            if ($action->statementIndex === $statementIndex) {
                continue;
            }

            if (SqlActionType::AddConstraint === $action->type && $action->isCheckNotNull && !$action->isNoInherit && null !== $action->checkedNotNullColumn) {
                $constraints[$constraintName] = [
                    'column' => self::normalizeTableName($action->checkedNotNullColumn, $this->dialect),
                    'validated' => !$action->isNotValid,
                ];
            } elseif (SqlActionType::ValidateConstraint === $action->type && isset($constraints[$constraintName])) {
                $constraints[$constraintName]['validated'] = true;
            }
        }

        foreach ($constraints as $constraint) {
            if ($constraint['validated'] && $constraint['column'] === $targetColumn) {
                return true;
            }
        }

        return false;
    }

    public static function normalizeTableName(string $name, Dialect $dialect = Dialect::PostgreSQL): string
    {
        $name = trim($name);
        if ('' === $name) {
            return '';
        }

        $parts = [];
        $part = '';
        $quote = null;
        $length = \strlen($name);
        for ($i = 0; $i < $length; ++$i) {
            $character = $name[$i];
            if (null !== $quote) {
                $part .= $character;
                if ($character === $quote) {
                    if ($i + 1 < $length && $name[$i + 1] === $quote) {
                        $part .= $name[++$i];
                    } else {
                        $quote = null;
                    }
                }
            } elseif ('"' === $character || '`' === $character) {
                $quote = $character;
                $part .= $character;
            } elseif ('.' === $character) {
                $parts[] = self::normalizeIdentifierPart($part, $dialect);
                $part = '';
            } else {
                $part .= $character;
            }
        }
        $parts[] = self::normalizeIdentifierPart($part, $dialect);

        return implode('.', $parts);
    }

    private static function normalizeIdentifierPart(string $part, Dialect $dialect): string
    {
        $part = trim($part);
        $length = \strlen($part);
        $isQuoted = $length >= 2 && ('"' === $part[0] || '`' === $part[0]) && $part[0] === $part[$length - 1];
        if ($isQuoted) {
            $part = str_replace($part[0].$part[0], $part[0], substr($part, 1, -1));
        } elseif (Dialect::PostgreSQL === $dialect) {
            $part = strtolower($part);
        }

        // Keep MySQL/MariaDB case because lower_case_table_names is deployment-specific.
        // Delimit special characters so a quoted dot cannot become a schema separator.
        if (
            1 === preg_match('/^[a-zA-Z_][a-zA-Z0-9_$]*$/D', $part)
            && !(Dialect::PostgreSQL === $dialect && $isQuoted && strtolower($part) !== $part)
        ) {
            return $part;
        }

        return '"'.str_replace('"', '""', $part).'"';
    }

    public static function tablesMayAlias(string $normalizedA, string $normalizedB): bool
    {
        if ('' === $normalizedA || '' === $normalizedB) {
            return false;
        }
        if ($normalizedA === $normalizedB) {
            return true;
        }

        $aParts = self::splitNormalizedQualifiedName($normalizedA);
        $bParts = self::splitNormalizedQualifiedName($normalizedB);
        // Only alias when one name is schema-qualified and the other is unqualified with the exact same bare table name.
        if (1 === \count($aParts) && \count($bParts) > 1) {
            return $aParts[0] === $bParts[\count($bParts) - 1];
        }
        if (1 === \count($bParts) && \count($aParts) > 1) {
            return $bParts[0] === $aParts[\count($aParts) - 1];
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function splitNormalizedQualifiedName(string $normalized): array
    {
        $parts = [];
        $current = '';
        $inQuotes = false;
        $length = \strlen($normalized);

        for ($i = 0; $i < $length; ++$i) {
            $ch = $normalized[$i];
            if ($inQuotes) {
                $current .= $ch;
                if ('"' === $ch) {
                    if ($i + 1 < $length && '"' === $normalized[$i + 1]) {
                        $current .= $normalized[++$i];
                    } else {
                        $inQuotes = false;
                    }
                }
            } elseif ('"' === $ch) {
                $inQuotes = true;
                $current .= $ch;
            } elseif ('.' === $ch) {
                $parts[] = $current;
                $current = '';
            } else {
                $current .= $ch;
            }
        }
        $parts[] = $current;

        return $parts;
    }

    private function actionTargetsTable(SqlAction $action, string $normalizedTarget): bool
    {
        if (null !== $action->tableName && self::normalizeTableName($action->tableName, $this->dialect) === $normalizedTarget) {
            return true;
        }

        foreach ($action->tableNames as $tableName) {
            if (self::normalizeTableName($tableName, $this->dialect) === $normalizedTarget) {
                return true;
            }
        }

        return false;
    }

    private function actionMayTargetTable(SqlAction $action, string $normalizedTarget): bool
    {
        if (null !== $action->tableName && self::tablesMayAlias(self::normalizeTableName($action->tableName, $this->dialect), $normalizedTarget)) {
            return true;
        }

        foreach ($action->tableNames as $tableName) {
            if (self::tablesMayAlias(self::normalizeTableName($tableName, $this->dialect), $normalizedTarget)) {
                return true;
            }
        }

        return false;
    }
}
