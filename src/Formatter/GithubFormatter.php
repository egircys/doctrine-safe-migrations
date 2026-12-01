<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Formatter;

use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;

/**
 * @internal
 */
final readonly class GithubFormatter implements ReportFormatterInterface
{
    public function supports(string $format): bool
    {
        return 'github' === strtolower(trim($format));
    }

    public function format(AnalysisReport $report): string
    {
        $lines = [];

        foreach ($report->parseErrors as $error) {
            $lines[] = \sprintf(
                '::error file=%s,title=%s::%s',
                $this->escapeProperty($error->filePath),
                $this->escapeProperty('PHP Parse Error'),
                $this->escapeData($error->message),
            );
        }

        foreach ($report->violations as $violation) {
            $command = ($violation->isUnanalyzed && $report->failOnUnanalyzed)
                ? 'error'
                : $violation->severity->githubCommand();

            $title = \sprintf('%s (%s)', $violation->ruleId, strtoupper($violation->severity->value));
            $body = $violation->message."\nSafe recipe:\n".trim($violation->recipe);

            $lines[] = \sprintf(
                '::%s file=%s,line=%d,title=%s::%s',
                $command,
                $this->escapeProperty($violation->filePath),
                $violation->line,
                $this->escapeProperty($title),
                $this->escapeData($body),
            );
        }

        if ([] === $lines) {
            return '';
        }

        return implode("\n", $lines)."\n";
    }

    private function escapeData(string $value): string
    {
        return str_replace(
            ['%', "\r", "\n"],
            ['%25', '%0D', '%0A'],
            $value,
        );
    }

    private function escapeProperty(string $value): string
    {
        return str_replace(
            ['%', "\r", "\n", ':', ','],
            ['%25', '%0D', '%0A', '%3A', '%2C'],
            $value,
        );
    }
}
