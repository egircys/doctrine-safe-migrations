<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Generic;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class UnboundedDmlRule implements RuleInterface
{
    public const RULE_ID = 'generic.unbounded-dml';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'Unbounded DELETE or UPDATE without an effective WHERE or row limit';
    }

    public function description(): string
    {
        return 'DELETE or UPDATE without an effective top-level WHERE clause or a supported row limit can affect every row in the table and cause massive WAL/replication lag or data loss.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::Critical;
    }

    public function supports(Dialect $dialect): bool
    {
        return true;
    }

    public function analyze(MigrationContext $context): iterable
    {
        foreach ($context->actions() as $action) {
            if (
                SqlActionType::Dml !== $action->type
                || !\in_array($action->dmlOperation, ['UPDATE', 'DELETE'], true)
                || $action->hasRowLimit
                || ($action->hasTopLevelWhere && !$action->hasIneffectiveWhere)
            ) {
                continue;
            }

            $operation = $action->dmlOperation ?? 'DML';
            $severity = 'DELETE' === $operation ? Severity::Critical : Severity::High;
            $target = null !== $action->tableName ? \sprintf(' on "%s"', $action->tableName) : '';
            $message = $action->hasIneffectiveWhere
                ? \sprintf(
                    'Unbounded %s%s uses a provably always-true WHERE clause, affecting the entire table and causing long-running row locks and replication bloat.',
                    $operation,
                    $target,
                )
                : \sprintf(
                    'Unbounded %s%s without a top-level WHERE clause affects the entire table and causes long-running row locks and replication bloat.',
                    $operation,
                    $target,
                );

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $severity,
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: $action->rawSql,
                message: $message,
                recipe: <<<'RECIPE'
                    1. Add a selective top-level WHERE clause, or a supported single-table MySQL/MariaDB LIMIT for a bounded batch.
                    2. For large table backfills or cleanups, avoid running a single transaction inside a migration:
                       batch by primary key range (e.g., 1,000-10,000 rows per batch) in a console command.
                    3. For small lookup tables intentionally updated in full, suppress with "-- <reason>".
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
