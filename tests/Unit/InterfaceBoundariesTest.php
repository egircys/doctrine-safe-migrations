<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzer;
use Egircys\DoctrineSafeMigrations\Ast\MigrationParserInterface;
use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedMigration;
use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedSqlCall;
use Egircys\DoctrineSafeMigrations\Ast\TransactionalState;
use Egircys\DoctrineSafeMigrations\Baseline\Baseline;
use Egircys\DoctrineSafeMigrations\Baseline\BaselineEntry;
use Egircys\DoctrineSafeMigrations\Baseline\BaselineRepositoryInterface;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Environment\SystemEnvironment;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\SqlAction;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;
use Egircys\DoctrineSafeMigrations\Rule\RuleRegistry;
use Egircys\DoctrineSafeMigrations\Sql\SqlSplitterInterface;
use PHPUnit\Framework\TestCase;

final class InterfaceBoundariesTest extends TestCase
{
    public function testAnalyzerOperatesPurelyAgainstInjectedInterfacePorts(): void
    {
        $fakeParser = new class implements MigrationParserInterface {
            public function parseFile(string $filePath, array $knownRuleIds = []): ExtractedMigration
            {
                return new ExtractedMigration(
                    className: 'DoctrineMigrations\\VersionFake',
                    classLine: 5,
                    upMethodLine: 8,
                    transactionalState: TransactionalState::False,
                    sqlCalls: [ExtractedSqlCall::resolved('up', 10, 10, 'CUSTOM DDL')],
                    suppressions: [],
                    invalidSuppressions: [],
                );
            }

            public function parseSource(string $source, string $filePath, array $knownRuleIds = []): ?ExtractedMigration
            {
                return null;
            }
        };

        $fakeSplitter = new class implements SqlSplitterInterface {
            public function split(
                string $sql,
                Dialect $dialect,
                string $method,
                int $startLine,
                int $endLine,
                int $statementIndexStart = 0,
            ): array {
                $action = new SqlAction(
                    type: SqlActionType::Other,
                    actionIndex: 0,
                    rawSql: $sql,
                    normalizedSql: 'CUSTOM DDL',
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndexStart,
                    isDdl: true,
                );

                return [new SqlStatement($sql, 'CUSTOM DDL', $method, $startLine, $endLine, $statementIndexStart, true, [$action])];
            }
        };

        $customRule = new class implements RuleInterface {
            public function id(): string
            {
                return 'acme.custom-port-rule';
            }

            public function title(): string
            {
                return 'Custom Port Rule';
            }

            public function description(): string
            {
                return 'Verifies custom rules registered via interfaces.';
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
                    if ('CUSTOM DDL' === $action->normalizedSql) {
                        yield new Violation(
                            ruleId: $this->id(),
                            severity: $this->defaultSeverity(),
                            filePath: $context->filePath,
                            line: $action->startLine,
                            method: $action->method,
                            sql: $action->rawSql,
                            message: 'Custom port rule matched.',
                            recipe: 'Follow Acme migration guidelines.',
                            fingerprint: 'fp-custom-1',
                        );
                    }
                }
            }
        };

        $fakeBaselineRepo = new class implements BaselineRepositoryInterface {
            public function load(string $filePath): Baseline
            {
                return new Baseline([]);
            }

            public function save(string $filePath, Baseline $baseline, Dialect $dialect): void
            {
            }

            public function filter(array $violations, Baseline $baseline): array
            {
                return $baseline->partition($violations);
            }
        };

        $analyzer = new MigrationAnalyzer(
            migrationParser: $fakeParser,
            sqlSplitter: $fakeSplitter,
            ruleRegistry: new RuleRegistry([]),
            baselineRepository: $fakeBaselineRepo,
        );

        $config = new CheckConfig(
            dialect: Dialect::PostgreSQL,
            customRules: [$customRule],
        );

        $report = $analyzer->analyzeFiles(['/virtual/VersionFake.php'], $config);
        self::assertCount(1, $report->violations);
        self::assertSame('acme.custom-port-rule', $report->violations[0]->ruleId);
        self::assertSame(1, $report->exitCode());

        // Passing matching baseline filters the custom rule violation via BaselineRepositoryInterface
        $baseline = new Baseline([new BaselineEntry('/virtual/VersionFake.php', 'acme.custom-port-rule', 'fp-custom-1', 1)]);
        $baselinedReport = $analyzer->analyzeFiles(['/virtual/VersionFake.php'], $config, $baseline);
        self::assertSame([], $baselinedReport->violations);
        self::assertCount(1, $baselinedReport->baselinedViolations);
        self::assertSame(0, $baselinedReport->exitCode());
    }

    public function testSystemEnvironmentReturnsNullForUnsetVariableAndFactoryBuildsAnalyzer(): void
    {
        $env = new SystemEnvironment();
        self::assertNull($env->get('DSM_DEFINITELY_UNSET_ENV_VAR_9999'));

        $analyzer = ApplicationFactory::createAnalyzer();
        $report = $analyzer->analyzeFiles([], new CheckConfig(dialect: Dialect::PostgreSQL));
        self::assertSame(0, $report->scannedFiles);
        self::assertSame(0, $report->exitCode());
    }
}
