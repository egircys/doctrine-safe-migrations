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
final readonly class CreateIndexNotConcurrentRule implements RuleInterface
{
    public const RULE_ID = 'pg.create-index-not-concurrent';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL CREATE/DROP/REINDEX without CONCURRENTLY';
    }

    public function description(): string
    {
        return 'Creating, dropping, or rebuilding an index without CONCURRENTLY takes a SHARE or ACCESS EXCLUSIVE lock that blocks writes (or all queries) for the entire operation.';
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
            if (SqlActionType::CreateIndex === $action->type) {
                if ($action->isConcurrently) {
                    continue;
                }

                $tableName = $action->tableName ?? '';
                if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                    continue;
                }

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: $action->isOnOnly ? \sprintf(
                        'CREATE INDEX ON ONLY "%s" does not establish that the target is a partitioned parent. On an ordinary table it still builds the index under a SHARE lock, blocking writes; the existing relation type requires review.',
                        '' !== $tableName ? $tableName : '<unknown>',
                    ) : \sprintf(
                        'CREATE %sINDEX on "%s" without CONCURRENTLY acquires a SHARE lock, blocking all INSERT/UPDATE/DELETE queries until index build finishes.',
                        $action->isUnique ? 'UNIQUE ' : '',
                        '' !== $tableName ? $tableName : '<unknown>',
                    ),
                    recipe: $action->isOnOnly ? <<<'RECIPE'
                        1. Verify that the existing target is a partitioned parent before using the metadata-only ON ONLY workflow.
                        2. For an ordinary table, set isTransactional() to false, ensure all_or_nothing does not wrap it, and use a separate session lock_timeout call.
                        3. Build its index in a separate call: $this->addSql('CREATE INDEX CONCURRENTLY idx_name ON table_name (column_name)');
                        4. For a verified partitioned parent, build child indexes CONCURRENTLY and attach them to the parent index.
                        5. Suppress this finding only with a reason recording the verified partitioned-parent prerequisite.
                        RECIPE : <<<'RECIPE'
                        1. Override isTransactional() in this migration class: public function isTransactional(): bool { return false; }
                        2. Set a session lock_timeout in a separate addSql() call and ensure all_or_nothing does not wrap it:
                           $this->addSql("SET SESSION lock_timeout = '2s'");
                        3. Use CONCURRENTLY in its own addSql() call:
                           $this->addSql('CREATE INDEX CONCURRENTLY idx_name ON table_name (column_name)');
                        4. If a concurrent build fails, inspect and drop any INVALID index before retrying.
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::DropIndex === $action->type && !$action->isConcurrently) {
                $indexName = $action->indexName ?? '';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: \sprintf(
                        'DROP INDEX "%s" without CONCURRENTLY acquires an ACCESS EXCLUSIVE lock, blocking all reads and writes on the table.',
                        '' !== $indexName ? $indexName : '<unknown>',
                    ),
                    recipe: <<<'RECIPE'
                        1. Override isTransactional() in this migration class: public function isTransactional(): bool { return false; }
                        2. Set a session lock_timeout in a separate addSql() call: $this->addSql("SET SESSION lock_timeout = '2s'");
                        3. Drop the index without blocking reads/writes (ensure all_or_nothing does not wrap this migration):
                           $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_name');
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::Reindex === $action->type && !$action->isConcurrently) {
                if (null !== $action->tableName && $context->wasTableCreatedBefore($action->tableName, $action->statementIndex)) {
                    continue;
                }

                $target = $action->tableName ?? $action->indexName ?? '<unknown>';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: \sprintf(
                        'REINDEX on "%s" without CONCURRENTLY acquires SHARE / ACCESS EXCLUSIVE locks, blocking concurrent writes (or all queries) for the entire rebuild.',
                        $target,
                    ),
                    recipe: <<<'RECIPE'
                        1. Override isTransactional() in this migration class: public function isTransactional(): bool { return false; }
                        2. Set a session lock_timeout in a separate addSql() call: $this->addSql("SET SESSION lock_timeout = '2s'");
                        3. On PostgreSQL 12+, rebuild without blocking traffic (isolated from all_or_nothing):
                           $this->addSql('REINDEX INDEX CONCURRENTLY idx_name');
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
            }
        }
    }
}
