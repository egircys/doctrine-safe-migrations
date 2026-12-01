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
final readonly class TruncateTableRule implements RuleInterface
{
    public const RULE_ID = 'generic.truncate-table';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'Destructive TRUNCATE TABLE statement';
    }

    public function description(): string
    {
        return 'TRUNCATE wipes all table data irreversibly and acquires an exclusive lock that blocks concurrent reads and writes.';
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
            if (SqlActionType::TruncateTable !== $action->type) {
                continue;
            }

            $tablesLabel = [] !== $action->tableNames ? implode(', ', $action->tableNames) : 'table';

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: $action->rawSql,
                message: \sprintf(
                    'TRUNCATE on "%s" permanently wipes all rows and acquires a heavy table lock (ACCESS EXCLUSIVE / metadata lock).',
                    $tablesLabel,
                ),
                recipe: <<<'RECIPE'
                    1. Avoid TRUNCATE inside schema migrations; it cannot be rolled back safely on MySQL and blocks all traffic.
                    2. Delete stale rows in bounded primary-key batches via a Symfony console command:
                       DELETE FROM table_name WHERE id BETWEEN :start AND :end;
                    3. If truncating an intentional scratch/cache table during maintenance, suppress with "-- <reason>".
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $action->normalizedSql),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
