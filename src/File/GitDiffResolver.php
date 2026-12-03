<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\File;

use Egircys\DoctrineSafeMigrations\Exception\DiscoveryException;

/**
 * @internal
 */
final readonly class GitDiffResolver implements GitDiffResolverInterface
{
    public function resolveChangedFiles(string $diffBase, string $workingDirectory): array
    {
        [$repoRoot, $baseRef] = $this->resolveRepoAndBaseRef($diffBase, $workingDirectory, '--diff-base');

        $diffResult = $this->runGit(['diff', '--name-only', '--diff-filter=ACMR', $baseRef], $repoRoot);
        if (0 !== $diffResult['exitCode']) {
            throw new DiscoveryException(\sprintf('git diff failed for --diff-base="%s": %s', $diffBase, trim($diffResult['stderr'])));
        }

        return $this->resolveExistingRelativePaths($diffResult['stdout'], $repoRoot);
    }

    public function resolveUnchangedFilesAtRef(string $diffBase, string $workingDirectory): array
    {
        [$repoRoot, $baseRef] = $this->resolveRepoAndBaseRef($diffBase, $workingDirectory, '--baseline-base');

        $treeResult = $this->runGit(['ls-tree', '-r', '--name-only', $baseRef], $repoRoot);
        if (0 !== $treeResult['exitCode']) {
            throw new DiscoveryException(\sprintf('git ls-tree failed for --baseline-base="%s": %s', $diffBase, trim($treeResult['stderr'])));
        }

        $diffResult = $this->runGit(['diff', '--name-only', '--diff-filter=ACMR', $baseRef], $repoRoot);
        if (0 !== $diffResult['exitCode']) {
            throw new DiscoveryException(\sprintf('git diff failed for --baseline-base="%s": %s', $diffBase, trim($diffResult['stderr'])));
        }

        $baseFiles = $this->resolveExistingRelativePaths($treeResult['stdout'], $repoRoot);
        $changedSet = array_flip($this->resolveExistingRelativePaths($diffResult['stdout'], $repoRoot));

        return array_values(array_filter(
            $baseFiles,
            static fn (string $file): bool => !isset($changedSet[$file]),
        ));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveRepoAndBaseRef(string $diffBase, string $workingDirectory, string $optionName): array
    {
        $topLevelResult = $this->runGit(['rev-parse', '--show-toplevel'], $workingDirectory);
        if (0 !== $topLevelResult['exitCode']) {
            throw new DiscoveryException(\sprintf('Unable to resolve git repository root for %s="%s": %s', $optionName, $diffBase, trim($topLevelResult['stderr'])));
        }

        $repoRoot = trim($topLevelResult['stdout']);

        $verifyResult = $this->runGit(['rev-parse', '--verify', $diffBase], $repoRoot);
        if (0 !== $verifyResult['exitCode']) {
            throw new DiscoveryException(\sprintf('Invalid git ref for %s="%s": %s', $optionName, $diffBase, trim($verifyResult['stderr'])));
        }

        $mergeBaseResult = $this->runGit(['merge-base', $diffBase, 'HEAD'], $repoRoot);
        if (0 === $mergeBaseResult['exitCode'] && '' !== trim($mergeBaseResult['stdout'])) {
            return [$repoRoot, trim($mergeBaseResult['stdout'])];
        }

        return [$repoRoot, $diffBase];
    }

    /**
     * @return list<string>
     */
    private function resolveExistingRelativePaths(string $stdout, string $repoRoot): array
    {
        $lines = preg_split("/\r\n|\n|\r/", trim($stdout));
        if (false === $lines) {
            return [];
        }

        $paths = [];
        foreach ($lines as $relative) {
            $relative = trim($relative);
            if ('' === $relative) {
                continue;
            }

            $candidate = $repoRoot.\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $relative);
            $real = realpath($candidate);
            if (false !== $real && is_file($real)) {
                $paths[] = $real;
            }
        }

        $paths = array_values(array_unique($paths));
        sort($paths, \SORT_STRING);

        return $paths;
    }

    /**
     * @param list<string> $args
     *
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runGit(array $args, string $cwd): array
    {
        $command = array_merge(['git'], $args);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, $cwd);
        if (!\is_resource($process)) {
            throw new DiscoveryException('Failed to start git process.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [
            'exitCode' => $exitCode,
            'stdout' => false === $stdout ? '' : $stdout,
            'stderr' => false === $stderr ? '' : $stderr,
        ];
    }
}
