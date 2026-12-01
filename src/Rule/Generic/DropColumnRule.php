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
final readonly class DropColumnRule implements RuleInterface
{
    public const RULE_ID = 'generic.drop-column';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'Unsafe DROP COLUMN breaks ORM entity hydration';
    }

    public function description(): string
    {
        return 'Doctrine ORM selects every mapped column explicitly; dropping a column before old containers drain causes runtime SQL errors.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::Critical;
    }

    public function supports(Dialect $dialect): bool
    {
        return true;
    }

    public function analyze(MigrationContext $context): iterable
    {
        foreach ($context->actions() as $action) {
            if (SqlActionType::DropColumn !== $action->type) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            if ($context->wasTableCreatedBefore($tableName, $action->statementIndex)) {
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
                    'Dropping column "%s.%s" breaks active Doctrine ORM hydration on running app instances before old containers drain.',
                    $tableName,
                    $col,
                ),
                recipe: <<<'RECIPE'
                    1. Release 1: Remove the Doctrine property/mapping (make column nullable first if needed) and deploy.
                    2. Confirm all running containers and async workers no longer select or write this column.
                    3. Release 2: Drop the column in a dedicated migration with an audited suppression:
                       // safe-migrations:ignore generic.drop-column -- Mapping removed in release X.Y
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
