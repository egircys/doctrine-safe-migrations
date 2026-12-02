<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\SqlAction;
use Egircys\DoctrineSafeMigrations\Sql\SqlLexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlCoverageRegressionTest extends TestCase
{
    #[DataProvider('provideExecutableComments')]
    public function testExecutableCommentBodiesRemainVisible(string $sql, Dialect $dialect, bool $isConditional): void
    {
        $statements = ApplicationFactory::createSqlSplitter()->split($sql, $dialect, 'up', 1, 1);

        self::assertCount(1, $statements);
        self::assertSame(SqlActionType::DropTable, $statements[0]->actions[0]->type);
        self::assertSame(['users'], $statements[0]->actions[0]->tableNames);
        self::assertSame($isConditional, [] !== $statements[0]->unanalyzedReasons);
    }

    /**
     * @return iterable<string, array{string, Dialect, bool}>
     */
    public static function provideExecutableComments(): iterable
    {
        yield 'mysql unconditional' => ['/*! DROP TABLE users */', Dialect::MySQL, false];
        yield 'mysql versioned' => ['/*!80000 DROP TABLE users */', Dialect::MySQL, true];
        yield 'mariadb mysql syntax' => ['/*! DROP TABLE users */', Dialect::MariaDB, false];
        yield 'mariadb native' => ['/*M! DROP TABLE users */', Dialect::MariaDB, false];
        yield 'mariadb native versioned' => ['/*M!100300 DROP TABLE users */', Dialect::MariaDB, true];
        yield 'mariadb potentially ignored mysql version' => ['/*!50700 DROP TABLE users */', Dialect::MariaDB, true];
    }

    public function testNonExecutableCommentsStayIgnored(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();
        self::assertSame([], $splitter->split('/*! DROP TABLE users */', Dialect::PostgreSQL, 'up', 1, 1));
        self::assertSame([], $splitter->split('/*M! DROP TABLE users */', Dialect::MySQL, 'up', 1, 1));
        self::assertSame([], $splitter->split('/* DROP TABLE users */ -- DROP TABLE invoices', Dialect::MariaDB, 'up', 1, 1));
    }

    public function testConditionalCommentHintsCannotEstablishSafety(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();
        $statements = $splitter->split('ALTER TABLE users ADD COLUMN code INT NOT NULL /*!80000 DEFAULT 1 */, /*!80000 ALGORITHM=INSTANT, LOCK=NONE */', Dialect::MySQL, 'up', 1, 1);

        self::assertNotEmpty($statements[0]->unanalyzedReasons);
        self::assertTrue($statements[0]->actions[0]->isNotNull);
        self::assertFalse($statements[0]->actions[0]->hasDefault);
        self::assertNull($statements[0]->algorithm);
        self::assertNull($statements[0]->lock);

        $delete = $splitter->split('DELETE FROM users /*!80000 WHERE id = 1 */', Dialect::MySQL, 'up', 1, 1);
        self::assertFalse($delete[0]->actions[0]->hasTopLevelWhere);
        self::assertNotEmpty($delete[0]->unanalyzedReasons);
        $temporary = $splitter->split('DROP /*!80000 TEMPORARY */ TABLE users', Dialect::MySQL, 'up', 1, 1);
        self::assertFalse($temporary[0]->actions[0]->isTemporary);
        self::assertNotEmpty($temporary[0]->unanalyzedReasons);

        $unconditional = $splitter->split('ALTER TABLE users ADD COLUMN code INT, /*! ALGORITHM=INSTANT */', Dialect::MySQL, 'up', 1, 1);
        self::assertSame('INSTANT', $unconditional[0]->algorithm);
        self::assertSame([], $unconditional[0]->unanalyzedReasons);
    }

    public function testMysqlDoubleMinusRequiresWhitespaceForAComment(): void
    {
        $sql = 'UPDATE users SET score = score--1; DELETE FROM users';
        $splitter = ApplicationFactory::createSqlSplitter();

        self::assertCount(2, $splitter->split($sql, Dialect::MySQL, 'up', 1, 1));
        self::assertCount(1, $splitter->split($sql, Dialect::PostgreSQL, 'up', 1, 1));
    }

    public function testWritableCteWhereDoesNotLeakAcrossQueryScopes(): void
    {
        $sql = 'WITH deleted AS (DELETE FROM users RETURNING id), updated AS (UPDATE invoices SET archived = true WHERE id = 1 RETURNING id) SELECT * FROM deleted WHERE id = 7';
        $statements = ApplicationFactory::createSqlSplitter()->split($sql, Dialect::PostgreSQL, 'up', 3, 5);

        self::assertSame([], $statements[0]->unanalyzedReasons);
        self::assertCount(2, $statements[0]->actions);
        self::assertSame('DELETE', $statements[0]->actions[0]->dmlOperation);
        self::assertSame('users', $statements[0]->actions[0]->tableName);
        self::assertFalse($statements[0]->actions[0]->hasTopLevelWhere);
        self::assertSame('UPDATE', $statements[0]->actions[1]->dmlOperation);
        self::assertTrue($statements[0]->actions[1]->hasTopLevelWhere);
        self::assertSame([0, 1], array_map(static fn (SqlAction $action): int => $action->actionIndex, $statements[0]->actions));
        self::assertSame('DELETE FROM users RETURNING id', $statements[0]->actions[0]->rawSql);
    }

    public function testNestedCtesAndOuterDmlAreAllInspected(): void
    {
        $sql = 'WITH outer_cte AS (WITH inner_cte AS (DELETE FROM users WHERE id = 1 RETURNING id) SELECT id FROM inner_cte), source(id) AS NOT MATERIALIZED (SELECT 1) UPDATE invoices SET user_id = (SELECT id FROM outer_cte WHERE id = 1)';
        $statement = ApplicationFactory::createSqlSplitter()->split($sql, Dialect::PostgreSQL, 'up', 1, 1)[0];

        self::assertSame([], $statement->unanalyzedReasons);
        self::assertCount(2, $statement->actions);
        self::assertTrue($statement->actions[0]->hasTopLevelWhere);
        self::assertFalse($statement->actions[1]->hasTopLevelWhere);
        self::assertSame('invoices', $statement->actions[1]->tableName);
    }

    public function testInsertAndSelectForUpdateDoNotInventUpdateOperations(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();
        $insert = $splitter->split('WITH removed AS (DELETE FROM users RETURNING id) INSERT INTO archived_users SELECT id FROM removed ON CONFLICT (id) DO UPDATE SET id = excluded.id', Dialect::PostgreSQL, 'up', 1, 1)[0];

        self::assertCount(2, $insert->actions);
        self::assertSame('DELETE', $insert->actions[0]->dmlOperation);
        self::assertSame('INSERT', $insert->actions[1]->dmlOperation);
        self::assertSame('archived_users', $insert->actions[1]->tableName);
        self::assertSame([], $insert->unanalyzedReasons);

        $select = $splitter->split('WITH rows AS (SELECT * FROM users FOR UPDATE) SELECT * FROM rows', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::Other, $select->actions[0]->type);
        self::assertSame([], $select->unanalyzedReasons);
    }

    public function testAlterGrammarAndConstraintIdentityArePreserved(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();
        $pg = $splitter->split('ALTER TABLE IF EXISTS ONLY "public"."Users" DROP COLUMN "Email", DROP CONSTRAINT IF EXISTS "Check", VALIDATE CONSTRAINT "OtherCheck"', Dialect::PostgreSQL, 'up', 1, 1)[0];

        self::assertSame([], $pg->unanalyzedReasons);
        self::assertSame('public."Users"', $pg->normalizedTableName);
        self::assertSame('"Email"', $pg->actions[0]->columnName);
        self::assertSame(SqlActionType::DropConstraint, $pg->actions[1]->type);
        self::assertSame('"Check"', $pg->actions[1]->constraintName);
        self::assertSame('"OtherCheck"', $pg->actions[2]->constraintName);

        $maria = $splitter->split('ALTER ONLINE TABLE `Users` DROP COLUMN email', Dialect::MariaDB, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::DropColumn, $maria->actions[0]->type);
        self::assertSame('NONE', $maria->lock);
        self::assertSame([], $maria->unanalyzedReasons);
    }

    public function testQuotedIdentifiersHaveDistinctFingerprintsAndPredicateIdentity(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();
        $upper = $splitter->split('DROP TABLE "User"', Dialect::PostgreSQL, 'up', 1, 1)[0];
        $lower = $splitter->split('DROP TABLE "user"', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertNotSame($upper->normalizedSql, $lower->normalizedSql);
        self::assertSame('DROP TABLE "User"', $upper->normalizedSql);
        $mysqlUpper = $splitter->split('DROP TABLE Users', Dialect::MySQL, 'up', 1, 1)[0];
        $mysqlLower = $splitter->split('DROP TABLE users', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertNotSame($mysqlUpper->normalizedSql, $mysqlLower->normalizedSql);
        $mysqlQuotedUpper = $splitter->split('DROP TABLE `Users`', Dialect::MySQL, 'up', 1, 1)[0];
        $mysqlQuotedLower = $splitter->split('DROP TABLE `users`', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertNotSame($mysqlQuotedUpper->normalizedSql, $mysqlQuotedLower->normalizedSql);

        $check = $splitter->split('ALTER TABLE users ADD CONSTRAINT "EmailCheck" CHECK (("Email" IS NOT NULL)) NOT VALID', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame('"Email"', $check->actions[0]->checkedNotNullColumn);
        self::assertSame('"EmailCheck"', $check->actions[0]->constraintName);
        self::assertNotSame(SqlLexer::normalizeTableName('`Users`', Dialect::MySQL), SqlLexer::normalizeTableName('`users`', Dialect::MySQL));
    }

    public function testCreateIfNotExistsAndPopulatedTablesDoNotLoseTheirSemantics(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();
        $conditional = $splitter->split('CREATE TABLE IF NOT EXISTS users (id INT)', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertTrue($conditional->actions[0]->isIfNotExists);
        self::assertSame([], $conditional->unanalyzedReasons);

        $populated = $splitter->split('CREATE TABLE users AS SELECT * FROM old_users', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertNotEmpty($populated->unanalyzedReasons);
        $like = $splitter->split('CREATE TABLE users LIKE old_users', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertNotEmpty($like->unanalyzedReasons);
    }

    #[DataProvider('provideMysqlPopulatingCreates')]
    public function testMysqlQueryCreateFormsDoNotEstablishEmptyTables(string $sql): void
    {
        $statement = ApplicationFactory::createSqlSplitter()->split($sql, Dialect::MySQL, 'up', 1, 1)[0];

        self::assertSame(SqlActionType::CreateTable, $statement->actions[0]->type);
        self::assertNotEmpty($statement->unanalyzedReasons);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMysqlPopulatingCreates(): iterable
    {
        yield 'table expression after columns' => ['CREATE TABLE users (id INT) TABLE old_users'];
        yield 'values expression' => ['CREATE TABLE users VALUES ROW(1), ROW(2)'];
        yield 'parenthesized select' => ['CREATE TABLE users (SELECT id FROM old_users)'];
        yield 'parenthesized query after columns' => ['CREATE TABLE users (id INT) (SELECT id FROM old_users)'];
        yield 'cte after columns' => ['CREATE TABLE users (id INT) WITH rows AS (SELECT id FROM old_users) SELECT * FROM rows'];
    }

    public function testTimeoutScopeAndResetAreExplicit(): void
    {
        $statements = ApplicationFactory::createSqlSplitter()->split("SET LOCAL lock_timeout = '2s'; RESET lock_timeout; SET statement_timeout = '1s'; SELECT set_config('lock_timeout', '3s', false); RESET ALL", Dialect::PostgreSQL, 'up', 1, 1);

        self::assertTrue($statements[0]->actions[0]->isValidLockTimeout);
        self::assertTrue($statements[0]->actions[0]->isLocalLockTimeout);
        self::assertSame(SqlActionType::SetLockTimeout, $statements[1]->actions[0]->type);
        self::assertFalse($statements[1]->actions[0]->isValidLockTimeout);
        self::assertSame(SqlActionType::Other, $statements[2]->actions[0]->type);
        self::assertSame([], $statements[2]->unanalyzedReasons);
        self::assertTrue($statements[3]->actions[0]->isValidLockTimeout);
        self::assertFalse($statements[3]->actions[0]->isLocalLockTimeout);
        self::assertSame(SqlActionType::SetLockTimeout, $statements[4]->actions[0]->type);
        self::assertFalse($statements[4]->actions[0]->isValidLockTimeout);
    }

    #[DataProvider('provideUnanalyzedSql')]
    public function testUnsupportedAndIncompleteSqlIsExplicit(string $sql): void
    {
        $statement = ApplicationFactory::createSqlSplitter()->split($sql, Dialect::PostgreSQL, 'up', 1, 1)[0];

        self::assertNotEmpty($statement->unanalyzedReasons);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnanalyzedSql(): iterable
    {
        yield 'procedural block' => ['DO $$ BEGIN EXECUTE \'DROP TABLE users\'; END $$'];
        yield 'procedure call' => ['CALL purge_users()'];
        yield 'merge' => ['MERGE INTO users USING old_users ON true WHEN MATCHED THEN DELETE'];
        yield 'function body' => ['CREATE FUNCTION purge() RETURNS void AS $$ DELETE FROM users $$ LANGUAGE sql'];
        yield 'unsupported alter' => ['ALTER TABLE users ENABLE ROW LEVEL SECURITY'];
        yield 'incomplete alter' => ['ALTER TABLE users'];
        yield 'incomplete drop' => ['DROP TABLE'];
        yield 'incomplete truncate' => ['TRUNCATE TABLE'];
        yield 'partial drop' => ['DROP TABLE users UNKNOWN SUFFIX'];
        yield 'incomplete index' => ['CREATE INDEX idx ON users'];
        yield 'incomplete update' => ['UPDATE users'];
        yield 'select into' => ['SELECT * INTO users FROM old_users'];
        yield 'broken cte' => ['WITH changed AS DELETE FROM users SELECT 1'];
        yield 'session schema' => ["SET search_path = 'other'"];
        yield 'set schema' => ["SET SCHEMA 'other'"];
        yield 'reset schema' => ['RESET search_path'];
        yield 'transaction boundary' => ['COMMIT'];
        yield 'conditional set_config' => ["SELECT set_config('lock_timeout', '2s', true) WHERE false"];
        yield 'dynamic set_config' => ["SELECT set_config(setting, '2s', true)"];
        yield 'nested state change' => ["WITH cfg AS (SELECT set_config('search_path', 'other', false)) SELECT * FROM cfg"];
        yield 'unclosed string' => ["SELECT 'unterminated"];
        yield 'unclosed escaped string' => ["SELECT E'unterminated"];
        yield 'unclosed identifier' => ['DROP TABLE "unterminated'];
        yield 'unclosed dollar string' => ['DO $body$ unterminated'];
        yield 'unclosed comment' => ['/* unterminated'];
        yield 'unclosed parentheses' => ['SELECT (1'];
        yield 'extra parentheses' => ['SELECT 1)'];
    }

    public function testUnknownAlterSiblingDoesNotHideKnownDangerousActions(): void
    {
        $statement = ApplicationFactory::createSqlSplitter()->split('ALTER TABLE users DROP COLUMN email, ENABLE TRIGGER ALL', Dialect::PostgreSQL, 'up', 1, 1)[0];

        self::assertCount(2, $statement->actions);
        self::assertSame(SqlActionType::DropColumn, $statement->actions[0]->type);
        self::assertNotEmpty($statement->unanalyzedReasons);
    }

    public function testCommonBenignStatementsRemainRecognized(): void
    {
        $statements = ApplicationFactory::createSqlSplitter()->split("SELECT 1; INSERT INTO users (id) VALUES (1); ALTER TABLE users ALTER COLUMN email SET DEFAULT ''; ALTER TABLE users ALTER COLUMN email DROP DEFAULT; ALTER TABLE users ALTER COLUMN email DROP NOT NULL; CREATE TABLE events (created_at TIMESTAMP WITH TIME ZONE); VACUUM ANALYZE users", Dialect::PostgreSQL, 'up', 1, 1);

        self::assertCount(7, $statements);
        foreach ($statements as $statement) {
            self::assertSame([], $statement->unanalyzedReasons);
        }
    }

    public function testMysqlDoubleQuotedEscapesAndExecutableCommentStringsStayContained(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();

        $escaped = $splitter->split('UPDATE users SET bio = "hello \" WHERE id = 1"', Dialect::MySQL, 'up', 1, 1);
        self::assertCount(1, $escaped);
        self::assertSame([], $escaped[0]->unanalyzedReasons);
        self::assertSame('UPDATE', $escaped[0]->actions[0]->dmlOperation);
        self::assertFalse($escaped[0]->actions[0]->hasTopLevelWhere);

        $commentString = $splitter->split("/*! UPDATE users SET note = '*/' */", Dialect::MySQL, 'up', 1, 1);
        self::assertCount(1, $commentString);
        self::assertSame([], $commentString[0]->unanalyzedReasons);
        self::assertSame('UPDATE', $commentString[0]->actions[0]->dmlOperation);
        self::assertFalse($commentString[0]->actions[0]->hasTopLevelWhere);
    }

    public function testColumnsNamedAlgorithmOrLockDoNotFakeMysqlOnlineOptions(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();

        $addCols = $splitter->split('ALTER TABLE jobs ADD COLUMN algorithm VARCHAR(50), ADD COLUMN lock INT', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertNull($addCols->algorithm);
        self::assertNull($addCols->lock);

        $changeLock = $splitter->split('ALTER TABLE jobs ALGORITHM=INPLACE, LOCK=NONE, CHANGE lock exclusive INT', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertSame('INPLACE', $changeLock->algorithm);
        self::assertSame('NONE', $changeLock->lock);

        $conditionalBlocking = $splitter->split('ALTER TABLE users ADD COLUMN x INT, /*!80000 ALGORITHM=COPY, LOCK=EXCLUSIVE */', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertNull($conditionalBlocking->algorithm);
        self::assertNull($conditionalBlocking->lock);
        self::assertSame('COPY', $conditionalBlocking->conditionalAlgorithm);
        self::assertSame('EXCLUSIVE', $conditionalBlocking->conditionalLock);
        self::assertNotEmpty($conditionalBlocking->unanalyzedReasons);
    }

    public function testParsesPostgresMaintenancePartitionConstraintsAndMysqlIndexOptions(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();

        $reindex = $splitter->split('REINDEX (VERBOSE, CONCURRENTLY) INDEX idx_email', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::Reindex, $reindex->actions[0]->type);
        self::assertTrue($reindex->actions[0]->isConcurrently);
        self::assertTrue($reindex->actions[0]->containsConcurrently);
        self::assertSame([], $reindex->unanalyzedReasons);

        $refresh = $splitter->split('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_stats', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::RefreshMaterializedView, $refresh->actions[0]->type);
        self::assertTrue($refresh->actions[0]->isConcurrently);
        self::assertFalse($refresh->actions[0]->containsConcurrently);
        self::assertSame([], $refresh->unanalyzedReasons);

        $detach = $splitter->split('ALTER TABLE events DETACH PARTITION events_2025 CONCURRENTLY', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::DetachPartition, $detach->actions[0]->type);
        self::assertTrue($detach->actions[0]->isConcurrently);
        self::assertTrue($detach->actions[0]->containsConcurrently);
        self::assertSame([], $detach->unanalyzedReasons);

        $attach = $splitter->split('ALTER TABLE events ATTACH PARTITION events_2025 FOR VALUES FROM (1) TO (2)', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::AttachPartition, $attach->actions[0]->type);
        self::assertSame('events_2025', $attach->actions[0]->partitionName);
        self::assertSame([], $attach->unanalyzedReasons);

        $mysqlDropIdx = $splitter->split('DROP INDEX idx_email ON users ALGORITHM=INPLACE LOCK=NONE', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::DropIndex, $mysqlDropIdx->actions[0]->type);
        self::assertSame('INPLACE', $mysqlDropIdx->algorithm);
        self::assertSame('NONE', $mysqlDropIdx->lock);
        self::assertSame([], $mysqlDropIdx->unanalyzedReasons);

        $mysqlSetAuto = $splitter->split('SET @@autocommit = 0', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertNotEmpty($mysqlSetAuto->unanalyzedReasons);

        $pgInherits = $splitter->split('CREATE TABLE child_t (id INT) INHERITS (parent_t)', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertNotEmpty($pgInherits->unanalyzedReasons);
    }

    #[DataProvider('provideWhereTautologyCases')]
    public function testWhereTautologyDetectionIsAccurate(string $sql, bool $expectedIneffective): void
    {
        $stmt = ApplicationFactory::createSqlSplitter()->split($sql, Dialect::PostgreSQL, 'up', 1, 1)[0];

        self::assertSame(SqlActionType::Dml, $stmt->actions[0]->type);
        self::assertTrue($stmt->actions[0]->hasTopLevelWhere);
        self::assertSame($expectedIneffective, $stmt->actions[0]->hasIneffectiveWhere);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideWhereTautologyCases(): iterable
    {
        yield '1 = 1' => ['DELETE FROM users WHERE 1 = 1', true];
        yield 'TRUE' => ['DELETE FROM users WHERE TRUE', true];
        yield 'numeric 1' => ['UPDATE users SET active = false WHERE 1', true];
        yield 'NOT FALSE' => ['DELETE FROM users WHERE NOT FALSE', true];
        yield 'string equality' => ["DELETE FROM users WHERE 'a' = 'a'", true];
        yield 'disjunction with 1 = 1' => ['UPDATE users SET active = false WHERE id = 5 OR 1 = 1', true];
        yield 'complementary null checks' => ['DELETE FROM users WHERE email IS NULL OR email IS NOT NULL', true];
        yield 'nested tautology' => ['DELETE FROM users WHERE (2 > 1) AND (NOT (0 = 1))', true];
        yield 'query builder 1 = 1 AND selective predicate is bounded' => ['DELETE FROM users WHERE 1 = 1 AND id = 42', false];
        yield 'selective column equality is bounded' => ['DELETE FROM users WHERE id = 42', false];
        yield 'column self comparison can be NULL' => ['DELETE FROM users WHERE email = email', false];
        yield 'EXISTS subquery depends on rows' => ['DELETE FROM users WHERE EXISTS (SELECT 1 FROM other WHERE 1 = 1)', false];
        yield 'contradiction is not always-true' => ['DELETE FROM users WHERE 1 = 0', false];
        yield 'parenthesized OR inside AND' => ['DELETE FROM users WHERE (1 = 1 OR id = 5) AND TRUE', true];
        yield 'AND with parenthesized OR tautology' => ['DELETE FROM users WHERE 1 = 1 AND (id = 5 OR 2 = 2)', true];
        yield 'quoted and unquoted complementary null checks' => ['DELETE FROM users WHERE "id" IS NULL OR id IS NOT NULL', true];
        yield 'SQL 3VL NOT NULL matches zero rows' => ['DELETE FROM users WHERE NOT NULL', false];
        yield 'SQL 3VL NOT (1 = NULL) matches zero rows' => ['DELETE FROM users WHERE NOT (1 = NULL)', false];
        yield 'SQL 3VL NOT (NULL AND col = val) is bounded' => ["UPDATE users SET x = 1 WHERE NOT (NULL AND status = 'active')", false];
    }

    public function testMysqlSpecificTautologiesAndLimitBatchedDeletes(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();

        self::assertTrue($splitter->split('DELETE FROM users WHERE 1 <=> 1', Dialect::MySQL, 'up', 1, 1)[0]->actions[0]->hasIneffectiveWhere);
        self::assertTrue($splitter->split('DELETE FROM users WHERE NULL <=> NULL', Dialect::MySQL, 'up', 1, 1)[0]->actions[0]->hasIneffectiveWhere);
        self::assertTrue($splitter->split('DELETE FROM users WHERE 1 IS TRUE', Dialect::MySQL, 'up', 1, 1)[0]->actions[0]->hasIneffectiveWhere);
        self::assertTrue($splitter->split('DELETE FROM users WHERE !FALSE', Dialect::MySQL, 'up', 1, 1)[0]->actions[0]->hasIneffectiveWhere);
        self::assertTrue($splitter->split('DELETE FROM users WHERE `id` IS NULL OR id IS NOT NULL', Dialect::MySQL, 'up', 1, 1)[0]->actions[0]->hasIneffectiveWhere);
        self::assertFalse($splitter->split('DELETE FROM users WHERE 1 IS NOT TRUE', Dialect::MySQL, 'up', 1, 1)[0]->actions[0]->hasIneffectiveWhere);
        self::assertFalse($splitter->split('DELETE FROM users WHERE 0 IS NOT FALSE', Dialect::MySQL, 'up', 1, 1)[0]->actions[0]->hasIneffectiveWhere);
        $boundedDelete = $splitter->split('DELETE FROM audit_logs WHERE 1 = 1 ORDER BY id LIMIT 1000', Dialect::MySQL, 'up', 1, 1)[0]->actions[0];
        self::assertTrue($boundedDelete->hasIneffectiveWhere);
        self::assertTrue($boundedDelete->hasRowLimit);
    }

    #[DataProvider('provideDmlRowLimits')]
    public function testDmlRowLimitsAreIndependentOfWhereAndRequireSupportedSyntax(string $sql, Dialect $dialect, bool $bounded, bool $incomplete): void
    {
        $statement = ApplicationFactory::createSqlSplitter()->split($sql, $dialect, 'up', 1, 1)[0];

        self::assertSame($bounded, $statement->actions[0]->hasRowLimit);
        self::assertSame($incomplete, [] !== $statement->unanalyzedReasons);
    }

    /**
     * @return iterable<string, array{string, Dialect, bool, bool}>
     */
    public static function provideDmlRowLimits(): iterable
    {
        yield 'DELETE without WHERE' => ['DELETE FROM users ORDER BY id LIMIT 1000', Dialect::MySQL, true, false];
        yield 'DELETE with tautology' => ['DELETE FROM users WHERE TRUE ORDER BY id LIMIT 1000', Dialect::MySQL, true, false];
        yield 'qualified limit column before DELETE bound' => ['DELETE FROM users WHERE users.limit = 5 LIMIT 1000', Dialect::MySQL, true, false];
        yield 'quoted limit column before DELETE bound' => ['DELETE FROM users WHERE users.`limit` = 5 LIMIT 1000', Dialect::MySQL, true, false];
        yield 'qualified limit column before UPDATE bound' => ['UPDATE users SET users.limit = 0 LIMIT 1000', Dialect::MySQL, true, false];
        yield 'MariaDB qualified limit column before UPDATE bound' => ['UPDATE users SET users.limit = 0 LIMIT 1000', Dialect::MariaDB, true, false];
        yield 'qualified limit column without a DELETE bound' => ['DELETE FROM users WHERE users.limit = 5', Dialect::MySQL, false, false];
        yield 'qualified limit column without an UPDATE bound' => ['UPDATE users SET users.limit = 0', Dialect::MySQL, false, false];
        yield 'UPDATE without WHERE' => ['UPDATE users SET active = 0 ORDER BY id LIMIT 1000', Dialect::MySQL, true, false];
        yield 'UPDATE with alias and zero limit' => ['UPDATE users AS u SET active = 0 LIMIT 0', Dialect::MySQL, true, false];
        yield 'DELETE modifiers and qualified name' => ['DELETE LOW_PRIORITY QUICK IGNORE FROM app.users LIMIT 10', Dialect::MySQL, true, false];
        yield 'DELETE partition' => ['DELETE FROM users PARTITION (p0) LIMIT 10', Dialect::MySQL, true, false];
        yield 'MariaDB bounded DELETE RETURNING' => ['DELETE FROM users LIMIT 10 RETURNING id', Dialect::MariaDB, true, false];
        yield 'subquery limit is not an outer bound' => ['UPDATE users SET score = (SELECT score FROM scores LIMIT 1)', Dialect::MySQL, false, false];
        yield 'nested predicate limit is not an outer bound' => ['DELETE FROM users WHERE id IN (SELECT id FROM old_users LIMIT 10)', Dialect::MySQL, false, false];
        yield 'outer limit after CTE' => ['WITH ids AS (SELECT id FROM users) UPDATE users SET active = 0 LIMIT 10', Dialect::MySQL, true, false];
        yield 'negative limit' => ['DELETE FROM users LIMIT -1', Dialect::MySQL, false, true];
        yield 'fractional limit' => ['DELETE FROM users LIMIT 1.5', Dialect::MySQL, false, true];
        yield 'unresolved parameter limit' => ['DELETE FROM users LIMIT ?', Dialect::MySQL, false, true];
        yield 'limit offset syntax is not DML syntax' => ['DELETE FROM users LIMIT 1 OFFSET 2', Dialect::MySQL, false, true];
        yield 'comma limit syntax is not DML syntax' => ['DELETE FROM users LIMIT 2, 1', Dialect::MySQL, false, true];
        yield 'duplicate limit' => ['DELETE FROM users LIMIT 1 LIMIT 2', Dialect::MySQL, false, true];
        yield 'overflow limit' => ['DELETE FROM users LIMIT 18446744073709551616', Dialect::MySQL, false, true];
        yield 'multi-table DELETE is not exempted' => ['DELETE u FROM users u JOIN tenants t ON t.id = u.tenant_id LIMIT 10', Dialect::MySQL, false, true];
        yield 'multi-table UPDATE is not exempted' => ['UPDATE users u JOIN tenants t ON t.id = u.tenant_id SET u.active = 0 LIMIT 10', Dialect::MySQL, false, true];
        yield 'conditional limit is not a bound' => ['DELETE FROM users /*!80000 LIMIT 10 */', Dialect::MySQL, false, true];
        yield 'PostgreSQL DELETE has no LIMIT clause' => ['DELETE FROM users WHERE TRUE LIMIT 10', Dialect::PostgreSQL, false, true];
        yield 'MySQL DELETE RETURNING is unsupported' => ['DELETE FROM users LIMIT 10 RETURNING id', Dialect::MySQL, false, true];
        yield 'limit literal text is not a clause' => ["DELETE FROM users WHERE name = 'LIMIT 10'", Dialect::MySQL, false, false];
    }

    #[DataProvider('provideExactConstantPredicates')]
    public function testConstantPredicatesPreserveExactNumbersAndAvoidUnknownCoercions(string $predicate, bool $tautological): void
    {
        $statement = ApplicationFactory::createSqlSplitter()->split('DELETE FROM users WHERE '.$predicate, Dialect::MySQL, 'up', 1, 1)[0];

        self::assertSame($tautological, $statement->actions[0]->hasIneffectiveWhere);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideExactConstantPredicates(): iterable
    {
        yield 'neighboring integers beyond float precision differ' => ['9007199254740992 <> 9007199254740993', true];
        yield 'neighboring integers beyond float precision are not equal' => ['9007199254740992 = 9007199254740993', false];
        yield 'large integers compare in decimal' => ['9223372036854775808 > 9223372036854775807', true];
        yield 'negative large integer ordering' => ['-9007199254740993 < -9007199254740992', true];
        yield 'signed zero equals zero' => ['-0.000 = +0', true];
        yield 'leading and fractional zeros normalize exactly' => ['0001.230000 = +1.23', true];
        yield 'decimal neighbor beyond float precision' => ['1.00000000000000001 > 1.00000000000000000', true];
        yield 'fractional padding' => ['1.2 < 1.23', true];
        yield 'negative fractional padding' => ['-1.2 > -1.23', true];
        yield 'different integer lengths' => ['100 > 99', true];
        yield 'different signs' => ['-1 < 0', true];
        yield 'null safe comparison normalizes decimal' => ['1.00 <=> 1', true];
        yield 'nonzero exact fraction is true' => ['0.000000000000000000000000000001', true];
        yield 'approximate exponent is not guessed' => ['1e1000 = 2e1000', false];
        yield 'different strings depend on collation' => ["'a' <> 'A'", false];
        yield 'different string ordering depends on collation' => ["'a' > 'A'", false];
        yield 'identical strings are equal' => ["'a' = 'a'", true];
        yield 'different escaping is not guessed' => ["'\\n' = 'n'", false];
        yield 'mixed numeric string coercion is not guessed' => ["'1' = 1", false];
        yield 'unary exclamation does not negate an entire comparison' => ['!2 = 1', false];
        yield 'explicit parenthesized exclamation' => ['!(2 = 1)', true];
    }

    public function testAdversarialSqlEdgeCasesAreParsedAccurately(): void
    {
        $splitter = ApplicationFactory::createSqlSplitter();

        // Standard Doctrine PG COMMENT ON and CREATE SEQUENCE do not emit spurious unanalyzed errors:
        $comment = $splitter->split("COMMENT ON COLUMN orders.id IS '(DC2Type:uuid)'", Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame([], $comment->unanalyzedReasons);
        self::assertFalse($comment->isDdl);
        $seq = $splitter->split('CREATE SEQUENCE orders_id_seq INCREMENT BY 1 MINVALUE 1 START 1', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame([], $seq->unanalyzedReasons);

        // CREATE TABLE with column named `values` is a clean empty table creation:
        $metrics = $splitter->split('CREATE TABLE metrics (id INT PRIMARY KEY, values JSONB NOT NULL)', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame([], $metrics->unanalyzedReasons);
        self::assertFalse($metrics->actions[0]->isPopulatedCreate);

        // USING INDEX TABLESPACE is NOT attaching an existing index:
        $tablespace = $splitter->split('ALTER TABLE users ADD CONSTRAINT uq_users_email UNIQUE (email) USING INDEX TABLESPACE fast_ssd', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertFalse($tablespace->actions[0]->usesExistingIndex);

        // ON DELETE SET DEFAULT is NOT a column DEFAULT value:
        $onDeleteSetDefault = $splitter->split('ALTER TABLE orders ADD COLUMN user_id INT NOT NULL REFERENCES users(id) ON DELETE SET DEFAULT NOT VALID', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertFalse($onDeleteSetDefault->actions[0]->hasDefault);

        // Quoted volatile function after ON DELETE SET DEFAULT:
        $quotedVolatile = $splitter->split('ALTER TABLE orders ADD COLUMN token UUID REFERENCES other(id) ON DELETE SET DEFAULT DEFAULT "gen_random_uuid"() NOT VALID', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertTrue($quotedVolatile->actions[0]->hasVolatileDefault);

        // PG unreserved column name `key` is AddColumn, not AddIndex:
        $pgKeyCol = $splitter->split('ALTER TABLE settings ADD key TEXT NOT NULL', Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::AddColumn, $pgKeyCol->actions[0]->type);
        self::assertSame('key', $pgKeyCol->actions[0]->columnName);

        // Quoted false in REINDEX and VACUUM utility options:
        $reindexFalse = $splitter->split("REINDEX (CONCURRENTLY 'false') TABLE users", Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertFalse($reindexFalse->actions[0]->isConcurrently);
        $vacuumFalse = $splitter->split("VACUUM (FULL 'false') users", Dialect::PostgreSQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::Vacuum, $vacuumFalse->actions[0]->type);

        // MariaDB WAIT / NOWAIT and MySQL multi-partition DROP PARTITION / DROP FOREIGN KEY / RENAME without TO:
        $waitDrop = $splitter->split('ALTER TABLE users WAIT 5 DROP COLUMN email, ALGORITHM=INPLACE, LOCK=NONE', Dialect::MariaDB, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::DropColumn, $waitDrop->actions[0]->type);
        $multiPart = $splitter->split('ALTER TABLE events DROP PARTITION p2023, p2024, ALGORITHM=INPLACE, LOCK=NONE', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertSame([], $multiPart->unanalyzedReasons);
        self::assertSame(SqlActionType::DropPartition, $multiPart->actions[0]->type);
        $dropFk = $splitter->split('ALTER TABLE orders DROP FOREIGN KEY FK_1234, ALGORITHM=INPLACE, LOCK=NONE', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertSame([], $dropFk->unanalyzedReasons);
        $renameShort = $splitter->split('ALTER TABLE old_users RENAME new_users', Dialect::MySQL, 'up', 1, 1)[0];
        self::assertSame(SqlActionType::RenameTable, $renameShort->actions[0]->type);
        $multiSet = $splitter->split("SET sql_mode = '', autocommit = 0", Dialect::MySQL, 'up', 1, 1)[0];
        self::assertNotEmpty($multiSet->unanalyzedReasons);
    }
}
