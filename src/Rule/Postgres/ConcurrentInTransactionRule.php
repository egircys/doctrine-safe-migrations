<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Postgres;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;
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
        if (!$context->isTransactionalOverridden) {
            $stateReason = 'isTransactional() is not overridden (Doctrine defaults to true)';
        } elseif (true === $context->isTransactional) {
            $stateReason = 'isTransactional() returns true';
        } elseif (false === $context->isTransactional) {
            $stateReason = null;
        } else {
            $stateReason = 'isTransactional() does not statically return false';
        }

        foreach ($context->actions() as $action) {
            if (!$action->containsConcurrently) {
                continue;
            }

            $statement = $context->statementAt($action->statementIndex);
            $inMultiStatementCall = $statement instanceof SqlStatement && $statement->inMultiStatementCall;
            $hasUnanalyzedBefore = $this->hasUnanalyzedBoundaryBefore($context, $action->statementIndex);

            if (false === $context->isTransactional && !$inMultiStatementCall && !$hasUnanalyzedBefore) {
                continue;
            }

            if (false === $context->isTransactional && $inMultiStatementCall) {
                $message = 'Statement uses CONCURRENTLY inside a multi-statement addSql() call; PostgreSQL executes multi-statement queries in an implicit transaction block and rejects CONCURRENTLY.';
            } elseif (false === $context->isTransactional) {
                $message = 'Statement uses CONCURRENTLY after unanalyzed SQL or PHP execution (such as BEGIN or beginTransaction()) that may have opened a transaction block.';
            } else {
                $message = \sprintf(
                    'Statement uses CONCURRENTLY, but %s; PostgreSQL rejects it if a transaction block is active.',
                    $stateReason ?? 'transaction state is unknown',
                );
            }

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: $action->rawSql,
                message: $message,
                recipe: <<<'RECIPE'
                    1. Disable the wrapping transaction: public function isTransactional(): bool { return false; }
                    2. Put each CONCURRENTLY statement in its own separate $this->addSql(...) call (never combined with ";" in one call).
                    3. Isolate CONCURRENTLY statements in a dedicated migration and ensure all_or_nothing does not wrap it in a transaction.
                    4. After a failed concurrent index build, inspect index validity and drop/rebuild an invalid index before retrying.
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                suppressionLines: $action->coveredLines(),
            );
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
