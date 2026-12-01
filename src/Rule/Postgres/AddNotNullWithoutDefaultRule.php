<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Postgres;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class AddNotNullWithoutDefaultRule implements RuleInterface
{
    public const RULE_ID = 'pg.add-not-null-without-default';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL NOT NULL column added or enforced unsafely';
    }

    public function description(): string
    {
        return 'ADD COLUMN ... NOT NULL without DEFAULT fails on non-empty tables, and ALTER COLUMN ... SET NOT NULL scans the entire table under ACCESS EXCLUSIVE lock unless backed by a validated CHECK constraint.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::High;
    }

    public function supports(Dialect $dialect): bool
    {
        return Dialect::PostgreSQL === $dialect;
    }

    public function analyze(MigrationContext $context): iterable
    {
        foreach ($context->actions() as $action) {
            if (!$action->isAlterTableAction) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if (
                \in_array($action->type, [SqlActionType::AddColumn, SqlActionType::AlterColumnSetNotNull], true)
                && $context->wasEmptyTableCreatedBefore($tableName, $action->statementIndex)
            ) {
                continue;
            }

            $normalizedTable = $action->normalizedTableName ?? '';

            if (
                SqlActionType::AddColumn === $action->type
                && $action->isNotNull
                && !$action->hasDefault
                && !$action->isAutoIncrementOrGenerated
            ) {
                $col = $action->columnName ?? '<unknown>';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: \sprintf(
                        'Adding NOT NULL column "%s.%s" without a DEFAULT fails on non-empty tables and requires an ACCESS EXCLUSIVE lock.',
                        $tableName,
                        $col,
                    ),
                    recipe: <<<'RECIPE'
                        Option A (PG 11+): A constant, non-volatile DEFAULT avoids a table rewrite but still needs a brief lock:
                          $this->addSql("ALTER TABLE users ADD COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active'");
                        Option B: Add a nullable column, backfill in batches, then add CHECK (col IS NOT NULL) NOT VALID.
                        Commit before VALIDATE CONSTRAINT; ensure an all_or_nothing wrapper does not retain the ADD lock.
                        On PG 12+, SET NOT NULL in a subsequent statement while the validated CHECK still exists, then drop the CHECK separately.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::AlterColumnSetNotNull === $action->type && null !== $action->columnName) {
                if ($context->hasPriorCheckNotNullConstraint($tableName, $action->columnName, $action->statementIndex, $action->actionIndex)) {
                    continue;
                }

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: \sprintf(
                        'ALTER COLUMN "%s.%s" SET NOT NULL without a proven validated CHECK (%s IS NOT NULL) scans the full table under ACCESS EXCLUSIVE lock.',
                        $tableName,
                        $action->columnName,
                        $action->columnName,
                    ),
                    recipe: <<<'RECIPE'
                        1. With a short lock_timeout, add CHECK: $this->addSql('ALTER TABLE tbl ADD CONSTRAINT chk_col_not_null CHECK (col IS NOT NULL) NOT VALID');
                        2. Commit the ADD transaction; ensure all_or_nothing does not combine it with validation.
                        3. In a later transaction with its own lock_timeout: $this->addSql('ALTER TABLE tbl VALIDATE CONSTRAINT chk_col_not_null');
                        4. In a subsequent statement on PG 12+, SET NOT NULL while that validated CHECK still exists to avoid the full scan.
                        5. Drop the redundant CHECK in a subsequent statement, after SET NOT NULL.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
            }
        }
    }
}
