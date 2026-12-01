<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Postgres;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class BlockingTableMaintenanceRule implements RuleInterface
{
    public const RULE_ID = 'pg.blocking-table-maintenance';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL blocking table rewrite, refresh, or partition operation';
    }

    public function description(): string
    {
        return 'VACUUM FULL, CLUSTER, non-concurrent REFRESH MATERIALIZED VIEW, non-concurrent DETACH PARTITION, and ATTACH PARTITION acquire ACCESS EXCLUSIVE locks that block production traffic.';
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
            if (SqlActionType::Vacuum === $action->type) {
                $statement = $context->statementAt($action->statementIndex);
                $inMultiStatementCall = $statement instanceof SqlStatement && $statement->inMultiStatementCall;
                $hasUnanalyzedBefore = $this->hasUnanalyzedBoundaryBefore($context, $action->statementIndex);

                if (false === $context->isTransactional && !$inMultiStatementCall && !$hasUnanalyzedBefore) {
                    continue;
                }

                $target = $action->tableName ?? 'database';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: \sprintf('VACUUM on "%s" cannot run inside a transaction block; PostgreSQL will reject it at runtime unless isTransactional() returns false and it executes in its own addSql() call.', $target),
                    recipe: <<<'RECIPE'
                        1. Override isTransactional(): public function isTransactional(): bool { return false; }
                        2. Place VACUUM in its own separate $this->addSql(...) call and ensure all_or_nothing does not wrap it.
                        3. Prefer operational autovacuum tuning or running maintenance commands outside Doctrine migrations.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::VacuumFull === $action->type) {
                $target = $action->tableName ?? 'database';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: \sprintf('VACUUM FULL on "%s" rewrites the entire table under an ACCESS EXCLUSIVE lock, blocking all reads and writes.', $target),
                    recipe: <<<'RECIPE'
                        1. Avoid VACUUM FULL in online schema migrations; use regular VACUUM (non-blocking) or pg_repack.
                        2. If reclaiming disk space is required, run pg_repack operationally outside Doctrine migrations.
                        3. Only suppress with "-- <reason>" during an explicit offline maintenance window.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::Cluster === $action->type) {
                $target = $action->tableName ?? 'database';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: \sprintf('CLUSTER on "%s" rewrites the entire table under an ACCESS EXCLUSIVE lock, blocking all reads and writes.', $target),
                    recipe: <<<'RECIPE'
                        1. Avoid CLUSTER in online schema migrations; it locks the table exclusively for the entire rewrite.
                        2. Use pg_repack operationally if physical reordering is needed without downtime.
                        3. Suppress with "-- <reason>" only when executed during a planned maintenance window.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::RefreshMaterializedView === $action->type && !$action->isConcurrently) {
                $target = $action->tableName ?? '<unknown>';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: \sprintf('REFRESH MATERIALIZED VIEW "%s" without CONCURRENTLY takes an ACCESS EXCLUSIVE lock, blocking all reads until refresh completes.', $target),
                    recipe: <<<'RECIPE'
                        1. Ensure the materialized view has at least one non-partial UNIQUE index covering all rows.
                        2. Use CONCURRENTLY so concurrent SELECT queries are not blocked (allowed inside a transaction):
                           $this->addSql('REFRESH MATERIALIZED VIEW CONCURRENTLY view_name');
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::DetachPartition === $action->type && !$action->isConcurrently) {
                $tableName = $action->tableName ?? '';
                if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                    continue;
                }

                $partition = $action->partitionName ?? '<unknown>';
                $normalizedTable = $action->normalizedTableName ?? '';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: \sprintf('DETACH PARTITION "%s" from "%s" without CONCURRENTLY acquires an ACCESS EXCLUSIVE lock on the parent table.', $partition, $tableName),
                    recipe: <<<'RECIPE'
                        1. On PostgreSQL 14+, disable the wrapping transaction: public function isTransactional(): bool { return false; }
                        2. Set a session lock_timeout in a separate addSql() call and ensure all_or_nothing does not wrap the migration.
                        3. Detach concurrently so parent reads/writes continue:
                           $this->addSql('ALTER TABLE parent DETACH PARTITION child CONCURRENTLY');
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::AttachPartition === $action->type) {
                $tableName = $action->tableName ?? '';
                $partition = $action->partitionName ?? '';
                // Only exempt when the attached child table itself is proven newly created and empty;
                // attaching a pre-existing populated table to a brand-new parent still locks and scans the child.
                if ('' !== $partition && $context->wasEmptyTableCreatedBefore($partition, $action->statementIndex)) {
                    continue;
                }

                $normalizedTable = $action->normalizedTableName ?? '';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: \sprintf(
                        'ATTACH PARTITION "%s" to "%s" acquires an ACCESS EXCLUSIVE lock on the child table (and scans it unless a matching validated CHECK constraint already exists; also locks any DEFAULT partition).',
                        '' !== $partition ? $partition : '<unknown>',
                        $tableName,
                    ),
                    recipe: <<<'RECIPE'
                        1. Add a CHECK constraint matching the partition bounds on the child table as NOT VALID, commit, then VALIDATE CONSTRAINT.
                        2. With a short lock_timeout, run ATTACH PARTITION so PostgreSQL skips scanning the child table under ACCESS EXCLUSIVE lock.
                        3. Verify no DEFAULT partition needs scanning, then suppress with "-- <reason>" once pre-validated.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
            }
        }
    }

    private function hasUnanalyzedBoundaryBefore(MigrationContext $context, int $statementIndex): bool
    {
        if ($context->hasUnanalyzedSql && [] === $context->unanalyzedStatementIndexes) {
            return true;
        }

        foreach ($context->unanalyzedStatementIndexes as $boundary) {
            if ($boundary <= $statementIndex) {
                return true;
            }
        }

        return false;
    }
}
