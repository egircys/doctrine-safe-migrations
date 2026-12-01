<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\AutoDetection;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;

/**
 * @internal
 */
interface ProjectDetectorInterface
{
    public const DEFAULT_CONFIG_FILENAME = 'doctrine-safe-migrations.php';
    public const DIST_CONFIG_FILENAME = 'doctrine-safe-migrations.dist.php';

    public function detect(string $workingDirectory): DetectedProject;

    public function detectConfigFile(string $workingDirectory): ?string;

    /**
     * @return list<string>
     */
    public function detectMigrationsPaths(string $workingDirectory): array;

    /**
     * @param list<string> $migrationsPaths
     */
    public function detectDialect(string $workingDirectory, array $migrationsPaths = []): ?Dialect;

    public function detectBaselineFile(string $workingDirectory): ?string;

    public function detectDefaultFormat(): string;
}
