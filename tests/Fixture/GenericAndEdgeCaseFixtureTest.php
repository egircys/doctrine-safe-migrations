<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Fixture;

use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzerInterface;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\DiagnosticRules;
use PHPUnit\Framework\TestCase;

final class GenericAndEdgeCaseFixtureTest extends TestCase
{
    private MigrationAnalyzerInterface $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = ApplicationFactory::createAnalyzer();
    }

    public function testDestructiveGenericFixtureFlagsAllViolationsAndIgnoresDown(): void
    {
        $fixture = __DIR__.'/Migrations/Generic/Version20260101000001DestructiveGeneric.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);

        self::assertSame([
            'generic.drop-table',
            'generic.drop-column',
            'generic.rename-table-or-column',
            'generic.rename-table-or-column',
            'generic.truncate-table',
            'generic.unbounded-dml',
            'generic.unbounded-dml',
            'generic.unbounded-dml',
            'generic.unbounded-dml',
        ], $ruleIds);

        $dmlViolations = array_values(array_filter(
            $report->violations,
            static fn (Violation $v): bool => 'generic.unbounded-dml' === $v->ruleId,
        ));
        self::assertCount(4, $dmlViolations);
        self::assertSame(Severity::Critical, $dmlViolations[0]->severity);
        self::assertSame(Severity::High, $dmlViolations[1]->severity);
        self::assertSame(Severity::High, $dmlViolations[2]->severity);
        self::assertSame(Severity::Critical, $dmlViolations[3]->severity);
    }

    public function testDynamicSqlAndHeredocFixtureFailsClosed(): void
    {
        $fixture = __DIR__.'/Migrations/EdgeCases/Version20260105000001DynamicSqlAndHeredoc.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        $unanalyzed = array_values(array_filter(
            $report->violations,
            static fn (Violation $v): bool => $v->isUnanalyzed,
        ));
        self::assertCount(4, $unanalyzed);
        self::assertTrue($report->hasActiveUnanalyzed());
        self::assertSame(1, $report->exitCode(Severity::High, failOnUnanalyzed: false));
        self::assertSame(2, $report->exitCode(Severity::High, failOnUnanalyzed: true));
    }

    public function testInlineSuppressionFixtureAppliesValidAndRejectsInvalidSuppressions(): void
    {
        $fixture = __DIR__.'/Migrations/EdgeCases/Version20260105000002Suppressions.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        self::assertCount(5, $report->suppressedViolations);

        $activeRuleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($activeRuleIds);

        self::assertSame([
            DiagnosticRules::INVALID_SUPPRESSION,
            DiagnosticRules::INVALID_SUPPRESSION,
            DiagnosticRules::INVALID_SUPPRESSION,
            'generic.drop-table',
            'generic.truncate-table',
        ], $activeRuleIds);
    }

    public function testDynamicTransactionalOverrideFailsSafeOnConcurrentIndex(): void
    {
        $fixture = __DIR__.'/Migrations/EdgeCases/Version20260105000003DynamicTransactional.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        self::assertCount(1, $report->violations);
        self::assertSame('pg.concurrent-in-transaction', $report->violations[0]->ruleId);
    }

    public function testNonMigrationAndBrokenSyntaxFixtures(): void
    {
        $nonMig = __DIR__.'/Migrations/EdgeCases/NotAMigration.php';
        $nonMigReport = $this->analyzer->analyzeFiles([$nonMig], new CheckConfig());
        self::assertSame(1, $nonMigReport->scannedFiles);
        self::assertSame(0, $nonMigReport->analyzedMigrations);
        self::assertSame([], $nonMigReport->violations);
        self::assertSame([], $nonMigReport->parseErrors);

        $broken = __DIR__.'/Migrations/EdgeCases/BrokenSyntax.php';
        $brokenReport = $this->analyzer->analyzeFiles([$broken], new CheckConfig());
        self::assertCount(1, $brokenReport->parseErrors);
        self::assertSame(2, $brokenReport->exitCode(Severity::High, failOnUnanalyzed: false));
    }
}
