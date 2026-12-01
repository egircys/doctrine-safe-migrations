<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Baseline;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Exception\BaselineException;

/**
 * @internal
 */
final readonly class BaselineStorage implements BaselineRepositoryInterface
{
    public const SCHEMA_VERSION = 2;

    public function load(string $filePath): Baseline
    {
        if (!is_file($filePath)) {
            throw new BaselineException(\sprintf('Baseline file does not exist: "%s".', $filePath));
        }

        $raw = @file_get_contents($filePath);
        if (false === $raw) {
            throw new BaselineException(\sprintf('Unable to read baseline file "%s".', $filePath));
        }

        try {
            $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new BaselineException(\sprintf('Invalid JSON in baseline file "%s": %s', $filePath, $e->getMessage()), 0, $e);
        }

        if (!\is_array($decoded) || !isset($decoded['entries']) || !\is_array($decoded['entries'])) {
            throw new BaselineException(\sprintf('Malformed baseline file "%s": expected top-level "entries" array.', $filePath));
        }

        if (!isset($decoded['version']) || self::SCHEMA_VERSION !== $decoded['version']) {
            throw new BaselineException(\sprintf('Unsupported baseline version in "%s". Expected version %d. Identifier matching and fingerprints have changed; review findings with --no-baseline before regenerating the baseline.', $filePath, self::SCHEMA_VERSION));
        }

        $entries = [];
        foreach ($decoded['entries'] as $index => $item) {
            if (
                !\is_array($item)
                || !isset($item['file'], $item['ruleId'], $item['fingerprint'])
                || !\is_string($item['file'])
                || !\is_string($item['ruleId'])
                || !\is_string($item['fingerprint'])
            ) {
                throw new BaselineException(\sprintf('Malformed baseline entry at index %d in "%s".', (int) $index, $filePath));
            }

            $count = 1;
            if (isset($item['count'])) {
                if (!\is_int($item['count']) || $item['count'] < 1) {
                    throw new BaselineException(\sprintf('Invalid baseline entry count at index %d in "%s".', (int) $index, $filePath));
                }
                $count = $item['count'];
            }

            $entries[] = new BaselineEntry(
                file: $item['file'],
                ruleId: $item['ruleId'],
                fingerprint: $item['fingerprint'],
                count: $count,
            );
        }

        return new Baseline($entries);
    }

    public function save(string $filePath, Baseline $baseline, Dialect $dialect): void
    {
        $payload = [
            'version' => self::SCHEMA_VERSION,
            'dialect' => $dialect->value,
            'entries' => array_map(
                static fn (BaselineEntry $entry): array => $entry->toArray(),
                $baseline->entries,
            ),
        ];

        $json = json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";

        $directory = \dirname($filePath);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new BaselineException(\sprintf('Unable to create directory for baseline file "%s".', $filePath));
        }

        if (false === @file_put_contents($filePath, $json)) {
            throw new BaselineException(\sprintf('Unable to write baseline file "%s".', $filePath));
        }
    }

    public function filter(array $violations, Baseline $baseline): array
    {
        return $baseline->partition($violations);
    }
}
