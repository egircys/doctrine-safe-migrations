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
final readonly class AlterColumnTypeRule implements RuleInterface
{
    public const RULE_ID = 'pg.alter-column-type';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL ALTER COLUMN TYPE may rewrite entire table';
    }

    public function description(): string
    {
        return 'Changing a column data type often rewrites the whole table and rebuilds its indexes while holding an ACCESS EXCLUSIVE lock.';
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
            if (SqlActionType::AlterColumnType !== $action->type) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $col = $action->columnName ?? '<unknown>';
            $normalizedTable = $action->normalizedTableName ?? '';

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                message: \sprintf(
                    'Changing column type on "%s.%s" can trigger a full table rewrite and index rebuild under an ACCESS EXCLUSIVE lock.',
                    $tableName,
                    $col,
                ),
                recipe: <<<'RECIPE'
                    1. Prefer expand-and-contract: add a new column with the target type, dual-write, backfill in batches, switch reads, then drop the old column.
                    2. If this is a verified metadata-only widening (e.g. VARCHAR(50) -> VARCHAR(255) or TEXT with no indexes/views rewritten),
                       set a strict lock_timeout and suppress with an audit reason:
                       // safe-migrations:ignore pg.alter-column-type -- Metadata-only VARCHAR widening verified on PG 16
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
