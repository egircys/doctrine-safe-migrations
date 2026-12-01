<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\AutoDetection;

use Egircys\DoctrineSafeMigrations\Baseline\BaselineRepositoryInterface;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Environment\EnvironmentInterface;

/**
 * Zero-config auto-detector for Symfony/Doctrine projects.
 *
 * @internal
 */
final readonly class ProjectDetector implements ProjectDetectorInterface
{
    private const MAX_MIGRATION_SAMPLE_FILES = 5;

    public function __construct(
        private EnvironmentInterface $environment,
    ) {
    }

    public function detect(string $workingDirectory): DetectedProject
    {
        $configFile = $this->detectConfigFile($workingDirectory);
        $migrationsPaths = $this->detectMigrationsPaths($workingDirectory);
        $dialect = $this->detectDialect($workingDirectory, $migrationsPaths);
        $baselineFile = $this->detectBaselineFile($workingDirectory);
        $defaultFormat = $this->detectDefaultFormat();

        return new DetectedProject(
            configFile: $configFile,
            migrationsPaths: $migrationsPaths,
            dialect: $dialect,
            baselineFile: $baselineFile,
            defaultFormat: $defaultFormat,
        );
    }

    public function detectConfigFile(string $workingDirectory): ?string
    {
        foreach ([self::DEFAULT_CONFIG_FILENAME, self::DIST_CONFIG_FILENAME] as $filename) {
            $candidate = rtrim($workingDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.$filename;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function detectMigrationsPaths(string $workingDirectory): array
    {
        $yamlPath = rtrim($workingDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.'config/packages/doctrine_migrations.yaml';
        if (is_file($yamlPath)) {
            $fromYaml = $this->parseDoctrineMigrationsYaml($yamlPath, $workingDirectory);
            if ([] !== $fromYaml) {
                return $fromYaml;
            }
        }

        foreach (['migrations', 'src/Migrations'] as $fallback) {
            $candidate = rtrim($workingDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.$fallback;
            if (is_dir($candidate)) {
                return [$fallback];
            }
        }

        return [];
    }

    public function detectDialect(string $workingDirectory, array $migrationsPaths = []): ?Dialect
    {
        foreach (['.env.local', '.env'] as $envFilename) {
            $envPath = rtrim($workingDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.$envFilename;
            if (!is_file($envPath)) {
                continue;
            }

            $dialect = $this->detectDialectFromEnvFile($envPath);
            if ($dialect instanceof Dialect) {
                return $dialect;
            }
        }

        return $this->detectDialectFromMigrations($workingDirectory, $migrationsPaths);
    }

    public function detectBaselineFile(string $workingDirectory): ?string
    {
        $candidate = rtrim($workingDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.BaselineRepositoryInterface::DEFAULT_FILENAME;

        return is_file($candidate) ? $candidate : null;
    }

    public function detectDefaultFormat(): string
    {
        $envValue = $this->environment->get('GITHUB_ACTIONS') ?? '';

        return 'true' === strtolower(trim($envValue)) ? 'github' : 'text';
    }

    /**
     * @return list<string>
     */
    private function parseDoctrineMigrationsYaml(string $yamlFile, string $workingDirectory): array
    {
        $content = @file_get_contents($yamlFile);
        if (false === $content) {
            return [];
        }

        $lines = preg_split("/\r\n|\n|\r/", $content);
        if (false === $lines) {
            return [];
        }

        $inMigrationsPaths = false;
        $baseIndent = 0;
        $paths = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ('' === $trimmed || str_starts_with($trimmed, '#')) {
                continue;
            }

            $indent = \strlen($line) - \strlen(ltrim($line, " \t"));

            if (!$inMigrationsPaths) {
                if (1 === preg_match('/^migrations_paths\s*:\s*(?:#.*)?$/', $trimmed)) {
                    $inMigrationsPaths = true;
                    $baseIndent = $indent;
                }
                continue;
            }

            if ($indent <= $baseIndent) {
                break;
            }

            if (1 !== preg_match('/^(?:[^:#]+|"[^"]*"|\'[^\']*\')\s*:\s*(.+)$/', $trimmed, $matches)) {
                continue;
            }

            $rawValue = $this->unquoteYamlScalar(trim($matches[1]));
            if ('' === $rawValue) {
                continue;
            }

            $normalized = str_replace(
                ['%kernel.project_dir%/', '%kernel.project_dir%\\', '%kernel.project_dir%'],
                '',
                $rawValue,
            );
            $normalized = str_replace('\\', '/', $normalized);
            $normalized = trim($normalized);
            if (str_starts_with($normalized, './')) {
                $normalized = substr($normalized, 2);
            }
            $normalized = rtrim($normalized, '/');

            if ('' === $normalized) {
                continue;
            }

            $resolved = $this->resolvePath($normalized, $workingDirectory);
            if (is_dir($resolved) && !\in_array($normalized, $paths, true)) {
                $paths[] = $normalized;
            }
        }

        return $paths;
    }

    private function unquoteYamlScalar(string $value): string
    {
        if ('' === $value) {
            return '';
        }

        if (str_starts_with($value, "'") && 1 === preg_match("/^'((?:[^']|'')*)'/", $value, $m)) {
            return str_replace("''", "'", $m[1]);
        }

        if (str_starts_with($value, '"') && 1 === preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $value, $m)) {
            return stripslashes($m[1]);
        }

        $commentPos = strpos($value, ' #');
        if (false !== $commentPos) {
            $value = substr($value, 0, $commentPos);
        }

        return trim($value);
    }

    private function detectDialectFromEnvFile(string $envFile): ?Dialect
    {
        $content = @file_get_contents($envFile);
        if (false === $content) {
            return null;
        }

        $lines = preg_split("/\r\n|\n|\r/", $content);
        if (false === $lines) {
            return null;
        }

        $databaseUrl = null;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ('' === $trimmed || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (1 === preg_match('/^(?:export\s+)?DATABASE_URL\s*=\s*(.+)$/', $trimmed, $matches)) {
                $databaseUrl = $this->unquoteEnvValue(trim($matches[1]));
            }
        }

        if (null === $databaseUrl || '' === $databaseUrl) {
            return null;
        }

        return $this->parseDialectFromDatabaseUrl($databaseUrl);
    }

    private function unquoteEnvValue(string $raw): string
    {
        if (
            (\strlen($raw) >= 2 && str_starts_with($raw, '"') && str_ends_with($raw, '"'))
            || (\strlen($raw) >= 2 && str_starts_with($raw, "'") && str_ends_with($raw, "'"))
        ) {
            return substr($raw, 1, -1);
        }

        $commentPos = strpos($raw, ' #');
        if (false !== $commentPos) {
            $raw = substr($raw, 0, $commentPos);
        }

        return trim($raw);
    }

    private function parseDialectFromDatabaseUrl(string $url): ?Dialect
    {
        if (1 !== preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):\/\//', $url, $schemeMatch)) {
            return null;
        }

        $scheme = strtolower($schemeMatch[1]);

        if (\in_array($scheme, ['postgresql', 'postgres', 'pgsql', 'pdo-pgsql'], true)) {
            return Dialect::PostgreSQL;
        }

        if ('mariadb' === $scheme) {
            return Dialect::MariaDB;
        }

        if (\in_array($scheme, ['mysql', 'pdo-mysql'], true)) {
            $queryStart = strpos($url, '?');
            if (false !== $queryStart) {
                $query = urldecode(substr($url, $queryStart + 1));
                if (1 === preg_match('/(?:^|&)serverVersion=[^&]*mariadb/i', $query)) {
                    return Dialect::MariaDB;
                }
            }

            return Dialect::MySQL;
        }

        return null;
    }

    /**
     * @param list<string> $migrationsPaths
     */
    private function detectDialectFromMigrations(string $workingDirectory, array $migrationsPaths): ?Dialect
    {
        $versionFiles = [];

        foreach ($migrationsPaths as $path) {
            $resolved = $this->resolvePath($path, $workingDirectory);
            if (is_file($resolved)) {
                if (1 === preg_match('/^Version.*\.php$/i', basename($resolved))) {
                    $versionFiles[] = $resolved;
                }
                continue;
            }

            if (!is_dir($resolved)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
            );

            /** @var \SplFileInfo $fileInfo */
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }
                if (1 !== preg_match('/^Version.*\.php$/i', $fileInfo->getFilename())) {
                    continue;
                }
                $real = $fileInfo->getRealPath();
                if (false !== $real) {
                    $versionFiles[] = $real;
                }
            }
        }

        $versionFiles = array_values(array_unique($versionFiles));
        sort($versionFiles, \SORT_STRING);
        $sample = \array_slice($versionFiles, 0, self::MAX_MIGRATION_SAMPLE_FILES);

        foreach ($sample as $file) {
            $content = @file_get_contents($file);
            if (false === $content) {
                continue;
            }

            if (1 !== preg_match('/abortIf|DatabasePlatform|Platform/i', $content)) {
                continue;
            }

            if (1 === preg_match('/MariaDB[A-Za-z]*Platform|\bmariadb\b/i', $content)) {
                return Dialect::MariaDB;
            }

            if (1 === preg_match('/PostgreSQL[A-Za-z]*Platform|\bpostgresql\b/i', $content)) {
                return Dialect::PostgreSQL;
            }

            if (1 === preg_match('/MySQL[A-Za-z]*Platform|\bmysql\b/i', $content)) {
                return Dialect::MySQL;
            }
        }

        return null;
    }

    private function resolvePath(string $path, string $workingDirectory): string
    {
        if (str_starts_with($path, \DIRECTORY_SEPARATOR) || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            return $path;
        }

        return rtrim($workingDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.$path;
    }
}
