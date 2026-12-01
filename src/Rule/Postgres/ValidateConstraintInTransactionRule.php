<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Postgres;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\SqlAction;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class ValidateConstraintInTransactionRule implements RuleInterface
{
    public const RULE_ID = 'pg.validate-constraint-in-transaction';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'PostgreSQL constraint validation before releasing the ADD lock';
    }

    public function description(): string
    {
        return 'ADD CHECK/FOREIGN KEY NOT VALID retains its stronger lock until commit. VALIDATE in the same transaction scans under that lock; unknown transaction modes are treated conservatively.';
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
        /** @var list<array{table: string, constraint: ?string, action: SqlAction}> $addedConstraints */
        $addedConstraints = [];
        $previousCallIndex = null;

        foreach ($context->actions() as $action) {
            $statement = $context->statementAt($action->statementIndex);
            $inMultiStatementCall = $statement instanceof SqlStatement && $statement->inMultiStatementCall;
            // When callers build MigrationContext directly with default callIndex=0 and inMultiStatementCall=false,
            // distinct statementIndex values represent distinct addSql() calls.
            $effectiveGroup = $inMultiStatementCall
                ? 'call:'.$statement->callIndex
                : 'stmt:'.$action->statementIndex;

            if (false === $context->isTransactional && !$context->hasUnanalyzedSql && $previousCallIndex !== $effectiveGroup) {
                // Separate addSql() calls commit independently without the Doctrine wrapper.
                $addedConstraints = [];
            }
            $previousCallIndex = $effectiveGroup;

            if (null === $action->tableName) {
                continue;
            }

            $normalizedTable = MigrationContext::normalizeTableName($action->tableName, $context->dialect);
            $normalizedConstraint = null !== $action->constraintName
                ? MigrationContext::normalizeTableName($action->constraintName, $context->dialect)
                : null;

            if (SqlActionType::DropConstraint === $action->type && null !== $normalizedConstraint) {
                if (!$context->isStatementConditional($action->statementIndex)) {
                    $addedConstraints = array_values(array_filter(
                        $addedConstraints,
                        static fn (array $entry): bool => $entry['table'] !== $normalizedTable || $entry['constraint'] !== $normalizedConstraint,
                    ));
                }
                continue;
            }

            if (SqlActionType::AddConstraint === $action->type) {
                if ($action->isNotValid) {
                    $addedConstraints[] = [
                        'table' => $normalizedTable,
                        'constraint' => $normalizedConstraint,
                        'action' => $action,
                    ];
                }
                continue;
            }

            if (SqlActionType::ValidateConstraint !== $action->type || null === $normalizedConstraint) {
                continue;
            }

            $matchedAdded = null;
            foreach ($addedConstraints as $entry) {
                if (!MigrationContext::tablesMayAlias($entry['table'], $normalizedTable)) {
                    continue;
                }
                if (null === $entry['constraint'] || $entry['constraint'] === $normalizedConstraint) {
                    $matchedAdded = $entry['action'];
                    break;
                }
            }

            if (!$matchedAdded instanceof SqlAction) {
                continue;
            }

            $constraintKey = $normalizedTable."\0".$normalizedConstraint;
            $lockDescription = $matchedAdded->isForeignKey
                ? 'SHARE ROW EXCLUSIVE locks on the child and referenced parent'
                : 'an ACCESS EXCLUSIVE lock on the table';
            if (false === $context->isTransactional && $inMultiStatementCall) {
                $transactionDescription = 'both statements share a single multi-statement addSql() call, which PostgreSQL executes in one implicit transaction block';
            } elseif (null === $context->isTransactional || $context->hasUnanalyzedSql) {
                $transactionDescription = 'transaction boundaries cannot be proven from the analyzed code';
            } else {
                $transactionDescription = 'no commit separates ADD from VALIDATE';
            }

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $action->startLine,
                method: $action->method,
                sql: \sprintf('ALTER TABLE %s %s', $action->tableName, $action->rawSql),
                message: \sprintf(
                    'VALIDATE CONSTRAINT %s on %s may scan while ADD NOT VALID still holds %s; %s.',
                    $action->constraintName ?? '<unknown>',
                    $action->tableName,
                    $lockDescription,
                    $transactionDescription,
                ),
                recipe: <<<'RECIPE'
                    1. Add the CHECK or FOREIGN KEY with NOT VALID and a short lock_timeout.
                    2. Commit the ADD transaction before running VALIDATE CONSTRAINT (never combine both in one multi-statement addSql() call).
                    3. Use a later migration/deployment and ensure all_or_nothing does not combine both transactions.
                    4. Run $this->addSql('ALTER TABLE tbl VALIDATE CONSTRAINT constraint_name') with its own lock_timeout.
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $constraintKey.'|'.$action->normalizedSql, $action->actionIndex),
                suppressionLines: $action->coveredLines(),
            );
        }
    }
}
