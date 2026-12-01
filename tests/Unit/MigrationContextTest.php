<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationContextTest extends TestCase
{
    #[DataProvider('provideIdentifierCases')]
    public function testIdentifierNormalizationPreservesDatabaseIdentity(string $input, Dialect $dialect, string $expected): void
    {
        $normalized = MigrationContext::normalizeTableName($input, $dialect);

        self::assertSame($expected, $normalized);
        self::assertSame($expected, MigrationContext::normalizeTableName($normalized, $dialect));
    }

    /**
     * @return iterable<string, array{string, Dialect, string}>
     */
    public static function provideIdentifierCases(): iterable
    {
        yield 'PostgreSQL unquoted case folds' => ['PUBLIC.Users', Dialect::PostgreSQL, 'public.users'];
        yield 'PostgreSQL quoted lower case is equivalent' => ['"public"."users"', Dialect::PostgreSQL, 'public.users'];
        yield 'PostgreSQL quoted upper case remains distinct' => ['"public"."Users"', Dialect::PostgreSQL, 'public."Users"'];
        yield 'quoted dot remains part of one identifier' => ['"audit.users"', Dialect::PostgreSQL, '"audit.users"'];
        yield 'schema and table remain separate components' => ['audit.users', Dialect::PostgreSQL, 'audit.users'];
        yield 'quoted escaped delimiter survives' => ['"some""table"', Dialect::PostgreSQL, '"some""table"'];
        yield 'whitespace around components is ignored' => [' "public" . "Users" ', Dialect::PostgreSQL, 'public."Users"'];
        yield 'MySQL case remains deployment-specific' => ['`App`.`Users`', Dialect::MySQL, 'App.Users'];
        yield 'MariaDB case remains deployment-specific' => ['App.Users', Dialect::MariaDB, 'App.Users'];
        yield 'MySQL quoted dot remains distinct' => ['`audit.users`', Dialect::MySQL, '"audit.users"'];
        yield 'empty name remains empty' => ['', Dialect::PostgreSQL, ''];
    }

    /**
     * @param list<string> $sql
     * @param list<int>    $conditionalIndexes
     */
    #[DataProvider('provideNewTableCases')]
    public function testNewTableProofTracksIdentityAndConditionalChanges(array $sql, string $table, bool $expected, array $conditionalIndexes = [], bool $hasUnanalyzedSql = false): void
    {
        $context = $this->context($sql, $conditionalIndexes, $hasUnanalyzedSql);

        self::assertSame($expected, $context->wasTableCreatedBefore($table, \count($context->sqlStatements())));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string, 2: bool, 3?: list<int>, 4?: bool}>
     */
    public static function provideNewTableCases(): iterable
    {
        yield 'unconditional creation establishes proof' => [['CREATE TABLE staging (id INT)'], 'staging', true];
        yield 'IF NOT EXISTS can target existing data' => [['CREATE TABLE IF NOT EXISTS staging (id INT)'], 'staging', false];
        yield 'conditional creation establishes no proof' => [['CREATE TABLE staging (id INT)'], 'staging', false, [0]];
        yield 'DROP removes proof' => [['CREATE TABLE staging (id INT)', 'DROP TABLE staging'], 'staging', false];
        yield 'conditional DROP removes proof' => [['CREATE TABLE staging (id INT)', 'DROP TABLE staging'], 'staging', false, [1]];
        yield 'RENAME removes old-name proof' => [['CREATE TABLE staging (id INT)', 'ALTER TABLE staging RENAME TO archived'], 'staging', false];
        yield 'later definite recreation establishes new proof' => [['CREATE TABLE staging (id INT)', 'DROP TABLE staging', 'CREATE TABLE staging (id INT)'], 'staging', true];
        yield 'unknown execution prevents proof' => [['CREATE TABLE staging (id INT)'], 'staging', false, [], true];
        yield 'quoted case is distinct' => [['CREATE TABLE "Staging" (id INT)'], 'staging', false];
        yield 'matching quoted names retain proof' => [['CREATE TABLE "Staging" (id INT)'], '"Staging"', true];
        yield 'public is not an implicit search path' => [['CREATE TABLE public.staging (id INT)'], 'staging', false];
        yield 'matching explicit schema retains proof' => [['CREATE TABLE "public".staging (id INT)'], 'public.staging', true];
        yield 'seeded table is still newly created' => [['CREATE TABLE staging (id INT)', 'INSERT INTO staging (id) VALUES (1)'], 'staging', true];
    }

    public function testSeedInsertChangesEmptyProofWithoutChangingNewTableProof(): void
    {
        $context = $this->context(['CREATE TABLE staging (id INT)', 'INSERT INTO staging (id) VALUES (1)', 'CREATE TABLE IF NOT EXISTS staging (id INT)'], [1]);

        self::assertTrue($context->wasEmptyTableCreatedBefore('staging', 1));
        self::assertFalse($context->wasEmptyTableCreatedBefore('staging', 2));
        self::assertTrue($context->wasTableCreatedBefore('staging', 2));
        self::assertFalse($context->wasEmptyTableCreatedBefore('staging', 3));
        self::assertTrue($context->wasTableCreatedBefore('staging', 3));
        self::assertFalse($context->isStatementConditional(0));
        self::assertTrue($context->isStatementConditional(1));
    }

    /**
     * @param list<string> $sql
     * @param list<int>    $conditionalIndexes
     */
    #[DataProvider('provideCheckCases')]
    public function testCheckProofRequiresCurrentValidatedConstraint(array $sql, bool $expected, array $conditionalIndexes = []): void
    {
        $context = $this->context($sql, $conditionalIndexes);

        self::assertSame($expected, $context->hasPriorCheckNotNullConstraint('users', 'email', \count($context->sqlStatements())));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: bool, 2?: list<int>}>
     */
    public static function provideCheckCases(): iterable
    {
        yield 'validated named CHECK' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)'], true];
        yield 'NOT VALID CHECK' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID'], false];
        yield 'validation establishes proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email'], true];
        yield 'validation of other name does not establish proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_other'], false];
        yield 'conditional ADD does not establish proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)'], false, [0]];
        yield 'conditional validation does not establish proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email'], false, [1]];
        yield 'conditional removal invalidates proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users DROP CONSTRAINT chk_email'], false, [1]];
        yield 'recreated NOT VALID CHECK needs fresh validation' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users DROP CONSTRAINT chk_email', 'ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID'], false];
        yield 'dropping its column removes proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users DROP COLUMN email'], false];
        yield 'altering column type removes proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users ALTER COLUMN email TYPE VARCHAR(255)'], false];
        yield 'NO INHERIT CHECK cannot supply proof' => [['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NO INHERIT'], false];
        yield 'another table cannot supply proof' => [['ALTER TABLE contacts ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)'], false];
    }

    /**
     * @param list<string> $sql
     * @param list<int>    $conditionalIndexes
     */
    private function context(array $sql, array $conditionalIndexes = [], bool $hasUnanalyzedSql = false): MigrationContext
    {
        $splitter = ApplicationFactory::createSqlSplitter();
        $statements = [];
        foreach ($sql as $index => $statement) {
            foreach ($splitter->split($statement, Dialect::PostgreSQL, 'up', $index + 10, $index + 10, \count($statements)) as $parsed) {
                $statements[] = $parsed;
            }
        }

        return new MigrationContext(
            filePath: 'migrations/VersionContext.php',
            className: 'DoctrineMigrations\\VersionContext',
            classLine: 5,
            upMethodLine: 9,
            dialect: Dialect::PostgreSQL,
            isTransactional: true,
            isTransactionalOverridden: false,
            statements: $statements,
            conditionalStatementIndexes: $conditionalIndexes,
            hasUnanalyzedSql: $hasUnanalyzedSql,
        );
    }
}
