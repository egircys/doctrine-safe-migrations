<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Mysql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class AddUniqueIndexRule implements RuleInterface
{
    public const RULE_ID = 'mysql.add-unique-index';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'MySQL/MariaDB ADD UNIQUE INDEX risks deploy failures and lock contention';
    }

    public function description(): string
    {
        return 'Adding a UNIQUE index on an existing table fails mid-deploy if duplicate rows exist and increases duplicate-check lock contention.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::High;
    }

    public function supports(Dialect $dialect): bool
    {
        return $dialect->isMysqlFamily();
    }

    public function analyze(MigrationContext $context): iterable
    {
        foreach ($context->actions() as $action) {
            if (SqlActionType::CreateIndex === $action->type) {
                if (!$action->isUnique) {
                    continue;
                }

                $tableName = $action->tableName ?? '';
                if ($context->wasEmptyTableCreatedBefore($tableName, $action->statementIndex)) {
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
                        'CREATE UNIQUE INDEX on "%s" can fail mid-deploy on existing duplicate rows and increase lock contention during index creation.',
                        '' !== $tableName ? $tableName : '<unknown>',
                    ),
                    recipe: $this->recipe(),
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (!$action->isAlterTableAction) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasEmptyTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $addsUnique = (SqlActionType::AddIndex === $action->type && $action->isUnique)
                || (SqlActionType::AddConstraint === $action->type && $action->isUnique)
                || (SqlActionType::AddColumn === $action->type && $action->isUnique);

            if (!$addsUnique) {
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
                    'Adding a UNIQUE index/constraint on "%s" can abort deployment on duplicate data and cause elevated lock contention.',
                    $tableName,
                ),
                recipe: $this->recipe(),
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }

    private function recipe(): string
    {
        return <<<'RECIPE'
            1. Audit and deduplicate existing rows first (SELECT col, COUNT(*) FROM tbl GROUP BY col HAVING COUNT(*) > 1).
            2. Enforce uniqueness at the application layer before adding the DB constraint.
            3. Add the index with explicit ALGORITHM=INPLACE, LOCK=NONE (or gh-ost / pt-osc on large tables),
               then suppress with an audit reason: // safe-migrations:ignore mysql.add-unique-index -- Deduplicated & verified
            RECIPE;
    }
}
