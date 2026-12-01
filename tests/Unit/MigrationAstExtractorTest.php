<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Ast\MigrationParserInterface;
use Egircys\DoctrineSafeMigrations\Ast\TransactionalState;
use Egircys\DoctrineSafeMigrations\Exception\MigrationParseException;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('conditionalSqlScopes')]
    public function testMarksConditionalSqlWithoutLeakingTheScope(string $body): void
    {
        $source = '<?php use Doctrine\\Migrations\\AbstractMigration; final class ConditionalMigration extends AbstractMigration {'
            .'public function up($schema): void {'
            .'$this->addSql("SELECT 1");'
            .$body
            .'$this->addSql("SELECT 2");'
            .'}}';
        $migration = $this->parser->parseSource($source, 'ConditionalMigration.php');

        self::assertNotNull($migration);
        self::assertCount(3, $migration->sqlCalls);
        self::assertFalse($migration->sqlCalls[0]->isConditional);
        self::assertSame('CREATE TABLE users (id INT)', $migration->sqlCalls[1]->sql);
        self::assertTrue($migration->sqlCalls[1]->isConditional);
        self::assertFalse($migration->sqlCalls[2]->isConditional);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function conditionalSqlScopes(): iterable
    {
        $sql = '$this->addSql("CREATE TABLE users (id INT)")';

        yield 'if' => ['if ($condition) {'.$sql.';}'];
        yield 'else if' => ['if ($condition) {} elseif ($other) {'.$sql.';}'];
        yield 'else' => ['if ($condition) {} else {'.$sql.';}'];
        yield 'nested branches' => ['if ($condition) { while ($other) {'.$sql.'; break;} }'];
        yield 'for' => ['for ($i = 0; $i < $count; ++$i) {'.$sql.';}'];
        yield 'foreach' => ['foreach ($items as $item) {'.$sql.';}'];
        yield 'while' => ['while ($condition) {'.$sql.'; break;}'];
        yield 'do while' => ['do {'.$sql.';} while ($condition);'];
        yield 'switch' => ['switch ($value) { case 1: '.$sql.'; break; }'];
        yield 'try' => ['try {'.$sql.';} catch (\\Throwable $error) {}'];
        yield 'catch' => ['try {} catch (\\Throwable $error) {'.$sql.';}'];
        yield 'finally' => ['try {} finally {'.$sql.';}'];
        yield 'ternary' => ['$condition ? '.$sql.' : null;'];
        yield 'match' => ['match ($value) {1 => '.$sql.', default => null};'];
        yield 'boolean and' => ['$condition && '.$sql.';'];
        yield 'boolean or' => ['$condition || '.$sql.';'];
        yield 'logical and' => ['$condition and '.$sql.';'];
        yield 'logical or' => ['$condition or '.$sql.';'];
        yield 'coalesce' => ['$value ?? '.$sql.';'];
        yield 'coalesce assignment' => ['$value ??= '.$sql.';'];
        yield 'nullsafe call' => ['$this?->addSql("CREATE TABLE users (id INT)");'];
    }

    #[DataProvider('earlyExits')]
    public function testDoesNotTreatSqlAfterPossibleEarlyExitAsGuaranteed(string $exit): void
    {
        $source = '<?php use Doctrine\\Migrations\\AbstractMigration; final class EarlyExitMigration extends AbstractMigration {'
            .'public function preUp($schema): void {'.$exit.'$this->addSql("CREATE TABLE users (id INT)"); done:;}'
            .'public function up($schema): void {$this->addSql("CREATE INDEX idx_users ON users (id)");}'
            .'}';
        $migration = $this->parser->parseSource($source, 'EarlyExitMigration.php');

        self::assertNotNull($migration);
        self::assertCount(2, $migration->sqlCalls);
        self::assertTrue($migration->sqlCalls[0]->isConditional);
        self::assertFalse($migration->sqlCalls[1]->isConditional);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function earlyExits(): iterable
    {
        yield 'return' => ['return;'];
        yield 'conditional return' => ['if ($condition) { return; }'];
        yield 'throw' => ['if ($condition) { throw new \\RuntimeException(); }'];
        yield 'exit' => ['if ($condition) { exit; }'];
        yield 'goto' => ['goto done;'];
    }

    public function testExtractsSupportedDirectCallForms(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class DirectCalls extends AbstractMigration {
                public function up($schema): void {
                    $this->ADDSQL('SELECT 1');
                    $this->{'addSql'}('SELECT 2');
                    $this->{'add' . 'Sql'}('SELECT 3');
                    self::addSql('SELECT 4');
                    parent::addSql('SELECT 5');
                    static::addSql(sql: 'SELECT 6');
                    $this::addSql('SELECT 7');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'DirectCalls.php');

        self::assertNotNull($migration);
        self::assertCount(7, $migration->sqlCalls);
        foreach ($migration->sqlCalls as $index => $call) {
            self::assertSame('SELECT '.($index + 1), $call->sql);
            self::assertFalse($call->isConditional);
        }
    }

    public function testReportsCalledHelpersAndDynamicMigrationMethods(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class HelperCalls extends AbstractMigration {
                public function up($schema): void {
                    $this->changeSchema();
                    self::changeSchema();
                    parent::up($schema);
                    $this->{$method}();
                    $alias = $this;
                    $alias->addSql('CREATE TABLE not_proven_new (id INT)');
                }
                private function changeSchema(): void {
                    $this->addSql('DROP TABLE users');
                }
                private function unused(): void {
                    $this->addSql('CREATE TABLE unused (id INT)');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'HelperCalls.php');

        self::assertNotNull($migration);
        self::assertCount(5, $migration->sqlCalls);
        foreach ($migration->sqlCalls as $call) {
            self::assertFalse($call->isResolved());
            self::assertSame('up', $call->method);
            self::assertNotNull($call->unanalyzedExpression);
            self::assertNotNull($call->unanalyzedReason);
        }
        self::assertSame(5, $migration->sqlCalls[0]->startLine);
        self::assertStringContainsString('Helper method changeschema()', $migration->sqlCalls[0]->unanalyzedReason ?? '');
        self::assertStringContainsString('Dynamic migration method', $migration->sqlCalls[3]->unanalyzedReason ?? '');
        self::assertStringContainsString('migration alias', $migration->sqlCalls[4]->unanalyzedReason ?? '');
    }

    public function testIgnoresBodiesOfUnusedClosuresFunctionsAndClassMethods(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class UnusedBodies extends AbstractMigration {
                public function up($schema): void {
                    $unused = function () { $this->addSql('CREATE TABLE users (id INT)'); return; };
                    $arrow = fn () => $this->addSql('CREATE TABLE users (id INT)');
                    function unusedFunction() { $this->addSql('CREATE TABLE users (id INT)'); }
                    $helper = new class {
                        public function unused() { $this->addSql('CREATE TABLE users (id INT)'); }
                    };
                    $this->addSql('CREATE INDEX idx_users ON users (id)');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'UnusedBodies.php');

        self::assertNotNull($migration);
        self::assertCount(1, $migration->sqlCalls);
        self::assertSame('CREATE INDEX idx_users ON users (id)', $migration->sqlCalls[0]->sql);
        self::assertFalse($migration->sqlCalls[0]->isConditional);
    }

    public function testReportsUnmodeledClosureAndCallbackInvocation(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class InvokedClosures extends AbstractMigration {
                public function up($schema): void {
                    (function () { $this->addSql('DROP TABLE users'); })();
                    (fn () => $this->addSql('DROP TABLE users'))();
                    $run = fn () => $this->addSql('DROP TABLE users');
                    $run();
                    call_user_func([$this, 'changeSchema']);
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'InvokedClosures.php');

        self::assertNotNull($migration);
        self::assertCount(4, $migration->sqlCalls);
        foreach ($migration->sqlCalls as $call) {
            self::assertFalse($call->isResolved());
            self::assertStringContainsString('callback invocation', $call->unanalyzedReason ?? '');
        }
    }

    #[DataProvider('sqlCapableCallbacks')]
    public function testReportsHigherOrderSqlCallbacksWithoutTreatingTheirSqlAsExecuted(string $callbackCall): void
    {
        $source = '<?php use Doctrine\\Migrations\\AbstractMigration; final class HigherOrderCallbacks extends AbstractMigration {'
            .'public function up($schema): void {'
            .$callbackCall
            .'$this->addSql("CREATE INDEX idx_users ON users (id)");'
            .'}}';
        $migration = $this->parser->parseSource($source, 'HigherOrderCallbacks.php');

        self::assertNotNull($migration);
        self::assertCount(2, $migration->sqlCalls);
        self::assertFalse($migration->sqlCalls[0]->isResolved());
        self::assertStringContainsString('callback that may queue or execute SQL', $migration->sqlCalls[0]->unanalyzedReason ?? '');
        self::assertSame('CREATE INDEX idx_users ON users (id)', $migration->sqlCalls[1]->sql);
        self::assertFalse($migration->sqlCalls[1]->isConditional);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sqlCapableCallbacks(): iterable
    {
        yield 'inline arrow' => ['array_map(fn ($item) => $this->addSql("CREATE TABLE users (id INT)"), $items);'];
        yield 'inline closure' => ['array_walk($items, function ($item) { $this->addSql("CREATE TABLE users (id INT)"); });'];
        yield 'helper call' => ['array_map(fn ($item) => $this->changeSchema(), $items);'];
        yield 'connection write' => ['array_map(fn ($item) => $this->connection->executeStatement("DROP TABLE users"), $items);'];
        yield 'schema write' => ['array_map(fn ($item) => $schema->dropTable("users"), $items);'];
        yield 'named helper inside callback' => ['array_map(fn ($item) => queueReset($this), $items);'];
        yield 'stored callable alias' => ['$callback = fn ($item) => $this->addSql("CREATE TABLE users (id INT)"); $alias = $callback; array_map($alias, $items);'];
        yield 'array callable' => ['array_map([$this, "changeSchema"], $items);'];
        yield 'external instance method' => ['$runner->each($items, fn ($item) => $this->addSql("CREATE TABLE users (id INT)"));'];
        yield 'external static method' => ['Runner::each($items, fn ($item) => $this->addSql("CREATE TABLE users (id INT)"));'];
    }

    public function testKeepsFormattingAndReadOnlySchemaCallbacksQuiet(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class ReadOnlyCallbacks extends AbstractMigration {
                public function up($schema): void {
                    array_map(fn ($name) => strtoupper($name), $names);
                    array_map(function ($name) { return sprintf('prefix_%s', $name); }, $names);
                    array_filter($names, fn ($name) => $schema->hasTable($name));
                    $hasColumn = fn ($name) => $schema->getTable('users')->hasColumn($name);
                    $alias = $hasColumn;
                    array_filter($names, $alias);
                    array_map([$this, 'getDescription'], $names);
                    $this->addSql('SELECT 1');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'ReadOnlyCallbacks.php');

        self::assertNotNull($migration);
        self::assertCount(1, $migration->sqlCalls);
        self::assertSame('SELECT 1', $migration->sqlCalls[0]->sql);
        self::assertFalse($migration->sqlCalls[0]->isConditional);
    }

    #[DataProvider('externalReferenceCalls')]
    public function testReportsExternalCallsReceivingMigrationDatabaseOrSchemaReferences(string $helperCall): void
    {
        $source = '<?php use Doctrine\\Migrations\\AbstractMigration;'
            .'function queueReset($migration) {$migration->addSql("RESET lock_timeout");}'
            .'final class ExternalHelpers extends AbstractMigration {'
            .'public function up($schema): void {'
            .'$this->addSql("SET lock_timeout = 2000");'
            .$helperCall
            .'$this->addSql("ALTER TABLE users ADD COLUMN nickname TEXT");'
            .'}}';
        $migration = $this->parser->parseSource($source, 'ExternalHelpers.php');

        self::assertNotNull($migration);
        self::assertCount(3, $migration->sqlCalls);
        self::assertTrue($migration->sqlCalls[0]->isResolved());
        self::assertFalse($migration->sqlCalls[1]->isResolved());
        self::assertStringContainsString('reference is passed to an external', $migration->sqlCalls[1]->unanalyzedReason ?? '');
        self::assertSame('ALTER TABLE users ADD COLUMN nickname TEXT', $migration->sqlCalls[2]->sql);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function externalReferenceCalls(): iterable
    {
        yield 'migration reference' => ['queueReset($this);'];
        yield 'connection reference' => ['runSql($this->connection);'];
        yield 'schema reference' => ['changeSchema($schema);'];
        yield 'migration alias' => ['$migration = $this; queueReset($migration);'];
        yield 'connection alias' => ['$connection = $this->connection; runSql($connection);'];
        yield 'schema alias' => ['$plan = $schema; changeSchema($plan);'];
        yield 'table object alias' => ['$table = $schema->getTable("users"); changeSchema($table);'];
        yield 'schema manager' => ['changeSchema($this->connection->createSchemaManager());'];
        yield 'static helper' => ['Helper::queueReset($this);'];
        yield 'external instance helper' => ['$helper->queueReset($this);'];
    }

    public function testKeepsScalarValuesAndReadOnlyReferenceInspectionsQuiet(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class ScalarHelperArguments extends AbstractMigration {
                public function up($schema): void {
                    sprintf('schema_%s', $schema->getName());
                    $name = $schema->getName();
                    strtoupper($name);
                    $exists = $schema->hasTable('users');
                    formatBoolean($exists);
                    $platform = $this->connection->getDatabasePlatform()->getName();
                    strtoupper($platform);
                    Helpers::formatValue($this->getDescription());
                    get_class($this);
                    method_exists($this, 'up');
                    is_callable([$this, 'changeSchema']);
                    $this->addSql('SELECT 1');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'ScalarHelperArguments.php');

        self::assertNotNull($migration);
        self::assertCount(1, $migration->sqlCalls);
        self::assertSame('SELECT 1', $migration->sqlCalls[0]->sql);
    }

    public function testReportsIdentifiableDirectDatabaseAndSchemaModifications(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class DirectChanges extends AbstractMigration {
                public function up($plan): void {
                    $this->connection->executeStatement('DROP TABLE users');
                    $this->connection->executeQuery('DELETE FROM users');
                    $connection = $this->connection;
                    $connection->delete('users', []);
                    $plan->dropTable('users');
                    $plan->getTable('users')->dropColumn('name');
                    $table = $plan->getTable('users');
                    $table->addColumn('name', 'string');
                    $manager = $this->connection->createSchemaManager();
                    $manager->dropTable('users');
                    $this->getConnection()->exec('DROP TABLE users');
                    $connection->{$method}('users');
                    $plan->{$method}('users');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'DirectChanges.php');

        self::assertNotNull($migration);
        self::assertCount(10, $migration->sqlCalls);
        foreach ($migration->sqlCalls as $call) {
            self::assertFalse($call->isResolved());
            self::assertStringContainsString('cannot be statically analyzed', $call->unanalyzedReason ?? '');
        }
    }

    public function testDoesNotReportDoctrineGuardsOrReadOnlySchemaChecks(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class ReadOnlyChecks extends AbstractMigration {
                public function up($schema): void {
                    $this->abortIf(!$schema->hasTable('users'), 'Missing users');
                    $this->skipIf($schema->getTable('users')->hasColumn('name'), 'Already migrated');
                    $this->warnIf($this->connection->getDatabasePlatform()->getName() !== 'postgresql', 'Platform');
                    $this->write($this->getDescription());
                    $manager = $this->connection->createSchemaManager();
                    $manager->tablesExist(['users']);
                    $manager->introspectSchema();
                    $manager->createSchema();
                    $manager->createComparator();
                    $this->connection->fetchOne('SELECT 1');
                    $this->getConnection()->getDatabasePlatform();
                    $other->addSql('DROP TABLE unrelated');
                    $other->delete('users');
                    $this->addSql('SELECT 1');
                }
                public function getDescription(): string { return 'Read-only checks'; }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'ReadOnlyChecks.php');

        self::assertNotNull($migration);
        self::assertCount(1, $migration->sqlCalls);
        self::assertSame('SELECT 1', $migration->sqlCalls[0]->sql);
        self::assertFalse($migration->sqlCalls[0]->isConditional);
    }

    public function testReportsAdditionalDoctrineExecutionBypassPatterns(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class ExtraBypasses extends AbstractMigration {
                use SharedMigrationTrait;
                public function up($schema): void {
                    $this->sm->dropTable('users');
                    (new SchemaHelper($this->connection))->run();
                    $fn = fn () => $this->addSql('DROP TABLE users');
                    $fn->__invoke();
                    runHelper(['conn' => $this->connection]);
                    runCallbacks([fn () => $this->addSql('DROP TABLE users')]);
                    $this->connection->createSavepoint('sp1');
                    [$destructured] = [$this->connection];
                    $destructured->executeStatement('DROP TABLE users');
                    $ref = &$this;
                    $ref->addSql('DROP TABLE users');
                    $fns = [fn () => $this->addSql('DROP TABLE users')];
                    $fns[0]->__invoke();
                    $bag = [$this->connection];
                    $bag[0]->executeStatement('DROP TABLE users');
                    $this->conn = $this->connection;
                    $this->conn->executeStatement('DROP TABLE users');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'ExtraBypasses.php');

        self::assertNotNull($migration);
        self::assertSame(TransactionalState::Unknown, $migration->transactionalState);
        self::assertCount(12, $migration->sqlCalls);
        foreach ($migration->sqlCalls as $call) {
            self::assertFalse($call->isResolved());
            self::assertNotNull($call->unanalyzedReason);
        }
        self::assertSame('class', $migration->sqlCalls[0]->method);
        self::assertStringContainsString('trait', $migration->sqlCalls[0]->unanalyzedReason ?? '');
    }

    public function testBenignConstructorsReadOnlySmAndStoredClosuresRemainQuiet(): void
    {
        $source = <<<'PHP'
            <?php
            use Doctrine\Migrations\AbstractMigration;
            final class BenignExtras extends AbstractMigration {
                public function up($schema): void {
                    $now = new \DateTimeImmutable();
                    $exists = $this->sm->tablesExist(['users']);
                    $storedOnly = fn () => $this->addSql('DROP TABLE never_executed');
                    $this->addSql('SELECT 1');
                }
            }
            PHP;
        $migration = $this->parser->parseSource($source, 'BenignExtras.php');

        self::assertNotNull($migration);
        self::assertCount(1, $migration->sqlCalls);
        self::assertSame('SELECT 1', $migration->sqlCalls[0]->sql);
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
