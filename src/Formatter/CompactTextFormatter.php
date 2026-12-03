<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Formatter;

use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;

/**
 * Compact one-line-per-finding terminal formatter without multi-line SQL or recipes.
 *
 * @internal
 */
final readonly class CompactTextFormatter implements ReportFormatterInterface
{
    public function supports(string $format): bool
    {
        return 'compact' === strtolower(trim($format));
    }

    public function format(AnalysisReport $report): string
    {
        $lines = [];

        foreach ($report->parseErrors as $error) {
            $lines[] = \sprintf('[PARSE ERROR] %s: %s', $error->filePath, $error->message);
        }

        foreach ($report->violations as $violation) {
            $badge = strtoupper($violation->severity->value);
            if ($violation->isUnanalyzed && $report->failOnUnanalyzed) {
                $badge = 'UNANALYZED/ERROR';
            }

            $lines[] = \sprintf(
                '[%s] %s:%d (%s) [%s] - %s',
                $badge,
                $violation->filePath,
                $violation->line,
                $violation->ruleId,
                $violation->method,
                $violation->message,
            );
        }

        if ([] !== $lines) {
            $lines[] = '';
        }

        $counts = $report->countBySeverity();
        $status = match ($report->exitCode()) {
            0 => 'OK',
            1 => 'FAILED',
            default => 'ERROR',
        };

        $lines[] = \sprintf(
            '%s | dialect=%s | files=%d | migrations=%d | critical=%d high=%d warning=%d | suppressed=%d baselined=%d parse_errors=%d',
            $status,
            $report->dialect->value,
            $report->scannedFiles,
            $report->analyzedMigrations,
            $counts['critical'],
            $counts['high'],
            $counts['warning'],
            \count($report->suppressedViolations),
            \count($report->baselinedViolations),
            \count($report->parseErrors),
        );

        return implode("\n", $lines)."\n";
    }
}
