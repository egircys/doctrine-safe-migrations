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
final readonly class MissingLockTimeoutRule implements RuleInterface
{
    public const RULE_ID = 'pg.missing-lock-timeout';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL DDL migration missing explicit lock_timeout';
    }

    public function description(): string
    {
        return 'Every DDL statement needs an effective positive lock_timeout; resets and SET LOCAL outside a transaction do not provide that protection.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::Warning;
    }

    public function supports(Dialect $dialect): bool
    {
        return Dialect::PostgreSQL === $dialect;
    }

    public function analyze(MigrationContext $context): iterable
    {
        $hasEffectiveLockTimeout = false;
        $firstUnprotectedDdl = null;
        $hasUnlocatedUnknownSql = $context->hasUnanalyzedSql && [] === $context->unanalyzedStatementIndexes;
        $hasUnmodeledTransactionChange = $hasUnlocatedUnknownSql;

        foreach ($context->sqlStatements() as $statement) {
            if (\in_array($statement->statementIndex, $context->unanalyzedStatementIndexes, true)) {
                $hasEffectiveLockTimeout = false;
                $hasUnmodeledTransactionChange = true;
            }

            foreach ($statement->actions as $action) {
                if (SqlActionType::SetLockTimeout !== $action->type) {
                    continue;
                }

                if ($action->isLocalLockTimeout && false === $context->isTransactional && !$hasUnmodeledTransactionChange) {
                    // PostgreSQL ignores SET LOCAL outside a transaction block.
                    continue;
                }

                if (!$action->isValidLockTimeout) {
                    // A conditional reset can still remove a previously proven timeout.
                    $hasEffectiveLockTimeout = false;
                } elseif (
                    !$hasUnlocatedUnknownSql
                    && [] === $statement->unanalyzedReasons
                    && !$context->isStatementConditional($action->statementIndex)
                    && (!$action->isLocalLockTimeout || (true === $context->isTransactional && !$hasUnmodeledTransactionChange))
                ) {
                    $hasEffectiveLockTimeout = true;
                }
            }

            if ($statement->isDdl && !$hasEffectiveLockTimeout) {
                $firstUnprotectedDdl = $statement;
                break;
            }
        }

        if (!$firstUnprotectedDdl instanceof SqlStatement) {
            return;
        }

        $suppressionLines = array_values(array_unique(array_merge(
            $firstUnprotectedDdl->coveredLines(),
            [$context->upMethodLine, $context->classLine],
        )));

        yield new Violation(
            ruleId: self::RULE_ID,
            severity: $this->defaultSeverity(),
            filePath: $context->filePath,
            line: $firstUnprotectedDdl->startLine,
            method: $firstUnprotectedDdl->method,
            sql: $this->excerpt($firstUnprotectedDdl),
            message: 'This DDL statement has no proven effective positive PostgreSQL lock_timeout, risking lock queue pile-ups in production.',
            recipe: <<<'RECIPE'
                1. Set a short timeout before DDL: $this->addSql("SET SESSION lock_timeout = '2s'");
                2. Use SET LOCAL only when the DDL executes in the same known transaction.
                3. Keep the positive timeout effective for every DDL statement; restore session settings after the migration.
                4. Pair with a deployment retry policy so blocked lock acquisition fails fast.
                RECIPE,
            fingerprint: Violation::computeFingerprint(self::RULE_ID, $context->className.'|missing-lock-timeout'),
            suppressionLines: $suppressionLines,
        );
    }

    private function excerpt(SqlStatement $statement): string
    {
        $sql = $statement->rawSql;
        if (\strlen($sql) > 120) {
            return substr($sql, 0, 117).'...';
        }

        return $sql;
    }
}
