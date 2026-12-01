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
        $topLevelResult = $this->runGit(['rev-parse', '--show-toplevel'], $workingDirectory);
        if (0 !== $topLevelResult['exitCode']) {
            throw new DiscoveryException(\sprintf('Unable to resolve git repository root for --diff-base="%s": %s', $diffBase, trim($topLevelResult['stderr'])));
        }

        $repoRoot = trim($topLevelResult['stdout']);

        $verifyResult = $this->runGit(['rev-parse', '--verify', $diffBase], $repoRoot);
        if (0 !== $verifyResult['exitCode']) {
            throw new DiscoveryException(\sprintf('Invalid git ref for --diff-base="%s": %s', $diffBase, trim($verifyResult['stderr'])));
        }

        $mergeBaseResult = $this->runGit(['merge-base', $diffBase, 'HEAD'], $repoRoot);
        if (0 === $mergeBaseResult['exitCode'] && '' !== trim($mergeBaseResult['stdout'])) {
            $baseCommit = trim($mergeBaseResult['stdout']);
            $diffResult = $this->runGit(['diff', '--name-only', '--diff-filter=ACMR', $baseCommit], $repoRoot);
        } else {
            $diffResult = $this->runGit(['diff', '--name-only', '--diff-filter=ACMR', $diffBase.'...HEAD'], $repoRoot);
        }

        if (0 !== $diffResult['exitCode']) {
            throw new DiscoveryException(\sprintf('git diff failed for --diff-base="%s": %s', $diffBase, trim($diffResult['stderr'])));
        }

        $lines = preg_split("/\r\n|\n|\r/", trim($diffResult['stdout']));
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
