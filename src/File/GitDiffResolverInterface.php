<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\File;

/**
 * @internal
 */
interface GitDiffResolverInterface
{
    /**
     * @return list<string>
     */
    public function resolveChangedFiles(string $diffBase, string $workingDirectory): array;

    /**
     * Returns realpaths of files that exist at $diffBase and have not been modified
     * relative to it (excludes added, modified, renamed, and untracked working-tree files).
     *
     * @return list<string>
     */
    public function resolveUnchangedFilesAtRef(string $diffBase, string $workingDirectory): array;
}
