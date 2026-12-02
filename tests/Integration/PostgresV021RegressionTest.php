<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class PostgresV021RegressionTest extends TestCase
{
    public function testStrictCliRejectsUnprovenExistingSchemaExemptions(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runCli('Migrations/Postgres/Version20261202000018UnprovenSchemaExemptions.php');

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('"totalFindings": 3', $stdout);
        self::assertStringContainsString('"pg.create-index-not-concurrent"', $stdout);
        self::assertStringContainsString('"pg.blocking-constraint"', $stdout);
        self::assertStringContainsString('"pg.blocking-table-maintenance"', $stdout);
        self::assertStringNotContainsString('"analysis.unanalyzed-sql"', $stdout);
    }

    public function testStrictCliAcceptsProvenNewRelationsAndExplicitReviewedPrerequisites(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runCli('Safe/Version20261202000019ProvenAndReviewedSchemaPrerequisites.php');

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('"findings": []', $stdout);
        self::assertStringContainsString('"suppressed": 3', $stdout);
    }

    /**
     * @return array{int, string, string}
     */
    private function runCli(string $fixture): array
    {
        $root = \dirname(__DIR__, 2);
        $process = proc_open(
            [\PHP_BINARY, $root.'/bin/doctrine-safe-migrations', 'check', __DIR__.'/../Fixture/'.$fixture,
                '--dialect=postgresql', '--no-config', '--no-baseline', '--format=json', '--fail-level=warning', '--fail-on-unanalyzed'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
