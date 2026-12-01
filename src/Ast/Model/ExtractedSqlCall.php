<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast\Model;

/**
 * @internal
 */
final readonly class ExtractedSqlCall
{
    private function __construct(
        public string $method,
        public int $startLine,
        public int $endLine,
        public ?string $sql,
        public ?string $unanalyzedExpression,
        public ?string $unanalyzedReason,
        public bool $isConditional = false,
    ) {
    }

    public static function resolved(string $method, int $startLine, int $endLine, string $sql, bool $isConditional = false): self
    {
        return new self(
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            sql: $sql,
            unanalyzedExpression: null,
            unanalyzedReason: null,
            isConditional: $isConditional,
        );
    }

    public static function unanalyzed(
        string $method,
        int $startLine,
        int $endLine,
        string $expression,
        string $reason,
    ): self {
        return new self(
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            sql: null,
            unanalyzedExpression: $expression,
            unanalyzedReason: $reason,
        );
    }

    public function isResolved(): bool
    {
        return null !== $this->sql;
    }

    /**
     * @return list<int>
     */
    public function coveredLines(): array
    {
        $end = max($this->startLine, $this->endLine);

        return range($this->startLine, $end);
    }
}
