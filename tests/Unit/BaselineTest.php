<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Baseline\Baseline;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Exception\BaselineException;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BaselineTest extends TestCase
{
    #[DataProvider('differentQuotedTargets')]
    public function testBaselineDoesNotHideAChangedQuotedTarget(string $original, string $changed, Dialect $dialect = Dialect::PostgreSQL): void
    {
        $tmpDir = sys_get_temp_dir().'/dsm_quoted_baseline_'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0o775, true);
        $migrationFile = $tmpDir.'/VersionQuoted.php';

        try {
            $analyzer = ApplicationFactory::createAnalyzer();
            $config = new CheckConfig(dialect: $dialect, workingDirectory: $tmpDir);
            file_put_contents($migrationFile, $this->migrationDropping($original, $dialect));
            $originalReport = $analyzer->analyzeFiles([$migrationFile], $config);
            self::assertCount(1, $originalReport->violations);
            $baseline = Baseline::fromFindings($originalReport->violations);

            file_put_contents($migrationFile, $this->migrationDropping($changed, $dialect));
            $changedReport = $analyzer->analyzeFiles([$migrationFile], $config, $baseline);

            self::assertCount(1, $changedReport->violations);
            self::assertSame('generic.drop-table', $changedReport->violations[0]->ruleId);
            self::assertSame([], $changedReport->baselinedViolations);
            self::assertNotSame($originalReport->violations[0]->fingerprint, $changedReport->violations[0]->fingerprint);
            self::assertSame(1, $changedReport->exitCode());
        } finally {
            @unlink($migrationFile);
            @rmdir($tmpDir);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: Dialect}>
     */
    public static function differentQuotedTargets(): iterable
    {
        yield 'quoted case matters' => ['"User"', '"user"'];
        yield 'quoted dot is not qualification' => ['"a.b"', '"a"."b"'];
        yield 'quoted schema is case-sensitive' => ['"Public".users', '"public".users'];
        yield 'escaped quotes distinguish target' => ['"a""b"', '"a""c"'];
        yield 'mysql backtick case matters' => ['`Users`', '`users`', Dialect::MySQL];
        yield 'mysql backtick dot is not qualification' => ['`a.b`', '`a`.`b`', Dialect::MySQL];
    }

    public function testLegacyBaselineRequiresExplicitReviewAndRegeneration(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'dsm_legacy_baseline_');
        self::assertNotFalse($file);
        file_put_contents($file, '{"version":1,"entries":[]}');

        try {
            $this->expectException(BaselineException::class);
            $this->expectExceptionMessage('review findings with --no-baseline');
            ApplicationFactory::createBaselineRepository()->load($file);
        } finally {
            @unlink($file);
        }
    }

    public function testBaselineRoundTripAndResilienceToLineNumberShifts(): void
    {
        $tmpDir = sys_get_temp_dir().'/dsm_baseline_'.bin2hex(random_bytes(6));
        mkdir($tmpDir.'/migrations', 0o775, true);

        $migFile = $tmpDir.'/migrations/Version20260101000001.php';
        $baselineFile = $tmpDir.'/.doctrine-safe-migrations-baseline.json';

        file_put_contents($migFile, <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class Version20260101000001 extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql("SET lock_timeout = '2s'");
                    $this->addSql('DROP TABLE legacy_a');
                }
            }
            PHP);

        try {
            $analyzer = ApplicationFactory::createAnalyzer();
            $storage = ApplicationFactory::createBaselineRepository();
            $config = new CheckConfig(dialect: Dialect::PostgreSQL, workingDirectory: $tmpDir);

            $initial = $analyzer->analyzeFiles([$migFile], $config);
            self::assertCount(1, $initial->violations);

            $baseline = Baseline::fromFindings($initial->violations);
            $storage->save($baselineFile, $baseline, Dialect::PostgreSQL);
            $loaded = $storage->load($baselineFile);

            file_put_contents($migFile, <<<'PHP'
                <?php
                use Doctrine\Migrations\AbstractMigration;
                // Added extra comment lines to shift line numbers
                // Another comment line
                final class Version20260101000001 extends AbstractMigration {
                    public function up($schema): void {
                        $this->addSql("SET lock_timeout = '2s'");

                        $this->addSql('DROP TABLE legacy_a');
                    }
                }
                PHP);

            $afterShift = $analyzer->analyzeFiles([$migFile], $config, $loaded);
            self::assertSame([], $afterShift->violations);
            self::assertCount(1, $afterShift->baselinedViolations);

            file_put_contents($migFile, <<<'PHP'
                <?php
                use Doctrine\Migrations\AbstractMigration;
                final class Version20260101000001 extends AbstractMigration {
                    public function up($schema): void {
                        $this->addSql("SET lock_timeout = '2s'");
                        $this->addSql('DROP TABLE legacy_a');
                        $this->addSql('TRUNCATE TABLE newly_added_hazard');
                    }
                }
                PHP);

            $afterAddition = $analyzer->analyzeFiles([$migFile], $config, $loaded);
            self::assertCount(1, $afterAddition->violations);
            self::assertSame('generic.truncate-table', $afterAddition->violations[0]->ruleId);
            self::assertCount(1, $afterAddition->baselinedViolations);
        } finally {
            @unlink($migFile);
            @unlink($baselineFile);
            @rmdir($tmpDir.'/migrations');
            @rmdir($tmpDir);
        }
    }

    public function testTotalFindingsCountsGroupedDuplicatesAccurately(): void
    {
        $tmpDir = sys_get_temp_dir().'/dsm_dup_baseline_'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0o775, true);
        $migFile = $tmpDir.'/VersionDup.php';
        file_put_contents($migFile, <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class VersionDup extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql("SET lock_timeout = '2s'");
                    $this->addSql('DROP TABLE legacy_dup');
                    $this->addSql('DROP TABLE legacy_dup');
                }
            }
            PHP);

        try {
            $analyzer = ApplicationFactory::createAnalyzer();
            $config = new CheckConfig(dialect: Dialect::PostgreSQL, workingDirectory: $tmpDir);
            $report = $analyzer->analyzeFiles([$migFile], $config);
            self::assertCount(2, $report->violations);

            $baseline = Baseline::fromFindings($report->violations);
            self::assertCount(1, $baseline->entries);
            self::assertSame(2, $baseline->totalFindings());

            $filtered = $analyzer->analyzeFiles([$migFile], $config, $baseline);
            self::assertSame([], $filtered->violations);
            self::assertCount(2, $filtered->baselinedViolations);
        } finally {
            @unlink($migFile);
            @rmdir($tmpDir);
        }
    }

    public function testMalformedBaselineThrowsBaselineException(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'dsm_bad_baseline_');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, '{"not": "a baseline"}');

        try {
            $this->expectException(BaselineException::class);
            ApplicationFactory::createBaselineRepository()->load($tmpFile);
        } finally {
            @unlink($tmpFile);
        }
    }

    private function migrationDropping(string $table, Dialect $dialect = Dialect::PostgreSQL): string
    {
        $timeout = Dialect::PostgreSQL === $dialect ? '$this->addSql("SET lock_timeout = \'2s\'");' : '';

        return '<?php use Doctrine\Migrations\AbstractMigration; final class VersionQuoted extends AbstractMigration {'
            .'public function up($schema): void {'
            .$timeout
            .'$this->addSql('.var_export('DROP TABLE '.$table, true).');'
            .'}}';
    }
}
