<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Formatter;

use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;

/**
 * @internal
 */
final readonly class TextFormatter implements ReportFormatterInterface
{
    public function supports(string $format): bool
    {
        return 'text' === strtolower(trim($format));
    }

    public function format(AnalysisReport $report): string
    {
        $lines = [];

        foreach ($report->parseErrors as $error) {
            $lines[] = \sprintf('[PARSE ERROR] %s', $error->filePath);
            $lines[] = \sprintf('  %s', $error->message);
            $lines[] = '';
        }

        foreach ($report->violations as $violation) {
            $badge = strtoupper($violation->severity->value);
            if ($violation->isUnanalyzed && $report->failOnUnanalyzed) {
                $badge = 'UNANALYZED/ERROR';
            }

            $lines[] = \sprintf(
                '[%s] %s:%d (%s) [%s]',
                $badge,
                $violation->filePath,
                $violation->line,
                $violation->ruleId,
                $violation->method,
            );
            $lines[] = \sprintf('  SQL: %s', $this->singleLineSql($violation->sql));
            $lines[] = \sprintf('  Problem: %s', $violation->message);
            $lines[] = '  Safe recipe:';
            foreach (explode("\n", trim($violation->recipe)) as $recipeLine) {
                $lines[] = '    '.$recipeLine;
            }
            $lines[] = '';
        }

        $counts = $report->countBySeverity();
        $exitCode = $report->exitCode();

        $status = match ($exitCode) {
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

    private function singleLineSql(string $sql): string
    {
        $collapsed = (string) preg_replace('/\s+/', ' ', trim($sql));
        if (\strlen($collapsed) > 160) {
            return substr($collapsed, 0, 157).'...';
        }

        return $collapsed;
    }
}
