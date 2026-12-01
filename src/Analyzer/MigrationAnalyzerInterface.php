<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Analyzer;

use Egircys\DoctrineSafeMigrations\Baseline\Baseline;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;

/**
 * Orchestrates migration parsing, SQL splitting, rule evaluation, suppressions, and baseline filtering.
 *
 * @internal
 */
interface MigrationAnalyzerInterface
{
    public const VERSION = '0.1.0';

    /**
     * @param list<string> $filePaths
     */
    public function analyzeFiles(array $filePaths, CheckConfig $config, ?Baseline $baseline = null): AnalysisReport;
}
