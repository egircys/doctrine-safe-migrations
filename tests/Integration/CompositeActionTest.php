<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class CompositeActionTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/safe-migrations-action-'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir.'/tools', 0o775, true);
        mkdir($this->tmpDir.'/runner', 0o775, true);
        mkdir($this->tmpDir.'/project/vendor/bin', 0o775, true);

        // A project installation must not override the selected Action source/version.
        file_put_contents($this->tmpDir.'/project/vendor/bin/doctrine-safe-migrations', '<?php exit(88);');
        file_put_contents($this->tmpDir.'/project/composer.lock', 'project lock sentinel');
        file_put_contents($this->tmpDir.'/project/VersionActionPolicy.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            use Doctrine\Migrations\AbstractMigration;
            final class VersionActionPolicy extends AbstractMigration {
                public function isTransactional(): bool { return false; }
                public function up($schema): void {
                    $this->addSql('CREATE INDEX CONCURRENTLY idx_orders_email ON orders(email)');
                }
            }
            PHP);
        file_put_contents($this->tmpDir.'/project/doctrine-safe-migrations.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            use Egircys\DoctrineSafeMigrations\Config\Config;
            use Egircys\DoctrineSafeMigrations\Enum\Dialect;
            use Egircys\DoctrineSafeMigrations\Enum\Severity;
            return Config::create()
                ->withPaths(['VersionActionPolicy.php'])
                ->withDialect(Dialect::PostgreSQL)
                ->withFailLevel(Severity::Warning);
            PHP);

        // Stub only the network/dependency installation. The policy tests execute
        // the actual analyzer and config; CI also installs the archived Action.
        file_put_contents($this->tmpDir.'/tools/composer', <<<'PHP'
            #!/usr/bin/env php
            <?php
            declare(strict_types=1);
            $toolDir = getenv('SAFE_MIGRATIONS_TOOL_DIR');
            $manifest = json_decode(file_get_contents($toolDir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
            file_put_contents(getenv('SAFE_MIGRATIONS_TEST_LOG'), json_encode([
                'requirement' => $manifest['require']['egircys/doctrine-safe-migrations'],
                'source' => $manifest['repositories'][0]['url'] ?? null,
                'directory' => $toolDir,
            ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
            if ('1' === getenv('SAFE_MIGRATIONS_TEST_INSTALL_FAIL')) {
                exit(1);
            }
            mkdir($toolDir.'/vendor/bin', 0775, true);
            file_put_contents($toolDir.'/vendor/bin/doctrine-safe-migrations', <<<'BIN'
            <?php
            declare(strict_types=1);
            if ('metadata' === getenv('SAFE_MIGRATIONS_TEST_MODE')) {
                $manifest = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true, 512, JSON_THROW_ON_ERROR);
                echo json_encode(['requirement' => $manifest['require']['egircys/doctrine-safe-migrations']], JSON_THROW_ON_ERROR);
                exit(0);
            }
            require getenv('SAFE_MIGRATIONS_TEST_ROOT').'/vendor/autoload.php';
            exit(Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory::createApplication()->run());
            BIN);
            PHP);
        chmod($this->tmpDir.'/tools/composer', 0o775);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            self::assertInstanceOf(\SplFileInfo::class, $item);
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->tmpDir);
    }

    public function testDefaultActionUsesItsSourceAndHonorsProjectWarningPolicy(): void
    {
        $result = $this->runAction(['INPUT_FORMAT' => 'json']);

        self::assertSame(1, $result['exit'], $result['stderr']);
        $report = json_decode($result['stdout'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame('0.2.1', $report['version']);
        self::assertIsArray($report['summary']);
        self::assertSame(1, $report['summary']['warning']);
        self::assertSame(1, $report['summary']['exitCode']);

        $installations = $this->installations();
        self::assertCount(1, $installations);
        self::assertSame('dev-action', $installations[0]['requirement']);
        self::assertSame(\dirname(__DIR__, 2), $installations[0]['source']);
        self::assertDirectoryDoesNotExist($installations[0]['directory']);
        self::assertSame('project lock sentinel', file_get_contents($this->tmpDir.'/project/composer.lock'));
        self::assertSame('<?php exit(88);', file_get_contents($this->tmpDir.'/project/vendor/bin/doctrine-safe-migrations'));
    }

    public function testExplicitThresholdOverridesConfigAndDefaultFormatRemainsAutomatic(): void
    {
        $result = $this->runAction(['INPUT_FAIL_LEVEL' => 'high']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('::warning ', $result['stdout']);
        self::assertStringContainsString('pg.missing-lock-timeout', $result['stdout']);
    }

    public function testExplicitVersionsAreHonoredOnEveryInvocation(): void
    {
        foreach (['0.2.0', '0.2.1'] as $version) {
            $result = $this->runAction([
                'INPUT_VERSION' => $version,
                'SAFE_MIGRATIONS_TEST_MODE' => 'metadata',
            ]);
            self::assertSame(0, $result['exit'], $result['stderr']);
            self::assertSame(['requirement' => $version], json_decode($result['stdout'], true, 512, \JSON_THROW_ON_ERROR));
        }

        $installations = $this->installations();
        self::assertCount(2, $installations);
        self::assertSame('0.2.0', $installations[0]['requirement']);
        self::assertSame('0.2.1', $installations[1]['requirement']);
        self::assertNull($installations[0]['source']);
        self::assertNull($installations[1]['source']);
        self::assertNotSame($installations[0]['directory'], $installations[1]['directory']);
        self::assertDirectoryDoesNotExist($installations[0]['directory']);
        self::assertDirectoryDoesNotExist($installations[1]['directory']);
    }

    public function testInstallationFailureReturnsErrorAndCleansUp(): void
    {
        $result = $this->runAction(['SAFE_MIGRATIONS_TEST_INSTALL_FAIL' => '1']);

        self::assertSame(2, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Unable to install the selected', $result['stderr']);
        self::assertDirectoryDoesNotExist($this->installations()[0]['directory']);
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runAction(array $overrides): array
    {
        $root = \dirname(__DIR__, 2);
        $parentEnvironment = getenv();
        $environment = array_merge($parentEnvironment, [
            'PATH' => $this->tmpDir.'/tools:'.($parentEnvironment['PATH'] ?? ''),
            'GITHUB_ACTION_PATH' => $root,
            'GITHUB_ACTIONS' => 'true',
            'RUNNER_TEMP' => $this->tmpDir.'/runner',
            'INPUT_PATHS' => '',
            'INPUT_DIALECT' => '',
            'INPUT_CONFIG' => '',
            'INPUT_BASELINE' => '',
            'INPUT_FAIL_LEVEL' => '',
            'INPUT_FORMAT' => '',
            'INPUT_DIFF_BASE' => '',
            'INPUT_WORKING_DIRECTORY' => $this->tmpDir.'/project',
            'INPUT_VERSION' => '',
            'SAFE_MIGRATIONS_TEST_ROOT' => $root,
            'SAFE_MIGRATIONS_TEST_LOG' => $this->tmpDir.'/installations.jsonl',
            'SAFE_MIGRATIONS_TEST_MODE' => 'linter',
            'SAFE_MIGRATIONS_TEST_INSTALL_FAIL' => '',
        ], $overrides);
        $process = proc_open(['bash', $root.'/action/run.sh'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $root, $environment);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @return list<array{requirement: string, source: ?string, directory: string}>
     */
    private function installations(): array
    {
        $lines = file($this->tmpDir.'/installations.jsonl', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        $installations = [];
        foreach ($lines as $line) {
            $item = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($item);
            self::assertIsString($item['requirement']);
            self::assertTrue(null === $item['source'] || \is_string($item['source']));
            self::assertIsString($item['directory']);
            $installations[] = ['requirement' => $item['requirement'], 'source' => $item['source'], 'directory' => $item['directory']];
        }

        return $installations;
    }
}
