<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Result;

use Egircys\DoctrineSafeMigrations\Enum\Severity;

/**
 * Immutable metadata describing an active or diagnostic rule for machine-readable reports.
 *
 * @api
 */
final readonly class RuleMetadata
{
    public function __construct(
        public string $id,
        public string $title,
        public string $description,
        public Severity $defaultSeverity,
    ) {
    }
}
