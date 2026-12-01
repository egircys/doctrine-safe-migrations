<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Integration;

use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SafetyRegressionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/dsm_safety_'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0o775, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory.'/*');
        if (false !== $files) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
        @rmdir($this->directory);
    }

    /**
     * @param list<string> $sql
     */
    #[DataProvider('dangerousSql')]
    public function testPreviouslyMissedSqlCannotPassStrictAnalysis(Dialect $dialect, array $sql, string $ruleId, int $exitCode): void
    {
        $file = $this->writeSqlMigration($sql, $dialect);
        $report = ApplicationFactory::createAnalyzer()->analyzeFiles([$file], new CheckConfig(
            dialect: $dialect,
            failLevel: Severity::Warning,
            failOnUnanalyzed: true,
        ));

        self::assertSame([], $report->parseErrors);
        self::assertContains($ruleId, array_map(static fn (Violation $v): string => $v->ruleId, $report->violations));
        self::assertSame($exitCode, $report->exitCode());
    }

    /**
     * @return iterable<string, array{Dialect, list<string>, string, int}>
     */
    public static function dangerousSql(): iterable
    {
        yield 'mysql executable comment' => [Dialect::MySQL, ['/*! DROP TABLE users */'], 'generic.drop-table', 1];
        yield 'mariadb executable comment' => [Dialect::MariaDB, ['/*M! DROP TABLE users */'], 'generic.drop-table', 1];
        yield 'postgres writable CTE' => [Dialect::PostgreSQL, ['WITH removed AS (DELETE FROM users RETURNING id) SELECT count(*) FROM removed'], 'generic.unbounded-dml', 1];
        yield 'postgres IF EXISTS ONLY grammar' => [Dialect::PostgreSQL, ['ALTER TABLE IF EXISTS ONLY public.users DROP COLUMN email'], 'generic.drop-column', 1];
        yield 'mariadb ONLINE grammar' => [Dialect::MariaDB, ['ALTER ONLINE TABLE users DROP COLUMN email'], 'generic.drop-column', 1];
        yield 'procedural SQL requires review' => [Dialect::PostgreSQL, ["DO $$ BEGIN EXECUTE 'DROP TABLE users'; END $$"], 'analysis.unanalyzed-sql', 2];
        yield 'known destructive sibling survives unsupported clause' => [Dialect::PostgreSQL, ['ALTER TABLE users DROP COLUMN email, ENABLE ROW LEVEL SECURITY'], 'generic.drop-column', 2];
        yield 'existing table is not new' => [Dialect::PostgreSQL, ['CREATE TABLE IF NOT EXISTS users (id BIGINT)', 'DROP TABLE users'], 'generic.drop-table', 1];
        yield 'quoted table is a different object' => [Dialect::PostgreSQL, ['CREATE TABLE "Users" (id BIGINT)', 'DROP TABLE users'], 'generic.drop-table', 1];
        yield 'explicit MySQL blocking clauses' => [Dialect::MySQL, ['ALTER TABLE users ADD COLUMN nickname VARCHAR(100), ALGORITHM=COPY, LOCK=EXCLUSIVE'], 'mysql.blocking-alter', 1];
        yield 'PostgreSQL CHECK without NOT VALID' => [Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_age CHECK (age > 0)'], 'pg.blocking-constraint', 1];
        yield 'PostgreSQL CHECK without NOT VALID cannot silently bypass SET NOT NULL' => [Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 'pg.blocking-constraint', 1];
        yield 'PostgreSQL volatile DEFAULT rewrites table' => [Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN token UUID NOT NULL DEFAULT gen_random_uuid()'], 'pg.add-column-table-rewrite', 1];
        yield 'PostgreSQL STORED generated column rewrites table' => [Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN full_name TEXT GENERATED ALWAYS AS (first || last) STORED'], 'pg.add-column-table-rewrite', 1];
        yield 'PostgreSQL REINDEX without CONCURRENTLY' => [Dialect::PostgreSQL, ['REINDEX TABLE users'], 'pg.create-index-not-concurrent', 1];
        yield 'PostgreSQL VACUUM FULL' => [Dialect::PostgreSQL, ['VACUUM FULL users'], 'pg.blocking-table-maintenance', 1];
        yield 'PostgreSQL DETACH PARTITION CONCURRENTLY in transaction' => [Dialect::PostgreSQL, ['ALTER TABLE events DETACH PARTITION events_2025 CONCURRENTLY'], 'pg.concurrent-in-transaction', 1];
        yield 'PostgreSQL DROP CONSTRAINT CASCADE' => [Dialect::PostgreSQL, ['ALTER TABLE users DROP CONSTRAINT fk_org CASCADE'], 'pg.destructive-cascade', 1];
        yield 'MySQL double-quoted backslash escape cannot smuggle WHERE' => [Dialect::MySQL, ['UPDATE users SET bio = "hello \" WHERE id = 1"'], 'generic.unbounded-dml', 1];
        yield 'tautological WHERE 1 = 1' => [Dialect::PostgreSQL, ['DELETE FROM users WHERE 1 = 1'], 'generic.unbounded-dml', 1];
        yield 'MySQL ENGINE rebuild' => [Dialect::MySQL, ['ALTER TABLE users ENGINE=InnoDB'], 'mysql.table-rebuild-option', 1];
        yield 'MySQL CONVERT TO CHARACTER SET' => [Dialect::MySQL, ['ALTER TABLE users CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'], 'mysql.table-rebuild-option', 1];
        yield 'MySQL DROP PARTITION' => [Dialect::MySQL, ['ALTER TABLE events DROP PARTITION p2024'], 'mysql.destructive-partition', 1];
        yield 'MySQL ADD FOREIGN KEY INPLACE fails or copies' => [Dialect::MySQL, ['ALTER TABLE orders ADD CONSTRAINT fk_org FOREIGN KEY (org_id) REFERENCES orgs(id), ALGORITHM=INPLACE, LOCK=NONE'], 'mysql.blocking-alter', 1];
        yield 'MySQL column named algorithm/lock cannot fake clauses' => [Dialect::MySQL, ['ALTER TABLE jobs ADD COLUMN algorithm VARCHAR(50), ADD COLUMN lock INT'], 'mysql.alter-missing-algorithm-lock', 1];
        yield 'MySQL ALGORITHM=DEFAULT LOCK=DEFAULT' => [Dialect::MySQL, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=DEFAULT, LOCK=DEFAULT'], 'mysql.alter-missing-algorithm-lock', 1];
        yield 'MySQL conditional blocking clauses' => [Dialect::MySQL, ['ALTER TABLE users ADD COLUMN x INT, /*!80000 ALGORITHM=COPY, LOCK=EXCLUSIVE */'], 'mysql.blocking-alter', 2];
        yield 'MySQL SET @@autocommit' => [Dialect::MySQL, ['SET @@autocommit = 0'], 'analysis.unanalyzed-sql', 2];
        yield 'PostgreSQL CREATE TABLE INHERITS' => [Dialect::PostgreSQL, ['CREATE TABLE child_t (id INT) INHERITS (parent_t)'], 'analysis.unanalyzed-sql', 2];
    }

    public function testTransformationMovingDeleteIntoCtePreservesUnboundedFinding(): void
    {
        $analyzer = ApplicationFactory::createAnalyzer();
        $config = new CheckConfig(dialect: Dialect::PostgreSQL, failLevel: Severity::Warning, failOnUnanalyzed: true);

        $directFile = $this->writeSqlMigration(['DELETE FROM users'], Dialect::PostgreSQL);
        $directReport = $analyzer->analyzeFiles([$directFile], $config);
        $cteFile = $this->writeSqlMigration(['WITH removed AS (DELETE FROM users RETURNING id) SELECT * FROM removed WHERE id = 1'], Dialect::PostgreSQL);
        $cteReport = $analyzer->analyzeFiles([$cteFile], $config);

        self::assertSame(['generic.unbounded-dml'], array_map(static fn (Violation $v): string => $v->ruleId, $directReport->violations));
        self::assertSame(['generic.unbounded-dml'], array_map(static fn (Violation $v): string => $v->ruleId, $cteReport->violations));
        self::assertSame(1, $cteReport->exitCode());
    }

    public function testMultiStatementAddSqlImplicitTransactionBlocksValidationAndConcurrently(): void
    {
        $file = $this->writeMigration(
            <<<'PHP'
                $this->addSql("SET SESSION lock_timeout = '2s'");
                $this->addSql('ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID; ALTER TABLE users VALIDATE CONSTRAINT chk_email');
                $this->addSql("SET SESSION lock_timeout = '2s'; CREATE INDEX CONCURRENTLY idx_users_email ON users (email)");
                PHP,
            'public function isTransactional(): bool { return false; }',
        );

        [$exitCode, $stdout, $stderr] = $this->runCli($file, Dialect::PostgreSQL);
        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('"pg.validate-constraint-in-transaction"', $stdout);
        self::assertStringContainsString('"pg.concurrent-in-transaction"', $stdout);
    }

    #[DataProvider('provideUnanalyzedPhpExecutionBypasses')]
    public function testRealCliFailsWithExitTwoForPhpExecutionBypasses(string $body, string $classHeader = ''): void
    {
        $file = $this->directory.'/VersionPhpBypass.php';
        file_put_contents($file, "<?php\ndeclare(strict_types=1);\n"
            ."use Doctrine\\Migrations\\AbstractMigration;\n"
            ."final class VersionPhpBypass extends AbstractMigration {\n"
            .$classHeader."\n"
            ."public function up(\$schema): void {\n".$body."\n}\n}\n");

        [$exitCode, $stdout, $stderr] = $this->runCli($file, Dialect::PostgreSQL);
        self::assertSame('', $stderr);
        self::assertSame(2, $exitCode);
        self::assertStringContainsString('"analysis.unanalyzed-sql"', $stdout);
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function provideUnanalyzedPhpExecutionBypasses(): iterable
    {
        yield 'AbstractMigration::$sm direct drop' => ['$this->sm->dropTable("users");'];
        yield 'constructor receiving connection' => ['(new SchemaHelper($this->connection))->run();'];
        yield 'closure __invoke' => ['$fn = fn () => $this->addSql("DROP TABLE users"); $fn->__invoke();'];
        yield 'array containing connection reference' => ['runHelper(["conn" => $this->connection]);'];
        yield 'trait used on migration class' => ['', 'use DropUsersTrait;'];
    }

    public function testRealCliExitsZeroForCleanModernPostgresMigration(): void
    {
        $file = $this->writeMigration(
            <<<'PHP'
                if ($schema->hasTable('audit_events')) {
                    return;
                }
                $this->addSql("SET LOCAL lock_timeout = '2s'");
                $this->addSql('CREATE TABLE audit_events (id UUID NOT NULL, values JSONB NOT NULL, created_at TIMESTAMPTZ NOT NULL, PRIMARY KEY(id))');
                $this->addSql("COMMENT ON COLUMN audit_events.id IS '(DC2Type:uuid)'");
                $this->addSql('CREATE INDEX idx_audit_events_created ON audit_events (created_at)');
                $this->addSql('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_stats');
                $this->addSql("ALTER TABLE users ADD COLUMN created_at TIMESTAMPTZ NOT NULL DEFAULT now()");
                $this->addSql('DELETE FROM sessions WHERE 1 = 1 AND id = 42');
                PHP,
        );

        [$exitCode, $stdout, $stderr] = $this->runCli($file, Dialect::PostgreSQL);
        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('"findings": []', $stdout);
    }

    public function testConcurrentIndexAfterExplicitBeginFailsEvenWhenNonTransactional(): void
    {
        $file = $this->writeMigration(
            <<<'PHP'
                $this->addSql("SET SESSION lock_timeout = '2s'");
                $this->addSql('BEGIN');
                $this->addSql('CREATE INDEX CONCURRENTLY idx_u ON users (email)');
                $this->addSql('COMMIT');
                PHP,
            'public function isTransactional(): bool { return false; }',
        );

        [$exitCode, $stdout, $stderr] = $this->runCli($file, Dialect::PostgreSQL);
        self::assertSame('', $stderr);
        self::assertSame(2, $exitCode);
        self::assertStringContainsString('"pg.concurrent-in-transaction"', $stdout);
    }

    public function testAttachingExistingPartitionToNewParentInvalidatesEmptyTableProof(): void
    {
        $file = $this->writeSqlMigration([
            'CREATE TABLE events_new (id BIGINT NOT NULL) PARTITION BY RANGE (id)',
            'ALTER TABLE events_new ATTACH PARTITION existing_events FOR VALUES FROM (1) TO (1000)',
            'ALTER TABLE events_new ADD COLUMN required_col TEXT NOT NULL',
        ], Dialect::PostgreSQL);

        [$exitCode, $stdout, $stderr] = $this->runCli($file, Dialect::PostgreSQL);
        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('"pg.blocking-table-maintenance"', $stdout);
        self::assertStringContainsString('"pg.add-not-null-without-default"', $stdout);
    }

    public function testConditionalCreationCannotExemptAnExistingTableIndex(): void
    {
        $file = $this->writeMigration(<<<'PHP'
            $this->addSql("SET lock_timeout = '2s'");
            if (!$schema->hasTable('users')) {
                $this->addSql('CREATE TABLE users (id BIGINT, email TEXT)');
            }
            $this->addSql('CREATE INDEX idx_users_email ON users (email)');
            PHP);

        $report = ApplicationFactory::createAnalyzer()->analyzeFiles([$file], new CheckConfig(dialect: Dialect::PostgreSQL));
        self::assertContains('pg.create-index-not-concurrent', array_map(static fn (Violation $v): string => $v->ruleId, $report->violations));
        self::assertSame(1, $report->exitCode());
    }

    public function testUnexaminedHelperDoesNotBecomeAnEmptySuccessfulMigration(): void
    {
        $file = $this->writeMigration('$this->dropEverything();', <<<'PHP'
            private function dropEverything(): void
            {
                $this->addSql('DROP TABLE users');
            }
            PHP);

        $report = ApplicationFactory::createAnalyzer()->analyzeFiles([$file], new CheckConfig(
            dialect: Dialect::PostgreSQL,
            failOnUnanalyzed: true,
        ));
        self::assertTrue($report->hasActiveUnanalyzed());
        self::assertSame(2, $report->exitCode());
    }

    public function testBoundedWritableCteDoesNotProduceAnUnboundedDmlFinding(): void
    {
        $file = $this->writeSqlMigration([
            'WITH removed AS (DELETE FROM users WHERE id = 42 RETURNING id) SELECT count(*) FROM removed',
        ], Dialect::PostgreSQL);
        $report = ApplicationFactory::createAnalyzer()->analyzeFiles([$file], new CheckConfig(
            dialect: Dialect::PostgreSQL,
            failLevel: Severity::Warning,
            failOnUnanalyzed: true,
        ));

        self::assertSame([], $report->violations);
        self::assertSame(0, $report->exitCode());
    }

    public function testRealCliFailsIncompleteAnalysisAndRetainsKnownFindings(): void
    {
        $file = $this->writeSqlMigration([
            'DO $$ BEGIN PERFORM 1; END $$',
            'DROP TABLE users',
        ], Dialect::PostgreSQL);
        [$exitCode, $stdout, $stderr] = $this->runCli($file, Dialect::PostgreSQL);

        self::assertSame('', $stderr);
        self::assertSame(2, $exitCode);
        self::assertStringContainsString('"analysis.unanalyzed-sql"', $stdout);
        self::assertStringContainsString('"generic.drop-table"', $stdout);
        self::assertStringContainsString('"unanalyzed": true', $stdout);
    }

    public function testRealCliFailsExplicitBlockingDdl(): void
    {
        $file = $this->writeSqlMigration([
            'ALTER TABLE users ADD COLUMN nickname VARCHAR(100), ALGORITHM=COPY, LOCK=EXCLUSIVE',
        ], Dialect::MySQL);
        [$exitCode, $stdout, $stderr] = $this->runCli($file, Dialect::MySQL);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('"mysql.blocking-alter"', $stdout);
        self::assertStringContainsString('"severity": "high"', $stdout);
    }

    /**
     * @param list<string> $sql
     */
    private function writeSqlMigration(array $sql, Dialect $dialect): string
    {
        if (Dialect::PostgreSQL === $dialect) {
            array_unshift($sql, "SET lock_timeout = '2s'");
        }
        $body = implode("\n", array_map(static fn (string $statement): string => '$this->addSql('.var_export($statement, true).');', $sql));

        return $this->writeMigration($body);
    }

    private function writeMigration(string $body, string $extraMethods = ''): string
    {
        $file = $this->directory.'/VersionProbe.php';
        file_put_contents($file, "<?php\ndeclare(strict_types=1);\n"
            ."use Doctrine\\Migrations\\AbstractMigration;\n"
            ."final class VersionProbe extends AbstractMigration {\n"
            ."public function up(\$schema): void {\n".$body."\n}\n"
            .$extraMethods."\n}\n");

        return $file;
    }

    /**
     * @return array{int, string, string}
     */
    private function runCli(string $file, Dialect $dialect): array
    {
        $root = \dirname(__DIR__, 2);
        $process = proc_open(
            [\PHP_BINARY, $root.'/bin/doctrine-safe-migrations', 'check', $file, '--dialect='.$dialect->value,
                '--no-config', '--no-baseline', '--format=json', '--fail-level=warning', '--fail-on-unanalyzed'],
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
