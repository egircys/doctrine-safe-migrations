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
use Egircys\DoctrineSafeMigrations\Rule\Mysql\BlockingAlterRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\DestructivePartitionRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\ModifyOrChangeColumnRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\TableRebuildOptionRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddColumnTableRewriteRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddForeignKeyWithoutNotValidRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddNotNullWithoutDefaultRule as PostgresAddNotNullWithoutDefaultRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AlterColumnTypeRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\BlockingConstraintRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\BlockingTableMaintenanceRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\ConcurrentInTransactionRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\CreateIndexNotConcurrentRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\DestructiveCascadeRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\MissingLockTimeoutRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\ValidateConstraintInTransactionRule;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleDataProviderTest extends TestCase
{
    /**
     * @param class-string<RuleInterface> $ruleClass
     * @param list<string>                $sqlStatements
     * @param list<int>                   $conditionalStatementIndexes
     * @param list<int>                   $unanalyzedStatementIndexes
     */
    #[DataProvider('provideGenericRuleCases')]
    #[DataProvider('providePostgresRuleCases')]
    #[DataProvider('provideMysqlAndMariadbRuleCases')]
    #[DataProvider('provideCoverageRegressionCases')]
    public function testRuleEvaluation(
        string $ruleClass,
        Dialect $dialect,
        array $sqlStatements,
        int $expectedFindingCount,
        ?bool $isTransactional = true,
        bool $isTransactionalOverridden = false,
        array $conditionalStatementIndexes = [],
        bool $hasUnanalyzedSql = false,
        array $unanalyzedStatementIndexes = [],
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
            conditionalStatementIndexes: $conditionalStatementIndexes,
            hasUnanalyzedSql: $hasUnanalyzedSql,
            unanalyzedStatementIndexes: $unanalyzedStatementIndexes,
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
        yield 'generic.rename-table-or-column: safe MySQL CHANGE with quote-only difference' => [RenameTableOrColumnRule::class, Dialect::MySQL, ['ALTER TABLE users CHANGE `email` email VARCHAR(255) NOT NULL'], 0];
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
        yield 'generic.unbounded-dml: unsafe DELETE with WHERE 1 = 1' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['DELETE FROM sessions WHERE 1 = 1'], 1];
        yield 'generic.unbounded-dml: unsafe UPDATE with WHERE id = 5 OR 1 = 1' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['UPDATE users SET active = false WHERE id = 5 OR 1 = 1'], 1];
        yield 'generic.unbounded-dml: safe DELETE with 1 = 1 AND selective predicate' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['DELETE FROM sessions WHERE 1 = 1 AND id = 42'], 0];
    }

    /**
     * @return iterable<string, array{0: class-string<RuleInterface>, 1: Dialect, 2: list<string>, 3: int, 4?: ?bool, 5?: bool, 6?: list<int>, 7?: bool, 8?: list<int>}>
     */
    public static function providePostgresRuleCases(): iterable
    {
        yield 'pg.create-index-not-concurrent: unsafe CREATE INDEX' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE INDEX idx_u_email ON users (email)'], 1];
        yield 'pg.create-index-not-concurrent: unsafe CREATE UNIQUE INDEX' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE UNIQUE INDEX idx_u_email ON users (email)'], 1];
        yield 'pg.create-index-not-concurrent: unsafe DROP INDEX' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['DROP INDEX IF EXISTS idx_u_email'], 1];
        yield 'pg.create-index-not-concurrent: safe CREATE INDEX CONCURRENTLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE INDEX CONCURRENTLY idx_u_email ON users (email)'], 0];
        yield 'pg.create-index-not-concurrent: safe DROP INDEX CONCURRENTLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['DROP INDEX CONCURRENTLY IF EXISTS idx_u_email'], 0];
        yield 'pg.create-index-not-concurrent: safe CREATE INDEX on newly created table' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE invoices (id INT)', 'CREATE INDEX idx_inv ON invoices (id)'], 0];
        yield 'pg.create-index-not-concurrent: IF NOT EXISTS does not prove a new table' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE IF NOT EXISTS invoices (id INT)', 'CREATE INDEX idx_inv ON invoices (id)'], 1];
        yield 'pg.create-index-not-concurrent: conditional creation does not prove a new table' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE invoices (id INT)', 'CREATE INDEX idx_inv ON invoices (id)'], 1, true, false, [0]];
        yield 'pg.create-index-not-concurrent: quoted case identifies a different table' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE "Invoices" (id INT)', 'CREATE INDEX idx_inv ON invoices (id)'], 1];
        yield 'pg.create-index-not-concurrent: schema-qualified names are distinct from unqualified names' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE public.invoices (id INT)', 'CREATE INDEX idx_inv ON invoices (id)'], 1];
        yield 'pg.create-index-not-concurrent: matching quoted identity stays exempt' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE "Invoices" (id INT)', 'CREATE INDEX idx_inv ON "Invoices" (id)'], 0];
        yield 'pg.create-index-not-concurrent: seeded new table stays exempt' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE invoices (id INT)', 'INSERT INTO invoices (id) VALUES (1)', 'CREATE INDEX idx_inv ON invoices (id)'], 0];
        yield 'pg.create-index-not-concurrent: unknown SQL prevents new-table proof' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE invoices (id INT)', 'CREATE INDEX idx_inv ON invoices (id)'], 1, true, false, [], true];

        yield 'pg.create-index-not-concurrent: unsafe REINDEX TABLE without CONCURRENTLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['REINDEX TABLE users'], 1];
        yield 'pg.create-index-not-concurrent: safe REINDEX INDEX CONCURRENTLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['REINDEX INDEX CONCURRENTLY idx_u_email'], 0];
        yield 'pg.create-index-not-concurrent: safe REINDEX parenthesized CONCURRENTLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['REINDEX (VERBOSE, CONCURRENTLY) TABLE users'], 0];

        yield 'pg.concurrent-in-transaction: unsafe default true + CREATE CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['CREATE INDEX CONCURRENTLY idx_u ON users (email)'], 1, true, false];
        yield 'pg.concurrent-in-transaction: unsafe explicit true + DROP CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['DROP INDEX CONCURRENTLY idx_u'], 1, true, true];
        yield 'pg.concurrent-in-transaction: unsafe unknown + REINDEX CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['REINDEX INDEX CONCURRENTLY idx_u'], 1, null, true];
        yield 'pg.concurrent-in-transaction: unsafe transactional DETACH PARTITION CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE events DETACH PARTITION events_2025 CONCURRENTLY'], 1, true, false];
        yield 'pg.concurrent-in-transaction: safe REFRESH MATERIALIZED VIEW CONCURRENTLY inside transaction' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['REFRESH MATERIALIZED VIEW CONCURRENTLY mv_stats'], 0, true, false];
        yield 'pg.concurrent-in-transaction: safe false + CREATE CONCURRENTLY' => [ConcurrentInTransactionRule::class, Dialect::PostgreSQL, ['CREATE INDEX CONCURRENTLY idx_u ON users (email)'], 0, false, true];

        yield 'pg.blocking-constraint: unsafe ADD CHECK without NOT VALID' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_age CHECK (age > 0)'], 1];
        yield 'pg.blocking-constraint: unsafe ADD UNIQUE without USING INDEX' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT uq_email UNIQUE (email)'], 1];
        yield 'pg.blocking-constraint: unsafe ADD UNIQUE USING INDEX TABLESPACE' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT uq_email UNIQUE (email) USING INDEX TABLESPACE fast_ssd'], 1];
        yield 'pg.blocking-constraint: unsafe ADD PRIMARY KEY without USING INDEX' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT pk_users PRIMARY KEY (id)'], 1];
        yield 'pg.blocking-constraint: unsafe ADD EXCLUDE' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE bookings ADD CONSTRAINT ex_period EXCLUDE USING gist (period WITH &&)'], 1];
        yield 'pg.blocking-constraint: unsafe inline ADD COLUMN UNIQUE and CHECK' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN email TEXT UNIQUE, ADD COLUMN age INT CHECK (age > 0)'], 2];
        yield 'pg.blocking-constraint: safe ADD CHECK NOT VALID' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_age CHECK (age > 0) NOT VALID'], 0];
        yield 'pg.blocking-constraint: safe ADD UNIQUE USING INDEX' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT uq_email UNIQUE USING INDEX uq_users_email'], 0];
        yield 'pg.blocking-constraint: PRIMARY KEY USING INDEX requires nullability review' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT pk_users PRIMARY KEY USING INDEX pk_users_idx'], 1];
        yield 'pg.blocking-constraint: safe PRIMARY KEY USING INDEX on a new empty table' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['CREATE TABLE fresh (id INT NOT NULL)', 'CREATE UNIQUE INDEX fresh_id_idx ON fresh (id)', 'ALTER TABLE fresh ADD CONSTRAINT fresh_pk PRIMARY KEY USING INDEX fresh_id_idx'], 0];
        yield 'pg.blocking-constraint: populated new table does not exempt PRIMARY KEY USING INDEX' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['CREATE TABLE fresh (id INT)', 'INSERT INTO fresh (id) VALUES (1)', 'CREATE UNIQUE INDEX fresh_id_idx ON fresh (id)', 'ALTER TABLE fresh ADD CONSTRAINT fresh_pk PRIMARY KEY USING INDEX fresh_id_idx'], 1];
        yield 'pg.blocking-constraint: safe on brand-new empty table' => [BlockingConstraintRule::class, Dialect::PostgreSQL, ['CREATE TABLE fresh (id INT, email TEXT)', 'ALTER TABLE fresh ADD CONSTRAINT uq_email UNIQUE (email)'], 0];

        yield 'pg.add-column-table-rewrite: unsafe volatile DEFAULT gen_random_uuid' => [AddColumnTableRewriteRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN token UUID NOT NULL DEFAULT gen_random_uuid()'], 1];
        yield 'pg.add-column-table-rewrite: unsafe volatile DEFAULT clock_timestamp' => [AddColumnTableRewriteRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN seen_at TIMESTAMPTZ DEFAULT clock_timestamp()'], 1];
        yield 'pg.add-column-table-rewrite: unsafe GENERATED STORED' => [AddColumnTableRewriteRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN full_name TEXT GENERATED ALWAYS AS (first || last) STORED'], 1];
        yield 'pg.add-column-table-rewrite: unsafe BIGSERIAL and IDENTITY' => [AddColumnTableRewriteRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN seq BIGSERIAL NOT NULL', 'ALTER TABLE users ADD COLUMN ext_id INT GENERATED ALWAYS AS IDENTITY NOT NULL'], 2];
        yield 'pg.add-column-table-rewrite: safe constant and stable now() DEFAULT' => [AddColumnTableRewriteRule::class, Dialect::PostgreSQL, ["ALTER TABLE users ADD COLUMN status TEXT NOT NULL DEFAULT 'active'", 'ALTER TABLE users ADD COLUMN created_at TIMESTAMPTZ NOT NULL DEFAULT now()'], 0];
        yield 'pg.add-column-table-rewrite: safe PG 18 GENERATED VIRTUAL' => [AddColumnTableRewriteRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN total INT GENERATED ALWAYS AS (a + b) VIRTUAL'], 0];
        yield 'pg.add-column-table-rewrite: safe on brand-new empty table' => [AddColumnTableRewriteRule::class, Dialect::PostgreSQL, ['CREATE TABLE fresh (id INT)', 'ALTER TABLE fresh ADD COLUMN token UUID NOT NULL DEFAULT gen_random_uuid()'], 0];

        yield 'pg.blocking-table-maintenance: unsafe VACUUM FULL' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['VACUUM FULL users'], 1];
        yield 'pg.blocking-table-maintenance: unsafe plain VACUUM in transactional migration' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['VACUUM ANALYZE users'], 1, true, false];
        yield 'pg.blocking-table-maintenance: unsafe ATTACH PARTITION of existing child onto new parent' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['CREATE TABLE events_new (id BIGINT) PARTITION BY RANGE (id)', 'ALTER TABLE events_new ATTACH PARTITION existing_events FOR VALUES FROM (1) TO (1000)'], 1];
        yield 'pg.blocking-table-maintenance: safe DETACH PARTITION FINALIZE' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['ALTER TABLE events DETACH PARTITION events_2024 FINALIZE'], 0];
        yield 'pg.create-index-not-concurrent: ON ONLY requires proof of a partitioned parent' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE INDEX idx_parent ON ONLY events (created_at)'], 1];
        yield 'pg.create-index-not-concurrent: safe ON ONLY on a proven new partitioned parent' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE events (created_at DATE) PARTITION BY RANGE (created_at)', 'CREATE INDEX idx_parent ON ONLY events (created_at)'], 0];
        yield 'pg.create-index-not-concurrent: conditional parent creation cannot exempt ON ONLY' => [CreateIndexNotConcurrentRule::class, Dialect::PostgreSQL, ['CREATE TABLE events (created_at DATE) PARTITION BY RANGE (created_at)', 'CREATE INDEX idx_parent ON ONLY events (created_at)'], 1, true, false, [0]];
        yield 'pg.destructive-cascade: unsafe DROP SCHEMA CASCADE' => [DestructiveCascadeRule::class, Dialect::PostgreSQL, ['DROP SCHEMA legacy CASCADE'], 1];
        yield 'pg.validate-constraint-in-transaction: schema-qualified ADD + unqualified VALIDATE' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE public.orders ADD CONSTRAINT chk_amt CHECK (amount > 0) NOT VALID', 'ALTER TABLE orders VALIDATE CONSTRAINT chk_amt'], 1];
        yield 'pg.validate-constraint-in-transaction: unnamed ADD NOT VALID + VALIDATE' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD CHECK (amount > 0) NOT VALID', 'ALTER TABLE orders VALIDATE CONSTRAINT orders_amount_check'], 1];
        yield 'pg.blocking-table-maintenance: unsafe CLUSTER' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['CLUSTER users USING idx_users'], 1];
        yield 'pg.blocking-table-maintenance: unsafe REFRESH MATERIALIZED VIEW without CONCURRENTLY' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['REFRESH MATERIALIZED VIEW mv_stats'], 1];
        yield 'pg.blocking-table-maintenance: unsafe DETACH PARTITION without CONCURRENTLY' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['ALTER TABLE events DETACH PARTITION events_2025'], 1];
        yield 'pg.blocking-table-maintenance: unsafe ATTACH PARTITION of existing child' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['ALTER TABLE events ATTACH PARTITION events_2025 FOR VALUES FROM (1) TO (2)'], 1];
        yield 'pg.blocking-table-maintenance: safe VACUUM, REFRESH, DETACH and first ATTACH on new empty relations' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['VACUUM ANALYZE users', 'REFRESH MATERIALIZED VIEW CONCURRENTLY mv_stats', 'ALTER TABLE events DETACH PARTITION events_2025 CONCURRENTLY', 'CREATE TABLE fresh_events (id INT) PARTITION BY RANGE (id)', 'CREATE TABLE events_2026 (id INT)', 'ALTER TABLE fresh_events ATTACH PARTITION events_2026 FOR VALUES FROM (2) TO (3)'], 0, false, true];
        yield 'pg.blocking-table-maintenance: empty child does not prove existing DEFAULT partition safe' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['CREATE TABLE events_2026 (id INT)', 'ALTER TABLE events ATTACH PARTITION events_2026 FOR VALUES FROM (2) TO (3)'], 1];
        yield 'pg.blocking-table-maintenance: conditional parent creation cannot exempt ATTACH' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['CREATE TABLE events (id INT) PARTITION BY RANGE (id)', 'CREATE TABLE events_2026 (id INT)', 'ALTER TABLE events ATTACH PARTITION events_2026 FOR VALUES FROM (2) TO (3)'], 1, true, false, [0]];
        yield 'pg.blocking-table-maintenance: unknown execution prevents empty parent and child proof' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['CREATE TABLE events (id INT) PARTITION BY RANGE (id)', 'CREATE TABLE events_2026 (id INT)', 'ALTER TABLE events ATTACH PARTITION events_2026 FOR VALUES FROM (2) TO (3)'], 1, true, false, [], true];
        yield 'pg.blocking-table-maintenance: populated child is not exempt even with a new parent' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['CREATE TABLE events (id INT) PARTITION BY RANGE (id)', 'CREATE TABLE events_2026 (id INT)', 'INSERT INTO events_2026 (id) VALUES (2)', 'ALTER TABLE events ATTACH PARTITION events_2026 FOR VALUES FROM (2) TO (3)'], 1];
        yield 'pg.blocking-table-maintenance: later writes to a prior DEFAULT child prevent another ATTACH exemption' => [BlockingTableMaintenanceRule::class, Dialect::PostgreSQL, ['CREATE TABLE events (id INT) PARTITION BY RANGE (id)', 'CREATE TABLE events_default (id INT)', 'ALTER TABLE events ATTACH PARTITION events_default DEFAULT', 'INSERT INTO events_default (id) VALUES (1)', 'CREATE TABLE events_2026 (id INT)', 'ALTER TABLE events ATTACH PARTITION events_2026 FOR VALUES FROM (2) TO (3)'], 1];

        yield 'pg.destructive-cascade: unsafe DROP CONSTRAINT CASCADE' => [DestructiveCascadeRule::class, Dialect::PostgreSQL, ['ALTER TABLE users DROP CONSTRAINT fk_org CASCADE'], 1];
        yield 'pg.destructive-cascade: unsafe DROP INDEX CASCADE' => [DestructiveCascadeRule::class, Dialect::PostgreSQL, ['DROP INDEX idx_email CASCADE'], 1];
        yield 'pg.destructive-cascade: unsafe TRUNCATE CASCADE' => [DestructiveCascadeRule::class, Dialect::PostgreSQL, ['TRUNCATE TABLE orders CASCADE'], 1];
        yield 'pg.destructive-cascade: safe DROP CONSTRAINT RESTRICT and plain DROP INDEX' => [DestructiveCascadeRule::class, Dialect::PostgreSQL, ['ALTER TABLE users DROP CONSTRAINT fk_org RESTRICT', 'DROP INDEX CONCURRENTLY idx_email'], 0, false, true];

        yield 'pg.add-foreign-key-without-not-valid: unsafe ADD CONSTRAINT FK' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD CONSTRAINT fk_u FOREIGN KEY (user_id) REFERENCES users (id)'], 1];
        yield 'pg.add-foreign-key-without-not-valid: unsafe inline REFERENCES' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD COLUMN user_id INT REFERENCES users (id)'], 1];
        yield 'pg.add-foreign-key-without-not-valid: unsafe FK even on newly created child table' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['CREATE TABLE items (id INT, user_id INT)', 'ALTER TABLE items ADD FOREIGN KEY (user_id) REFERENCES users (id)'], 1];
        yield 'pg.add-foreign-key-without-not-valid: safe FK with NOT VALID + committed validation' => [AddForeignKeyWithoutNotValidRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD CONSTRAINT fk_u FOREIGN KEY (user_id) REFERENCES users (id) NOT VALID', 'ALTER TABLE orders VALIDATE CONSTRAINT fk_u'], 0, false, true];

        yield 'pg.validate-constraint-in-transaction: unsafe FK validation in same transaction' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ADD CONSTRAINT fk_u FOREIGN KEY (user_id) REFERENCES users (id) NOT VALID', 'ALTER TABLE orders VALIDATE CONSTRAINT fk_u'], 1];
        yield 'pg.validate-constraint-in-transaction: unsafe CHECK validation in same transaction' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_age CHECK (age > 0) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_age'], 1];
        yield 'pg.validate-constraint-in-transaction: unknown transaction mode is unsafe' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email'], 1, null, true];
        yield 'pg.validate-constraint-in-transaction: unknown SQL prevents autocommit proof' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email'], 1, false, true, [], true];
        yield 'pg.validate-constraint-in-transaction: conditional ADD may retain its lock' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email'], 1, true, false, [0]];
        yield 'pg.validate-constraint-in-transaction: unrelated DROP does not release the ADD lock' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'DROP TABLE staging', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email'], 1];
        yield 'pg.validate-constraint-in-transaction: unsafe multiple clauses in an autocommit statement' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID, VALIDATE CONSTRAINT chk_email'], 1, false, true];
        yield 'pg.validate-constraint-in-transaction: safe distinct autocommit statements' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email'], 0, false, true];
        yield 'pg.validate-constraint-in-transaction: existing constraint has no preceding ADD' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users VALIDATE CONSTRAINT chk_email'], 0];
        yield 'pg.validate-constraint-in-transaction: same name on another table is distinct' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE contacts VALIDATE CONSTRAINT chk_email'], 0];
        yield 'pg.validate-constraint-in-transaction: different constraint on same table is distinct' => [ValidateConstraintInTransactionRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT "CheckEmail" CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT checkemail'], 0];

        yield 'pg.add-not-null-without-default: unsafe ADD COLUMN NOT NULL' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN status VARCHAR(32) NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: unsafe SET NOT NULL without prior CHECK' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: safe ADD COLUMN NOT NULL DEFAULT' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ["ALTER TABLE users ADD COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active'"], 0];
        yield 'pg.add-not-null-without-default: safe ADD COLUMN SERIAL / IDENTITY' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN seq BIGSERIAL NOT NULL', 'ALTER TABLE users ADD COLUMN ext_id INT GENERATED ALWAYS AS IDENTITY NOT NULL'], 0];
        yield 'pg.add-not-null-without-default: safe SET NOT NULL after committed CHECK validation' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 0, false, true];
        yield 'pg.add-not-null-without-default: unsafe unvalidated CHECK' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: unsafe dropped CHECK' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email', 'ALTER TABLE users DROP CONSTRAINT chk_email', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: unsafe CHECK dropped later in same command' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL, DROP CONSTRAINT chk_email'], 1];
        yield 'pg.add-not-null-without-default: validation in same command scans under SET NOT NULL lock' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email, ALTER COLUMN email SET NOT NULL'], 1, false, true];
        yield 'pg.add-not-null-without-default: unsafe conditional validation' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1, true, false, [1]];
        yield 'pg.add-not-null-without-default: unsafe conditional CHECK removal' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users DROP CONSTRAINT chk_email', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1, true, false, [1]];
        yield 'pg.add-not-null-without-default: CHECK on quoted different column cannot prove NOT NULL' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK ("Email" IS NOT NULL)', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: safe validated CHECK with matching quoted names' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE "Users" ADD CONSTRAINT "CheckEmail" CHECK ("Email" IS NOT NULL) NOT VALID', 'ALTER TABLE "Users" VALIDATE CONSTRAINT "CheckEmail"', 'ALTER TABLE "Users" ALTER COLUMN "Email" SET NOT NULL'], 0, false, true];
        yield 'pg.add-not-null-without-default: unknown SQL prevents CHECK proof' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL)', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1, true, false, [], true];
        yield 'pg.add-not-null-without-default: safe on newly created table' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['CREATE TABLE new_t (id INT)', 'ALTER TABLE new_t ADD COLUMN code TEXT NOT NULL'], 0];
        yield 'pg.add-not-null-without-default: seed INSERT removes empty-table proof' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['CREATE TABLE new_t (id INT)', 'INSERT INTO new_t (id) VALUES (1)', 'ALTER TABLE new_t ADD COLUMN code TEXT NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: seed INSERT removes empty-table proof for SET NOT NULL too' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['CREATE TABLE new_t (id INT, email TEXT)', 'INSERT INTO new_t (id, email) VALUES (1, NULL)', 'ALTER TABLE new_t ALTER COLUMN email SET NOT NULL'], 1];
        yield 'pg.add-not-null-without-default: NO INHERIT CHECK cannot exempt SET NOT NULL' => [PostgresAddNotNullWithoutDefaultRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NO INHERIT NOT VALID', 'ALTER TABLE users VALIDATE CONSTRAINT chk_email', 'ALTER TABLE users ALTER COLUMN email SET NOT NULL'], 1, false, true];

        yield 'pg.alter-column-type: unsafe ALTER COLUMN TYPE' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ALTER COLUMN amount TYPE NUMERIC(14, 2)'], 1];
        yield 'pg.alter-column-type: unsafe SET DATA TYPE' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ALTER amount SET DATA TYPE BIGINT'], 1];
        yield 'pg.alter-column-type: safe SET DEFAULT' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['ALTER TABLE orders ALTER COLUMN amount SET DEFAULT 0'], 0];
        yield 'pg.alter-column-type: safe on newly created table' => [AlterColumnTypeRule::class, Dialect::PostgreSQL, ['CREATE TABLE fresh (x INT)', 'ALTER TABLE fresh ALTER COLUMN x TYPE BIGINT'], 0];

        yield 'pg.missing-lock-timeout: unsafe DDL without lock_timeout' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN bio TEXT'], 1];
        yield 'pg.missing-lock-timeout: unsafe lock_timeout set to 0' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '0'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 1];
        yield 'pg.missing-lock-timeout: unsafe lock_timeout set AFTER DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ['ALTER TABLE users ADD COLUMN bio TEXT', "SET lock_timeout = '2s'"], 1];
        yield 'pg.missing-lock-timeout: safe SET lock_timeout before DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 0];
        yield 'pg.missing-lock-timeout: safe SET LOCAL lock_timeout before DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET LOCAL lock_timeout = '2s'", 'CREATE TABLE foo (id INT)'], 0];
        yield 'pg.missing-lock-timeout: RESET lock_timeout invalidates earlier SET' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'RESET lock_timeout', 'ALTER TABLE users ADD COLUMN bio TEXT'], 1];
        yield 'pg.missing-lock-timeout: RESET ALL invalidates earlier SET' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'RESET ALL', 'ALTER TABLE users ADD COLUMN bio TEXT'], 1];
        yield 'pg.missing-lock-timeout: resetting after first DDL leaves later DDL unprotected' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT', 'SET lock_timeout = 0', 'ALTER TABLE users ADD COLUMN nickname TEXT'], 1];
        yield 'pg.missing-lock-timeout: SET LOCAL outside transaction is ineffective' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET LOCAL lock_timeout = '2s'", 'CREATE INDEX CONCURRENTLY idx_u ON users (email)'], 1, false, true];
        yield 'pg.missing-lock-timeout: SET LOCAL with unknown transaction is unproven' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET LOCAL lock_timeout = '2s'", 'CREATE TABLE foo (id INT)'], 1, null, true];
        yield 'pg.missing-lock-timeout: conditional positive setting is unproven' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 1, true, false, [0]];
        yield 'pg.missing-lock-timeout: conditional reset invalidates earlier SET' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'RESET lock_timeout', 'ALTER TABLE users ADD COLUMN bio TEXT'], 1, true, false, [1]];
        yield 'pg.missing-lock-timeout: unknown SQL prevents effective timeout proof' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 1, true, false, [], true];
        yield 'pg.missing-lock-timeout: unknown execution after DDL does not revoke earlier protection' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET SESSION lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 0, true, false, [], true, [2]];
        yield 'pg.missing-lock-timeout: explicit SESSION setting restores protection after unknown execution' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET SESSION lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 0, true, false, [], true, [0]];
        yield 'pg.missing-lock-timeout: unknown execution between SET and DDL invalidates protection' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET SESSION lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 1, true, false, [], true, [1]];
        yield 'pg.missing-lock-timeout: LOCAL cannot restore protection after an unknown transaction change' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET LOCAL lock_timeout = '2s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 1, true, false, [], true, [0]];
        yield 'pg.missing-lock-timeout: later SESSION setting restores protection' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET SESSION lock_timeout = '2s'", "SET SESSION lock_timeout = '3s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 0, true, false, [], true, [1]];
        yield 'pg.missing-lock-timeout: unrelated SET preserves protection' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", "SET statement_timeout = '30s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 0];
        yield 'pg.missing-lock-timeout: renewed SET restores protection after reset' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET lock_timeout = '2s'", 'RESET lock_timeout', "SET SESSION lock_timeout = '3s'", 'ALTER TABLE users ADD COLUMN bio TEXT'], 0];
        yield 'pg.missing-lock-timeout: ignored LOCAL reset leaves session protection active' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ["SET SESSION lock_timeout = '2s'", 'SET LOCAL lock_timeout = 0', 'CREATE INDEX CONCURRENTLY idx_u ON users (email)'], 0, false, true];
        yield 'pg.missing-lock-timeout: safe DML-only migration without DDL' => [MissingLockTimeoutRule::class, Dialect::PostgreSQL, ['UPDATE users SET active = true WHERE id = 1'], 0];
    }

    /**
     * @return iterable<string, array{class-string<RuleInterface>, Dialect, list<string>, int}>
     */
    public static function provideCoverageRegressionCases(): iterable
    {
        yield 'mysql.blocking-alter: COPY blocks writes' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=COPY, LOCK=DEFAULT'], 1];
        yield 'mysql.blocking-alter: EXCLUSIVE blocks reads and writes' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=INPLACE, LOCK=EXCLUSIVE'], 1];
        yield 'mysql.blocking-alter: SHARED blocks writes' => [BlockingAlterRule::class, Dialect::MariaDB, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=INPLACE, LOCK=SHARED'], 1];
        yield 'mysql.blocking-alter: conditional COPY and EXCLUSIVE in versioned comment' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN x INT, /*!80000 ALGORITHM=COPY, LOCK=EXCLUSIVE */'], 1];
        yield 'mysql.blocking-alter: MySQL INSTANT with LOCK=NONE fails at runtime' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=INSTANT, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: MySQL ADD FOREIGN KEY requires COPY under default checks' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE orders ADD CONSTRAINT fk_org FOREIGN KEY (org_id) REFERENCES orgs(id), ALGORITHM=INPLACE, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: MariaDB ADD FOREIGN KEY with ALGORITHM=NOCOPY fails under default checks' => [BlockingAlterRule::class, Dialect::MariaDB, ['ALTER TABLE orders ADD CONSTRAINT fk_org FOREIGN KEY (org_id) REFERENCES orgs(id), ALGORITHM=NOCOPY, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: MariaDB ADD FOREIGN KEY with COPY LOCK=NONE stays version-dependent' => [BlockingAlterRule::class, Dialect::MariaDB, ['ALTER TABLE orders ADD CONSTRAINT fk_org FOREIGN KEY (org_id) REFERENCES orgs(id), ALGORITHM=COPY, LOCK=NONE'], 0];
        yield 'mysql.blocking-alter: MySQL FULLTEXT and SPATIAL index creation' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE FULLTEXT INDEX ft_bio ON users (bio)', 'CREATE SPATIAL INDEX sp_loc ON places (loc)'], 2];
        yield 'mysql.blocking-alter: MySQL ADD SPATIAL/FULLTEXT without optional INDEX keyword' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE places ADD SPATIAL sp_loc (loc), ALGORITHM=INPLACE, LOCK=NONE', 'ALTER TABLE posts ADD FULLTEXT ft_body (body), ALGORITHM=INPLACE, LOCK=NONE'], 2];
        yield 'mysql.blocking-alter: MySQL ADD COLUMN GENERATED STORED requires COPY' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN full_name VARCHAR(255) GENERATED ALWAYS AS (CONCAT(a, b)) STORED, ALGORITHM=INPLACE, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: MySQL ADD PRIMARY KEY rebuilds clustered index' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD PRIMARY KEY (id), ALGORITHM=INPLACE, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: MariaDB COPY without LOCK=NONE blocks writes' => [BlockingAlterRule::class, Dialect::MariaDB, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=COPY, LOCK=DEFAULT'], 1];
        yield 'mysql.blocking-alter: online INPLACE' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=INPLACE, LOCK=NONE'], 0];
        yield 'mysql.blocking-alter: instant operation' => [BlockingAlterRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=INSTANT'], 0];
        yield 'mysql.blocking-alter: MariaDB COPY NONE depends on version' => [BlockingAlterRule::class, Dialect::MariaDB, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=COPY, LOCK=NONE'], 0];
        yield 'mysql.blocking-alter: genuinely new table' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE scratch_table (id INT)', 'ALTER TABLE scratch_table ADD COLUMN bio TEXT, ALGORITHM=COPY, LOCK=EXCLUSIVE'], 0];
        yield 'mysql.blocking-alter: IF NOT EXISTS does not prove a new table' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE IF NOT EXISTS users (id INT)', 'ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=COPY, LOCK=EXCLUSIVE'], 1];

        yield 'mysql.table-rebuild-option: unsafe CONVERT TO CHARACTER SET' => [TableRebuildOptionRule::class, Dialect::MySQL, ['ALTER TABLE users CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'], 1];
        yield 'mysql.table-rebuild-option: unsafe ENGINE and ROW_FORMAT and FORCE' => [TableRebuildOptionRule::class, Dialect::MariaDB, ['ALTER TABLE users ENGINE=InnoDB', 'ALTER TABLE users ROW_FORMAT=DYNAMIC', 'ALTER TABLE users FORCE'], 3];
        yield 'mysql.table-rebuild-option: safe COMMENT and DEFAULT CHARACTER SET without CONVERT' => [TableRebuildOptionRule::class, Dialect::MySQL, ["ALTER TABLE users COMMENT = 'ok'", 'ALTER TABLE users DEFAULT CHARACTER SET utf8mb4'], 0];
        yield 'mysql.table-rebuild-option: safe on newly created table' => [TableRebuildOptionRule::class, Dialect::MySQL, ['CREATE TABLE fresh (id INT)', 'ALTER TABLE fresh ENGINE=InnoDB'], 0];

        yield 'mysql.destructive-partition: unsafe DROP and TRUNCATE PARTITION' => [DestructivePartitionRule::class, Dialect::MySQL, ['ALTER TABLE events DROP PARTITION p2024', 'ALTER TABLE events TRUNCATE PARTITION p2025'], 2];
        yield 'mysql.destructive-partition: safe on newly created table' => [DestructivePartitionRule::class, Dialect::MariaDB, ['CREATE TABLE fresh (id INT)', 'ALTER TABLE fresh DROP PARTITION p0'], 0];

        yield 'mysql.alter-missing-algorithm-lock: ALGORITHM=DEFAULT and LOCK=DEFAULT do not protect' => [AlterMissingAlgorithmLockRule::class, Dialect::MySQL, ['ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=DEFAULT, LOCK=DEFAULT'], 1];
        yield 'mysql.alter-missing-algorithm-lock: column named algorithm/lock does not satisfy clause' => [AlterMissingAlgorithmLockRule::class, Dialect::MySQL, ['ALTER TABLE jobs ADD COLUMN algorithm VARCHAR(50), ADD COLUMN lock INT'], 1];
        yield 'mysql.add-unique-index: seeded new table is not exempt' => [AddUniqueIndexRule::class, Dialect::MySQL, ['CREATE TABLE seeded (id INT, email VARCHAR(255))', 'INSERT INTO seeded (id, email) VALUES (1, "a@b.c")', 'CREATE UNIQUE INDEX uq_email ON seeded (email)'], 1];
        yield 'mysql.add-not-null-without-default: seeded new table is not empty' => [MysqlAddNotNullWithoutDefaultRule::class, Dialect::MySQL, ['CREATE TABLE seeded (id INT)', 'INSERT INTO seeded (id) VALUES (1)', 'ALTER TABLE seeded ADD COLUMN required_name VARCHAR(32) NOT NULL'], 1];
        yield 'generic.unbounded-dml: writable CTE' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['WITH removed AS (DELETE FROM users RETURNING id) SELECT count(*) FROM removed'], 1];
        yield 'generic.unbounded-dml: bounded writable CTE' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['WITH removed AS (DELETE FROM users WHERE id = 42 RETURNING id) SELECT count(*) FROM removed'], 0];
        yield 'generic.unbounded-dml: plain INSERT is not UPDATE or DELETE' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['INSERT INTO users (id) VALUES (42)'], 0];
        yield 'generic.unbounded-dml: DELETE LIMIT without WHERE' => [UnboundedDmlRule::class, Dialect::MySQL, ['DELETE FROM sessions ORDER BY id LIMIT 1000'], 0];
        yield 'generic.unbounded-dml: tautological WHERE does not change LIMIT' => [UnboundedDmlRule::class, Dialect::MySQL, ['DELETE FROM sessions WHERE TRUE ORDER BY id LIMIT 1000'], 0];
        yield 'generic.unbounded-dml: MariaDB UPDATE LIMIT' => [UnboundedDmlRule::class, Dialect::MariaDB, ['UPDATE users SET active = 0 LIMIT 1000'], 0];
        yield 'generic.unbounded-dml: subquery LIMIT does not bound UPDATE' => [UnboundedDmlRule::class, Dialect::MySQL, ['UPDATE users SET score = (SELECT score FROM scores LIMIT 1)'], 1];
        yield 'generic.unbounded-dml: unsupported multi-table LIMIT is not an exemption' => [UnboundedDmlRule::class, Dialect::MySQL, ['DELETE u FROM users u JOIN tenants t ON t.id = u.tenant_id LIMIT 10'], 1];
        yield 'generic.unbounded-dml: exact integers are unequal' => [UnboundedDmlRule::class, Dialect::MySQL, ['DELETE FROM users WHERE 9007199254740992 <> 9007199254740993'], 1];
        yield 'generic.unbounded-dml: exact integer equality is false' => [UnboundedDmlRule::class, Dialect::MySQL, ['DELETE FROM users WHERE 9007199254740992 = 9007199254740993'], 0];
        yield 'generic.unbounded-dml: exact decimal comparison' => [UnboundedDmlRule::class, Dialect::PostgreSQL, ['DELETE FROM users WHERE 1.00000000000000001 > 1.00000000000000000'], 1];
        yield 'generic.unbounded-dml: unknown collation is not a proof' => [UnboundedDmlRule::class, Dialect::MySQL, ["DELETE FROM users WHERE 'a' <> 'A'"], 0];

        yield 'mysql.blocking-alter: new table INSTANT NONE is still incompatible' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN email VARCHAR(100), ALGORITHM=INSTANT, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: new table conditional INSTANT NONE is still incompatible' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN email VARCHAR(100), /*!80000 ALGORITHM=INSTANT, LOCK=NONE */'], 1];
        yield 'mysql.blocking-alter: new table INSTANT without LOCK works' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN email VARCHAR(100), ALGORITHM=INSTANT'], 0];
        yield 'mysql.blocking-alter: new table COPY NONE is incompatible' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN email VARCHAR(100), ALGORITHM=COPY, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: empty FK still rejects INPLACE with checks enabled' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT, parent_id INT)', 'ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=INPLACE, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: empty MariaDB FK still rejects NOCOPY with checks enabled' => [BlockingAlterRule::class, Dialect::MariaDB, ['CREATE TABLE child (id INT, parent_id INT)', 'ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=NOCOPY, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: empty FK permits COPY SHARED' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT, parent_id INT)', 'ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=COPY, LOCK=SHARED'], 0];
        yield 'mysql.blocking-alter: empty MariaDB FK permits version-dependent COPY NONE' => [BlockingAlterRule::class, Dialect::MariaDB, ['CREATE TABLE child (id INT, parent_id INT)', 'ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=COPY, LOCK=NONE'], 0];
        yield 'mysql.blocking-alter: new stored generated column still rejects INPLACE' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN plus_one INT GENERATED ALWAYS AS (id + 1) STORED, ALGORITHM=INPLACE, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: new stored generated column permits COPY' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN plus_one INT GENERATED ALWAYS AS (id + 1) STORED, ALGORITHM=COPY, LOCK=EXCLUSIVE'], 0];
        yield 'mysql.blocking-alter: new FULLTEXT still rejects LOCK NONE' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT, bio TEXT)', 'ALTER TABLE child ADD FULLTEXT INDEX ft_bio (bio), ALGORITHM=INPLACE, LOCK=NONE'], 1];
        yield 'mysql.blocking-alter: new SPATIAL permits LOCK SHARED' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT, location POINT NOT NULL)', 'ALTER TABLE child ADD SPATIAL INDEX sp_location (location), ALGORITHM=INPLACE, LOCK=SHARED'], 0];
        yield 'mysql.blocking-alter: new primary key still rejects INSTANT' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT NOT NULL)', 'ALTER TABLE child ADD PRIMARY KEY (id), ALGORITHM=INSTANT'], 1];
        yield 'mysql.blocking-alter: empty primary key permits INPLACE' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT NOT NULL)', 'ALTER TABLE child ADD PRIMARY KEY (id), ALGORITHM=INPLACE, LOCK=NONE'], 0];
        yield 'mysql.blocking-alter: seeded primary key needs validation' => [BlockingAlterRule::class, Dialect::MySQL, ['CREATE TABLE child (id INT)', 'INSERT INTO child (id) VALUES (1), (1)', 'ALTER TABLE child ADD PRIMARY KEY (id), ALGORITHM=INPLACE, LOCK=NONE'], 1];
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
