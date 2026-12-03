<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Analyzer;

use Egircys\DoctrineSafeMigrations\Ast\MigrationParserInterface;
use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedMigration;
use Egircys\DoctrineSafeMigrations\Ast\Model\InlineSuppression;
use Egircys\DoctrineSafeMigrations\Ast\TransactionalState;
use Egircys\DoctrineSafeMigrations\Baseline\Baseline;
use Egircys\DoctrineSafeMigrations\Baseline\BaselineRepositoryInterface;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Exception\MigrationParseException;
use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\ParseError;
use Egircys\DoctrineSafeMigrations\Result\RuleMetadata;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\DiagnosticRules;
use Egircys\DoctrineSafeMigrations\Rule\RuleRegistryInterface;
use Egircys\DoctrineSafeMigrations\Sql\SqlSplitterInterface;

/**
 * @internal
 */
final readonly class MigrationAnalyzer implements MigrationAnalyzerInterface
{
    public function __construct(
        private MigrationParserInterface $migrationParser,
        private SqlSplitterInterface $sqlSplitter,
        private RuleRegistryInterface $ruleRegistry,
        private BaselineRepositoryInterface $baselineRepository,
    ) {
    }

    public function analyzeFiles(array $filePaths, CheckConfig $config, ?Baseline $baseline = null): AnalysisReport
    {
        $effectiveRegistry = $this->ruleRegistry->withAdditionalRules($config->customRules);
        $knownRuleIds = $effectiveRegistry->suppressibleRuleIds();
        $activeRules = $effectiveRegistry->forDialect($config->dialect, $config->disabledRules);

        $allActiveViolations = [];
        $allSuppressedViolations = [];
        $parseErrors = [];
        $analyzedMigrations = 0;

        foreach ($filePaths as $filePath) {
            $displayPath = $this->toDisplayPath($filePath, $config->workingDirectory);

            try {
                $migration = $this->migrationParser->parseFile($filePath, $knownRuleIds);
            } catch (MigrationParseException $e) {
                $parseErrors[] = new ParseError($displayPath, $e->getMessage());
                continue;
            }

            if (!$migration instanceof ExtractedMigration) {
                continue;
            }

            ++$analyzedMigrations;
            $fileViolations = [];

            foreach ($migration->invalidSuppressions as $invalid) {
                $fileViolations[] = new Violation(
                    ruleId: DiagnosticRules::INVALID_SUPPRESSION,
                    severity: Severity::High,
                    filePath: $displayPath,
                    line: $invalid->line,
                    method: 'comment',
                    sql: $invalid->rawComment,
                    message: $invalid->message,
                    recipe: <<<'RECIPE'
                        Use the mandatory reason format on the target statement, the line immediately above it, or at file scope:
                          // safe-migrations:ignore <rule-id> -- Explain why this migration is verified safe
                          // safe-migrations:ignore-next-line <rule-id> -- Explain why this migration is verified safe
                          // safe-migrations:ignore-file <rule-id> -- Explain why this entire migration file is verified safe
                        RECIPE,
                    fingerprint: Violation::computeFingerprint(DiagnosticRules::INVALID_SUPPRESSION, $invalid->rawComment.'|'.$invalid->line),
                    isInvalidSuppression: true,
                );
            }

            $parsedStatements = [];
            $statementIndex = 0;
            $callIndex = 0;
            $conditionalStatementIndexes = [];
            $hasUnanalyzedSql = false;
            $unanalyzedStatementIndexes = [];

            foreach ($migration->sqlCalls as $call) {
                $currentCallIndex = $callIndex++;
                if (!$call->isResolved()) {
                    $hasUnanalyzedSql = true;
                    $unanalyzedStatementIndexes[] = $statementIndex;
                    $expr = $call->unanalyzedExpression ?? '<dynamic>';
                    $reason = $call->unanalyzedReason ?? 'Dynamic SQL passed to addSql() cannot be statically analyzed.';

                    $fileViolations[] = new Violation(
                        ruleId: DiagnosticRules::UNANALYZED_SQL,
                        severity: Severity::Warning,
                        filePath: $displayPath,
                        line: $call->startLine,
                        method: $call->method,
                        sql: $expr,
                        message: \sprintf('UNANALYZED SQL: %s', $reason),
                        recipe: <<<'RECIPE'
                            1. Prefer static SQL string literals, heredocs/nowdocs, or literal concatenations in $this->addSql(...).
                            2. Review helper methods, direct database calls, and dynamic SQL that the analyzer cannot follow.
                            3. If this path is intentional, audit its SQL and transaction behavior and document your review:
                               // safe-migrations:ignore analysis.unanalyzed-sql -- Audited SQL and transaction behavior in this execution path
                            RECIPE,
                        fingerprint: Violation::computeFingerprint(DiagnosticRules::UNANALYZED_SQL, $call->method.'|'.$expr),
                        suppressionLines: $call->coveredLines(),
                        isUnanalyzed: true,
                    );
                    continue;
                }

                $statements = $this->sqlSplitter->split(
                    sql: $call->sql ?? '',
                    dialect: $config->dialect,
                    method: $call->method,
                    startLine: $call->startLine,
                    endLine: $call->endLine,
                    statementIndexStart: $statementIndex,
                );
                $inMultiStatementCall = \count($statements) > 1;

                foreach ($statements as $stmt) {
                    $annotatedStmt = new SqlStatement(
                        rawSql: $stmt->rawSql,
                        normalizedSql: $stmt->normalizedSql,
                        method: $stmt->method,
                        startLine: $stmt->startLine,
                        endLine: $stmt->endLine,
                        statementIndex: $stmt->statementIndex,
                        isDdl: $stmt->isDdl,
                        actions: $stmt->actions,
                        isAlterTable: $stmt->isAlterTable,
                        tableName: $stmt->tableName,
                        normalizedTableName: $stmt->normalizedTableName,
                        algorithm: $stmt->algorithm,
                        lock: $stmt->lock,
                        unanalyzedReasons: $stmt->unanalyzedReasons,
                        callIndex: $currentCallIndex,
                        inMultiStatementCall: $inMultiStatementCall,
                        conditionalAlgorithm: $stmt->conditionalAlgorithm,
                        conditionalLock: $stmt->conditionalLock,
                    );
                    $parsedStatements[] = $annotatedStmt;
                    if ($call->isConditional) {
                        $conditionalStatementIndexes[] = $annotatedStmt->statementIndex;
                    }
                    if ([] !== $annotatedStmt->unanalyzedReasons) {
                        $hasUnanalyzedSql = true;
                        $unanalyzedStatementIndexes[] = $annotatedStmt->statementIndex + 1;
                        $fileViolations[] = new Violation(
                            ruleId: DiagnosticRules::UNANALYZED_SQL,
                            severity: Severity::Warning,
                            filePath: $displayPath,
                            line: $annotatedStmt->startLine,
                            method: $annotatedStmt->method,
                            sql: $annotatedStmt->rawSql,
                            message: \sprintf('UNANALYZED SQL: %s', implode(' ', $annotatedStmt->unanalyzedReasons)),
                            recipe: <<<'RECIPE'
                                1. Review the unsupported SQL and all effects of any procedural or dynamic execution.
                                2. Prefer supported explicit statements so each operation can be checked.
                                3. Keep --fail-on-unanalyzed enabled in CI; suppress only after a documented manual review:
                                   // safe-migrations:ignore analysis.unanalyzed-sql -- Audited this unsupported statement and its lock behavior
                                RECIPE,
                            fingerprint: Violation::computeFingerprint(DiagnosticRules::UNANALYZED_SQL, 'sql|'.$annotatedStmt->normalizedSql),
                            suppressionLines: $annotatedStmt->coveredLines(),
                            isUnanalyzed: true,
                        );
                    }
                    ++$statementIndex;
                }
            }

            $isTransactional = match ($migration->transactionalState) {
                TransactionalState::DefaultTrue, TransactionalState::True => true,
                TransactionalState::False => false,
                TransactionalState::Unknown => null,
            };

            $context = new MigrationContext(
                filePath: $displayPath,
                className: $migration->className,
                classLine: $migration->classLine,
                upMethodLine: $migration->upMethodLine,
                dialect: $config->dialect,
                isTransactional: $isTransactional,
                isTransactionalOverridden: TransactionalState::DefaultTrue !== $migration->transactionalState,
                statements: $parsedStatements,
                conditionalStatementIndexes: $conditionalStatementIndexes,
                hasUnanalyzedSql: $hasUnanalyzedSql,
                unanalyzedStatementIndexes: array_values(array_unique($unanalyzedStatementIndexes)),
            );

            foreach ($activeRules as $rule) {
                foreach ($rule->analyze($context) as $violation) {
                    $fileViolations[] = $violation;
                }
            }

            foreach ($fileViolations as $violation) {
                if (!$violation->isInvalidSuppression && $this->isSuppressed($violation, $migration->suppressions)) {
                    $allSuppressedViolations[] = $violation;
                } else {
                    $allActiveViolations[] = $violation;
                }
            }
        }

        usort($allActiveViolations, $this->compareViolations(...));
        usort($allSuppressedViolations, $this->compareViolations(...));

        $baselinedViolations = [];
        if ($baseline instanceof Baseline) {
            $partitioned = $this->baselineRepository->filter($allActiveViolations, $baseline);
            $allActiveViolations = $partitioned['active'];
            $baselinedViolations = $partitioned['baselined'];
        }

        $ruleMetadata = [];
        foreach ($effectiveRegistry->all() as $rule) {
            $ruleMetadata[] = new RuleMetadata(
                id: $rule->id(),
                title: $rule->title(),
                description: $rule->description(),
                defaultSeverity: $rule->defaultSeverity(),
            );
        }
        foreach (DiagnosticRules::metadata() as $diagnostic) {
            $ruleMetadata[] = $diagnostic;
        }

        return new AnalysisReport(
            dialect: $config->dialect,
            version: self::VERSION,
            failLevel: $config->failLevel,
            failOnUnanalyzed: $config->failOnUnanalyzed,
            scannedFiles: \count($filePaths),
            analyzedMigrations: $analyzedMigrations,
            violations: $allActiveViolations,
            suppressedViolations: $allSuppressedViolations,
            baselinedViolations: $baselinedViolations,
            parseErrors: $parseErrors,
            rules: $ruleMetadata,
        );
    }

    /**
     * @param list<InlineSuppression> $suppressions
     */
    private function isSuppressed(Violation $violation, array $suppressions): bool
    {
        $candidateLines = $violation->candidateSuppressionLines();

        foreach ($suppressions as $suppression) {
            if ($suppression->matches(strtolower($violation->ruleId), $candidateLines)) {
                return true;
            }
        }

        return false;
    }

    private function toDisplayPath(string $filePath, ?string $workingDirectory): string
    {
        $normalizedFile = str_replace('\\', '/', $filePath);

        if (null !== $workingDirectory) {
            $realWorkDir = realpath($workingDirectory);
            $base = str_replace('\\', '/', false !== $realWorkDir ? $realWorkDir : $workingDirectory);
            $base = rtrim($base, '/').'/';

            if (str_starts_with($normalizedFile, $base)) {
                return substr($normalizedFile, \strlen($base));
            }
        }

        return $normalizedFile;
    }

    private function compareViolations(Violation $a, Violation $b): int
    {
        return [$a->filePath, $a->line, $a->ruleId, $a->fingerprint]
            <=> [$b->filePath, $b->line, $b->ruleId, $b->fingerprint];
    }
}
