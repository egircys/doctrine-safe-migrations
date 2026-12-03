<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\File;

use Egircys\DoctrineSafeMigrations\Exception\DiscoveryException;
use Egircys\DoctrineSafeMigrations\Exception\InvalidInputException;

/**
 * @internal
 */
final readonly class MigrationFileDiscoverer implements MigrationFileDiscovererInterface
{
    public function __construct(
        private GitDiffResolverInterface $gitDiffResolver,
    ) {
    }

    public function discover(
        array $inputPaths,
        string $workingDirectory,
        ?string $diffBase = null,
        ?string $stdinContent = null,
    ): array {
        $explicitStdinRequested = false;
        $expandedInputs = [];
        foreach ($inputPaths as $path) {
            if ('-' === $path) {
                $explicitStdinRequested = true;
                foreach ($this->parseStdinPaths($stdinContent ?? '') as $stdinPath) {
                    $expandedInputs[] = $stdinPath;
                }
                continue;
            }

            $expandedInputs[] = $path;
        }

        if ([] === $expandedInputs && $explicitStdinRequested) {
            return [];
        }

        if ([] === $expandedInputs && null !== $stdinContent && '' !== trim($stdinContent)) {
            $expandedInputs = $this->parseStdinPaths($stdinContent);
        }

        if ([] === $expandedInputs) {
            if (null !== $diffBase) {
                $changed = $this->gitDiffResolver->resolveChangedFiles($diffBase, $workingDirectory);

                return array_values(array_filter(
                    $changed,
                    static fn (string $file): bool => str_ends_with(strtolower($file), '.php'),
                ));
            }

            $defaultMigrations = $workingDirectory.\DIRECTORY_SEPARATOR.'migrations';
            if (is_dir($defaultMigrations)) {
                $expandedInputs = [$defaultMigrations];
            } else {
                throw new DiscoveryException('No paths provided and default "migrations/" directory does not exist. Pass one or more files/directories, "-" for stdin, or --diff-base.');
            }
        }

        $files = [];
        foreach ($expandedInputs as $rawPath) {
            $resolved = $this->resolvePath($rawPath, $workingDirectory);
            if (null === $resolved) {
                throw new DiscoveryException(\sprintf('Path does not exist: "%s".', $rawPath));
            }

            if (is_file($resolved)) {
                if (str_ends_with(strtolower($resolved), '.php')) {
                    $files[] = $resolved;
                }
                continue;
            }

            if (is_dir($resolved)) {
                foreach ($this->scanDirectory($resolved) as $phpFile) {
                    $files[] = $phpFile;
                }
            }
        }

        $files = array_values(array_unique($files));

        if (null !== $diffBase) {
            $changedSet = array_flip($this->gitDiffResolver->resolveChangedFiles($diffBase, $workingDirectory));
            $files = array_values(array_filter(
                $files,
                static fn (string $file): bool => isset($changedSet[$file]),
            ));
        }

        sort($files, \SORT_STRING);

        return $files;
    }

    public function filterForBaseline(
        array $files,
        string $workingDirectory,
        ?string $baselineBase = null,
        ?string $baselineUntil = null,
    ): array {
        $scoped = $files;

        if (null !== $baselineBase) {
            $unchangedSet = array_flip($this->gitDiffResolver->resolveUnchangedFilesAtRef($baselineBase, $workingDirectory));
            $scoped = array_values(array_filter(
                $scoped,
                static fn (string $file): bool => isset($unchangedSet[$file]),
            ));
        }

        if (null !== $baselineUntil) {
            $cutoff = $this->normalizeVersionCutoff($baselineUntil);
            $scoped = array_values(array_filter(
                $scoped,
                static fn (string $file): bool => strcmp(pathinfo($file, \PATHINFO_FILENAME), $cutoff) <= 0,
            ));
        }

        sort($scoped, \SORT_STRING);

        return $scoped;
    }

    private function normalizeVersionCutoff(string $rawCutoff): string
    {
        $trimmed = trim($rawCutoff);
        $base = basename(str_replace('\\', '/', $trimmed));
        $normalized = (string) preg_replace('/\.php$/i', '', $base);
        if ('' === $normalized) {
            throw new InvalidInputException('Option --baseline-until must specify a non-empty migration filename or version.');
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function parseStdinPaths(string $content): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $content);
        if (false === $lines) {
            return [];
        }

        $paths = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ('' !== $trimmed) {
                $paths[] = $trimmed;
            }
        }

        return $paths;
    }

    private function resolvePath(string $path, string $workingDirectory): ?string
    {
        if (str_starts_with($path, \DIRECTORY_SEPARATOR) || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            $real = realpath($path);

            return false === $real ? null : $real;
        }

        $combined = $workingDirectory.\DIRECTORY_SEPARATOR.$path;
        $real = realpath($combined);

        return false === $real ? null : $real;
    }

    /**
     * @return list<string>
     */
    private function scanDirectory(string $directory): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $fileInfo */
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }

            if ('php' !== strtolower($fileInfo->getExtension())) {
                continue;
            }

            $real = $fileInfo->getRealPath();
            if (false !== $real) {
                $found[] = $real;
            }
        }

        sort($found, \SORT_STRING);

        return $found;
    }
}
