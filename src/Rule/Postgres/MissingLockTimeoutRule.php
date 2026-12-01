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
        return 'Running DDL without SET lock_timeout risks queueing all production queries behind a blocked lock acquisition.';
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
        $hasValidLockTimeoutBeforeDdl = false;
        $firstDdl = null;

        foreach ($context->sqlStatements() as $statement) {
            foreach ($statement->actions as $action) {
                if (SqlActionType::SetLockTimeout === $action->type && $action->isValidLockTimeout) {
                    $hasValidLockTimeoutBeforeDdl = true;
                }
            }

            if ($statement->isDdl) {
                $firstDdl = $statement;
                break;
            }
        }

        if (!$firstDdl instanceof SqlStatement || $hasValidLockTimeoutBeforeDdl) {
            return;
        }

        $suppressionLines = array_values(array_unique(array_merge(
            $firstDdl->coveredLines(),
            [$context->upMethodLine, $context->classLine],
        )));

        yield new Violation(
            ruleId: self::RULE_ID,
            severity: $this->defaultSeverity(),
            filePath: $context->filePath,
            line: $firstDdl->startLine,
            method: $firstDdl->method,
            sql: $this->excerpt($firstDdl),
            message: 'DDL migration does not set an explicit PostgreSQL lock_timeout before its first DDL statement, risking lock queue pile-ups in production.',
            recipe: <<<'RECIPE'
                1. Set a short lock_timeout at the start of up() (or preUp()) before any DDL statement:
                   $this->addSql("SET lock_timeout = '2s'");
                2. Inside transactional migrations you may use SET LOCAL lock_timeout = '2s'.
                3. Pair with a deployment retry policy so the migration fails fast instead of blocking live traffic.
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
