<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Formatter;

use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;
use Egircys\DoctrineSafeMigrations\Result\ParseError;
use Egircys\DoctrineSafeMigrations\Result\Violation;

/**
 * @internal
 */
final readonly class JsonFormatter implements ReportFormatterInterface
{
    public function supports(string $format): bool
    {
        return 'json' === strtolower(trim($format));
    }

    public function format(AnalysisReport $report): string
    {
        $counts = $report->countBySeverity();

        $payload = [
            'version' => $report->version,
            'dialect' => $report->dialect->value,
            'summary' => [
                'scannedFiles' => $report->scannedFiles,
                'analyzedMigrations' => $report->analyzedMigrations,
                'totalFindings' => \count($report->violations),
                'critical' => $counts['critical'],
                'high' => $counts['high'],
                'warning' => $counts['warning'],
                'suppressed' => \count($report->suppressedViolations),
                'baselined' => \count($report->baselinedViolations),
                'parseErrors' => \count($report->parseErrors),
                'exitCode' => $report->exitCode(),
            ],
            'parseErrors' => array_map(
                static fn (ParseError $error): array => [
                    'file' => $error->filePath,
                    'message' => $error->message,
                ],
                $report->parseErrors,
            ),
            'findings' => array_map(
                static fn (Violation $violation): array => [
                    'ruleId' => $violation->ruleId,
                    'severity' => $violation->severity->value,
                    'file' => $violation->filePath,
                    'line' => $violation->line,
                    'method' => $violation->method,
                    'sql' => $violation->sql,
                    'message' => $violation->message,
                    'recipe' => $violation->recipe,
                    'fingerprint' => $violation->fingerprint,
                    'unanalyzed' => $violation->isUnanalyzed,
                ],
                $report->violations,
            ),
        ];

        return json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
    }
}
