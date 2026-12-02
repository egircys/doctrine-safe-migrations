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

final class PostgresFixtureTest extends TestCase
{
    private MigrationAnalyzerInterface $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = ApplicationFactory::createAnalyzer();
    }

    public function testAllSafeFalsePositiveProtectionFixturesProduceZeroFindings(): void
    {
        $discoverer = ApplicationFactory::createFileDiscoverer();
        $safeFiles = $discoverer->discover([__DIR__.'/Safe'], __DIR__);

        self::assertCount(7, $safeFiles);

        $report = $this->analyzer->analyzeFiles($safeFiles, new CheckConfig(dialect: Dialect::PostgreSQL));

        self::assertSame(7, $report->analyzedMigrations);
        self::assertSame([], $report->parseErrors);
        self::assertSame([], $report->violations);
        self::assertSame(0, $report->exitCode(Severity::Warning, failOnUnanalyzed: true));
    }

    public function testUnsafePostgresDoctrineDiffTriggersAllExpectedRules(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20260102000001UnsafeDoctrineDiff.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'generic.drop-column',
            'pg.add-foreign-key-without-not-valid',
            'pg.add-not-null-without-default',
            'pg.add-not-null-without-default',
            'pg.alter-column-type',
            'pg.create-index-not-concurrent',
            'pg.create-index-not-concurrent',
            'pg.missing-lock-timeout',
        ], $ruleIds);
    }

    public function testConcurrentIndexWithoutTransactionalOverrideTriggersCriticalViolation(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20260102000002ConcurrentWithoutTransactionalOverride.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        self::assertCount(1, $report->violations);
        self::assertSame('pg.concurrent-in-transaction', $report->violations[0]->ruleId);
        self::assertSame(Severity::Critical, $report->violations[0]->severity);
    }

    public function testPreUpLockTimeoutSatisfiesRuleAndPostUpDdlIsEvaluated(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20260102000005PreUpLockTimeoutAndPostUpDdl.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        self::assertCount(1, $report->violations);
        self::assertSame('pg.create-index-not-concurrent', $report->violations[0]->ruleId);
        self::assertSame('postUp', $report->violations[0]->method);
    }

    public function testConstraintValidationRequiresCommitAndCurrentValidatedCheck(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20260102000008UnsafeConstraintValidation.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'pg.add-not-null-without-default',
            'pg.add-not-null-without-default',
            'pg.validate-constraint-in-transaction',
            'pg.validate-constraint-in-transaction',
        ], $ruleIds);
    }

    public function testUnprovenTableIdentityAndResetTimeoutDoNotExemptUnsafeChanges(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20260102000009UnsafeContextProofs.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'pg.add-not-null-without-default',
            'pg.create-index-not-concurrent',
            'pg.create-index-not-concurrent',
            'pg.create-index-not-concurrent',
            'pg.missing-lock-timeout',
        ], $ruleIds);
        self::assertSame([], $report->parseErrors);
    }

    public function testLocalTimeoutOutsideTransactionDoesNotProtectDdl(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20260102000010LocalTimeoutWithoutTransaction.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        self::assertCount(1, $report->violations);
        self::assertSame('pg.missing-lock-timeout', $report->violations[0]->ruleId);
        self::assertSame(Severity::Warning, $report->violations[0]->severity);
    }

    public function testValidationAndSetNotNullCannotShareOneAlterCommand(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20260102000012SameStatementCheckValidation.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        self::assertCount(1, $report->violations);
        self::assertSame('pg.add-not-null-without-default', $report->violations[0]->ruleId);
        self::assertSame(Severity::High, $report->violations[0]->severity);
    }

    public function testBlockingConstraintsRewritesMaintenanceCascadeAndImplicitTransactionsAreFlagged(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20261201000013BlockingConstraintsAndRewrites.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(dialect: Dialect::PostgreSQL));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'pg.add-column-table-rewrite',
            'pg.add-column-table-rewrite',
            'pg.blocking-constraint',
            'pg.blocking-constraint',
            'pg.blocking-constraint',
            'pg.blocking-table-maintenance',
            'pg.blocking-table-maintenance',
            'pg.concurrent-in-transaction',
            'pg.create-index-not-concurrent',
            'pg.destructive-cascade',
            'pg.validate-constraint-in-transaction',
        ], $ruleIds);
        self::assertSame([], $report->parseErrors);
    }

    public function testExistingSchemaAssumptionsCannotSilentlyExemptBlockingOperations(): void
    {
        $fixture = __DIR__.'/Migrations/Postgres/Version20261202000018UnprovenSchemaExemptions.php';
        $report = $this->analyzer->analyzeFiles([$fixture], new CheckConfig(
            dialect: Dialect::PostgreSQL,
            failLevel: Severity::Warning,
            failOnUnanalyzed: true,
        ));

        $ruleIds = array_map(static fn (Violation $v): string => $v->ruleId, $report->violations);
        sort($ruleIds);

        self::assertSame([
            'pg.blocking-constraint',
            'pg.blocking-table-maintenance',
            'pg.create-index-not-concurrent',
        ], $ruleIds);
        self::assertSame([], $report->parseErrors);
        self::assertSame(1, $report->exitCode());
    }
}
