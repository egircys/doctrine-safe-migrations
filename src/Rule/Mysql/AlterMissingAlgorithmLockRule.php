<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule\Mysql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class AlterMissingAlgorithmLockRule implements RuleInterface
{
    public const RULE_ID = 'mysql.alter-missing-algorithm-lock';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'MySQL/MariaDB ALTER TABLE missing explicit ALGORITHM / LOCK clauses';
    }

    public function description(): string
    {
        return 'Without explicit ALGORITHM and LOCK clauses, MySQL/MariaDB may silently fall back to a blocking ALGORITHM=COPY table rebuild.';
    }

    public function defaultSeverity(): Severity
    {
        return Severity::Warning;
    }

    public function supports(Dialect $dialect): bool
    {
        return $dialect->isMysqlFamily();
    }

    public function analyze(MigrationContext $context): iterable
    {
        foreach ($context->sqlStatements() as $statement) {
            if (!$statement->isAlterTable) {
                continue;
            }

            $tableName = $statement->tableName ?? '';
            if ($context->wasTableCreatedBefore($tableName, $statement->statementIndex)) {
                continue;
            }

            $modifiesSchema = false;
            foreach ($statement->actions as $action) {
                if ($action->modifiesSchemaStructure()) {
                    $modifiesSchema = true;
                    break;
                }
            }

            if (!$modifiesSchema) {
                continue;
            }

            if ('INSTANT' === $statement->algorithm) {
                continue;
            }

            // On MySQL, explicit ALGORITHM=COPY with LOCK=DEFAULT is already reported as High by mysql.blocking-alter.
            if (Dialect::MySQL === $context->dialect && 'COPY' === $statement->algorithm && null !== $statement->lock) {
                continue;
            }

            $hasExplicitAlgorithm = null !== $statement->algorithm && 'DEFAULT' !== $statement->algorithm;
            $hasExplicitLock = null !== $statement->lock && 'DEFAULT' !== $statement->lock;

            if ($hasExplicitAlgorithm && $hasExplicitLock) {
                continue;
            }

            $missing = [];
            if (!$hasExplicitAlgorithm) {
                $missing[] = 'DEFAULT' === $statement->algorithm ? 'non-DEFAULT ALGORITHM' : 'ALGORITHM';
            }
            if (!$hasExplicitLock) {
                $missing[] = 'DEFAULT' === $statement->lock ? 'non-DEFAULT LOCK' : 'LOCK';
            }

            $recipe = Dialect::MariaDB === $context->dialect
                ? <<<'RECIPE'
                    1. Make lock/copy behavior explicit so MariaDB fails fast instead of silently rebuilding the table:
                       $this->addSql('ALTER TABLE tbl ADD INDEX idx_col (col), ALGORITHM=INPLACE, LOCK=NONE');
                       (Or ALGORITHM=INSTANT / ALGORITHM=NOCOPY where supported by MariaDB.)
                    2. For operations requiring COPY on large tables, use gh-ost or pt-online-schema-change.
                    RECIPE
                : <<<'RECIPE'
                    1. Make lock/copy behavior explicit so MySQL fails fast instead of silently falling back to ALGORITHM=COPY:
                       $this->addSql('ALTER TABLE tbl ADD INDEX idx_col (col), ALGORITHM=INPLACE, LOCK=NONE');
                       (Or use ALGORITHM=INSTANT alone for instant-eligible column additions on MySQL 8.0+.)
                    2. For operations that cannot run INPLACE with LOCK=NONE on large tables, use gh-ost or pt-online-schema-change.
                    RECIPE;

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $statement->startLine,
                method: $statement->method,
                sql: $statement->rawSql,
                message: \sprintf(
                    'ALTER TABLE "%s" omits explicit %s clause(s); %s may silently fall back to a blocking table copy.',
                    $tableName,
                    implode(' and ', $missing),
                    Dialect::MariaDB === $context->dialect ? 'MariaDB' : 'MySQL',
                ),
                recipe: $recipe,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $statement->normalizedSql),
                suppressionLines: $statement->coveredLines(),
            );
        }
    }
}
