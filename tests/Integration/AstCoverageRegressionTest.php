<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AstCoverageRegressionTest extends TestCase
{
    /**
     * @param list<string> $expectedRuleIds
     */
    #[DataProvider('migrationExecutionCases')]
    public function testRealCliAccountsForExecutionAndPreservesKnownFindings(string $fixture, int $exitCode, array $expectedRuleIds): void
    {
        $root = \dirname(__DIR__, 2);
        $process = proc_open(
            [\PHP_BINARY, $root.'/bin/doctrine-safe-migrations', 'check',
                __DIR__.'/../Fixture/Migrations/V021Ast/'.$fixture,
                '--dialect=postgresql', '--no-config', '--no-baseline',
                '--format=json', '--fail-level=warning', '--fail-on-unanalyzed'],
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
        self::assertJson($stdout);
        self::assertStringContainsString('"analyzedMigrations": 1', $stdout);
        self::assertStringContainsString('"parseErrors": []', $stdout);
        foreach ($expectedRuleIds as $ruleId) {
            self::assertStringContainsString('"ruleId": "'.$ruleId.'"', $stdout);
        }
        if ([] === $expectedRuleIds) {
            self::assertStringContainsString('"findings": []', $stdout);
        }
    }

    /**
     * @return iterable<string, array{string, int, list<string>}>
     */
    public static function migrationExecutionCases(): iterable
    {
        yield 'fetch methods with static destructive sibling' => ['Version20261202010001FetchWrites.php', 2, ['analysis.unanalyzed-sql', 'generic.drop-table']];
        yield 'aliases persist on the migration object' => ['Version20261202010002LifecycleAliases.php', 2, ['analysis.unanalyzed-sql']];
        yield 'schema mutation through foreach' => ['Version20261202010003SchemaCollections.php', 2, ['analysis.unanalyzed-sql']];
        yield 'unresolved ancestry keeps local hazards' => ['Version20261202010004ExternalParent.php', 2, ['analysis.unanalyzed-sql', 'generic.drop-table']];
        yield 'abstract base does not hide concrete migration' => ['Version20261202010005LocalParent.php', 2, ['analysis.unanalyzed-sql', 'generic.drop-table']];
        yield 'literal queries and schema reads stay clean' => ['Version20261202010006LiteralAndSchemaReads.php', 0, []];
    }
}
