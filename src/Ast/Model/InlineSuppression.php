<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast\Model;

/**
 * @internal
 */
final readonly class InlineSuppression
{
    /**
     * @param list<string> $ruleIds
     */
    public function __construct(
        public int $targetLine,
        public array $ruleIds,
        public string $reason,
        public bool $fileWide = false,
    ) {
    }

    /**
     * @param list<int> $candidateLines
     */
    public function matches(string $ruleId, array $candidateLines): bool
    {
        if (!\in_array($ruleId, $this->ruleIds, true)) {
            return false;
        }

        if ($this->fileWide) {
            return true;
        }

        return \in_array($this->targetLine, $candidateLines, true);
    }
}
