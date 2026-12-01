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
final readonly class AddColumnTableRewriteRule implements RuleInterface
{
    public const RULE_ID = 'pg.add-column-table-rewrite';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL ADD COLUMN triggers full table rewrite';
    }

    public function description(): string
    {
        return 'Adding a column with a volatile DEFAULT, SERIAL/IDENTITY sequence, or GENERATED ... STORED expression rewrites the entire table and all its indexes under an ACCESS EXCLUSIVE lock.';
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
            if (SqlActionType::AddColumn !== $action->type) {
                continue;
            }

            if (!$action->hasVolatileDefault && !$action->isStoredGenerated && !$action->isIdentityOrSerial) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasEmptyTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $col = $action->columnName ?? '<unknown>';
            $normalizedTable = $action->normalizedTableName ?? '';

            $reasons = [];
            if ($action->hasVolatileDefault) {
                $reasons[] = 'a volatile DEFAULT expression';
            }
            if ($action->isStoredGenerated) {
                $reasons[] = 'a GENERATED ... STORED expression';
            }
            if ($action->isIdentityOrSerial) {
                $reasons[] = 'a SERIAL or GENERATED AS IDENTITY sequence';
            }

            $recipe = $action->isStoredGenerated
                ? <<<'RECIPE'
                    1. On PostgreSQL 18+, prefer a VIRTUAL generated column (no table rewrite):
                       $this->addSql('ALTER TABLE tbl ADD COLUMN col <type> GENERATED ALWAYS AS (<expr>) VIRTUAL');
                    2. On PostgreSQL 12-17, compute the value in a view/application layer, OR add a nullable regular column,
                       maintain it with a trigger/dual-write, and backfill existing rows in bounded batches.
                    RECIPE
                : <<<'RECIPE'
                    1. Add the column as nullable without a volatile default or sequence:
                       $this->addSql('ALTER TABLE tbl ADD COLUMN col <type>');
                    2. Set the default for future writes: $this->addSql('ALTER TABLE tbl ALTER COLUMN col SET DEFAULT <expr>');
                    3. Backfill existing rows in bounded primary-key batches (outside the DDL lock).
                    4. If NOT NULL is required, add CHECK (col IS NOT NULL) NOT VALID, commit, VALIDATE, then SET NOT NULL on PG 12+.
                    RECIPE;

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                message: \sprintf(
                    'Adding column "%s.%s" with %s forces PostgreSQL to rewrite the entire table and all indexes under an ACCESS EXCLUSIVE lock.',
                    $tableName,
                    $col,
                    implode(' and ', $reasons),
                ),
                recipe: $recipe,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
