<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Integration;

use Egircys\DoctrineSafeMigrations\Cli\CheckCommand;
use Egircys\DoctrineSafeMigrations\Environment\EnvironmentInterface;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class CliCheckCommandTest extends TestCase
{
    public function testAllFourOutputFormatsAndSchemaFieldsOnPostgresFixture(): void
    {
        $root = \dirname(__DIR__, 2);
        $fixture = 'tests/Fixture/Migrations/Postgres/Version20260102000001UnsafeDoctrineDiff.php';

        $textTester = $this->createTester($root);
        $exit = $textTester->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--format' => 'text', '--no-baseline' => true, '--no-config' => true]);
        self::assertSame(CheckCommand::EXIT_VIOLATIONS, $exit);
        $text = $textTester->getDisplay();
        self::assertStringContainsString('pg.create-index-not-concurrent', $text);
        self::assertStringContainsString('Safe recipe:', $text);
        self::assertStringContainsString('FAILED | dialect=postgresql', $text);

        $jsonTester = $this->createTester($root);
        $exit = $jsonTester->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--format' => 'json', '--no-baseline' => true, '--no-config' => true]);
        self::assertSame(CheckCommand::EXIT_VIOLATIONS, $exit);
        $decoded = json_decode($jsonTester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('version', $decoded);
        self::assertSame('0.2.2', $decoded['version']);
        self::assertSame('postgresql', $decoded['dialect']);
        self::assertIsArray($decoded['summary']);
        self::assertSame(1, $decoded['summary']['scannedFiles']);
        self::assertSame(1, $decoded['summary']['analyzedMigrations']);
        self::assertSame(8, $decoded['summary']['totalFindings']);
        self::assertSame(1, $decoded['summary']['critical']);
        self::assertSame(6, $decoded['summary']['high']);
        self::assertSame(1, $decoded['summary']['warning']);
        self::assertSame(1, $decoded['summary']['exitCode']);
        self::assertIsArray($decoded['findings']);
        self::assertCount(8, $decoded['findings']);
        self::assertIsArray($decoded['findings'][0]);
        foreach (['ruleId', 'severity', 'file', 'line', 'method', 'sql', 'message', 'recipe', 'fingerprint', 'unanalyzed'] as $key) {
            self::assertArrayHasKey($key, $decoded['findings'][0]);
        }

        $ghTester = $this->createTester($root);
        $exit = $ghTester->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--format' => 'github', '--no-baseline' => true, '--no-config' => true]);
        self::assertSame(CheckCommand::EXIT_VIOLATIONS, $exit);
        $ghOut = $ghTester->getDisplay();
        self::assertStringContainsString('::error file=tests/Fixture/Migrations/Postgres/Version20260102000001UnsafeDoctrineDiff.php,line=', $ghOut);
        self::assertStringContainsString('::warning file=tests/Fixture/Migrations/Postgres/Version20260102000001UnsafeDoctrineDiff.php,line=', $ghOut);

        $sarifTester = $this->createTester($root);
        $exit = $sarifTester->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--format' => 'sarif', '--no-baseline' => true, '--no-config' => true]);
        self::assertSame(CheckCommand::EXIT_VIOLATIONS, $exit);
        $sarif = json_decode($sarifTester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($sarif);
        self::assertSame('https://json.schemastore.org/sarif-2.1.0.json', $sarif['$schema']);
        self::assertSame('2.1.0', $sarif['version']);
        self::assertIsArray($sarif['runs']);
        self::assertCount(1, $sarif['runs']);
        self::assertIsArray($sarif['runs'][0]);
        $run = $sarif['runs'][0];

        self::assertIsArray($run['tool']);
        self::assertIsArray($run['tool']['driver']);
        self::assertSame('doctrine-safe-migrations', $run['tool']['driver']['name']);
        self::assertSame('0.2.2', $run['tool']['driver']['version']);
        self::assertIsArray($run['tool']['driver']['rules']);
        self::assertCount(25, $run['tool']['driver']['rules']);

        self::assertIsArray($run['results']);
        self::assertCount(8, $run['results']);
        self::assertIsArray($run['results'][0]);
        $firstResult = $run['results'][0];
        self::assertArrayHasKey('ruleId', $firstResult);
        self::assertArrayHasKey('level', $firstResult);
        self::assertArrayHasKey('message', $firstResult);
        self::assertArrayHasKey('locations', $firstResult);
        self::assertArrayHasKey('partialFingerprints', $firstResult);
        self::assertIsArray($firstResult['locations']);
        self::assertIsArray($firstResult['locations'][0]);
        self::assertIsArray($firstResult['locations'][0]['physicalLocation']);
        self::assertIsArray($firstResult['locations'][0]['physicalLocation']['artifactLocation']);
        self::assertIsArray($firstResult['locations'][0]['physicalLocation']['region']);
        self::assertSame($fixture, $firstResult['locations'][0]['physicalLocation']['artifactLocation']['uri']);
        self::assertGreaterThanOrEqual(1, $firstResult['locations'][0]['physicalLocation']['region']['startLine']);
    }

    public function testZeroConfigPrecedenceCustomRuleDisableRulesAndGithubActionsAutoFormat(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);

        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="mysql://user:TopSecret123@127.0.0.1:3306/app"'."\n");
        file_put_contents($tmpDir.'/migrations/Version20260120Custom.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class Version20260120Custom extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql('ALTER TABLE orders ADD COLUMN note VARCHAR(255) DEFAULT NULL');
                    $this->addSql('CREATE INDEX idx_forbidden_tag ON orders (note)');
                }
            }
            PHP);

        file_put_contents($tmpDir.'/doctrine-safe-migrations.php', <<<'PHP'
            <?php
            declare(strict_types=1);

            use Egircys\DoctrineSafeMigrations\Config\Config;
            use Egircys\DoctrineSafeMigrations\Enum\Dialect;
            use Egircys\DoctrineSafeMigrations\Enum\Severity;
            use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
            use Egircys\DoctrineSafeMigrations\Result\Violation;
            use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

            $customRule = new class () implements RuleInterface {
                public function id(): string { return 'custom.no-forbidden-tag'; }
                public function title(): string { return 'Forbid idx_forbidden_tag'; }
                public function description(): string { return 'Project convention test rule.'; }
                public function defaultSeverity(): Severity { return Severity::High; }
                public function supports(Dialect $dialect): bool { return true; }
                public function analyze(MigrationContext $context): iterable {
                    foreach ($context->sqlStatements() as $stmt) {
                        if (str_contains($stmt->rawSql, 'idx_forbidden_tag')) {
                            yield new Violation(
                                ruleId: $this->id(),
                                severity: Severity::High,
                                filePath: $context->filePath,
                                line: $stmt->startLine,
                                method: $stmt->method,
                                sql: $stmt->rawSql,
                                message: 'Forbidden index name used.',
                                recipe: 'Rename index to follow project naming conventions.',
                            );
                        }
                    }
                }
            };

            return Config::create()
                ->withPaths(['migrations'])
                ->withDialect(Dialect::PostgreSQL)
                ->withFailLevel(Severity::High)
                ->disableRules(['pg.create-index-not-concurrent', 'pg.missing-lock-timeout'])
                ->addRules($customRule);
            PHP);

        try {
            $ghTester = $this->createTester($tmpDir, 'true');
            $exit = $ghTester->execute([]);
            self::assertSame(CheckCommand::EXIT_VIOLATIONS, $exit);
            $ghOut = $ghTester->getDisplay();
            self::assertStringContainsString('::error file=migrations/Version20260120Custom.php,line=6,title=custom.no-forbidden-tag (HIGH)::', $ghOut);
            self::assertStringNotContainsString('pg.create-index-not-concurrent', $ghOut);
            self::assertStringNotContainsString('TopSecret123', $ghOut);

            $cliOverride = $this->createTester($tmpDir, 'false');
            $exitOverride = $cliOverride->execute(['--dialect' => 'mysql', '--format' => 'json']);
            self::assertSame(CheckCommand::EXIT_VIOLATIONS, $exitOverride);
            $decoded = json_decode($cliOverride->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('mysql', $decoded['dialect']);

            $noConfig = $this->createTester($tmpDir, 'false');
            $noConfigExit = $noConfig->execute(['--no-config' => true, '--format' => 'json']);
            self::assertSame(CheckCommand::EXIT_OK, $noConfigExit);
            $noConfigJson = json_decode($noConfig->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($noConfigJson);
            self::assertSame('mysql', $noConfigJson['dialect']);

            file_put_contents($tmpDir.'/broken-config.php', "<?php\nreturn 'invalid';\n");
            $badConfig = $this->createTester($tmpDir, 'false');
            self::assertSame(CheckCommand::EXIT_ERROR, $badConfig->execute(['--config' => 'broken-config.php']));
            self::assertStringContainsString('must return an instance of', $badConfig->getDisplay());
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testUndeterminedDialectExitsWithCodeTwoAndClearTwoLineHint(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/migrations/VersionPlain.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class VersionPlain extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql('SELECT 1');
                }
            }
            PHP);

        try {
            $tester = $this->createTester($tmpDir, 'false');
            $exit = $tester->execute(['paths' => ['migrations']]);
            self::assertSame(CheckCommand::EXIT_ERROR, $exit);
            $output = $tester->getDisplay();
            self::assertStringContainsString('--dialect=postgresql|mysql|mariadb', $output);
            self::assertStringContainsString('doctrine-safe-migrations init', $output);
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testApplicationDefaultCommandExecutesCheckWithoutSubcommand(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="postgresql://u:p@localhost/db"'."\n");
        file_put_contents($tmpDir.'/migrations/VersionEmpty.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class VersionEmpty extends AbstractMigration {
                public function up($schema): void {}
            }
            PHP);

        try {
            $app = ApplicationFactory::createApplication($tmpDir, $this->fakeEnv('false'));
            $app->setAutoExit(false);
            $appTester = new ApplicationTester($app);

            self::assertSame(0, $appTester->run([]));
            self::assertStringContainsString('OK | dialect=postgresql', $appTester->getDisplay());
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testFailLevelWarningVsHighAndStrictUnanalyzedExitCode(): void
    {
        $tmpDir = $this->createTempDir();
        $warningOnlyFile = $tmpDir.'/VersionWarningOnly.php';
        $dynamicOnlyFile = $tmpDir.'/VersionDynamicOnly.php';

        file_put_contents($warningOnlyFile, <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class VersionWarningOnly extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql("ALTER TABLE users ADD COLUMN bio TEXT DEFAULT ''");
                }
            }
            PHP);

        file_put_contents($dynamicOnlyFile, <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class VersionDynamicOnly extends AbstractMigration {
                public function up($schema): void {
                    $sql = 'SELECT 1';
                    $this->addSql($sql);
                }
            }
            PHP);

        try {
            $t1 = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_OK,
                $t1->execute(['paths' => ['VersionWarningOnly.php'], '--dialect' => 'postgresql', '--fail-level' => 'high']),
            );

            $t2 = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_VIOLATIONS,
                $t2->execute(['paths' => ['VersionWarningOnly.php'], '--dialect' => 'postgresql', '--fail-level' => 'warning']),
            );

            $t3 = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_OK,
                $t3->execute(['paths' => ['VersionDynamicOnly.php'], '--dialect' => 'postgresql', '--fail-level' => 'high']),
            );

            $t4 = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_ERROR,
                $t4->execute(['paths' => ['VersionDynamicOnly.php'], '--dialect' => 'postgresql', '--fail-on-unanalyzed' => true]),
            );
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testBaselineGenerationAutoLoadExplicitPathAndNoBaseline(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="postgresql://u:p@localhost/db"'."\n");
        file_put_contents($tmpDir.'/migrations/VersionLegacy.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class VersionLegacy extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql('DROP TABLE legacy_stuff');
                }
            }
            PHP);

        try {
            $before = $this->createTester($tmpDir);
            self::assertSame(CheckCommand::EXIT_VIOLATIONS, $before->execute([]));

            $gen = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_OK,
                $gen->execute(['paths' => ['migrations'], '--generate-baseline' => true]),
            );
            self::assertFileExists($tmpDir.'/.doctrine-safe-migrations-baseline.json');

            $after = $this->createTester($tmpDir);
            self::assertSame(CheckCommand::EXIT_OK, $after->execute(['paths' => ['migrations']]));
            self::assertStringContainsString('baselined=2', $after->getDisplay());

            $explicit = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_OK,
                $explicit->execute(['paths' => ['migrations'], '--baseline' => '.doctrine-safe-migrations-baseline.json']),
            );

            $ignored = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_VIOLATIONS,
                $ignored->execute(['paths' => ['migrations'], '--no-baseline' => true]),
            );
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testConfigPathAndParseErrorsReturnExitCodeTwo(): void
    {
        $root = \dirname(__DIR__, 2);

        $badDialect = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $badDialect->execute(['paths' => ['tests/Fixture/Safe'], '--dialect' => 'oracle']),
        );

        $badFormat = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $badFormat->execute(['paths' => ['tests/Fixture/Safe'], '--dialect' => 'postgresql', '--format' => 'xml']),
        );

        $badFailLevel = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $badFailLevel->execute(['paths' => ['tests/Fixture/Safe'], '--dialect' => 'postgresql', '--fail-level' => 'info']),
        );

        $missingPath = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $missingPath->execute(['paths' => ['tests/Fixture/DoesNotExist'], '--dialect' => 'postgresql']),
        );

        $missingBaseline = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $missingBaseline->execute(['paths' => ['tests/Fixture/Safe'], '--dialect' => 'postgresql', '--baseline' => 'does-not-exist.json']),
        );

        $parseErr = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $parseErr->execute(['paths' => ['tests/Fixture/Migrations/EdgeCases/BrokenSyntax.php'], '--dialect' => 'postgresql', '--no-baseline' => true]),
        );
        self::assertStringContainsString('PARSE ERROR', $parseErr->getDisplay());

        $genWithParseErr = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $genWithParseErr->execute(['paths' => ['tests/Fixture/Migrations/EdgeCases/BrokenSyntax.php'], '--dialect' => 'postgresql', '--generate-baseline' => true]),
        );
    }

    public function testPipedStdinFileList(): void
    {
        $root = \dirname(__DIR__, 2);
        $tester = $this->createTester($root);
        $tester->setInputs([
            "tests/Fixture/Safe/Version20260102000003SafeConcurrentIndex.php\n"
            ."tests/Fixture/Migrations/Postgres/Version20260102000002ConcurrentWithoutTransactionalOverride.php\n",
        ]);

        $exit = $tester->execute([
            'paths' => ['-'],
            '--dialect' => 'postgresql',
            '--format' => 'json',
            '--no-baseline' => true,
        ]);

        self::assertSame(CheckCommand::EXIT_VIOLATIONS, $exit);
        $decoded = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['summary']);
        self::assertSame(2, $decoded['summary']['scannedFiles']);
        self::assertSame(1, $decoded['summary']['totalFindings']);
    }

    public function testEmptyPipedStdinReturnsZeroFilesInsteadOfScanningDefaultMigrations(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="postgresql://u:p@localhost/db"'."\n");
        file_put_contents($tmpDir.'/migrations/Version20250101000001Unsafe.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class Version20250101000001Unsafe extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql('DROP TABLE legacy_users');
                }
            }
            PHP);

        try {
            $tester = $this->createTester($tmpDir);
            $tester->setInputs(['']);

            $exit = $tester->execute([
                'paths' => ['-'],
                '--format' => 'json',
                '--no-baseline' => true,
            ]);

            self::assertSame(CheckCommand::EXIT_OK, $exit);
            $decoded = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertIsArray($decoded['summary']);
            self::assertSame(0, $decoded['summary']['scannedFiles']);
            self::assertSame(0, $decoded['summary']['totalFindings']);
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testDiffBaseOnlyLintsMigrationsChangedSinceGitBase(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="postgresql://u:p@localhost/db"'."\n");

        try {
            $this->runGit(['init', '-b', 'main'], $tmpDir);
            $this->runGit(['config', 'user.email', 'ci@example.com'], $tmpDir);
            $this->runGit(['config', 'user.name', 'CI'], $tmpDir);

            file_put_contents($tmpDir.'/migrations/Version20250101000001OldUnsafe.php', <<<'PHP'
                <?php
                use Doctrine\Migrations\AbstractMigration;
                final class Version20250101000001OldUnsafe extends AbstractMigration {
                    public function up($schema): void {
                        $this->addSql('DROP TABLE ancient_table');
                    }
                }
                PHP);
            $this->runGit(['add', '.'], $tmpDir);
            $this->runGit(['commit', '-m', 'Initial legacy migration'], $tmpDir);

            $this->runGit(['checkout', '-b', 'feat/safe-migration'], $tmpDir);
            file_put_contents($tmpDir.'/migrations/Version20260110000001SafeNew.php', <<<'PHP'
                <?php
                use Doctrine\Migrations\AbstractMigration;
                final class Version20260110000001SafeNew extends AbstractMigration {
                    public function isTransactional(): bool { return false; }
                    public function up($schema): void {
                        $this->addSql("SET lock_timeout = '2s'");
                        $this->addSql('CREATE INDEX CONCURRENTLY idx_orders_status ON orders (status)');
                    }
                }
                PHP);
            $this->runGit(['add', '.'], $tmpDir);
            $this->runGit(['commit', '-m', 'Add safe concurrent index'], $tmpDir);

            $full = $this->createTester($tmpDir);
            self::assertSame(CheckCommand::EXIT_VIOLATIONS, $full->execute(['paths' => ['migrations']]));

            $diffSafe = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_OK,
                $diffSafe->execute(['paths' => ['migrations'], '--diff-base' => 'main', '--format' => 'json']),
            );
            $decoded = json_decode($diffSafe->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertIsArray($decoded['summary']);
            self::assertSame(1, $decoded['summary']['scannedFiles']);
            self::assertSame(0, $decoded['summary']['totalFindings']);

            $badRef = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_ERROR,
                $badRef->execute(['paths' => ['migrations'], '--diff-base' => 'nonexistent-ref']),
            );
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testBinExecutableSelfDogfoodOnSafeFixturesPasses(): void
    {
        $root = \dirname(__DIR__, 2);
        $bin = $root.'/bin/doctrine-safe-migrations';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open(
            [\PHP_BINARY, $bin, 'check', 'tests/Fixture/Safe', '--dialect=postgresql', '--format=github', '--fail-level=warning', '--fail-on-unanalyzed'],
            $descriptors,
            $pipes,
            $root,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        self::assertSame(0, $exitCode, 'stderr: '.$stderr);
        self::assertSame('', $stdout);
    }

    public function testZeroArgBinaryDoesNotHangWithOpenNonTtyStdin(): void
    {
        $root = \dirname(__DIR__, 2);
        $bin = $root.'/bin/doctrine-safe-migrations';
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="postgresql://u:p@localhost/db"'."\n");
        file_put_contents($tmpDir.'/migrations/VersionClean.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class VersionClean extends AbstractMigration {
                public function up($schema): void {}
            }
            PHP);

        try {
            $env = getenv();
            $env['GITHUB_ACTIONS'] = 'false';

            // Keep STDIN pipe OPEN (simulating `docker compose exec -T` or CI runners).
            $proc = proc_open(
                [\PHP_BINARY, $bin],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $tmpDir,
                $env,
            );
            self::assertIsResource($proc);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $stdout = '';
            $stderr = '';
            $deadline = microtime(true) + 5.0;
            $running = true;
            $exitCode = -1;

            while (microtime(true) < $deadline) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $running = false;
                    $exitCode = $status['exitcode'];
                    break;
                }
                usleep(20_000);
            }

            if ($running) {
                proc_terminate($proc);
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], true);
            stream_set_blocking($pipes[2], true);
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $closeCode = proc_close($proc);
            if (-1 === $exitCode) {
                $exitCode = $closeCode;
            }

            self::assertFalse($running, 'Zero-argument CLI must not block waiting on an open non-TTY STDIN pipe.');
            self::assertSame(0, $exitCode, 'stderr: '.$stderr.' stdout: '.$stdout);
            self::assertStringContainsString('OK | dialect=postgresql', $stdout);
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testCompactAndSummaryOptionsAndValidation(): void
    {
        $root = \dirname(__DIR__, 2);
        $fixture = 'tests/Fixture/Migrations/Postgres/Version20260102000001UnsafeDoctrineDiff.php';

        $compact = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_VIOLATIONS,
            $compact->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--compact' => true, '--no-baseline' => true, '--no-config' => true]),
        );
        self::assertStringContainsString('(pg.create-index-not-concurrent)', $compact->getDisplay());
        self::assertStringNotContainsString('Safe recipe:', $compact->getDisplay());

        $summary = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_VIOLATIONS,
            $summary->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--summary' => true, '--no-baseline' => true, '--no-config' => true]),
        );
        self::assertStringContainsString('Findings by rule:', $summary->getDisplay());
        self::assertStringContainsString('Findings by file:', $summary->getDisplay());
        self::assertStringNotContainsString('Safe recipe:', $summary->getDisplay());

        $both = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $both->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--compact' => true, '--summary' => true, '--no-config' => true]),
        );
        self::assertStringContainsString('cannot be used together', $both->getDisplay());

        $conflict = $this->createTester($root);
        self::assertSame(
            CheckCommand::EXIT_ERROR,
            $conflict->execute(['paths' => [$fixture], '--dialect' => 'postgresql', '--format' => 'json', '--compact' => true, '--no-config' => true]),
        );
        self::assertStringContainsString('cannot be combined', $conflict->getDisplay());
    }

    public function testScopedBaselineGenerationAndAlignedDuplicateCounts(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="postgresql://u:p@localhost/db"'."\n");

        try {
            $this->runGit(['init', '-b', 'main'], $tmpDir);
            $this->runGit(['config', 'user.email', 'ci@example.com'], $tmpDir);
            $this->runGit(['config', 'user.name', 'CI'], $tmpDir);

            file_put_contents($tmpDir.'/migrations/Version20250101Legacy.php', <<<'PHP'
                <?php
                use Doctrine\Migrations\AbstractMigration;
                final class Version20250101Legacy extends AbstractMigration {
                    public function up($schema): void {
                        $this->addSql("SET lock_timeout = '2s'");
                        $this->addSql('DROP TABLE legacy_dup');
                        $this->addSql('DROP TABLE legacy_dup');
                    }
                }
                PHP);
            $this->runGit(['add', '.'], $tmpDir);
            $this->runGit(['commit', '-m', 'Legacy migration'], $tmpDir);

            $this->runGit(['checkout', '-b', 'feat/new-migration'], $tmpDir);
            file_put_contents($tmpDir.'/migrations/Version20261205NewCommitted.php', <<<'PHP'
                <?php
                use Doctrine\Migrations\AbstractMigration;
                final class Version20261205NewCommitted extends AbstractMigration {
                    public function up($schema): void {
                        $this->addSql("SET lock_timeout = '2s'");
                        $this->addSql('DROP TABLE pr_committed_hazard');
                    }
                }
                PHP);
            $this->runGit(['add', '.'], $tmpDir);
            $this->runGit(['commit', '-m', 'Add PR migration'], $tmpDir);

            // Untracked migration must also stay unbaselined when using --baseline-base=main.
            file_put_contents($tmpDir.'/migrations/Version20261206NewUntracked.php', <<<'PHP'
                <?php
                use Doctrine\Migrations\AbstractMigration;
                final class Version20261206NewUntracked extends AbstractMigration {
                    public function up($schema): void {
                        $this->addSql("SET lock_timeout = '2s'");
                        $this->addSql('TRUNCATE TABLE pr_untracked_hazard');
                    }
                }
                PHP);

            // Passing --baseline-base without --generate-baseline must fail clearly.
            $misuse = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_ERROR,
                $misuse->execute(['paths' => ['migrations'], '--baseline-base' => 'main']),
            );
            self::assertStringContainsString('--generate-baseline', $misuse->getDisplay());

            // Generate baseline scoped to main: only Version20250101Legacy (2 findings in 1 unique entry).
            $gen = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_OK,
                $gen->execute(['paths' => ['migrations'], '--generate-baseline' => true, '--baseline-base' => 'main']),
            );
            self::assertStringContainsString('2 baselined findings in 1 unique entries across 1 migrations', $gen->getDisplay());

            // Running check now baselines the 2 legacy findings and reports the 2 PR findings.
            $after = $this->createTester($tmpDir);
            self::assertSame(CheckCommand::EXIT_VIOLATIONS, $after->execute(['paths' => ['migrations'], '--compact' => true]));
            $out = $after->getDisplay();
            self::assertStringContainsString('baselined=2', $out);
            self::assertStringContainsString('Version20261205NewCommitted.php', $out);
            self::assertStringContainsString('Version20261206NewUntracked.php', $out);
            self::assertStringNotContainsString('Version20250101Legacy.php', $out);

            // Generate baseline using --baseline-until=Version20261205NewCommitted (excludes Version20261206NewUntracked).
            $until = $this->createTester($tmpDir);
            self::assertSame(
                CheckCommand::EXIT_OK,
                $until->execute(['paths' => ['migrations'], '--generate-baseline' => true, '--baseline-until' => 'Version20261205NewCommitted']),
            );
            self::assertStringContainsString('3 baselined findings in 2 unique entries across 2 migrations', $until->getDisplay());

            $afterUntil = $this->createTester($tmpDir);
            self::assertSame(CheckCommand::EXIT_VIOLATIONS, $afterUntil->execute(['paths' => ['migrations'], '--compact' => true]));
            self::assertStringContainsString('baselined=3', $afterUntil->getDisplay());
            self::assertStringContainsString('Version20261206NewUntracked.php', $afterUntil->getDisplay());
            self::assertStringNotContainsString('Version20261205NewCommitted.php', $afterUntil->getDisplay());
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testFileWideSuppressionAndReadOnlyCatalogSelectEndToEnd(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/migrations/VersionRefTable.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            // safe-migrations:ignore-file pg.alter-column-type, pg.create-index-not-concurrent -- Audited read-only reference tables rebuilt in maintenance window
            use Doctrine\Migrations\AbstractMigration;
            final class VersionRefTable extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql("SET LOCAL lock_timeout = '5s'");
                    $this->addSql('ALTER TABLE location_postcodes ALTER postal_code TYPE VARCHAR(10)');
                    $this->addSql('CREATE INDEX idx_loc_postal ON location_postcodes (postal_code)');
                    $this->addSql('ALTER TABLE location_streets ALTER postal_code TYPE VARCHAR(10)');
                    $this->addSql('CREATE INDEX idx_loc_streets ON location_streets (postal_code)');
                    $this->connection->fetchFirstColumn("SELECT attname FROM pg_attribute WHERE attrelid = 'directory_public_search'::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum");
                }
            }
            PHP);

        try {
            $tester = $this->createTester($tmpDir);
            $exit = $tester->execute([
                'paths' => ['migrations'],
                '--dialect' => 'postgresql',
                '--fail-level' => 'warning',
                '--fail-on-unanalyzed' => true,
                '--no-config' => true,
                '--no-baseline' => true,
            ]);
            self::assertSame(CheckCommand::EXIT_OK, $exit, $tester->getDisplay());
            self::assertStringContainsString('suppressed=4', $tester->getDisplay());
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    private function createTester(string $workingDirectory, string $githubActionsEnv = 'false'): CommandTester
    {
        $app = ApplicationFactory::createApplication($workingDirectory, $this->fakeEnv($githubActionsEnv));
        $command = $app->find('check');

        return new CommandTester($command);
    }

    private function fakeEnv(string $githubActions): EnvironmentInterface
    {
        return new class($githubActions) implements EnvironmentInterface {
            public function __construct(private readonly string $githubActions)
            {
            }

            public function get(string $name): ?string
            {
                return 'GITHUB_ACTIONS' === $name ? $this->githubActions : null;
            }
        };
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir().'/dsm_test_'.bin2hex(random_bytes(6));
        mkdir($dir, 0o775, true);

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }

    /**
     * @param list<string> $args
     */
    private function runGit(array $args, string $cwd): void
    {
        $proc = proc_open(
            array_merge(['git'], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        self::assertSame(0, $exit, 'git '.implode(' ', $args).' failed: '.$stderr);
    }
}
