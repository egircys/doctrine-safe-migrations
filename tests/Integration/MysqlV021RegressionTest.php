<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Integration;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MysqlV021RegressionTest extends TestCase
{
    /**
     * @param list<string> $sql
     */
    #[DataProvider('provideStrictCliRegressions')]
    public function testStrictCliReportsCompatibilityAndBoundednessAccurately(Dialect $dialect, array $sql, int $exitCode, ?string $ruleId): void
    {
        $directory = sys_get_temp_dir().'/dsm_mysql_v021_'.bin2hex(random_bytes(6));
        mkdir($directory, 0o775, true);
        $file = $directory.'/VersionProbe.php';
        $body = implode("\n", array_map(static fn (string $statement): string => '$this->addSql('.var_export($statement, true).');', $sql));
        file_put_contents($file, "<?php\ndeclare(strict_types=1);\n"
            ."use Doctrine\\Migrations\\AbstractMigration;\n"
            ."final class VersionProbe extends AbstractMigration {\n"
            ."public function up(\$schema): void {\n".$body."\n}\n}\n");

        try {
            $root = \dirname(__DIR__, 2);
            $process = proc_open(
                [\PHP_BINARY, $root.'/bin/doctrine-safe-migrations', 'check', $file, '--dialect='.$dialect->value,
                    '--no-config', '--no-baseline', '--format=json', '--fail-level=warning', '--fail-on-unanalyzed'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $root,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            self::assertSame($exitCode, proc_close($process), $stdout.$stderr);
            self::assertSame('', $stderr);
            self::assertStringContainsString('"analyzedMigrations": 1', $stdout);
            if (null === $ruleId) {
                self::assertStringContainsString('"totalFindings": 0', $stdout);
            } else {
                self::assertStringContainsString('"ruleId": "'.$ruleId.'"', $stdout);
            }
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    /**
     * @return iterable<string, array{Dialect, list<string>, int, string|null}>
     */
    public static function provideStrictCliRegressions(): iterable
    {
        yield 'new table invalid instant lock' => [Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN email VARCHAR(100), ALGORITHM=INSTANT, LOCK=NONE'], 1, 'mysql.blocking-alter'];
        yield 'new table valid instant options' => [Dialect::MySQL, ['CREATE TABLE child (id INT)', 'ALTER TABLE child ADD COLUMN email VARCHAR(100), ALGORITHM=INSTANT'], 0, null];
        yield 'new empty foreign key with incompatible algorithm' => [Dialect::MySQL, ['CREATE TABLE child (id INT, parent_id INT)', 'ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=INPLACE, LOCK=NONE'], 1, 'mysql.blocking-alter'];
        yield 'MariaDB new empty foreign key with incompatible algorithm' => [Dialect::MariaDB, ['CREATE TABLE child (id INT, parent_id INT)', 'ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=NOCOPY, LOCK=NONE'], 1, 'mysql.blocking-alter'];
        yield 'bounded cleanup without WHERE' => [Dialect::MySQL, ['DELETE FROM users ORDER BY id LIMIT 1000'], 0, null];
        yield 'bounded cleanup with tautology' => [Dialect::MySQL, ['DELETE FROM users WHERE TRUE ORDER BY id LIMIT 1000'], 0, null];
        yield 'qualified limit column does not hide DELETE bound' => [Dialect::MySQL, ['DELETE FROM users WHERE users.limit = 5 LIMIT 1000'], 0, null];
        yield 'qualified limit column does not hide UPDATE bound' => [Dialect::MySQL, ['UPDATE users SET users.limit = 0 LIMIT 1000'], 0, null];
        yield 'qualified limit column alone is not a clause' => [Dialect::MySQL, ['DELETE FROM users WHERE users.limit = 5'], 0, null];
        yield 'qualified limit column alone does not bound UPDATE' => [Dialect::MySQL, ['UPDATE users SET users.limit = 0'], 1, 'generic.unbounded-dml'];
        yield 'unsafe cleanup control' => [Dialect::MySQL, ['DELETE FROM users'], 1, 'generic.unbounded-dml'];
        yield 'exact integers are not equal' => [Dialect::MySQL, ['DELETE FROM users WHERE 9007199254740992 <> 9007199254740993'], 1, 'generic.unbounded-dml'];
        yield 'false exact integer equality is not unbounded' => [Dialect::MySQL, ['DELETE FROM users WHERE 9007199254740992 = 9007199254740993'], 0, null];
        yield 'unsupported multi-table limit cannot hide incomplete analysis' => [Dialect::MySQL, ['DELETE u FROM users u JOIN tenants t ON t.id = u.tenant_id WHERE TRUE LIMIT 1000'], 2, 'analysis.unanalyzed-sql'];
        yield 'invalid negative limit' => [Dialect::MySQL, ['DELETE FROM users LIMIT -1'], 2, 'analysis.unanalyzed-sql'];
    }
}
