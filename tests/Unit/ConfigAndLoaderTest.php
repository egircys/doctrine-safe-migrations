<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Config\Config;
use Egircys\DoctrineSafeMigrations\Config\ConfigLoader;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Exception\InvalidConfigurationException;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;
use PHPUnit\Framework\TestCase;

final class ConfigAndLoaderTest extends TestCase
{
    public function testFluentBuilderIsImmutableAndStoresAllOptions(): void
    {
        $customRule = $this->createCustomRule('custom.forbid-temp-prefix');

        $base = Config::create();
        $configured = $base
            ->withPaths(['migrations', 'src/Migrations'])
            ->withDialect(Dialect::PostgreSQL)
            ->withFailLevel(Severity::Warning)
            ->withBaseline('.custom-baseline.json')
            ->withFailOnUnanalyzed(true)
            ->disableRules(['PG.MISSING-LOCK-TIMEOUT', 'pg.missing-lock-timeout'])
            ->addRules($customRule);

        self::assertNull($base->paths());
        self::assertNull($base->dialect());
        self::assertNull($base->failLevel());
        self::assertFalse($base->hasExplicitBaseline());
        self::assertNull($base->failOnUnanalyzed());
        self::assertSame([], $base->disabledRules());
        self::assertSame([], $base->customRules());

        self::assertSame(['migrations', 'src/Migrations'], $configured->paths());
        self::assertSame(Dialect::PostgreSQL, $configured->dialect());
        self::assertSame(Severity::Warning, $configured->failLevel());
        self::assertSame('.custom-baseline.json', $configured->baselinePath());
        self::assertTrue($configured->hasExplicitBaseline());
        self::assertTrue($configured->failOnUnanalyzed());
        self::assertSame(['pg.missing-lock-timeout'], $configured->disabledRules());
        self::assertSame([$customRule], $configured->customRules());

        $noBaseline = $configured->withBaseline(null);
        self::assertNull($noBaseline->baselinePath());
        self::assertTrue($noBaseline->hasExplicitBaseline());
    }

    public function testBuilderRejectsEmptyPathsBlankBaselineBlankDisabledRuleAndBlankCustomRuleId(): void
    {
        $this->assertThrowsInvalidConfig(static fn (): Config => Config::create()->withPaths([]));
        $this->assertThrowsInvalidConfig(static fn (): Config => Config::create()->withPaths(['   ']));
        $this->assertThrowsInvalidConfig(static fn (): Config => Config::create()->withBaseline('   '));
        $this->assertThrowsInvalidConfig(static fn (): Config => Config::create()->disableRules(['  ']));
        $this->assertThrowsInvalidConfig(fn (): Config => Config::create()->addRules($this->createCustomRule('   ')));
    }

    public function testConfigLoaderLoadsValidConfigAndRejectsInvalidOnes(): void
    {
        $tmpDir = sys_get_temp_dir().'/dsm_cfg_'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0o775, true);

        $validFile = $tmpDir.'/valid.php';
        $wrongTypeFile = $tmpDir.'/wrong-type.php';
        $throwingFile = $tmpDir.'/throwing.php';

        file_put_contents($validFile, <<<'PHP'
            <?php
            declare(strict_types=1);

            use Egircys\DoctrineSafeMigrations\Config\Config;
            use Egircys\DoctrineSafeMigrations\Enum\Dialect;
            use Egircys\DoctrineSafeMigrations\Enum\Severity;

            return Config::create()
                ->withPaths(['migrations'])
                ->withDialect(Dialect::MariaDB)
                ->withFailLevel(Severity::Critical);
            PHP);

        file_put_contents($wrongTypeFile, "<?php\nreturn ['not' => 'a config'];\n");
        file_put_contents($throwingFile, "<?php\nthrow new \\RuntimeException('boom');\n");

        $loader = new ConfigLoader();

        try {
            $loaded = $loader->load($validFile);
            self::assertSame(['migrations'], $loaded->paths());
            self::assertSame(Dialect::MariaDB, $loaded->dialect());
            self::assertSame(Severity::Critical, $loaded->failLevel());

            $this->assertThrowsInvalidConfig(static fn (): Config => $loader->load($tmpDir.'/missing.php'));
            $this->assertThrowsInvalidConfig(static fn (): Config => $loader->load($wrongTypeFile));
            $this->assertThrowsInvalidConfig(static fn (): Config => $loader->load($throwingFile));
        } finally {
            @unlink($validFile);
            @unlink($wrongTypeFile);
            @unlink($throwingFile);
            @rmdir($tmpDir);
        }
    }

    private function assertThrowsInvalidConfig(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected InvalidConfigurationException to be thrown.');
        } catch (InvalidConfigurationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function createCustomRule(string $id): RuleInterface
    {
        return new class($id) implements RuleInterface {
            public function __construct(private readonly string $ruleId)
            {
            }

            public function id(): string
            {
                return $this->ruleId;
            }

            public function title(): string
            {
                return 'Custom test rule';
            }

            public function description(): string
            {
                return 'Custom test rule description.';
            }

            public function defaultSeverity(): Severity
            {
                return Severity::High;
            }

            public function supports(Dialect $dialect): bool
            {
                return true;
            }

            public function analyze(MigrationContext $context): iterable
            {
                foreach ($context->sqlStatements() as $stmt) {
                    if (str_contains($stmt->normalizedSql, 'FORBIDDEN_TOKEN')) {
                        yield new Violation(
                            ruleId: $this->ruleId,
                            severity: Severity::High,
                            filePath: $context->filePath,
                            line: $stmt->startLine,
                            method: $stmt->method,
                            sql: $stmt->rawSql,
                            message: 'Found forbidden token.',
                            recipe: 'Remove FORBIDDEN_TOKEN from the migration.',
                        );
                    }
                }
            }
        };
    }
}
