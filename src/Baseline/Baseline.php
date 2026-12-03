<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Baseline;

use Egircys\DoctrineSafeMigrations\Result\Violation;

/**
 * @internal
 */
final readonly class Baseline
{
    /**
     * @param list<BaselineEntry> $entries
     */
    public function __construct(
        public array $entries,
    ) {
    }

    /**
     * Total number of individual findings represented by this baseline (sum of entry counts).
     */
    public function totalFindings(): int
    {
        $total = 0;
        foreach ($this->entries as $entry) {
            $total += $entry->count;
        }

        return $total;
    }

    /**
     * @param list<Violation> $violations
     */
    public static function fromFindings(array $violations): self
    {
        /** @var array<string, array{file: string, ruleId: string, fingerprint: string, count: int}> $grouped */
        $grouped = [];

        foreach ($violations as $violation) {
            if ($violation->isInvalidSuppression) {
                continue;
            }

            $file = BaselineEntry::normalizePath($violation->filePath);
            $key = BaselineEntry::makeKey($file, $violation->ruleId, $violation->fingerprint);

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'file' => $file,
                    'ruleId' => $violation->ruleId,
                    'fingerprint' => $violation->fingerprint,
                    'count' => 1,
                ];
            } else {
                ++$grouped[$key]['count'];
            }
        }

        ksort($grouped, \SORT_STRING);

        $entries = [];
        foreach ($grouped as $item) {
            $entries[] = new BaselineEntry(
                file: $item['file'],
                ruleId: $item['ruleId'],
                fingerprint: $item['fingerprint'],
                count: $item['count'],
            );
        }

        return new self($entries);
    }

    /**
     * Partitions violations into active violations and violations matched by this baseline.
     *
     * @param list<Violation> $violations
     *
     * @return array{active: list<Violation>, baselined: list<Violation>}
     */
    public function partition(array $violations): array
    {
        /** @var array<string, int> $remaining */
        $remaining = [];
        foreach ($this->entries as $entry) {
            $key = $entry->key();
            $remaining[$key] = ($remaining[$key] ?? 0) + $entry->count;
        }

        $active = [];
        $baselined = [];

        foreach ($violations as $violation) {
            if ($violation->isInvalidSuppression) {
                $active[] = $violation;
                continue;
            }

            $key = BaselineEntry::makeKey($violation->filePath, $violation->ruleId, $violation->fingerprint);
            if (isset($remaining[$key]) && $remaining[$key] > 0) {
                --$remaining[$key];
                $baselined[] = $violation;
            } else {
                $active[] = $violation;
            }
        }

        return [
            'active' => $active,
            'baselined' => $baselined,
        ];
    }
}
