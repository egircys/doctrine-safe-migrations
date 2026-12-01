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
final readonly class AddForeignKeyWithoutNotValidRule implements RuleInterface
{
    public const RULE_ID = 'pg.add-foreign-key-without-not-valid';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL ADD FOREIGN KEY without NOT VALID';
    }

    public function description(): string
    {
        return 'Adding a validated foreign key takes SHARE ROW EXCLUSIVE locks on both child and referenced parent tables while scanning all existing rows.';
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
            if (!$action->isAlterTableAction) {
                continue;
            }

            $isValidatedFkConstraint = SqlActionType::AddConstraint === $action->type
                && $action->isForeignKey
                && !$action->isNotValid;

            $isInlineValidatedFk = SqlActionType::AddColumn === $action->type
                && $action->hasInlineReferences
                && !$action->isNotValid;

            if (!$isValidatedFkConstraint && !$isInlineValidatedFk) {
                continue;
            }

            $tableName = $action->tableName ?? '';
            $normalizedTable = $action->normalizedTableName ?? '';
            $constraintLabel = null !== $action->constraintName
                ? \sprintf('constraint "%s" on "%s"', $action->constraintName, $tableName)
                : \sprintf('foreign key on "%s"', $tableName);

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: \sprintf('ALTER TABLE %s %s', $tableName, $action->rawSql),
                message: \sprintf(
                    'Adding %s without NOT VALID holds SHARE ROW EXCLUSIVE locks on both "%s" and the referenced table during full validation.',
                    $constraintLabel,
                    $tableName,
                ),
                recipe: <<<'RECIPE'
                    1. Add the foreign key with NOT VALID and a short lock_timeout:
                       $this->addSql('ALTER TABLE child ADD CONSTRAINT fk_name FOREIGN KEY (parent_id) REFERENCES parent (id) NOT VALID');
                    2. Commit before validation; use a later migration/deployment without an all_or_nothing wrapper spanning both.
                    3. With its own lock_timeout, run $this->addSql('ALTER TABLE child VALIDATE CONSTRAINT fk_name');
                    4. Separate addSql calls inside one transaction retain the ADD lock throughout validation.
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $normalizedTable.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
