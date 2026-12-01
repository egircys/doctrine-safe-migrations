<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\AutoDetection\ProjectDetector;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Environment\EnvironmentInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectDetectorTest extends TestCase
{
    public function testDetectsMigrationsPathFromDoctrineMigrationsYamlAndFallbacks(): void
    {
        $tmpDir = $this->createTempDir();

        try {
            mkdir($tmpDir.'/config/packages', 0o775, true);
            mkdir($tmpDir.'/db/custom_migrations', 0o775, true);
            mkdir($tmpDir.'/src/Migrations', 0o775, true);

            file_put_contents($tmpDir.'/config/packages/doctrine_migrations.yaml', <<<'YAML'
                doctrine_migrations:
                    # Custom migrations path with project_dir placeholder
                    migrations_paths:
                        'App\Migrations': '%kernel.project_dir%/db/custom_migrations'
                        'App\Secondary': "src/Migrations" # trailing comment
                    enable_profiler: false
                YAML);

            $detector = new ProjectDetector($this->env([]));
            self::assertSame(['db/custom_migrations', 'src/Migrations'], $detector->detectMigrationsPaths($tmpDir));

            unlink($tmpDir.'/config/packages/doctrine_migrations.yaml');
            self::assertSame(['src/Migrations'], $detector->detectMigrationsPaths($tmpDir));

            mkdir($tmpDir.'/migrations', 0o775, true);
            self::assertSame(['migrations'], $detector->detectMigrationsPaths($tmpDir));
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    #[DataProvider('provideEnvDatabaseUrls')]
    public function testDetectsDialectFromEnvFilesWithEnvLocalPrecedence(
        ?string $envContent,
        ?string $envLocalContent,
        ?Dialect $expected,
    ): void {
        $tmpDir = $this->createTempDir();

        try {
            if (null !== $envContent) {
                file_put_contents($tmpDir.'/.env', $envContent);
            }
            if (null !== $envLocalContent) {
                file_put_contents($tmpDir.'/.env.local', $envLocalContent);
            }

            $detector = new ProjectDetector($this->env([]));
            self::assertSame($expected, $detector->detectDialect($tmpDir));
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    /**
     * @return iterable<string, array{?string, ?string, ?Dialect}>
     */
    public static function provideEnvDatabaseUrls(): iterable
    {
        yield 'postgresql scheme in .env' => [
            'DATABASE_URL="postgresql://app:SuperSecretPass@127.0.0.1:5432/app?serverVersion=16&charset=utf8"',
            null,
            Dialect::PostgreSQL,
        ];
        yield 'postgres short scheme in .env' => [
            "DATABASE_URL='postgres://user:pass@localhost/db'",
            null,
            Dialect::PostgreSQL,
        ];
        yield 'mysql scheme in .env' => [
            'DATABASE_URL=mysql://user:pass@127.0.0.1:3306/app?serverVersion=8.0.36 # inline comment',
            null,
            Dialect::MySQL,
        ];
        yield 'mariadb scheme in .env' => [
            'DATABASE_URL="mariadb://user:pass@127.0.0.1:3306/app"',
            null,
            Dialect::MariaDB,
        ];
        yield 'mysql scheme with mariadb serverVersion' => [
            'DATABASE_URL="mysql://user:pass@127.0.0.1:3306/app?serverVersion=10.11.6-MariaDB&charset=utf8mb4"',
            null,
            Dialect::MariaDB,
        ];
        yield 'mysql scheme with mariadb- prefix serverVersion' => [
            'DATABASE_URL="mysql://user:pass@127.0.0.1:3306/app?serverVersion=mariadb-11.2.2"',
            null,
            Dialect::MariaDB,
        ];
        yield '.env.local overrides .env' => [
            'DATABASE_URL="mysql://user:pass@127.0.0.1:3306/app"',
            'DATABASE_URL="postgresql://user:pass@127.0.0.1:5432/app"',
            Dialect::PostgreSQL,
        ];
        yield 'commented out DATABASE_URL ignored' => [
            "# DATABASE_URL=\"postgresql://user:pass@localhost/db\"\nAPP_ENV=dev\n",
            null,
            null,
        ];
        yield 'sqlite unsupported returns null' => [
            'DATABASE_URL="sqlite:///%kernel.project_dir%/var/data.db"',
            null,
            null,
        ];
    }

    public function testFallsBackToFirstFiveVersionFilesForDialectDetection(): void
    {
        $tmpDir = $this->createTempDir();
        mkdir($tmpDir.'/migrations', 0o775, true);

        try {
            for ($i = 1; $i <= 4; ++$i) {
                file_put_contents(
                    \sprintf('%s/migrations/Version2026010%d.php', $tmpDir, $i),
                    "<?php\nfinal class Version2026010{$i} {}\n",
                );
            }
            file_put_contents(
                $tmpDir.'/migrations/Version20260105.php',
                <<<'PHP'
                    <?php
                    final class Version20260105 {
                        public function up($schema): void {
                            $this->abortIf(!$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\MariaDBPlatform);
                        }
                    }
                    PHP,
            );
            file_put_contents(
                $tmpDir.'/migrations/Version20260106.php',
                <<<'PHP'
                    <?php
                    final class Version20260106 {
                        public function up($schema): void {
                            $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'postgresql');
                        }
                    }
                    PHP,
            );

            $detector = new ProjectDetector($this->env([]));
            self::assertSame(Dialect::MariaDB, $detector->detectDialect($tmpDir, ['migrations']));

            unlink($tmpDir.'/migrations/Version20260105.php');
            self::assertSame(Dialect::PostgreSQL, $detector->detectDialect($tmpDir, ['migrations']));
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testDetectsConfigFilesBaselineAndGithubActionsFormatViaInjectedEnvironment(): void
    {
        $emptyDir = $this->createTempDir();
        $distDir = $this->createTempDir();
        $fullDir = $this->createTempDir();

        try {
            $plainDetector = new ProjectDetector($this->env(['GITHUB_ACTIONS' => 'false']));
            self::assertNull($plainDetector->detectConfigFile($emptyDir));
            self::assertNull($plainDetector->detectBaselineFile($emptyDir));
            self::assertSame('text', $plainDetector->detectDefaultFormat());

            $emptyEnvDetector = new ProjectDetector($this->env([]));
            self::assertSame('text', $emptyEnvDetector->detectDefaultFormat());

            file_put_contents($distDir.'/doctrine-safe-migrations.dist.php', "<?php\n");
            self::assertSame($distDir.'/doctrine-safe-migrations.dist.php', $plainDetector->detectConfigFile($distDir));

            file_put_contents($fullDir.'/doctrine-safe-migrations.dist.php', "<?php\n");
            file_put_contents($fullDir.'/doctrine-safe-migrations.php', "<?php\n");
            file_put_contents($fullDir.'/.doctrine-safe-migrations-baseline.json', '{"version":1,"entries":[]}');

            $ghDetector = new ProjectDetector($this->env(['GITHUB_ACTIONS' => 'true']));
            $detected = $ghDetector->detect($fullDir);
            self::assertSame($fullDir.'/doctrine-safe-migrations.php', $detected->configFile);
            self::assertSame($fullDir.'/.doctrine-safe-migrations-baseline.json', $detected->baselineFile);
            self::assertSame('github', $detected->defaultFormat);
        } finally {
            $this->removeDir($emptyDir);
            $this->removeDir($distDir);
            $this->removeDir($fullDir);
        }
    }

    /**
     * @param array<string, string> $vars
     */
    private function env(array $vars): EnvironmentInterface
    {
        return new class($vars) implements EnvironmentInterface {
            /**
             * @param array<string, string> $vars
             */
            public function __construct(private readonly array $vars)
            {
            }

            public function get(string $name): ?string
            {
                return $this->vars[$name] ?? null;
            }
        };
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir().'/dsm_detect_'.bin2hex(random_bytes(6));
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
