<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Result;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;

/**
 * Immutable report produced by running migration analysis across a set of files.
 *
 * @api
 */
final readonly class AnalysisReport
{
    /**
     * @param list<Violation>    $violations
     * @param list<Violation>    $suppressedViolations
     * @param list<Violation>    $baselinedViolations
     * @param list<ParseError>   $parseErrors
     * @param list<RuleMetadata> $rules
     */
    public function __construct(
        public Dialect $dialect,
        public string $version,
        public Severity $failLevel,
        public bool $failOnUnanalyzed,
        public int $scannedFiles,
        public int $analyzedMigrations,
        public array $violations,
        public array $suppressedViolations,
        public array $baselinedViolations,
        public array $parseErrors,
        public array $rules = [],
    ) {
    }

    public function hasParseErrors(): bool
    {
        return [] !== $this->parseErrors;
    }

    public function hasActiveUnanalyzed(): bool
    {
        foreach ($this->violations as $violation) {
            if ($violation->isUnanalyzed) {
                return true;
            }
        }

        return false;
    }

    public function hasBlockingViolations(?Severity $failLevel = null): bool
    {
        $threshold = $failLevel ?? $this->failLevel;

        foreach ($this->violations as $violation) {
            if ($violation->severity->meetsOrExceeds($threshold)) {
                return true;
            }
        }

        return false;
    }

    public function exitCode(?Severity $failLevel = null, ?bool $failOnUnanalyzed = null): int
    {
        if ($this->hasParseErrors()) {
            return 2;
        }

        if (($failOnUnanalyzed ?? $this->failOnUnanalyzed) && $this->hasActiveUnanalyzed()) {
            return 2;
        }

        if ($this->hasBlockingViolations($failLevel ?? $this->failLevel)) {
            return 1;
        }

        return 0;
    }

    /**
     * @return array<string, int>
     */
    public function countBySeverity(): array
    {
        $counts = [
            Severity::Critical->value => 0,
            Severity::High->value => 0,
            Severity::Warning->value => 0,
        ];

        foreach ($this->violations as $violation) {
            ++$counts[$violation->severity->value];
        }

        return $counts;
    }
}
