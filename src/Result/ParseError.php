<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Result;

/**
 * Immutable record of a PHP syntax or file-read error encountered during analysis.
 *
 * @api
 */
final readonly class ParseError
{
    public function __construct(
        public string $filePath,
        public string $message,
    ) {
    }
}
