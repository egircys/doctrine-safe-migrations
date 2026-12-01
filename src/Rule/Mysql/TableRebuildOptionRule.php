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
final readonly class TableRebuildOptionRule implements RuleInterface
{
    public const RULE_ID = 'mysql.table-rebuild-option';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'MySQL/MariaDB ALTER TABLE triggers full table rebuild or charset conversion';
    }

    public function description(): string
    {
        return 'CONVERT TO CHARACTER SET, ENGINE changes, ROW_FORMAT changes, and FORCE rebuild the entire table (often requiring ALGORITHM=COPY on MySQL) and can cause long locks or heavy replication lag.';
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
            if (SqlActionType::TableRebuildOption !== $action->type) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $normalizedTable = $action->normalizedTableName ?? '';
            $isMysql = Dialect::MySQL === $context->dialect;
            $optionKind = $action->rebuildOptionType ?? 'REBUILD';

            $message = match ($optionKind) {
                'CONVERT_CHARSET' => $isMysql
                    ? \sprintf('CONVERT TO CHARACTER SET on "%s" rewrites all string columns and requires ALGORITHM=COPY on MySQL InnoDB, blocking concurrent writes.', $tableName)
                    : \sprintf('CONVERT TO CHARACTER SET on "%s" rewrites all string columns and triggers a full table rebuild on MariaDB.', $tableName),
                'ENGINE' => \sprintf('Changing or re-applying ENGINE on "%s" rebuilds the entire table (and requires ALGORITHM=COPY when converting between storage engines).', $tableName),
                'ROW_FORMAT' => \sprintf('Changing ROW_FORMAT on "%s" requires rebuilding the entire table on disk.', $tableName),
                default => \sprintf('ALTER TABLE "%s" FORCE triggers a full table rebuild.', $tableName),
            };

            $recipe = $isMysql
                ? <<<'RECIPE'
                    1. On large tables, run charset/engine/row-format rebuilds via gh-ost or pt-online-schema-change instead of a blocking ALTER TABLE.
                    2. If only setting defaults for future columns (not rewriting existing rows), use DEFAULT CHARACTER SET without CONVERT TO.
                    3. If an in-place rebuild (e.g. same-engine ENGINE=InnoDB or ROW_FORMAT) is verified acceptable, add ALGORITHM=INPLACE, LOCK=NONE and suppress with "-- <reason>".
                    RECIPE
                : <<<'RECIPE'
                    1. Verify your exact MariaDB version (MariaDB 11.2+ supports online COPY with LOCK=NONE for eligible InnoDB tables; earlier versions block writes).
                    2. On large tables, monitor replication lag/disk space or use an online migration tool (pt-osc / gh-ost) or maintenance window.
                    3. If only changing defaults for future columns, use DEFAULT CHARACTER SET without CONVERT TO; otherwise suppress with "-- <reason>" once audited.
                    RECIPE;

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                message: $message,
                recipe: $recipe,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
