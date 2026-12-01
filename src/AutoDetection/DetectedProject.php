<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\AutoDetection;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;

/**
 * @internal
 */
final readonly class DetectedProject
{
    /**
     * @param list<string> $migrationsPaths
     */
    public function __construct(
        public ?string $configFile,
        public array $migrationsPaths,
        public ?Dialect $dialect,
        public ?string $baselineFile,
        public string $defaultFormat,
    ) {
    }
}
