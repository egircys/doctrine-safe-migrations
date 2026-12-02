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
final readonly class BlockingAlterRule implements RuleInterface
{
    public const RULE_ID = 'mysql.blocking-alter';

    public function id(): string
    {
        return self::RULE_ID;
    }

    public function title(): string
    {
        return 'MySQL/MariaDB DDL requests blocking or incompatible online DDL behavior';
    }

    public function description(): string
    {
        return 'Flags LOCK=SHARED/EXCLUSIVE, MySQL ALGORITHM=COPY, MySQL ALGORITHM=INSTANT with LOCK=NONE, ADD FOREIGN KEY under default foreign_key_checks=ON, and MySQL FULLTEXT/SPATIAL index locking hazards. MariaDB COPY with LOCK=NONE is version-dependent and not assumed to have MySQL COPY restrictions.';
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
        foreach ($context->sqlStatements() as $statement) {
            $isAlterOrIndex = $statement->isAlterTable
                || (isset($statement->actions[0]) && \in_array($statement->actions[0]->type, [SqlActionType::CreateIndex, SqlActionType::DropIndex], true));

            if (!$isAlterOrIndex) {
                continue;
            }

            $tableName = $statement->tableName ?? '';
            $isNewTable = '' !== $tableName && $context->wasTableCreatedBefore($tableName, $statement->statementIndex);
            $isEmptyNewTable = '' !== $tableName && $context->wasEmptyTableCreatedBefore($tableName, $statement->statementIndex);

            $effectiveLock = $statement->lock ?? $statement->conditionalLock;
            $effectiveAlgorithm = $statement->algorithm ?? $statement->conditionalAlgorithm;
            $hasInstant = 'INSTANT' === $statement->algorithm || 'INSTANT' === $statement->conditionalAlgorithm;
            $hasNonCopyAlgorithm = \in_array($statement->algorithm, ['INPLACE', 'NOCOPY', 'INSTANT'], true)
                || \in_array($statement->conditionalAlgorithm, ['INPLACE', 'NOCOPY', 'INSTANT'], true);
            $hasLockNone = 'NONE' === $statement->lock || 'NONE' === $statement->conditionalLock;

            $blocking = [];
            // New/empty tables can avoid operational locking risk, but not invalid DDL options.
            if (Dialect::MySQL === $context->dialect) {
                if ($hasInstant && (\in_array($effectiveLock, ['NONE', 'SHARED', 'EXCLUSIVE'], true) || \in_array($statement->conditionalLock, ['NONE', 'SHARED', 'EXCLUSIVE'], true))) {
                    $blocking[] = 'MySQL ALGORITHM=INSTANT only supports LOCK=DEFAULT (omit LOCK or use LOCK=DEFAULT)';
                }
                if (('COPY' === $effectiveAlgorithm || 'COPY' === $statement->conditionalAlgorithm) && $hasLockNone) {
                    $blocking[] = 'MySQL ALGORITHM=COPY does not support LOCK=NONE';
                }
            }

            if (!$isNewTable) {
                if ('EXCLUSIVE' === $effectiveLock || 'EXCLUSIVE' === $statement->conditionalLock) {
                    $blocking[] = 'LOCK=EXCLUSIVE blocks reads and writes';
                } elseif ('SHARED' === $effectiveLock || 'SHARED' === $statement->conditionalLock) {
                    $blocking[] = 'LOCK=SHARED blocks writes';
                }

                if (Dialect::MySQL === $context->dialect && ('COPY' === $effectiveAlgorithm || 'COPY' === $statement->conditionalAlgorithm)) {
                    $blocking[] = 'ALGORITHM=COPY rebuilds the table and blocks writes';
                }

                // MariaDB 11.2+ supports online ALGORITHM=COPY only with LOCK=NONE; explicit COPY without LOCK=NONE blocks writes on earlier versions and ineligible tables.
                if (
                    Dialect::MariaDB === $context->dialect
                    && ('COPY' === $effectiveAlgorithm || 'COPY' === $statement->conditionalAlgorithm)
                    && 'NONE' !== $statement->lock
                ) {
                    $blocking[] = 'MariaDB ALGORITHM=COPY without LOCK=NONE blocks writes on MariaDB < 11.2 and when online COPY is not explicitly required';
                }
            }

            foreach ($statement->actions as $action) {
                // MySQL silently ignores inline column-level REFERENCES; MariaDB 10.5+ enforces it.
                $addsForeignKey = (SqlActionType::AddConstraint === $action->type && $action->isForeignKey)
                    || (Dialect::MariaDB === $context->dialect && SqlActionType::AddColumn === $action->type && $action->hasInlineReferences);

                if ($addsForeignKey && (!$isEmptyNewTable || $hasNonCopyAlgorithm || (Dialect::MySQL === $context->dialect && $hasLockNone))) {
                    if (Dialect::MySQL === $context->dialect) {
                        $blocking[] = 'MySQL ADD FOREIGN KEY requires ALGORITHM=COPY when foreign_key_checks=ON (blocking writes or failing under ALGORITHM=INPLACE)';
                    } elseif (
                        Dialect::MariaDB === $context->dialect
                        && $hasNonCopyAlgorithm
                    ) {
                        $algoName = $statement->algorithm ?? $statement->conditionalAlgorithm ?? 'INPLACE';
                        $blocking[] = \sprintf('MariaDB ADD FOREIGN KEY with ALGORITHM=%s fails when foreign_key_checks=ON (requires ALGORITHM=COPY unless foreign_key_checks=OFF)', $algoName);
                    }
                }

                if (Dialect::MySQL === $context->dialect && SqlActionType::AddColumn === $action->type && $action->isStoredGenerated && (!$isNewTable || $hasNonCopyAlgorithm || $hasLockNone)) {
                    $blocking[] = 'MySQL ADD COLUMN ... GENERATED ALWAYS AS (...) STORED requires ALGORITHM=COPY (fails under INPLACE/INSTANT or LOCK=NONE, or blocks writes)';
                }

                if (
                    Dialect::MySQL === $context->dialect
                    && ((SqlActionType::AddConstraint === $action->type && $action->isPrimaryKey) || (SqlActionType::AddColumn === $action->type && $action->isPrimaryKey))
                    && (!$isEmptyNewTable || $hasInstant)
                ) {
                    $blocking[] = $hasInstant
                        ? 'MySQL ADD PRIMARY KEY does not support ALGORITHM=INSTANT'
                        : 'MySQL ADD PRIMARY KEY rebuilds the InnoDB clustered index and verifies that key values are unique and NOT NULL';
                }

                if (Dialect::MySQL === $context->dialect && ('SPATIAL' === $action->indexType || 'FULLTEXT' === $action->indexType) && (!$isNewTable || $hasLockNone || $hasInstant)) {
                    if ('SPATIAL' === $action->indexType) {
                        $blocking[] = 'MySQL SPATIAL index creation does not permit concurrent DML (LOCK=NONE is unsupported; takes LOCK=SHARED)';
                    } else {
                        $blocking[] = 'MySQL FULLTEXT index creation does not permit concurrent DML (LOCK=NONE and ALGORITHM=INSTANT are unsupported) and may rebuild the table';
                    }
                }
            }

            $blocking = array_values(array_unique($blocking));
            if ([] === $blocking) {
                continue;
            }

            yield new Violation(
                ruleId: self::RULE_ID,
                severity: $this->defaultSeverity(),
                filePath: $context->filePath,
                line: $statement->startLine,
                method: $statement->method,
                sql: $statement->rawSql,
                message: \sprintf('DDL on "%s" requests blocking or incompatible online DDL behavior: %s.', '' !== $tableName ? $tableName : '<unknown>', implode('; ', $blocking)),
                recipe: <<<'RECIPE'
                    1. Check the operation against the exact database version and storage engine (MySQL 8.0/8.4 vs MariaDB).
                    2. Where supported, request ALGORITHM=INPLACE, LOCK=NONE (or MariaDB ALGORITHM=NOCOPY, LOCK=NONE) so unsupported concurrency fails explicitly.
                    3. For MySQL instant-eligible operations, use ALGORITHM=INSTANT without LOCK=NONE (omit LOCK or use LOCK=DEFAULT).
                    4. For COPY or blocking index operations on large tables, plan a maintenance window or verify an external schema-change workflow, including its foreign-key restrictions.
                    RECIPE,
                fingerprint: Violation::computeFingerprint(self::RULE_ID, $statement->normalizedSql),
                suppressionLines: $statement->coveredLines(),
            );
        }
    }
}
