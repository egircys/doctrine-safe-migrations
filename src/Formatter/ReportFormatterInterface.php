<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Formatter;

use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;

/**
 * Formats an AnalysisReport into terminal, JSON, GitHub Actions, or SARIF output.
 *
 * @internal
 */
interface ReportFormatterInterface
{
    public function supports(string $format): bool;

    public function format(AnalysisReport $report): string;
}
