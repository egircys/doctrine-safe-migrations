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
final readonly class ModifyOrChangeColumnRule implements RuleInterface
{
    public const RULE_ID = 'mysql.modify-or-change-column';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'MySQL/MariaDB MODIFY or CHANGE COLUMN may force ALGORITHM=COPY';
    }

    public function description(): string
    {
        return 'MODIFY COLUMN and CHANGE COLUMN frequently trigger a full blocking table copy (ALGORITHM=COPY) depending on data type, charset, or nullability changes.';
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
                SqlActionType::ModifyColumn !== $action->type
                && SqlActionType::ChangeColumn !== $action->type
            ) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $verb = SqlActionType::ChangeColumn === $action->type ? 'CHANGE COLUMN' : 'MODIFY COLUMN';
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
                    '%s on "%s.%s" can trigger a full blocking table copy (ALGORITHM=COPY) depending on the column definition change.',
                    $verb,
                    $tableName,
                    $col,
                ),
                recipe: <<<'RECIPE'
                    1. Test against a staging copy with explicit ALGORITHM=INPLACE, LOCK=NONE so MySQL fails fast if COPY is required.
                    2. For type/charset/length-boundary changes that force COPY on large tables, use expand-and-contract
                       (new column + dual-write + backfill) or an online schema migration tool (gh-ost / pt-online-schema-change).
                    3. If verified INPLACE-safe (e.g. VARCHAR widening within 1-byte/2-byte boundary), suppress with "-- <reason>".
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
