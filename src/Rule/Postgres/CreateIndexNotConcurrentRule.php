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
        return 'PostgreSQL CREATE/DROP INDEX without CONCURRENTLY';
    }

    public function description(): string
    {
        return 'Creating or dropping an index without CONCURRENTLY takes a SHARE or ACCESS EXCLUSIVE lock that blocks writes (or all queries) for the entire operation.';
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
                    message: \sprintf(
                        'CREATE %sINDEX on "%s" without CONCURRENTLY acquires a SHARE lock, blocking all INSERT/UPDATE/DELETE queries until index build finishes.',
                        $action->isUnique ? 'UNIQUE ' : '',
                        '' !== $tableName ? $tableName : '<unknown>',
                    ),
                    recipe: <<<'RECIPE'
                        1. Override isTransactional() in this migration class:
                           public function isTransactional(): bool { return false; }
                        2. Use CONCURRENTLY so writes are not blocked:
                           $this->addSql('CREATE INDEX CONCURRENTLY idx_name ON table_name (column_name)');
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
                        1. Override isTransactional() in this migration class:
                           public function isTransactional(): bool { return false; }
                        2. Drop the index without blocking reads/writes:
                           $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_name');
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
            }
        }
    }
}
