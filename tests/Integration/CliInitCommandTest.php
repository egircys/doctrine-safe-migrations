<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Integration;

use Egircys\DoctrineSafeMigrations\Cli\CheckCommand;
use Egircys\DoctrineSafeMigrations\Cli\InitCommand;
use Egircys\DoctrineSafeMigrations\Config\ConfigLoader;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Environment\EnvironmentInterface;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CliInitCommandTest extends TestCase
{
    public function testInitCreatesConfigRefusesOverwriteWithoutForceAndSupportsForce(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/.env', 'DATABASE_URL="postgresql://app:secret@127.0.0.1:5432/app"'."\n");

        try {
            $app = ApplicationFactory::createApplication($tmpDir, $this->fakeEnv('false'));
            $initTester = new CommandTester($app->find('init'));

            $exit = $initTester->execute([], ['interactive' => false]);
            self::assertSame(InitCommand::EXIT_OK, $exit);

            $configPath = $tmpDir.'/doctrine-safe-migrations.php';
            self::assertFileExists($configPath);

            $config = (new ConfigLoader())->load($configPath);
            self::assertSame(['migrations'], $config->paths());
            self::assertSame(Dialect::PostgreSQL, $config->dialect());
            self::assertFalse($config->hasExplicitBaseline());

            $out = $initTester->getDisplay();
            self::assertStringContainsString('Created: doctrine-safe-migrations.php', $out);
            self::assertStringContainsString('dialect=postgresql', $out);
            self::assertStringContainsString('vendor/bin/doctrine-safe-migrations', $out);
            self::assertStringNotContainsString('secret', $out);

            $refuseTester = new CommandTester($app->find('init'));
            $refuseExit = $refuseTester->execute([], ['interactive' => false]);
            self::assertSame(InitCommand::EXIT_ERROR, $refuseExit);
            self::assertStringContainsString('--force', $refuseTester->getDisplay());

            $forceTester = new CommandTester($app->find('init'));
            $forceExit = $forceTester->execute([
                '--dialect' => 'mysql',
                '--path' => ['src/Migrations'],
                '--force' => true,
            ], ['interactive' => false]);
            self::assertSame(InitCommand::EXIT_OK, $forceExit);

            $updated = (new ConfigLoader())->load($configPath);
            self::assertSame(['src/Migrations'], $updated->paths());
            self::assertSame(Dialect::MySQL, $updated->dialect());
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testInitWithBaselineProducesImmediatelyGreenCi(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);
        file_put_contents($tmpDir.'/migrations/Version20250101Legacy.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class Version20250101Legacy extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql('DROP TABLE ancient_legacy_table');
                }
            }
            PHP);

        try {
            $app = ApplicationFactory::createApplication($tmpDir, $this->fakeEnv('false'));
            $initTester = new CommandTester($app->find('init'));
            $exit = $initTester->execute([
                '--dialect' => 'postgresql',
                '--path' => ['migrations'],
                '--with-baseline' => true,
            ], ['interactive' => false]);

            self::assertSame(InitCommand::EXIT_OK, $exit);
            self::assertFileExists($tmpDir.'/doctrine-safe-migrations.php');
            self::assertFileExists($tmpDir.'/.doctrine-safe-migrations-baseline.json');

            $checkTester = new CommandTester($app->find('check'));
            self::assertSame(CheckCommand::EXIT_OK, $checkTester->execute([]));
            self::assertStringContainsString('baselined=2', $checkTester->getDisplay());
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testInitNonInteractiveFailsWhenDialectUndeterminedAndInteractiveSucceeds(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);

        try {
            $app = ApplicationFactory::createApplication($tmpDir, $this->fakeEnv('false'));

            $nonInteractive = new CommandTester($app->find('init'));
            self::assertSame(InitCommand::EXIT_ERROR, $nonInteractive->execute([], ['interactive' => false]));
            self::assertStringContainsString('--dialect=postgresql|mysql|mariadb', $nonInteractive->getDisplay());

            $interactive = new CommandTester($app->find('init'));
            $interactive->setInputs(['migrations', 'mariadb', 'no']);
            self::assertSame(InitCommand::EXIT_OK, $interactive->execute([], ['interactive' => true]));

            $config = (new ConfigLoader())->load($tmpDir.'/doctrine-safe-migrations.php');
            self::assertSame(Dialect::MariaDB, $config->dialect());
            self::assertSame(['migrations'], $config->paths());
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testInitSupportsFailOnUnanalyzedAndBaselineScopingWithAlignedCounts(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);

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
        file_put_contents($tmpDir.'/migrations/Version20261205New.php', <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class Version20261205New extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql("SET lock_timeout = '2s'");
                    $this->addSql('DROP TABLE new_unbaselined');
                }
            }
            PHP);

        try {
            $app = ApplicationFactory::createApplication($tmpDir, $this->fakeEnv('false'));
            $initTester = new CommandTester($app->find('init'));
            $exit = $initTester->execute([
                '--dialect' => 'postgresql',
                '--path' => ['migrations'],
                '--baseline-until' => 'Version20250101Legacy',
                '--fail-on-unanalyzed' => true,
            ], ['interactive' => false]);

            self::assertSame(InitCommand::EXIT_OK, $exit, $initTester->getDisplay());
            $out = $initTester->getDisplay();
            self::assertStringContainsString('2 baselined findings in 1 unique entries across 1 migrations', $out);
            self::assertStringContainsString('failOnUnanalyzed=true', $out);

            $config = (new ConfigLoader())->load($tmpDir.'/doctrine-safe-migrations.php');
            self::assertTrue($config->failOnUnanalyzed());
            self::assertTrue($config->hasExplicitBaseline());

            $checkTester = new CommandTester($app->find('check'));
            self::assertSame(CheckCommand::EXIT_VIOLATIONS, $checkTester->execute(['--compact' => true]));
            $checkOut = $checkTester->getDisplay();
            self::assertStringContainsString('baselined=2', $checkOut);
            self::assertStringContainsString('Version20261205New.php', $checkOut);
            self::assertStringNotContainsString('Version20250101Legacy.php', $checkOut);
        } finally {
            $this->removeDir($tmpDir);
        }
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
        $dir = sys_get_temp_dir().'/dsm_init_'.bin2hex(random_bytes(6));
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
}
