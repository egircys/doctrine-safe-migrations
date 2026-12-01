<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Ast\MigrationParserInterface;
use Egircys\DoctrineSafeMigrations\Ast\TransactionalState;
use Egircys\DoctrineSafeMigrations\Exception\MigrationParseException;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use PHPUnit\Framework\TestCase;

final class MigrationAstExtractorTest extends TestCase
{
    private MigrationParserInterface $parser;

    protected function setUp(): void
    {
        $this->parser = ApplicationFactory::createMigrationParser();
    }

    public function testExtractsPreUpUpPostUpInExecutionOrderAndIgnoresDown(): void
    {
        $fixture = __DIR__.'/../Fixture/Migrations/Postgres/Version20260102000005PreUpLockTimeoutAndPostUpDdl.php';
        $migration = $this->parser->parseFile($fixture, ApplicationFactory::createRuleRegistry()->suppressibleRuleIds());

        self::assertNotNull($migration);
        self::assertSame(TransactionalState::DefaultTrue, $migration->transactionalState);
        self::assertCount(3, $migration->sqlCalls);
        self::assertSame('preUp', $migration->sqlCalls[0]->method);
        self::assertSame('up', $migration->sqlCalls[1]->method);
        self::assertSame('postUp', $migration->sqlCalls[2]->method);
    }

    public function testResolvesIsTransactionalStates(): void
    {
        $safeConcurrent = __DIR__.'/../Fixture/Safe/Version20260102000003SafeConcurrentIndex.php';
        $mFalse = $this->parser->parseFile($safeConcurrent);
        self::assertNotNull($mFalse);
        self::assertSame(TransactionalState::False, $mFalse->transactionalState);

        $dynamicTx = __DIR__.'/../Fixture/Migrations/EdgeCases/Version20260105000003DynamicTransactional.php';
        $mUnknown = $this->parser->parseFile($dynamicTx);
        self::assertNotNull($mUnknown);
        self::assertSame(TransactionalState::Unknown, $mUnknown->transactionalState);

        $explicitTrueSource = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class ExplicitTrue extends AbstractMigration {
                public function isTransactional(): bool { return true; }
                public function up($schema): void { $this->addSql('SELECT 1'); }
            }
            PHP;
        $mTrue = $this->parser->parseSource($explicitTrueSource, 'ExplicitTrue.php');
        self::assertNotNull($mTrue);
        self::assertSame(TransactionalState::True, $mTrue->transactionalState);

        $branchingTxSource = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class BranchingTx extends AbstractMigration {
                public function isTransactional(): bool {
                    if (random_int(0, 1) === 1) {
                        return false;
                    }
                    return true;
                }
                public function up($schema): void { $this->addSql('SELECT 1'); }
            }
            PHP;
        $mBranching = $this->parser->parseSource($branchingTxSource, 'BranchingTx.php');
        self::assertNotNull($mBranching);
        self::assertSame(TransactionalState::Unknown, $mBranching->transactionalState);
    }

    public function testResolvesStaticLiteralsAndFlagsDynamicSqlFailClosed(): void
    {
        $fixture = __DIR__.'/../Fixture/Migrations/EdgeCases/Version20260105000001DynamicSqlAndHeredoc.php';
        $migration = $this->parser->parseFile($fixture);

        self::assertNotNull($migration);
        self::assertCount(8, $migration->sqlCalls);

        self::assertTrue($migration->sqlCalls[0]->isResolved());
        self::assertTrue($migration->sqlCalls[1]->isResolved());
        self::assertStringContainsString('DROP TABLE old_nowdoc_table', $migration->sqlCalls[1]->sql ?? '');
        self::assertTrue($migration->sqlCalls[2]->isResolved());
        self::assertStringContainsString('TRUNCATE TABLE old_heredoc_table', $migration->sqlCalls[2]->sql ?? '');
        self::assertTrue($migration->sqlCalls[3]->isResolved());
        self::assertSame('ALTER TABLE users DROP COLUMN legacy_concat', $migration->sqlCalls[3]->sql);

        for ($i = 4; $i < 8; ++$i) {
            self::assertFalse($migration->sqlCalls[$i]->isResolved(), \sprintf('Call #%d should be unanalyzed.', $i));
            self::assertNotNull($migration->sqlCalls[$i]->unanalyzedExpression);
            self::assertNotNull($migration->sqlCalls[$i]->unanalyzedReason);
        }
    }

    public function testHandlesPhpEolConcatNamedArgFirstClassCallableAndAnonymousClass(): void
    {
        $source = <<<'PHP_WRAP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class EdgeAstMigration extends AbstractMigration {
                public function up($schema): void {
                    $this->addSql('SELECT 1' . PHP_EOL . 'FROM dual');
                    $this->addSql(params: [], sql: 'DROP TABLE named_target');
                    $this->addSql('ALTER TABLE ' . $dynamicSuffix);
                    $fn = $this->addSql(...);
                    $this->addSql();
                    $helper = new class {
                        public function addSql(string $sql): void {}
                        public function run(): void { $this->addSql('DROP TABLE ignored_inside_anon_class'); }
                    };
                }
            }
            PHP_WRAP;
        $migration = $this->parser->parseSource($source, 'EdgeAstMigration.php');
        self::assertNotNull($migration);
        self::assertCount(5, $migration->sqlCalls);
        self::assertSame("SELECT 1\nFROM dual", $migration->sqlCalls[0]->sql);
        self::assertSame('DROP TABLE named_target', $migration->sqlCalls[1]->sql);
        self::assertFalse($migration->sqlCalls[2]->isResolved());
        self::assertFalse($migration->sqlCalls[3]->isResolved());
        self::assertFalse($migration->sqlCalls[4]->isResolved());
    }

    public function testSkipsNonMigrationClasses(): void
    {
        $fixture = __DIR__.'/../Fixture/Migrations/EdgeCases/NotAMigration.php';
        self::assertNull($this->parser->parseFile($fixture));
    }

    public function testThrowsMigrationParseExceptionOnSyntaxError(): void
    {
        $this->expectException(MigrationParseException::class);
        $this->parser->parseFile(__DIR__.'/../Fixture/Migrations/EdgeCases/BrokenSyntax.php');
    }

    public function testThrowsMigrationParseExceptionWhenFileDoesNotExist(): void
    {
        $this->expectException(MigrationParseException::class);
        $this->parser->parseFile(__DIR__.'/definitely-nonexistent-file.php');
    }
}
