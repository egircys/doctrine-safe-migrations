<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Fixture;

use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzerInterface;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use PHPUnit\Framework\TestCase;

final class MysqlMariadbFixtureTest extends TestCase
{
    private MigrationAnalyzerInterface $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = ApplicationFactory::createAnalyzer();
    }

    public function testUnsafeMysqlDoctrineDiffTriggersAllExpectedRules(): void
    {
        $fixture = __DIR__.'/Migrations/Mysql/Version20260103000001UnsafeDoctrineDiff.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::MySQL));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'generic.rename-table-or-column',
            'mysql.add-not-null-without-default',
            'mysql.add-unique-index',
            'mysql.add-unique-index',
            'mysql.alter-missing-algorithm-lock',
            'mysql.modify-or-change-column',
            'mysql.modify-or-change-column',
        ], $ruleIds);
    }

    public function testSafeMysqlOnlineAlterProducesZeroFindings(): void
    {
        $fixture = __DIR__.'/Migrations/Mysql/Version20260103000002SafeOnlineAlter.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::MySQL));

        self::assertSame([], $report->violations);
        self::assertSame(0, $report->exitCode(Severity::Warning, failOnUnanalyzed: true));
    }

    public function testExplicitBlockingMysqlAlterIsHighSeverity(): void
    {
        $fixture = __DIR__.'/Migrations/Mysql/Version20261201000001ExplicitBlockingAlter.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::MySQL));

        self::assertCount(3, $report->violations);
        foreach ($report->violations as $violation) {
            self::assertSame('mysql.blocking-alter', $violation->ruleId);
            self::assertSame(Severity::High, $violation->severity);
            self::assertSame('up', $violation->method);
            self::assertStringContainsString('LOCK=NONE', $violation->recipe);
        }
        self::assertSame(1, $report->exitCode());
    }

    public function testMariaDbCopyNoneIsNotAssumedToHaveMysqlCopyRestrictions(): void
    {
        $fixture = __DIR__.'/Migrations/Mariadb/Version20261201000002MariaDbCopyNone.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::MariaDB));

        self::assertSame([], $report->violations);
        self::assertSame(0, $report->exitCode(Severity::Warning, failOnUnanalyzed: true));
    }

    public function testMariadbUnsafeAndSafeFixtures(): void
    {
        $unsafe = __DIR__.'/Migrations/Mariadb/Version20260104000001MariadbAlter.php';
        $unsafeRes = $this->analyzer->analyzeFiles([$unsafe], new CheckConfig(dialect: Dialect::MariaDB));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $unsafeRes->violations);
        sort($ruleIds);

        self::assertSame([
            'mysql.add-not-null-without-default',
            'mysql.alter-missing-algorithm-lock',
        ], $ruleIds);

        $algoViolations = array_values(array_filter(
            $unsafeRes->violations,
            static fn (Violation $v): bool => 'mysql.alter-missing-algorithm-lock' === $v->ruleId,
        ));
        self::assertCount(1, $algoViolations);
        self::assertStringContainsString('MariaDB', $algoViolations[0]->message);
        self::assertStringContainsString('NOCOPY', $algoViolations[0]->recipe);

        $safe = __DIR__.'/Migrations/Mariadb/Version20260104000002SafeMariadbInstant.php';
        $safeRes = $this->analyzer->analyzeFiles([$safe], new CheckConfig(dialect: Dialect::MariaDB));
        self::assertSame([], $safeRes->violations);
    }

    public function testMysqlRebuildPartitionFkInstantLockNoneAndSafeMetadataFixtures(): void
    {
        $unsafe = __DIR__.'/Migrations/Mysql/Version20261201000015UnsafeRebuildPartitionAndFk.php';
        $report = $this->analyzer->analyzeFiles([$unsafe], new CheckConfig(dialect: Dialect::MySQL));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'mysql.alter-missing-algorithm-lock',
            'mysql.alter-missing-algorithm-lock',
            'mysql.blocking-alter',
            'mysql.blocking-alter',
            'mysql.blocking-alter',
            'mysql.destructive-partition',
            'mysql.table-rebuild-option',
            'mysql.table-rebuild-option',
        ], $ruleIds);

        $safe = __DIR__.'/Migrations/Mysql/Version20261201000016SafeMysqlMetadataAndDropIndex.php';
        $safeReport = $this->analyzer->analyzeFiles([$safe], new CheckConfig(dialect: Dialect::MySQL));
        self::assertSame([], $safeReport->violations);
        self::assertSame(0, $safeReport->exitCode(Severity::Warning, failOnUnanalyzed: true));
    }

    public function testMariadbForeignKeyNocopyAndTruncatePartitionFixture(): void
    {
        $fixture = __DIR__.'/Migrations/Mariadb/Version20261201000017MariadbForeignKeyAndRebuild.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::MariaDB));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'mysql.blocking-alter',
            'mysql.destructive-partition',
        ], $ruleIds);
    }

    public function testV021NewTableCompatibilityAndExactPredicateRegressions(): void
    {
        $fixture = __DIR__.'/Migrations/Mysql/Version20261202000021UnsafeNewTableOptionsAndExactPredicate.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::MySQL, failOnUnanalyzed: true));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);
        self::assertSame([
            'generic.unbounded-dml',
            'mysql.blocking-alter',
            'mysql.blocking-alter',
            'mysql.blocking-alter',
            'mysql.blocking-alter',
            'mysql.blocking-alter',
        ], $ruleIds);
        self::assertSame(1, $report->exitCode());

        $safe = __DIR__.'/Migrations/Mysql/Version20261202000022SafeNewTableAndBoundedCleanup.php';
        $safeReport = $this->analyzer->analyzeFiles([$safe], new CheckConfig(dialect: Dialect::MySQL, failLevel: Severity::Warning, failOnUnanalyzed: true));
        self::assertSame([], $safeReport->violations);
        self::assertSame(0, $safeReport->exitCode());
    }

    public function testV021MariaDbNewForeignKeyStillRequiresCompatibleAlgorithm(): void
    {
        $fixture = __DIR__.'/Migrations/Mariadb/Version20261202000023NewForeignKeyRequiresCopy.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::MariaDB, failOnUnanalyzed: true));

        self::assertSame(['mysql.blocking-alter'], array_map(static fn (Violation $v): string => $v->ruleId, $report->violations));
        self::assertSame(1, $report->exitCode());
    }
}
