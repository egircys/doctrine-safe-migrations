<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\File;

/**
 * @internal
 */
interface MigrationFileDiscovererInterface
{
    /**
     * @param list<string> $inputPaths
     *
     * @return list<string>
     */
    public function discover(
        array $inputPaths,
        string $workingDirectory,
        ?string $diffBase = null,
        ?string $stdinContent = null,
    ): array;

    /**
     * Scopes a discovered list of migration files for baseline generation.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    public function filterForBaseline(
        array $files,
        string $workingDirectory,
        ?string $baselineBase = null,
        ?string $baselineUntil = null,
    ): array;
}
