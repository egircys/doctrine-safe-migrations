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
final readonly class DropTableRule implements RuleInterface
{
    public const RULE_ID = 'generic.drop-table';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'Unsafe DROP TABLE during rolling deploys';
    }

    public function description(): string
    {
        return 'Dropping a table immediately breaks active application instances still querying it during a rolling deployment.';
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
            if (SqlActionType::DropTable !== $action->type || $action->isTemporary) {
                continue;
            }

            $existingTargets = array_values(array_filter(
                $action->tableNames,
                static fn (string $table): bool => !$context->wasTableCreatedBefore($table, $action->statementIndex),
            ));

            if ([] !== $action->tableNames && [] === $existingTargets) {
                continue;
            }

            $tablesLabel = [] !== $existingTargets ? implode(', ', $existingTargets) : 'table';

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: $action->rawSql,
                message: \sprintf(
                    'DROP TABLE on "%s" breaks running application containers during rolling deploys and causes irreversible data loss.',
                    $tablesLabel,
                ),
                recipe: <<<'RECIPE'
                    1. Deploy app changes that remove all ORM entity references and queries to this table first.
                    2. Wait until all old containers/workers have drained and verify zero reads/writes.
                    3. Run DROP TABLE in a separate follow-up migration and suppress with an audit reason:
                       // safe-migrations:ignore generic.drop-table -- Entity removed in release X.Y, zero traffic verified
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
