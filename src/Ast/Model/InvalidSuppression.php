<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast\Model;

/**
 * @internal
 */
final readonly class InvalidSuppression
{
    public function __construct(
        public int $line,
        public string $rawComment,
        public string $message,
    ) {
    }
}
