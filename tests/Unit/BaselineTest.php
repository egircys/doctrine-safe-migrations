<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Baseline\Baseline;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Exception\BaselineException;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use PHPUnit\Framework\TestCase;

final class BaselineTest extends TestCase
{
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
}
