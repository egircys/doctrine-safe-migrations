<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Formatter;

use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;

/**
 * Summary-only terminal formatter grouped by rule and file for rapid triage.
 *
 * @internal
 */
final readonly class SummaryTextFormatter implements ReportFormatterInterface
{
    public function supports(string $format): bool
    {
        return 'summary' === strtolower(trim($format));
    }

    public function format(AnalysisReport $report): string
    {
        $lines = [];

        foreach ($report->parseErrors as $error) {
            $lines[] = \sprintf('[PARSE ERROR] %s: %s', $error->filePath, $error->message);
        }

        if ([] !== $report->violations) {
            /** @var array<string, array{ruleId: string, label: string, count: int}> $byRule */
            $byRule = [];
            /** @var array<string, array{file: string, total: int, critical: int, high: int, warning: int}> $byFile */
            $byFile = [];

            foreach ($report->violations as $violation) {
                $label = $violation->isUnanalyzed && $report->failOnUnanalyzed
                    ? 'UNANALYZED/ERROR'
                    : strtoupper($violation->severity->value);

                $ruleKey = $violation->ruleId.'|'.$label;
                if (!isset($byRule[$ruleKey])) {
                    $byRule[$ruleKey] = [
                        'ruleId' => $violation->ruleId,
                        'label' => $label,
                        'count' => 1,
                    ];
                } else {
                    ++$byRule[$ruleKey]['count'];
                }

                $file = $violation->filePath;
                $byFile[$file] ??= [
                    'file' => $file,
                    'total' => 0,
                    'critical' => 0,
                    'high' => 0,
                    'warning' => 0,
                ];
                ++$byFile[$file]['total'];
                match ($violation->severity) {
                    Severity::Critical => ++$byFile[$file]['critical'],
                    Severity::High => ++$byFile[$file]['high'],
                    Severity::Warning => ++$byFile[$file]['warning'],
                };
            }

            $ruleList = array_values($byRule);
            usort($ruleList, static fn (array $a, array $b): int => [$b['count'], $a['ruleId']] <=> [$a['count'], $b['ruleId']]);

            $fileList = array_values($byFile);
            usort($fileList, static fn (array $a, array $b): int => [$b['total'], $a['file']] <=> [$a['total'], $b['file']]);

            if ([] !== $lines) {
                $lines[] = '';
            }

            $lines[] = 'Findings by rule:';
            foreach ($ruleList as $item) {
                $lines[] = \sprintf('  %s (%s): %d', $item['ruleId'], $item['label'], $item['count']);
            }

            $lines[] = '';
            $lines[] = 'Findings by file:';
            foreach ($fileList as $item) {
                $parts = [];
                if ($item['critical'] > 0) {
                    $parts[] = 'critical='.$item['critical'];
                }
                if ($item['high'] > 0) {
                    $parts[] = 'high='.$item['high'];
                }
                if ($item['warning'] > 0) {
                    $parts[] = 'warning='.$item['warning'];
                }
                $lines[] = \sprintf('  %s: %d (%s)', $item['file'], $item['total'], implode(', ', $parts));
            }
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
