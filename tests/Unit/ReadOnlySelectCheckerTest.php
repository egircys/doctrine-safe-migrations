<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Ast\ReadOnlySelectChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadOnlySelectCheckerTest extends TestCase
{
    #[DataProvider('provideSafeReadOnlySelects')]
    public function testAllowsProvenReadOnlySelectQueries(string $sql): void
    {
        $checker = new ReadOnlySelectChecker();

        self::assertTrue($checker->isProvenReadOnlySelect($sql), 'Expected safe read-only SELECT: '.$sql);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSafeReadOnlySelects(): iterable
    {
        yield 'scalar integer probe' => ['SELECT 1'];
        yield 'scalar literal probe with semicolon in string' => ["SELECT -2.5 AS number, NULL AS missing, 'DELETE FROM orders;' AS note"];
        yield 'scalar version probe' => ['SELECT VERSION(), current_database(), current_schema()'];
        yield 'postgresql pg_attribute catalog query with regclass cast' => [
            "SELECT attname FROM pg_attribute WHERE attrelid = 'directory_public_search'::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum",
        ];
        yield 'postgresql pg_catalog join probe' => [
            "SELECT c.relname FROM pg_catalog.pg_class c INNER JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname IN ('public', 'app') AND c.relname = :table",
        ];
        yield 'postgresql comma-joined catalog relations' => [
            "SELECT a.attname FROM pg_class c, pg_attribute a WHERE a.attrelid = c.oid AND c.relname = 'users'",
        ];
        yield 'information_schema count with pure current_schema()' => [
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'email'",
        ];
        yield 'mysql information_schema with DATABASE() and placeholder' => [
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
        ];
        yield 'parameterized catalog query with pure scalar functions and casts' => [
            'SELECT LOWER(column_name), COALESCE(data_type, \'\'), CAST(ordinal_position AS NUMERIC(10, 2)) FROM information_schema.columns WHERE table_name IN ($1, $2) AND column_name IS DISTINCT FROM \'id\' LIMIT 10;',
        ];
        yield 'backtick catalog identifiers with comments' => [
            "-- check column existence\n/* harmless comment */\nSELECT `column_name` FROM `information_schema`.`columns` WHERE `table_name` = 'orders' AND `column_name` <> 'legacy'",
        ];
        yield 'subquery with EXISTS against pg_class' => [
            "SELECT EXISTS(SELECT 1 FROM pg_class WHERE relname = 'users')",
        ];
        yield 'derived catalog subquery and UNION ALL' => [
            "SELECT name FROM (SELECT tablename AS name FROM pg_tables WHERE schemaname = 'public' UNION ALL SELECT viewname AS name FROM pg_views WHERE schemaname = 'public') catalog_objects",
        ];
        yield 'TRIM and SUBSTRING FROM syntax on catalog columns' => [
            "SELECT TRIM(BOTH ' ' FROM attname), SUBSTRING(attname FROM 1 FOR 16) FROM pg_attribute WHERE attname IS NOT DISTINCT FROM 'email'",
        ];
        yield 'sqlite_master introspection' => [
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'users'",
        ];
        yield 'concat operator and escaped single quote on catalog query' => [
            "SELECT table_schema || '.' || table_name FROM information_schema.tables WHERE table_name != 'it''s_ignored'",
        ];
    }

    #[DataProvider('provideUnsafeOrUnprovenQueries')]
    public function testRejectsUnsafeOrUnprovenQueries(string $sql): void
    {
        $checker = new ReadOnlySelectChecker();

        self::assertFalse($checker->isProvenReadOnlySelect($sql), 'Expected rejection for: '.$sql);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnsafeOrUnprovenQueries(): iterable
    {
        yield 'empty string' => [''];
        yield 'semicolon only' => [';'];
        yield 'user table query needs review' => ['SELECT COUNT(*) FROM orders'];
        yield 'quoted user table query needs review' => ['SELECT id FROM "users" WHERE id = $1'];
        yield 'custom schema shadowing pg_attribute' => ['SELECT attname FROM custom_schema.pg_attribute'];
        yield 'three-part table reference' => ['SELECT 1 FROM other_db.information_schema.tables'];
        yield 'catalog join to user table' => ['SELECT c.relname FROM pg_class c JOIN orders o ON o.id = 1'];
        yield 'catalog straight_join to user table' => ['SELECT 1 FROM information_schema.tables STRAIGHT_JOIN orders ON 1 = 1'];
        yield 'catalog join followed by comma-joined user table' => ['SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace, orders'];
        yield 'derived catalog subquery comma-joined with user table' => ['SELECT 1 FROM (SELECT 1 FROM pg_class) sub, orders'];
        yield 'scalar subquery reading user table' => ['SELECT (SELECT COUNT(*) FROM orders)'];
        yield 'exists subquery reading user table' => ['SELECT EXISTS(SELECT 1 FROM orders)'];
        yield 'where subquery reading user table' => ['SELECT 1 FROM pg_class WHERE EXISTS (SELECT 1 FROM orders)'];
        yield 'union with user table' => ['SELECT 1 FROM pg_class UNION SELECT 1 FROM orders'];
        yield 'union with TABLE shorthand' => ['SELECT 1 FROM pg_class UNION TABLE orders'];
        yield 'parenthesized non-select in FROM' => ['SELECT 1 FROM (VALUES (1)) t'];
        yield 'parenthesized join in FROM' => ['SELECT 1 FROM (pg_class JOIN orders ON true)'];
        yield 'lateral join in FROM' => ['SELECT 1 FROM pg_class, LATERAL (SELECT 1 FROM pg_attribute) a'];
        yield 'subquery inside SUBSTRING FROM' => ['SELECT SUBSTRING((SELECT email FROM orders LIMIT 1) FROM 1 FOR 3)'];
        yield 'non-pg_ relation in pg_catalog' => ['SELECT 1 FROM pg_catalog.custom_view'];
        yield 'table-valued function in pg_catalog' => ["SELECT * FROM pg_catalog.pg_ls_dir('.')"];
        yield 'truncated FROM clause' => ['SELECT 1 FROM'];
        yield 'trailing comma in FROM clause' => ['SELECT 1 FROM pg_class,'];
        yield 'dangling JOIN outside FROM' => ['SELECT 1 JOIN pg_class ON true'];
        yield 'delete returning' => ['DELETE FROM orders RETURNING id'];
        yield 'writable CTE' => ['WITH removed AS (DELETE FROM events RETURNING id) SELECT count(*) FROM removed'];
        yield 'stacked statements' => ['SELECT 1; DROP TABLE users'];
        yield 'advisory lock function' => ['SELECT pg_advisory_lock(1)'];
        yield 'sequence nextval mutation' => ["SELECT nextval('orders_id_seq')"];
        yield 'sequence setval mutation' => ["SELECT setval('orders_id_seq', 100)"];
        yield 'schema-qualified function call' => ['SELECT pg_catalog.count(*) FROM pg_class'];
        yield 'quoted function call' => ['SELECT "custom_fn"()'];
        yield 'select for update' => ['SELECT 1 FROM pg_class FOR UPDATE'];
        yield 'select for no key update' => ['SELECT 1 FROM pg_class FOR NO KEY UPDATE'];
        yield 'select for share' => ['SELECT 1 FROM pg_class FOR SHARE'];
        yield 'select for key share' => ['SELECT 1 FROM pg_class FOR KEY SHARE'];
        yield 'mysql lock in share mode' => ['SELECT 1 FROM information_schema.tables LOCK IN SHARE MODE'];
        yield 'select into table' => ['SELECT * INTO pg_class_backup FROM pg_class'];
        yield 'select into outfile' => ["SELECT * FROM information_schema.tables INTO OUTFILE '/tmp/dump.csv'"];
        yield 'mysql executable comment' => ['SELECT /*!50000 DROP TABLE users */ 1'];
        yield 'backslash escape inside string literal' => ["SELECT 'a\\'; DROP TABLE users --'"];
        yield 'backslash escape inside quoted identifier' => ['SELECT "a\\"" FROM pg_class'];
        yield 'empty quoted identifier' => ['SELECT "" FROM pg_class'];
        yield 'dollar-quoted string' => ['SELECT $$hello$$'];
        yield 'session variable assignment' => ['SELECT @x := 1'];
        yield 'unclosed single-quoted string' => ["SELECT 'unterminated"];
        yield 'unclosed double-quoted identifier' => ['SELECT "unterminated FROM pg_class'];
        yield 'unclosed block comment' => ['SELECT /* unclosed 1'];
        yield 'unbalanced closing paren' => ['SELECT ) 1'];
        yield 'unbalanced opening paren' => ['SELECT (1'];
    }
}
