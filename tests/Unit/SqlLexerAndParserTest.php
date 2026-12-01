<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Sql\SqlLexer;
use Egircys\DoctrineSafeMigrations\Sql\SqlSplitterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlLexerAndParserTest extends TestCase
{
    private SqlSplitterInterface $splitter;

    protected function setUp(): void
    {
        $this->splitter = ApplicationFactory::createSqlSplitter();
    }

    public function testSplitsMultiActionAlterTableWithoutBreakingNestedCommas(): void
    {
        $sql = <<<'SQL'
                -- Leading line comment with , and ;
                /* outer /* nested PG comment */ comment */
                alter table "public"."orders"
                    ADD COLUMN total NUMERIC(12, 2) NOT NULL,
                    ADD COLUMN tags TEXT DEFAULT 'a, b, ''c''',
                    DROP COLUMN legacy_flag,
                    ALTER COLUMN amount SET DATA TYPE NUMERIC(14, 4),
                    ADD CONSTRAINT fk_orders_org FOREIGN KEY (org_id, tenant_id) REFERENCES orgs (id, tenant_id) NOT VALID,
                    ADD CONSTRAINT chk_notes CHECK ((notes IS NOT NULL)) NOT VALID;
            SQL;

        $statements = $this->splitter->split($sql, Dialect::PostgreSQL, 'up', 10, 18);

        self::assertCount(1, $statements);
        $alter = $statements[0];
        self::assertTrue($alter->isAlterTable);
        self::assertSame('"public"."orders"', $alter->tableName);
        self::assertSame('public.orders', $alter->normalizedTableName);
        self::assertCount(6, $alter->actions);

        self::assertSame(SqlActionType::AddColumn, $alter->actions[0]->type);
        self::assertSame('total', $alter->actions[0]->columnName);
        self::assertTrue($alter->actions[0]->isNotNull);
        self::assertFalse($alter->actions[0]->hasDefault);

        self::assertSame(SqlActionType::AddColumn, $alter->actions[1]->type);
        self::assertSame('tags', $alter->actions[1]->columnName);
        self::assertTrue($alter->actions[1]->hasDefault);

        self::assertSame(SqlActionType::DropColumn, $alter->actions[2]->type);
        self::assertSame('legacy_flag', $alter->actions[2]->columnName);

        self::assertSame(SqlActionType::AlterColumnType, $alter->actions[3]->type);
        self::assertSame('amount', $alter->actions[3]->columnName);

        self::assertSame(SqlActionType::AddConstraint, $alter->actions[4]->type);
        self::assertTrue($alter->actions[4]->isForeignKey);
        self::assertTrue($alter->actions[4]->isNotValid);
        self::assertSame('fk_orders_org', $alter->actions[4]->constraintName);

        self::assertSame(SqlActionType::AddConstraint, $alter->actions[5]->type);
        self::assertTrue($alter->actions[5]->isCheckNotNull);
        self::assertSame('notes', $alter->actions[5]->checkedNotNullColumn);
        self::assertTrue($alter->actions[5]->isNotValid);
    }

    public function testParsesMysqlAlgorithmAndLockOptionsBothCommaAndSpaceSeparated(): void
    {
        $sqlComma = "ALTER TABLE `users` ADD COLUMN `role` ENUM('admin', 'user', 'it\\'s') NOT NULL DEFAULT 'user', ALGORITHM=INPLACE, LOCK=NONE;";
        $stmtsComma = $this->splitter->split($sqlComma, Dialect::MySQL, 'up', 1, 1);

        self::assertCount(1, $stmtsComma);
        self::assertTrue($stmtsComma[0]->isAlterTable);
        self::assertSame('INPLACE', $stmtsComma[0]->algorithm);
        self::assertSame('NONE', $stmtsComma[0]->lock);
        self::assertSame(SqlActionType::AddColumn, $stmtsComma[0]->actions[0]->type);
        self::assertTrue($stmtsComma[0]->actions[0]->hasDefault);

        $sqlSpace = 'ALTER IGNORE TABLE `users` ADD INDEX idx_role (`role`) ALGORITHM=INPLACE LOCK=NONE';
        $stmtsSpace = $this->splitter->split($sqlSpace, Dialect::MySQL, 'up', 1, 1);

        self::assertCount(1, $stmtsSpace);
        self::assertTrue($stmtsSpace[0]->isAlterTable);
        self::assertSame('INPLACE', $stmtsSpace[0]->algorithm);
        self::assertSame('NONE', $stmtsSpace[0]->lock);
        self::assertSame(SqlActionType::AddIndex, $stmtsSpace[0]->actions[0]->type);
    }

    public function testDisambiguatesAlterDropAndRenameNonColumnTargets(): void
    {
        $sql = <<<'SQL'
                ALTER TABLE orders
                    DROP CONSTRAINT fk_orders_user,
                    DROP INDEX idx_orders_old,
                    RENAME CONSTRAINT chk_a TO chk_b,
                    RENAME TO archived_orders,
                    VALIDATE CONSTRAINT fk_orders_org,
                    ADD FULLTEXT INDEX ft_notes (notes)
            SQL;

        $statements = $this->splitter->split($sql, Dialect::PostgreSQL, 'up', 1, 7);

        self::assertCount(1, $statements);
        $actions = $statements[0]->actions;
        self::assertCount(6, $actions);
        self::assertSame(SqlActionType::DropConstraint, $actions[0]->type);
        self::assertSame(SqlActionType::Other, $actions[1]->type);
        self::assertSame(SqlActionType::Other, $actions[2]->type);
        self::assertSame(SqlActionType::RenameTable, $actions[3]->type);
        self::assertSame('archived_orders', $actions[3]->newName);
        self::assertSame(SqlActionType::ValidateConstraint, $actions[4]->type);
        self::assertSame('fk_orders_org', $actions[4]->constraintName);
        self::assertSame(SqlActionType::AddIndex, $actions[5]->type);
        self::assertFalse($actions[5]->isUnique);
    }

    public function testSplitsMultipleSemicolonSeparatedStatementsRespectingDollarAndEscapedQuotes(): void
    {
        $sql = <<<'SQL'
                SET lock_timeout = '2s';
                CREATE FUNCTION foo() RETURNS void AS $fn$ BEGIN PERFORM E'hello; \'world\''; END; $fn$ LANGUAGE plpgsql;
                DROP TABLE IF EXISTS old_events, old_logs CASCADE;
                TRUNCATE TABLE ONLY scratch_a, ONLY scratch_b RESTART IDENTITY;
            SQL;

        $statements = $this->splitter->split($sql, Dialect::PostgreSQL, 'up', 1, 5);

        self::assertCount(4, $statements);
        self::assertSame(SqlActionType::SetLockTimeout, $statements[0]->actions[0]->type);
        self::assertTrue($statements[0]->actions[0]->isValidLockTimeout);
        self::assertTrue($statements[1]->isDdl);
        self::assertSame(SqlActionType::DropTable, $statements[2]->actions[0]->type);
        self::assertSame(['old_events', 'old_logs'], $statements[2]->actions[0]->tableNames);
        self::assertSame(SqlActionType::TruncateTable, $statements[3]->actions[0]->type);
        self::assertSame(['scratch_a', 'scratch_b'], $statements[3]->actions[0]->tableNames);
    }

    public function testParsesCreateAndDropTablesIndexesRenamesAndReindex(): void
    {
        $createTemp = $this->splitter->split('CREATE TEMPORARY TABLE IF NOT EXISTS tmp_stage (id INT)', Dialect::PostgreSQL, 'up', 1, 1);
        self::assertSame(SqlActionType::CreateTable, $createTemp[0]->actions[0]->type);
        self::assertTrue($createTemp[0]->actions[0]->isTemporary);
        self::assertSame('tmp_stage', $createTemp[0]->actions[0]->normalizedTableName);

        $dropTemp = $this->splitter->split('DROP TEMPORARY TABLE IF EXISTS tmp_stage', Dialect::MySQL, 'up', 1, 1);
        self::assertSame(SqlActionType::DropTable, $dropTemp[0]->actions[0]->type);
        self::assertTrue($dropTemp[0]->actions[0]->isTemporary);

        $unnamedIdx = $this->splitter->split('CREATE UNIQUE INDEX CONCURRENTLY ON ONLY public.users (email)', Dialect::PostgreSQL, 'up', 1, 1);
        self::assertSame(SqlActionType::CreateIndex, $unnamedIdx[0]->actions[0]->type);
        self::assertNull($unnamedIdx[0]->actions[0]->indexName);
        self::assertSame('public.users', $unnamedIdx[0]->actions[0]->normalizedTableName);
        self::assertTrue($unnamedIdx[0]->actions[0]->isUnique);
        self::assertTrue($unnamedIdx[0]->actions[0]->isConcurrently);

        $dropIdx = $this->splitter->split('DROP INDEX idx_foo ON `users`', Dialect::MySQL, 'up', 1, 1);
        self::assertSame(SqlActionType::DropIndex, $dropIdx[0]->actions[0]->type);
        self::assertSame('idx_foo', $dropIdx[0]->actions[0]->indexName);
        self::assertSame('`users`', $dropIdx[0]->actions[0]->tableName);

        $renameTable = $this->splitter->split('RENAME TABLE a TO b, c TO d', Dialect::MySQL, 'up', 1, 1);
        self::assertSame(SqlActionType::RenameTable, $renameTable[0]->actions[0]->type);
        self::assertCount(2, $renameTable[0]->actions[0]->renames);

        $reindex = $this->splitter->split('REINDEX INDEX CONCURRENTLY idx_orders_id', Dialect::PostgreSQL, 'up', 1, 1);
        self::assertTrue($reindex[0]->isDdl);
        self::assertTrue($reindex[0]->actions[0]->containsConcurrently);
    }

    #[DataProvider('provideLockTimeoutStatements')]
    public function testLockTimeoutValidation(string $sql, bool $expectedValid): void
    {
        $parsed = $this->splitter->split($sql, Dialect::PostgreSQL, 'up', 1, 1);

        self::assertCount(1, $parsed);
        self::assertSame(SqlActionType::SetLockTimeout, $parsed[0]->actions[0]->type);
        self::assertSame($expectedValid, $parsed[0]->actions[0]->isValidLockTimeout);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideLockTimeoutStatements(): iterable
    {
        yield 'zero string' => ["SET lock_timeout = '0'", false];
        yield 'zero ms' => ["SET lock_timeout = '0ms'", false];
        yield 'zero int' => ['SET lock_timeout = 0', false];
        yield 'submillisecond timeout' => ["SET lock_timeout = '1us'", false];
        yield 'invalid timeout' => ["SET lock_timeout = 'never'", false];
        yield 'default keyword' => ['SET lock_timeout TO DEFAULT', false];
        yield 'set_config zero' => ["SELECT set_config('lock_timeout', '0s', true)", false];
        yield 'valid seconds' => ["SET lock_timeout = '2s'", true];
        yield 'valid local ms' => ["SET LOCAL lock_timeout = '500ms'", true];
        yield 'valid fractional second' => ["SET lock_timeout = '0.1s'", true];
        yield 'valid session to' => ["SET SESSION lock_timeout TO '3s'", true];
        yield 'valid set_config' => ["SELECT set_config('lock_timeout', '3s', true)", true];
    }

    public function testDistinguishesTopLevelWhereFromSubqueryOrCteWhereInDml(): void
    {
        $unboundedSubquery = $this->splitter->split(
            'UPDATE users SET role = (SELECT name FROM roles WHERE id = 1)',
            Dialect::PostgreSQL,
            'up',
            1,
            1,
        );
        self::assertSame(SqlActionType::Dml, $unboundedSubquery[0]->actions[0]->type);
        self::assertFalse($unboundedSubquery[0]->actions[0]->hasTopLevelWhere);

        $unboundedCte = $this->splitter->split(
            'WITH old AS (SELECT id FROM logs WHERE created_at < NOW()) DELETE FROM logs',
            Dialect::PostgreSQL,
            'up',
            1,
            1,
        );
        self::assertSame(SqlActionType::Dml, $unboundedCte[0]->actions[0]->type);
        self::assertFalse($unboundedCte[0]->actions[0]->hasTopLevelWhere);

        $boundedCte = $this->splitter->split(
            'WITH old AS (SELECT id FROM logs WHERE created_at < NOW()) DELETE FROM logs WHERE id IN (SELECT id FROM old)',
            Dialect::PostgreSQL,
            'up',
            1,
            1,
        );
        self::assertSame(SqlActionType::Dml, $boundedCte[0]->actions[0]->type);
        self::assertTrue($boundedCte[0]->actions[0]->hasTopLevelWhere);

        $withSelect = $this->splitter->split(
            'WITH x AS (SELECT 1) SELECT * FROM x',
            Dialect::PostgreSQL,
            'up',
            1,
            1,
        );
        self::assertSame(SqlActionType::Other, $withSelect[0]->actions[0]->type);
        self::assertFalse($withSelect[0]->isDdl);
    }

    public function testMysqlHashCommentAndNormalization(): void
    {
        $sql = "# DROP TABLE should_be_ignored\nALTER TABLE `orders` ADD COLUMN `note` VARCHAR(64) DEFAULT NULL, ALGORITHM=INSTANT";
        $parsed = $this->splitter->split($sql, Dialect::MariaDB, 'up', 1, 2);

        self::assertCount(1, $parsed);
        self::assertTrue($parsed[0]->isAlterTable);
        self::assertSame('INSTANT', $parsed[0]->algorithm);
        self::assertSame('public."Orders"', MigrationContext::normalizeTableName('"public"."Orders"'));
        self::assertSame('public."Orders"', SqlLexer::normalizeTableName('"public"."Orders"'));
        self::assertSame('', SqlLexer::normalizeTokens([]));
    }

    public function testLexesEscapedIdentifiersOperatorsAndEscapedPostgresStrings(): void
    {
        $lexer = new SqlLexer();
        $tokens = $lexer->tokenize(
            "SELECT \"weird\"\"col\"::text, E'line\\n''quoted''', 12.34 FROM t WHERE a <> b AND c >= 1 AND d + 1 != 0",
            Dialect::PostgreSQL,
        );

        $normalized = SqlLexer::normalizeTokens($tokens);
        self::assertStringContainsString('"weird""col"', $normalized);
        self::assertStringContainsString('::', $normalized);
        self::assertStringContainsString('12.34', $normalized);
        self::assertStringContainsString('<>', $normalized);
        self::assertStringContainsString('>=', $normalized);
        self::assertStringContainsString('!=', $normalized);
    }
}
