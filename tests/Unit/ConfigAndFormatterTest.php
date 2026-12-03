<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Unit;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Exception\InvalidInputException;
use Egircys\DoctrineSafeMigrations\Formatter\CompactTextFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\GithubFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\JsonFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\SarifFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\SummaryTextFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\TextFormatter;
use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;
use Egircys\DoctrineSafeMigrations\Result\ParseError;
use Egircys\DoctrineSafeMigrations\Result\RuleMetadata;
use Egircys\DoctrineSafeMigrations\Result\Violation;
use Egircys\DoctrineSafeMigrations\Rule\DiagnosticRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigAndFormatterTest extends TestCase
{
    #[DataProvider('provideDialectInputs')]
    public function testDialectFromInput(string $input, Dialect $expected): void
    {
        self::assertSame($expected, Dialect::fromInput($input));
    }

    /**
     * @return iterable<string, array{string, Dialect}>
     */
    public static function provideDialectInputs(): iterable
    {
        yield 'postgresql' => ['postgresql', Dialect::PostgreSQL];
        yield 'postgres' => ['postgres', Dialect::PostgreSQL];
        yield 'pgsql' => ['pgsql', Dialect::PostgreSQL];
        yield 'pg uppercase' => [' PG ', Dialect::PostgreSQL];
        yield 'mysql' => ['mysql', Dialect::MySQL];
        yield 'mariadb' => ['mariadb', Dialect::MariaDB];
    }

    public function testInvalidDialectThrows(): void
    {
        $this->expectException(InvalidInputException::class);
        Dialect::fromInput('sqlite');
    }

    public function testSeverityComparisonsAndMappings(): void
    {
        self::assertSame(Severity::Critical, Severity::fromInput('CRITICAL'));
        self::assertSame(Severity::High, Severity::fromInput('high'));
        self::assertSame(Severity::Warning, Severity::fromInput('warning'));

        self::assertTrue(Severity::Critical->meetsOrExceeds(Severity::High));
        self::assertTrue(Severity::High->meetsOrExceeds(Severity::High));
        self::assertFalse(Severity::Warning->meetsOrExceeds(Severity::High));
        self::assertTrue(Severity::Warning->meetsOrExceeds(Severity::Warning));

        self::assertSame('error', Severity::Critical->sarifLevel());
        self::assertSame('error', Severity::High->sarifLevel());
        self::assertSame('warning', Severity::Warning->sarifLevel());

        self::assertSame('error', Severity::Critical->githubCommand());
        self::assertSame('warning', Severity::Warning->githubCommand());

        $this->expectException(InvalidInputException::class);
        Severity::fromInput('info');
    }

    public function testFormattersHandleParseErrorsUnanalyzedPromotionAndEscaping(): void
    {
        $unanalyzedViolation = new Violation(
            ruleId: DiagnosticRules::UNANALYZED_SQL,
            severity: Severity::Warning,
            filePath: 'migrations/Version1.php',
            line: 14,
            method: 'up',
            sql: '$sql',
            message: 'Dynamic SQL: 100% unanalyzed',
            recipe: "Line 1\nLine 2",
            fingerprint: 'abc123',
            isUnanalyzed: true,
        );

        $report = new AnalysisReport(
            dialect: Dialect::PostgreSQL,
            version: '0.1.0',
            failLevel: Severity::High,
            failOnUnanalyzed: true,
            scannedFiles: 2,
            analyzedMigrations: 1,
            violations: [$unanalyzedViolation],
            suppressedViolations: [],
            baselinedViolations: [],
            parseErrors: [new ParseError('migrations/Broken.php', 'Syntax error on line 5')],
            rules: [
                new RuleMetadata(
                    id: DiagnosticRules::UNANALYZED_SQL,
                    title: 'Unanalyzable SQL',
                    description: 'Dynamic SQL cannot be statically analyzed.',
                    defaultSeverity: Severity::Warning,
                ),
            ],
        );

        $textFormatter = new TextFormatter();
        self::assertTrue($textFormatter->supports('text'));
        self::assertFalse($textFormatter->supports('json'));
        $text = $textFormatter->format($report);
        self::assertStringContainsString('[PARSE ERROR] migrations/Broken.php', $text);
        self::assertStringContainsString('[UNANALYZED/ERROR] migrations/Version1.php:14', $text);
        self::assertStringContainsString('ERROR | dialect=postgresql', $text);

        $githubFormatter = new GithubFormatter();
        self::assertTrue($githubFormatter->supports('GITHUB'));
        $github = $githubFormatter->format($report);
        self::assertStringContainsString('::error file=migrations/Broken.php,title=PHP Parse Error::Syntax error on line 5', $github);
        self::assertStringContainsString('::error file=migrations/Version1.php,line=14,title=analysis.unanalyzed-sql (WARNING)::Dynamic SQL: 100%25 unanalyzed%0ASafe recipe:%0ALine 1%0ALine 2', $github);

        $jsonFormatter = new JsonFormatter();
        self::assertTrue($jsonFormatter->supports('json'));
        $decodedJson = json_decode($jsonFormatter->format($report), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedJson);
        self::assertIsArray($decodedJson['summary']);
        self::assertSame(2, $decodedJson['summary']['exitCode']);
        self::assertSame(1, $decodedJson['summary']['parseErrors']);

        $sarifFormatter = new SarifFormatter();
        self::assertTrue($sarifFormatter->supports('sarif'));
        $sarif = json_decode($sarifFormatter->format($report), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($sarif);
        self::assertSame('https://json.schemastore.org/sarif-2.1.0.json', $sarif['$schema']);
        self::assertSame('2.1.0', $sarif['version']);
        self::assertIsArray($sarif['runs']);
        self::assertIsArray($sarif['runs'][0]);
        self::assertIsArray($sarif['runs'][0]['results']);
        self::assertIsArray($sarif['runs'][0]['results'][0]);
        self::assertSame('error', $sarif['runs'][0]['results'][0]['level']);
        self::assertIsArray($sarif['runs'][0]['invocations']);
        self::assertIsArray($sarif['runs'][0]['invocations'][0]);
        self::assertFalse($sarif['runs'][0]['invocations'][0]['executionSuccessful']);
        self::assertIsArray($sarif['runs'][0]['invocations'][0]['toolExecutionNotifications']);
        self::assertCount(1, $sarif['runs'][0]['invocations'][0]['toolExecutionNotifications']);
    }

    public function testGithubFormatterReturnsEmptyStringWhenClean(): void
    {
        $cleanReport = new AnalysisReport(
            dialect: Dialect::PostgreSQL,
            version: '0.1.0',
            failLevel: Severity::High,
            failOnUnanalyzed: false,
            scannedFiles: 1,
            analyzedMigrations: 1,
            violations: [],
            suppressedViolations: [],
            baselinedViolations: [],
            parseErrors: [],
        );

        self::assertSame('', (new GithubFormatter())->format($cleanReport));
    }

    public function testCompactAndSummaryFormattersRenderConciseOutput(): void
    {
        $highA = new Violation(
            ruleId: 'pg.create-index-not-concurrent',
            severity: Severity::High,
            filePath: 'migrations/VersionA.php',
            line: 12,
            method: 'up',
            sql: 'CREATE INDEX idx_a ON orders (email)',
            message: 'Missing CONCURRENTLY.',
            recipe: "Step 1\nStep 2",
            fingerprint: 'fp-a',
        );
        $highB = new Violation(
            ruleId: 'pg.create-index-not-concurrent',
            severity: Severity::High,
            filePath: 'migrations/VersionA.php',
            line: 14,
            method: 'up',
            sql: 'CREATE INDEX idx_b ON orders (status)',
            message: 'Missing CONCURRENTLY.',
            recipe: "Step 1\nStep 2",
            fingerprint: 'fp-b',
        );
        $crit = new Violation(
            ruleId: 'generic.drop-table',
            severity: Severity::Critical,
            filePath: 'migrations/VersionB.php',
            line: 9,
            method: 'up',
            sql: 'DROP TABLE legacy',
            message: 'Irreversible drop.',
            recipe: 'Verify backup.',
            fingerprint: 'fp-c',
        );

        $report = new AnalysisReport(
            dialect: Dialect::PostgreSQL,
            version: '0.2.2',
            failLevel: Severity::High,
            failOnUnanalyzed: false,
            scannedFiles: 3,
            analyzedMigrations: 2,
            violations: [$highA, $highB, $crit],
            suppressedViolations: [],
            baselinedViolations: [],
            parseErrors: [new ParseError('migrations/Broken.php', 'Syntax error')],
        );

        $compact = new CompactTextFormatter();
        self::assertTrue($compact->supports('compact'));
        self::assertFalse($compact->supports('text'));
        $compactOut = $compact->format($report);
        self::assertStringContainsString('[PARSE ERROR] migrations/Broken.php: Syntax error', $compactOut);
        self::assertStringContainsString('[HIGH] migrations/VersionA.php:12 (pg.create-index-not-concurrent) [up] - Missing CONCURRENTLY.', $compactOut);
        self::assertStringNotContainsString('Safe recipe:', $compactOut);
        self::assertStringContainsString('ERROR | dialect=postgresql', $compactOut);

        $summary = new SummaryTextFormatter();
        self::assertTrue($summary->supports('summary'));
        self::assertFalse($summary->supports('text'));
        $summaryOut = $summary->format($report);
        self::assertStringContainsString('Findings by rule:', $summaryOut);
        self::assertStringContainsString('pg.create-index-not-concurrent (HIGH): 2', $summaryOut);
        self::assertStringContainsString('generic.drop-table (CRITICAL): 1', $summaryOut);
        self::assertStringContainsString('Findings by file:', $summaryOut);
        self::assertStringContainsString('migrations/VersionA.php: 2 (high=2)', $summaryOut);
        self::assertStringContainsString('migrations/VersionB.php: 1 (critical=1)', $summaryOut);
        self::assertStringNotContainsString('Safe recipe:', $summaryOut);

        $cleanReport = new AnalysisReport(
            dialect: Dialect::PostgreSQL,
            version: '0.2.2',
            failLevel: Severity::High,
            failOnUnanalyzed: false,
            scannedFiles: 1,
            analyzedMigrations: 1,
            violations: [],
            suppressedViolations: [],
            baselinedViolations: [],
            parseErrors: [],
        );
        self::assertStringStartsWith('OK | dialect=postgresql', $compact->format($cleanReport));
        self::assertStringStartsWith('OK | dialect=postgresql', $summary->format($cleanReport));
    }
}
