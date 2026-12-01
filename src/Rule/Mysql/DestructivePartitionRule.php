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
final readonly class DestructivePartitionRule implements RuleInterface
{
    public const RULE_ID = 'mysql.destructive-partition';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'Destructive MySQL/MariaDB DROP or TRUNCATE PARTITION';
    }

    public function description(): string
    {
        return 'DROP PARTITION and TRUNCATE PARTITION irreversibly delete all rows stored in the targeted partition(s) and cannot be rolled back.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::Critical;
    }

    public function supports(Dialect $dialect): bool
    {
        return $dialect->isMysqlFamily();
    }

    public function analyze(MigrationContext $context): iterable
    {
        foreach ($context->actions() as $action) {
            if (SqlActionType::DropPartition !== $action->type && SqlActionType::TruncatePartition !== $action->type) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $operation = SqlActionType::DropPartition === $action->type ? 'DROP PARTITION' : 'TRUNCATE PARTITION';
            $partition = $action->partitionName ?? '<unknown>';
            $normalizedTable = $action->normalizedTableName ?? '';

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                message: \sprintf(
                    '%s "%s" on "%s" permanently deletes all rows in the partition and cannot be rolled back.',
                    $operation,
                    $partition,
                    $tableName,
                ),
                recipe: <<<'RECIPE'
                    1. Archive or verify retention policy for the target partition before deleting its data.
                    2. Confirm application queries no longer depend on rows stored in this partition.
                    3. If this is an audited retention/cleanup migration, suppress explicitly with a reason:
                       // safe-migrations:ignore mysql.destructive-partition -- Partition retention expired and archived
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
