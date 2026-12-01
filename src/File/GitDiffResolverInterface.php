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
}
