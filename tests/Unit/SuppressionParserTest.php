<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Factory\ApplicationFactory;
use PHPUnit\Framework\TestCase;

final class SuppressionParserTest extends TestCase
{
    public function testParsesValidSuppressionsAndRejectsBareOrUnknownSuppressions(): void
    {
        $source = <<<'PHP'
            <?php
            final class TestMig
            {
                public function up(): void
                {
                    $this->addSql('DROP TABLE a'); // safe-migrations:ignore generic.drop-table -- Audited drop
                    // safe-migrations:ignore-next-line generic.drop-column, pg.alter-column-type -- Two rules on one line
                    $this->addSql('ALTER TABLE t DROP COLUMN c');
                    // safe-migrations:ignore generic.truncate-table
                    $this->addSql('TRUNCATE TABLE b');
                    // safe-migrations:ignore-next-line generic.drop-table --
                    $this->addSql('DROP TABLE c');
                    // safe-migrations:ignore pg.typo-rule -- Typo
                    $this->addSql('SELECT 1');
                    // String literal containing directive must NOT be parsed as a comment:
                    $this->addSql("SELECT '// safe-migrations:ignore generic.drop-table'");
                }
            }
            PHP;

        $parser = ApplicationFactory::createSuppressionParser();
        $result = $parser->parse($source, ApplicationFactory::createRuleRegistry()->suppressibleRuleIds());

        self::assertCount(2, $result['suppressions']);
        self::assertSame(6, $result['suppressions'][0]->targetLine);
        self::assertSame(['generic.drop-table'], $result['suppressions'][0]->ruleIds);
        self::assertSame('Audited drop', $result['suppressions'][0]->reason);

        self::assertSame(8, $result['suppressions'][1]->targetLine);
        self::assertSame(['generic.drop-column', 'pg.alter-column-type'], $result['suppressions'][1]->ruleIds);

        self::assertCount(3, $result['invalid']);
        self::assertSame(9, $result['invalid'][0]->line);
        self::assertSame(11, $result['invalid'][1]->line);
        self::assertSame(13, $result['invalid'][2]->line);
    }

    public function testHandlesEmptyPayloadMissingRuleIdBlockAndEofComments(): void
    {
        $source = <<<'PHP'
            <?php
            final class TestEdge
            {
                public function up(): void
                {
                    // safe-migrations:ignore
                    $this->addSql('SELECT 1');
                    // safe-migrations:ignore -- missing rule id
                    $this->addSql('SELECT 2');
                    /* safe-migrations:ignore-next-line generic.drop-table -- Block comment */
                    $this->addSql('DROP TABLE x');
                }
            }
            // safe-migrations:ignore-next-line generic.drop-table -- At EOF
            PHP;

        $parser = ApplicationFactory::createSuppressionParser();
        $result = $parser->parse($source, ApplicationFactory::createRuleRegistry()->suppressibleRuleIds());

        self::assertCount(2, $result['suppressions']);
        self::assertSame(11, $result['suppressions'][0]->targetLine);
        self::assertSame(15, $result['suppressions'][1]->targetLine);

        self::assertCount(2, $result['invalid']);
        self::assertSame(6, $result['invalid'][0]->line);
        self::assertSame(8, $result['invalid'][1]->line);
    }

    public function testParsesFileWideSuppressionsAndEnforcesMandatoryReasonAndKnownRules(): void
    {
        $source = <<<'PHP'
            <?php
            // safe-migrations:ignore-file pg.alter-column-type, pg.create-index-not-concurrent -- Audited reference-table maintenance window
            // safe-migrations:ignore-file generic.drop-table
            // safe-migrations:ignore-file pg.nonexistent-rule -- Typo
            final class TestFileWide
            {
                public function up(): void
                {
                    $this->addSql('ALTER TABLE ref_a ALTER code TYPE VARCHAR(10)');
                    $this->addSql('CREATE INDEX idx_ref_a ON ref_a (code)');
                    $this->addSql('DROP TABLE still_flagged');
                }
            }
            PHP;

        $parser = ApplicationFactory::createSuppressionParser();
        $result = $parser->parse($source, ApplicationFactory::createRuleRegistry()->suppressibleRuleIds());

        self::assertCount(1, $result['suppressions']);
        self::assertTrue($result['suppressions'][0]->fileWide);
        self::assertSame(['pg.alter-column-type', 'pg.create-index-not-concurrent'], $result['suppressions'][0]->ruleIds);
        self::assertSame('Audited reference-table maintenance window', $result['suppressions'][0]->reason);
        self::assertTrue($result['suppressions'][0]->matches('pg.alter-column-type', [999]));
        self::assertFalse($result['suppressions'][0]->matches('generic.drop-table', [2]));

        self::assertCount(2, $result['invalid']);
        self::assertSame(3, $result['invalid'][0]->line);
        self::assertSame(4, $result['invalid'][1]->line);
    }
}
