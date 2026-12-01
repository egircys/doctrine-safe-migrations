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
            if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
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
                        Option A (PG 11+ instant): Provide a constant, non-volatile DEFAULT value:
                          $this->addSql("ALTER TABLE users ADD COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active'");
                        Option B (backfill): Add the column as nullable, backfill existing rows in batches, then add a
                          CHECK (col IS NOT NULL) NOT VALID constraint, VALIDATE CONSTRAINT, and finally SET NOT NULL.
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
                        'ALTER COLUMN "%s.%s" SET NOT NULL without a prior CHECK (%s IS NOT NULL) NOT VALID + VALIDATE CONSTRAINT scans the full table under ACCESS EXCLUSIVE lock.',
                        $tableName,
                        $action->columnName,
                        $action->columnName,
                    ),
                    recipe: <<<'RECIPE'
                        1. Add an unvalidated CHECK constraint (metadata-only lock):
                           $this->addSql('ALTER TABLE tbl ADD CONSTRAINT chk_col_not_null CHECK (col IS NOT NULL) NOT VALID');
                        2. Validate without blocking reads/writes:
                           $this->addSql('ALTER TABLE tbl VALIDATE CONSTRAINT chk_col_not_null');
                        3. On PG 12+, SET NOT NULL now skips the full scan; then drop the redundant CHECK constraint.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
            }
        }
    }
}
