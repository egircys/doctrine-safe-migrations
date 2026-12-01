<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Result;

use Egircys\DoctrineSafeMigrations\Enum\Severity;

/**
 * Immutable violation reported by a built-in or custom migration safety rule.
 *
 * @api
 */
final readonly class Violation
{
    public string $fingerprint;

    /**
     * @param list<int> $suppressionLines
     */
    public function __construct(
        public string $ruleId,
        public Severity $severity,
        public string $filePath,
        public int $line,
        public string $method,
        public string $sql,
        public string $message,
        public string $recipe,
        ?string $fingerprint = null,
        public array $suppressionLines = [],
        public bool $isUnanalyzed = false,
        public bool $isInvalidSuppression = false,
    ) {
        $this->fingerprint = $fingerprint ?? self::computeFingerprint($ruleId, $sql);
    }

    public static function computeFingerprint(string $ruleId, string $normalizedSql, ?int $actionIndex = null): string
    {
        $payload = 'v2|'.$ruleId.'|'.$normalizedSql.(null !== $actionIndex ? '|'.$actionIndex : '');

        return hash('sha256', $payload);
    }

    /**
     * @internal
     *
     * @return list<int>
     */
    public function candidateSuppressionLines(): array
    {
        if ([] !== $this->suppressionLines) {
            return $this->suppressionLines;
        }

        return [$this->line];
    }
}
