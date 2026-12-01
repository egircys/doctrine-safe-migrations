<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Baseline;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Result\Violation;

/**
 * Loads, persists, and applies violation baselines.
 *
 * @internal
 */
interface BaselineRepositoryInterface
{
    public const DEFAULT_FILENAME = '.doctrine-safe-migrations-baseline.json';

    public function load(string $filePath): Baseline;

    public function save(string $filePath, Baseline $baseline, Dialect $dialect): void;

    /**
     * @param list<Violation> $violations
     *
     * @return array{active: list<Violation>, baselined: list<Violation>}
     */
    public function filter(array $violations, Baseline $baseline): array;
}
