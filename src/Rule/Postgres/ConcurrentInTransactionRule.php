<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Postgres;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class ConcurrentInTransactionRule implements RuleInterface
{
    public const RULE_ID = 'pg.concurrent-in-transaction';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL CONCURRENTLY used inside a transactional migration';
    }

    public function description(): string
    {
        return 'PostgreSQL rejects CONCURRENTLY statements inside a transaction block. Doctrine runs migrations transactionally unless isTransactional() returns false.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::Critical;
    }

    public function supports(Dialect $dialect): bool
    {
        return Dialect::PostgreSQL === $dialect;
    }

    public function analyze(MigrationContext $context): iterable
    {
        if (false === $context->isTransactional) {
            return;
        }

        if (!$context->isTransactionalOverridden) {
            $stateReason = 'isTransactional() is not overridden (Doctrine defaults to true)';
        } elseif (true === $context->isTransactional) {
            $stateReason = 'isTransactional() returns true';
        } else {
            $stateReason = 'isTransactional() does not statically return false';
        }

        foreach ($context->actions() as $action) {
            if (!$action->isConcurrently && !$action->containsConcurrently) {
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
                    'Statement uses CONCURRENTLY, but %s — PostgreSQL will fail at runtime with "cannot run inside a transaction block".',
                    $stateReason,
                ),
                recipe: <<<'RECIPE'
                    1. Override isTransactional() in this migration class to disable the wrapping transaction:
                       public function isTransactional(): bool
                       {
                           return false;
                       }
                    2. Keep CONCURRENTLY statements isolated in their own migration so partial failures are easy to re-run (e.g., IF NOT EXISTS / IF EXISTS).
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
