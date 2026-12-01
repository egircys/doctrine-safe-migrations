<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\Generic\DropColumnRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\DropTableRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\RenameTableOrColumnRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\TruncateTableRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\UnboundedDmlRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\AddNotNullWithoutDefaultRule as MysqlAddNotNullWithoutDefaultRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\AddUniqueIndexRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\AlterMissingAlgorithmLockRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\ModifyOrChangeColumnRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddForeignKeyWithoutNotValidRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddNotNullWithoutDefaultRule as PostgresAddNotNullWithoutDefaultRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AlterColumnTypeRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\ConcurrentInTransactionRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\CreateIndexNotConcurrentRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\MissingLockTimeoutRule;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleDataProviderTest extends TestCase
{
    /**
     * @param class-string<RuleInterface> $ruleClass
     * @param list<string>                $sqlStatements
     */
    #[DataProvider('provideGenericRuleCases')]
    #[DataProvider('providePostgresRuleCases')]
    #[DataProvider('provideMysqlAndMariadbRuleCases')]
    public function testRuleEvaluation(
        string $ruleClass,
        Dialect $dialect,
        array $sqlStatements,
        int $expectedFindingCount,
        ?bool $isTransactional = true,
        bool $isTransactionalOverridden = false,
    ): void {
        $rule = new $ruleClass();
        self::assertTrue($rule->supports($dialect));

        $splitter = ApplicationFactory::createSqlSplitter();

        $parsedStatements = [];
        $statementIndex = 0;
        foreach ($sqlStatements as $i => $sql) {
            $line = 10 + $i;
            foreach ($splitter->split($sql, $dialect, 'up', $line, $line, $statementIndex) as $stmt) {
                $parsedStatements[] = $stmt;
                ++$statementIndex;
            }
        }

        $context = new MigrationContext(
            filePath: 'migrations/VersionTest.php',
            className: 'DoctrineMigrations\\VersionTest',
            classLine: 5,
            upMethodLine: 9,
            dialect: $dialect,
            isTransactional: $isTransactional,
            isTransactionalOverridden: $isTransactionalOverridden,
            statements: $parsedStatements,
        );

        $violations = [];
        foreach ($rule->analyze($context) as $violation) {
            $violations[] = $violation;
        }

        self::assertCount(
            $expectedFindingCount,
            $violations,
            \sprintf(
                'Rule %s on dialect %s expected %d finding(s), got %d: %s',
                $rule->id(),
                $dialect->value,
                $expectedFindingCount,
                \count($violations),
                implode('; ', array_map(static fn (Violation $v): string => $v->message, $violations)),
            ),
        );

        foreach ($violations as $violation) {
            self::assertSame($rule->id(), $violation->ruleId);
            self::assertNotSame('', trim($violation->recipe));
            self::assertNotSame('', trim($violation->message));
            self::assertNotSame('', $violation->fingerprint);
        }
    }

    /**
     * @return iterable<string, array{class-string<RuleInterface>, Dialect, list<string>, int}>
     */
    public static function provideGenericRuleCases(): iterable
    {
        yield 'generic.drop-table: unsafe DROP TABLE' => [DropTableRule::class, Dialect::PostgreSQL, ['DROP TABLE users'], 1];
        yield 'generic.drop-table: unsafe DROP TABLE IF EXISTS' => [DropTableRule::class, Dialect::MySQL, ['DROP TABLE IF EXISTS legacy_a, legacy_b'], 1];
        yield 'generic.drop-table: safe DROP TEMPORARY TABLE' => [DropTableRule::class, Dialect::PostgreSQL, ['DROP TEMPORARY TABLE IF EXISTS tmp_work'], 0];
        yield 'generic.drop-table: safe drop of table created earlier in same migration' => [DropTableRule::class, Dialect::PostgreSQL, ['CREATE TABLE staging_tmp (id INT)', 'DROP TABLE staging_tmp'], 0];

        yield 'generic.drop-column: unsafe DROP COLUMN' => [DropColumnRule::class, Dialect::PostgreSQL, ['ALTER TABLE users DROP COLUMN legacy'], 1];
        yield 'generic.drop-column: unsafe shorthand DROP col' => [DropColumnRule::class, Dialect::MySQL, ['ALTER TABLE users DROP legacy'], 1];
        yield 'generic.drop-column: safe DROP CONSTRAINT' => [DropColumnRule::class, Dialect::PostgreSQL, ['ALTER TABLE users DROP CONSTRAINT fk_org'], 0];
        yield 'generic.drop-column: safe DROP INDEX' => [DropColumnRule::class, Dialect::MySQL, ['ALTER TABLE users DROP INDEX idx_email'], 0];
        yield 'generic.drop-column: safe on table created earlier in same migration' => [DropColumnRule::class, Dialect::PostgreSQL, ['CREATE TABLE tmp_t (a INT, b INT)', 'ALTER TABLE tmp_t DROP COLUMN b'], 0];

        yield 'generic.rename-table-or-column: unsafe RENAME TABLE' => [RenameTableOrColumnRule::class, Dialect::MySQL, ['RENAME TABLE old_t TO new_t'], 1];
        yield 'generic.rename-table-or-column: unsafe ALTER TABLE RENAME TO' => [RenameTableOrColumnRule::class, Dialect::PostgreSQL, ['ALTER TABLE old_t RENAME TO new_t'], 1];
        yield 'generic.rename-table-or-column: unsafe ALTER TABLE RENAME COLUMN' => [RenameTableOrColumnRule::class, Dialect::PostgreSQL, ['ALTER TABLE users RENAME COLUMN a TO b'], 1];
        yield 'generic.rename-table-or-column: unsafe PG shorthand RENAME col TO col2' => [RenameTableOrColumnRule::class, Dialect::PostgreSQL, ['ALTER TABLE users RENAME a TO b'], 1];
        yield 'generic.rename-table-or-column: unsafe MySQL CHANGE renaming column' => [RenameTableOrColumnRule::class, Dialect::MySQL, ['ALTER TABLE users CHANGE old_col new_col VARCHAR(255) NOT NULL'], 1];
        yield 'generic.rename-table-or-column: safe MySQL CHANGE keeping same name' => [RenameTableOrColumnRule::class, Dialect::MySQL, ['ALTER TABLE users CHANGE name name VARCHAR(255) NOT NULL'], 0];
        yield 'generic.rename-table-or-column: safe RENAME CONSTRAINT' => [RenameTableOrColumnRule::class, Dialect::PostgreSQL, ['ALTER TABLE users RENAME CONSTRAINT a TO b'], 0];

        yield 'generic.truncate-table: unsafe TRUNCATE TABLE' => [TruncateTableRule::class, Dialect::PostgreSQL, ['TRUNCATE TABLE audit_logs'], 1];
        yield 'generic.truncate-table: unsafe TRUNCATE without TABLE' => [TruncateTableRule::class, Dialect::PostgreSQL, ['TRUNCATE audit_logs CASCADE'], 1];
        yield 'generic.truncate-table: safe bounded DELETE' => [TruncateTableRule::class, Dialect::PostgreSQL, ['DELETE FROM audit_logs WHERE id < 100'], 0];

        yield 'generic.unbounded-dml: unsafe DELETE' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['DELETE FROM sessions'], 1];
        yield 'generic.unbounded-dml: unsafe UPDATE' => [UnboundedDmlRule::class, Dialect::MySQL, ['UPDATE users SET active = 0'], 1];
        yield 'generic.unbounded-dml: unsafe UPDATE with subquery WHERE only' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['UPDATE users SET tier = (SELECT name FROM tiers WHERE id = 1)'], 1];
        yield 'generic.unbounded-dml: unsafe CTE DELETE without top-level WHERE' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['WITH x AS (SELECT id FROM t WHERE a = 1) DELETE FROM t'], 1];
        yield 'generic.unbounded-dml: safe DELETE with WHERE' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['DELETE FROM sessions WHERE id = 1'], 0];
        yield 'generic.unbounded-dml: safe UPDATE with WHERE' => [UnboundedDmlRule::class, Dialect::MySQL, ['UPDATE users SET active = 1 WHERE id BETWEEN 1 AND 100'], 0];
    }

    /**
     * @return iterable<string, array{0: class-string<RuleInterface>, 1: Dialect, 2: list<string>, 3: int, 4?: ?bool, 5?: bool}>
     */
    public static function providePostgresRuleCases(): iterable
    {
        yield 'pg.create-index-not-concurrent: unsafe CREATE INDEX' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE INDEX idx_u_email ON users (email)'], 1];
        yield 'pg.create-index-not-concurrent: unsafe CREATE UNIQUE INDEX' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE UNIQUE INDEX idx_u_email ON users (email)'], 1];
        yield 'pg.create-index-not-concurrent: unsafe DROP INDEX' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['DROP INDEX IF EXISTS idx_u_email'], 1];
        yield 'pg.create-index-not-concurrent: safe CREATE INDEX CONCURRENTLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE INDEX CONCURRENTLY idx_u_email ON users (email)'], 0];
        yield 'pg.create-index-not-concurrent: safe DROP INDEX CONCURRENTLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['DROP INDEX CONCURRENTLY IF EXISTS idx_u_email'], 0];
        yield 'pg.create-index-not-concurrent: safe CREATE INDEX on newly created table' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE invoices (id INT)', 'CREATE INDEX idx_inv ON invoices (id)'], 0];

        yield 'pg.concurrent-in-transaction: unsafe default true + CREATE CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['CREATE INDEX CONCURRENTLY idx_u ON users (email)'], 1, true, false];
        yield 'pg.concurrent-in-transaction: unsafe explicit true + DROP CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['DROP INDEX CONCURRENTLY idx_u'], 1, true, true];
        yield 'pg.concurrent-in-transaction: unsafe unknown + REINDEX CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['REINDEX INDEX CONCURRENTLY idx_u'], 1, null, true];
        yield 'pg.concurrent-in-transaction: safe false + CREATE CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['CREATE INDEX CONCURRENTLY idx_u ON users (email)'], 0, false, true];

        yield 'pg.add-foreign-key-without-not-valid: unsafe ADD CONSTRAINT FK' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD CONSTRAINT fk_u FOREIGN KEY (user_id) REFERENCES users (id)'], 1];
        yield 'pg.add-foreign-key-without-not-valid: unsafe inline REFERENCES' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD COLUMN user_id INT REFERENCES users (id)'], 1];
        yield 'pg.add-foreign-key-without-not-valid: unsafe FK even on newly created child table' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['CREATE TABLE items (id INT, user_id INT)', 'ALTER TABLE items ADD FOREIGN KEY (user_id) REFERENCES users (id)'], 1];
        yield 'pg.add-foreign-key-without-not-valid: safe FK with NOT VALID + VALIDATE' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD CONSTRAINT fk_u FOREIGN KEY (user_id) REFERENCES users (id) NOT VALID', 'ALTER TABLE orders VALIDATE CONSTRAINT fk_u'], 0];

        yield 'pg.add-not-null-without-default: unsafe ADD COLUMN NOT NULL' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN status VARCHAR(32) NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: unsafe SET NOT NULL without prior CHECK' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: safe ADD COLUMN NOT NULL DEFAULT' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ["ALTER TABLE users ADD COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active'"], 0];
        yield 'pg.add-not-null-without-default: safe ADD COLUMN SERIAL / IDENTITY' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN seq BIGSERIAL NOT NULL', 'ALTER TABLE users ADD COLUMN ext_id INT GENERATED ALWAYS AS IDENTITY NOT NULL'], 0];
        yield 'pg.add-not-null-without-default: safe SET NOT NULL after CHECK NOT VALID' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 0];
        yield 'pg.add-not-null-without-default: safe on newly created table' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['CREATE TABLE new_t (id INT)', 'ALTER TABLE new_t ADD COLUMN code TEXT NOT NULL'], 0];

        yield 'pg.alter-column-type: unsafe ALTER COLUMN TYPE' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ALTER COLUMN amount TYPE NUMERIC(14, 2)'], 1];
        yield 'pg.alter-column-type: unsafe SET DATA TYPE' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ALTER amount SET DATA TYPE BIGINT'], 1];
        yield 'pg.alter-column-type: safe SET DEFAULT' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ALTER COLUMN amount SET DEFAULT 0'], 0];
        yield 'pg.alter-column-type: safe on newly created table' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['CREATE TABLE fresh (x INT)', 'ALTER TABLE fresh ALTER COLUMN x TYPE BIGINT'], 0];

        yield 'pg.missing-lock-timeout: unsafe DDL without lock_timeout' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN bio TEXT'], 1];
        yield 'pg.missing-lock-timeout: unsafe lock_timeout set to 0' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '0'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 1];
        yield 'pg.missing-lock-timeout: unsafe lock_timeout set AFTER DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN bio TEXT', "SET lock_timeout = '2s'"], 1];
        yield 'pg.missing-lock-timeout: safe SET lock_timeout before DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 0];
        yield 'pg.missing-lock-timeout: safe SET LOCAL lock_timeout before DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET LOCAL lock_timeout = '2s'", 'CREATE TABLE foo (id INT)'], 0];
        yield 'pg.missing-lock-timeout: safe DML-only migration without DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ['UPDATE users SET active = true WHERE id = 1'], 0];
    }

    /**
     * @return iterable<string, array{class-string<RuleInterface>, Dialect, list<string>, int}>
     */
    public static function provideMysqlAndMariadbRuleCases(): iterable
    {
        yield 'mysql.add-not-null-without-default: unsafe ADD COLUMN NOT NULL' => [MysqlAddNotNullWithoutDefaultRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD `token` VARCHAR(64) NOT NULL'], 1];
        yield 'mysql.add-not-null-without-default: safe ADD COLUMN NOT NULL DEFAULT' => [MysqlAddNotNullWithoutDefaultRule::class, Dialect::MySQL, ["ALTER TABLE `users` ADD `token` VARCHAR(64) NOT NULL DEFAULT ''"], 0];
        yield 'mysql.add-not-null-without-default: safe AUTO_INCREMENT and GENERATED' => [MysqlAddNotNullWithoutDefaultRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD `seq` INT AUTO_INCREMENT NOT NULL', 'ALTER TABLE `users` ADD `full` VARCHAR(255) GENERATED ALWAYS AS (CONCAT(a, b)) STORED NOT NULL'], 0];
        yield 'mysql.add-not-null-without-default: safe on newly created table' => [MysqlAddNotNullWithoutDefaultRule::class, Dialect::MariaDB, ['CREATE TABLE `tmp_x` (`id` INT)', 'ALTER TABLE `tmp_x` ADD `code` VARCHAR(32) NOT NULL'], 0];

        yield 'mysql.alter-missing-algorithm-lock: unsafe missing both' => [AlterMissingAlgorithmLockRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD INDEX idx_a (`a`)'], 1];
        yield 'mysql.alter-missing-algorithm-lock: unsafe missing LOCK on MariaDB NOCOPY' => [AlterMissingAlgorithmLockRule::class, Dialect::MariaDB, ['ALTER TABLE `users` ADD INDEX idx_a (`a`), ALGORITHM=NOCOPY'], 1];
        yield 'mysql.alter-missing-algorithm-lock: safe ALGORITHM=INSTANT alone' => [AlterMissingAlgorithmLockRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD COLUMN `bio` VARCHAR(255) DEFAULT NULL, ALGORITHM=INSTANT'], 0];
        yield 'mysql.alter-missing-algorithm-lock: safe ALGORITHM=INPLACE + LOCK=NONE' => [AlterMissingAlgorithmLockRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD INDEX idx_a (`a`), ALGORITHM=INPLACE, LOCK=NONE'], 0];
        yield 'mysql.alter-missing-algorithm-lock: safe table-option-only ALTER' => [AlterMissingAlgorithmLockRule::class, Dialect::MySQL, ["ALTER TABLE `users` COMMENT = 'Users table'"], 0];

        yield 'mysql.add-unique-index: unsafe CREATE UNIQUE INDEX' => [AddUniqueIndexRule::class, Dialect::MySQL, ['CREATE UNIQUE INDEX uniq_email ON `users` (`email`)'], 1];
        yield 'mysql.add-unique-index: unsafe ALTER ADD UNIQUE INDEX' => [AddUniqueIndexRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD UNIQUE INDEX uniq_email (`email`)'], 1];
        yield 'mysql.add-unique-index: unsafe ALTER ADD CONSTRAINT UNIQUE' => [AddUniqueIndexRule::class, Dialect::MariaDB, ['ALTER TABLE `users` ADD CONSTRAINT uniq_email UNIQUE (`email`)'], 1];
        yield 'mysql.add-unique-index: unsafe inline UNIQUE column' => [AddUniqueIndexRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD COLUMN `code` VARCHAR(32) UNIQUE'], 1];
        yield 'mysql.add-unique-index: safe non-unique INDEX' => [AddUniqueIndexRule::class, Dialect::MySQL, ['CREATE INDEX idx_email ON `users` (`email`)'], 0];
        yield 'mysql.add-unique-index: safe UNIQUE INDEX on newly created table' => [AddUniqueIndexRule::class, Dialect::MySQL, ['CREATE TABLE `t_new` (`id` INT, `email` VARCHAR(255))', 'CREATE UNIQUE INDEX uniq_new ON `t_new` (`email`)'], 0];

        yield 'mysql.modify-or-change-column: unsafe MODIFY COLUMN' => [ModifyOrChangeColumnRule::class, Dialect::MySQL, ['ALTER TABLE `users` MODIFY COLUMN `bio` LONGTEXT NOT NULL'], 1];
        yield 'mysql.modify-or-change-column: unsafe CHANGE COLUMN' => [ModifyOrChangeColumnRule::class, Dialect::MariaDB, ['ALTER TABLE `users` CHANGE `a` `a` BIGINT NOT NULL'], 1];
        yield 'mysql.modify-or-change-column: safe ADD INDEX' => [ModifyOrChangeColumnRule::class, Dialect::MySQL, ['ALTER TABLE `users` ADD INDEX idx_a (`a`), ALGORITHM=INPLACE, LOCK=NONE'], 0];
        yield 'mysql.modify-or-change-column: safe on newly created table' => [ModifyOrChangeColumnRule::class, Dialect::MySQL, ['CREATE TABLE `t_new` (`a` INT)', 'ALTER TABLE `t_new` MODIFY `a` BIGINT NOT NULL'], 0];
    }
}
