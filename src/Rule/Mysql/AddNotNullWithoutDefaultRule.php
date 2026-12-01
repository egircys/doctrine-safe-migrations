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
final readonly class AddNotNullWithoutDefaultRule implements RuleInterface
{
    public const RULE_ID = 'mysql.add-not-null-without-default';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'MySQL/MariaDB ADD COLUMN NOT NULL without DEFAULT';
    }

    public function description(): string
    {
        return 'Adding a NOT NULL column without a DEFAULT fails under strict SQL mode or triggers locking/implicit zero-value writes on non-empty tables.';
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
            if (
                SqlActionType::AddColumn !== $action->type
                || !$action->isNotNull
                || $action->hasDefault
                || $action->isAutoIncrementOrGenerated
            ) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasEmptyTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $col = $action->columnName ?? '<unknown>';
            $normalizedTable = $action->normalizedTableName ?? '';

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                message: \sprintf(
                    'Adding NOT NULL column "%s.%s" without a DEFAULT fails on non-empty tables under strict mode or forces locking table operations.',
                    $tableName,
                    $col,
                ),
                recipe: <<<'RECIPE'
                    Option A (instant on MySQL 8.0.12+/MariaDB 10.3+): Add an explicit DEFAULT value:
                      $this->addSql("ALTER TABLE users ADD COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active', ALGORITHM=INSTANT");
                    Option B (backfill): Add the column as nullable (DEFAULT NULL), backfill rows in batches,
                      then alter to NOT NULL (requires strict SQL mode and rebuilds the table in InnoDB; use ALGORITHM=INPLACE, LOCK=NONE or gh-ost / pt-osc on large tables).
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
