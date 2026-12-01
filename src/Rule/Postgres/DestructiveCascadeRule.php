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
final readonly class DestructiveCascadeRule implements RuleInterface
{
    public const RULE_ID = 'pg.destructive-cascade';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL CASCADE silently drops or truncates dependent objects';
    }

    public function description(): string
    {
        return 'Using CASCADE with DROP or TRUNCATE silently removes dependent views, foreign keys, triggers, indexes, or wipes referencing tables without listing them explicitly.';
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
            if (!$action->hasCascade) {
                continue;
            }

            if (SqlActionType::DropTable === $action->type) {
                if ($action->isTemporary) {
                    continue;
                }
                $existingTargets = array_values(array_filter(
                    $action->tableNames,
                    static fn (string $table): bool => !$context->wasTableCreatedBefore($table, $action->statementIndex),
                ));
                if ([] !== $action->tableNames && [] === $existingTargets) {
                    continue;
                }
            } elseif (\in_array($action->type, [SqlActionType::DropColumn, SqlActionType::DropConstraint], true)) {
                $tableName = $action->tableName ?? '';
                if ('' !== $tableName && $context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
                    continue;
                }
            } elseif (!\in_array($action->type, [SqlActionType::DropIndex, SqlActionType::TruncateTable, SqlActionType::Other], true)) {
                continue;
            }

            $sql = $action->isAlterTableAction && null !== $action->tableName
                ? \sprintf('ALTER TABLE %s %s', $action->tableName, $action->rawSql)
                : $action->rawSql;
            $fingerprintInput = $action->isAlterTableAction && null !== $action->normalizedTableName
                ? $action->normalizedTableName.'|'.$action->normalizedSql
                : $action->normalizedSql;

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: $sql,
                message: 'CASCADE silently drops or truncates dependent database objects (views, foreign keys, triggers, or child tables) not explicitly listed in this migration.',
                recipe: <<<'RECIPE'
                    1. Omit CASCADE (or use RESTRICT) so PostgreSQL refuses the operation if unexpected dependencies exist.
                    2. Explicitly list and drop/update each dependent view, constraint, or child table in controlled steps.
                    3. If CASCADE was audited against production dependencies, suppress with "-- <reason>".
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $fingerprintInput, $action->isAlterTableAction ? $action->actionIndex : null),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
