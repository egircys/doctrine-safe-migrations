<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Generic;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class RenameTableOrColumnRule implements RuleInterface
{
    public const RULE_ID = 'generic.rename-table-or-column';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'Unsafe RENAME TABLE or RENAME COLUMN';
    }

    public function description(): string
    {
        return 'Renaming a table or column in place breaks active containers expecting the old schema name during rolling deploys.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::High;
    }

    public function supports(Dialect $dialect): bool
    {
        return true;
    }

    public function analyze(MigrationContext $context): iterable
    {
        foreach ($context->actions() as $action) {
            if (SqlActionType::RenameTable === $action->type && !$action->isAlterTableAction) {
                $existingRenames = array_values(array_filter(
                    $action->renames,
                    static fn (array $r): bool => !$context->wasTableCreatedBefore($r['from'], $action->statementIndex),
                ));
                if ([] !== $action->renames && [] === $existingRenames) {
                    continue;
                }

                $pairs = array_map(
                    static fn (array $r): string => \sprintf('%s -> %s', $r['from'], $r['to']),
                    [] !== $existingRenames ? $existingRenames : $action->renames,
                );
                $label = [] !== $pairs ? implode(', ', $pairs) : 'table';

                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: $action->rawSql,
                    message: \sprintf(
                        'RENAME TABLE (%s) breaks running application instances querying the original table name during rolling deploys.',
                        $label,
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
            if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                continue;
            }

            $normalizedTable = $action->normalizedTableName ?? '';

            if (SqlActionType::RenameTable === $action->type) {
                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: \sprintf(
                        'Renaming table "%s" to "%s" breaks running application containers during rolling deploys.',
                        $tableName,
                        $action->newName ?? '<unknown>',
                    ),
                    recipe: $this->recipe(),
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (SqlActionType::RenameColumn === $action->type) {
                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: \sprintf(
                        'Renaming column "%s.%s" to "%s" breaks active Doctrine ORM hydration during rolling deploys.',
                        $tableName,
                        $action->columnName ?? '<unknown>',
                        $action->newName ?? '<unknown>',
                    ),
                    recipe: $this->recipe(),
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
                continue;
            }

            if (
                SqlActionType::ChangeColumn === $action->type
                && null !== $action->columnName
                && null !== $action->newName
                && $this->normalizeColumnName($action->columnName, $context->dialect) !== $this->normalizeColumnName($action->newName, $context->dialect)
            ) {
                yield new Violation(
                    ruleId: self::RULE_ID,
                    severity: $this->defaultSeverity(),
                    filePath: $context->filePath,
                    line: $action->startLine,
                    method: $action->method,
                    sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                    message: \sprintf(
                        'CHANGE COLUMN renames "%s.%s" to "%s", breaking active Doctrine ORM queries during rolling deploys.',
                        $tableName,
                        $action->columnName,
                        $action->newName,
                    ),
                    recipe: $this->recipe(),
                    fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                    suppressionLines: $action->coveredLines(),
                );
            }
        }
    }

    private function normalizeColumnName(string $name, Dialect $dialect): string
    {
        $trimmed = trim($name);
        $length = \strlen($trimmed);
        if ($length >= 2 && ('`' === $trimmed[0] || '"' === $trimmed[0]) && $trimmed[0] === $trimmed[$length - 1]) {
            $unquoted = str_replace($trimmed[0].$trimmed[0], $trimmed[0], substr($trimmed, 1, -1));

            return $dialect->isMysqlFamily() ? strtolower($unquoted) : $unquoted;
        }

        return strtolower($trimmed);
    }

    private function recipe(): string
    {
        return <<<'RECIPE'
            Use the expand-and-contract pattern instead of an in-place rename:
            1. Add the new column/table (nullable) and dual-write both old and new names in application code.
            2. Backfill historical rows in bounded batches.
            3. Switch reads to the new name and deploy; drop the old column/table in a later cleanup migration.
            RECIPE;
    }
}
