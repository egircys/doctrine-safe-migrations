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
final readonly class BlockingConstraintRule implements RuleInterface
{
    public const RULE_ID = 'pg.blocking-constraint';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL blocking CHECK, UNIQUE, PRIMARY KEY, or EXCLUDE constraint';
    }

    public function description(): string
    {
        return 'Adding CHECK without NOT VALID, UNIQUE/PRIMARY KEY without USING INDEX, or EXCLUDE scans the table or builds an index under ACCESS EXCLUSIVE. PRIMARY KEY USING INDEX also requires review because nullable key columns can trigger a full-table scan.';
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
            if (!$action->isAlterTableAction) {
                continue;
            }

            if (SqlActionType::AddConstraint !== $action->type && SqlActionType::AddColumn !== $action->type) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasEmptyTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $normalizedTable = $action->normalizedTableName ?? '';
            $issues = [];

            if ($action->isCheck && !$action->isNotValid) {
                $issues[] = [
                    'kind' => 'CHECK',
                    'message' => \sprintf(
                        'Adding CHECK constraint on "%s" without NOT VALID scans the entire table under an ACCESS EXCLUSIVE lock.',
                        $tableName,
                    ),
                    'recipe' => <<<'RECIPE'
                        1. Add the CHECK constraint as NOT VALID with a short lock_timeout:
                           $this->addSql('ALTER TABLE tbl ADD CONSTRAINT chk_name CHECK (expr) NOT VALID');
                        2. Commit the ADD transaction (ensure all_or_nothing does not combine ADD and VALIDATE).
                        3. In a later transaction with its own lock_timeout, validate without blocking reads/writes:
                           $this->addSql('ALTER TABLE tbl VALIDATE CONSTRAINT chk_name');
                        RECIPE,
                ];
            }

            if ($action->isUnique && !$action->usesExistingIndex) {
                $issues[] = [
                    'kind' => 'UNIQUE',
                    'message' => \sprintf(
                        'Adding UNIQUE constraint on "%s" without USING INDEX builds the backing index non-concurrently under an ACCESS EXCLUSIVE lock.',
                        $tableName,
                    ),
                    'recipe' => <<<'RECIPE'
                        1. In a non-transactional migration (isTransactional() => false) with lock_timeout, build the index concurrently:
                           $this->addSql('CREATE UNIQUE INDEX CONCURRENTLY uq_tbl_col ON tbl (col)');
                        2. Attach the existing index as a constraint (metadata-only, brief ACCESS EXCLUSIVE lock):
                           $this->addSql('ALTER TABLE tbl ADD CONSTRAINT uq_tbl_col UNIQUE USING INDEX uq_tbl_col');
                        RECIPE,
                ];
            }

            if ($action->isPrimaryKey) {
                $issues[] = [
                    'kind' => 'PRIMARY KEY',
                    'message' => $action->usesExistingIndex ? \sprintf(
                        'Adding PRIMARY KEY USING INDEX on "%s" may scan the entire table under an ACCESS EXCLUSIVE lock when index columns are not already NOT NULL. The existing index columns and their nullability are not established by this migration.',
                        $tableName,
                    ) : \sprintf(
                        'Adding PRIMARY KEY constraint on "%s" without USING INDEX builds the backing index non-concurrently and verifies NOT NULL under an ACCESS EXCLUSIVE lock.',
                        $tableName,
                    ),
                    'recipe' => $action->usesExistingIndex ? <<<'RECIPE'
                        1. Inspect every key column of the existing index and verify that each is already NOT NULL.
                        2. If needed, establish NOT NULL using CHECK ... NOT VALID, committed validation, and a separate SET NOT NULL command.
                        3. With a short lock_timeout, attach the verified index: $this->addSql('ALTER TABLE tbl ADD CONSTRAINT pk_tbl PRIMARY KEY USING INDEX pk_tbl');
                        4. Suppress this finding only with a reason recording the verified index and NOT NULL prerequisites.
                        RECIPE : <<<'RECIPE'
                        1. Ensure key columns are already NOT NULL (via CHECK ... NOT VALID, committed VALIDATE, then SET NOT NULL on PG 12+).
                        2. In a non-transactional migration with lock_timeout, create the unique index concurrently:
                           $this->addSql('CREATE UNIQUE INDEX CONCURRENTLY pk_tbl ON tbl (id)');
                        3. Promote the index to a primary key with a short lock_timeout:
                           $this->addSql('ALTER TABLE tbl ADD CONSTRAINT pk_tbl PRIMARY KEY USING INDEX pk_tbl');
                        RECIPE,
                ];
            }

            if ($action->isExclude) {
                $issues[] = [
                    'kind' => 'EXCLUDE',
                    'message' => \sprintf(
                        'Adding EXCLUDE constraint on "%s" builds its backing index non-concurrently under an ACCESS EXCLUSIVE lock.',
                        $tableName,
                    ),
                    'recipe' => <<<'RECIPE'
                        1. PostgreSQL does not support CONCURRENTLY or USING INDEX for EXCLUDE constraints.
                        2. Set a strict lock_timeout, verify table size/traffic impact, and schedule during a low-traffic window.
                        3. Once audited, suppress explicitly with a reason:
                           // safe-migrations:ignore pg.blocking-constraint -- Small table / maintenance window verified
                        RECIPE,
                ];
            }

            foreach ($issues as $issue) {
                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: $issue['message'],
                    recipe: $issue['recipe'],
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$issue['kind'].'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
            }
        }
    }
}
