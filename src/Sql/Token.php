<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

/**
 * @internal
 */
final readonly class Token
{
    public string $upper;

    public function __construct(
        public TokenType $type,
        public string $value,
        public string $raw,
        public int $startOffset,
        public int $endOffset,
        public bool $isConditional = false,
        public ?string $unanalyzedReason = null,
    ) {
        $this->upper = strtoupper($value);
    }

    public function isKeyword(string $keyword): bool
    {
        return TokenType::Word === $this->type && $this->upper === strtoupper($keyword);
    }

    public function isWordOrIdentifier(): bool
    {
        return TokenType::Word === $this->type || TokenType::Identifier === $this->type;
    }

    public function identifierName(): string
    {
        return TokenType::Identifier === $this->type ? $this->raw : $this->value;
    }
}
