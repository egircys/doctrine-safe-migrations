<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Baseline;

/**
 * @internal
 */
final readonly class BaselineEntry
{
    public function __construct(
        public string $file,
        public string $ruleId,
        public string $fingerprint,
        public int $count = 1,
    ) {
    }

    public function key(): string
    {
        return self::makeKey($this->file, $this->ruleId, $this->fingerprint);
    }

    public static function makeKey(string $file, string $ruleId, string $fingerprint): string
    {
        return self::normalizePath($file).'|'.$ruleId.'|'.$fingerprint;
    }

    public static function normalizePath(string $path): string
    {
        return ltrim(str_replace('\\', '/', $path), './');
    }

    /**
     * @return array{file: string, ruleId: string, fingerprint: string, count: int}
     */
    public function toArray(): array
    {
        return [
            'file' => self::normalizePath($this->file),
            'ruleId' => $this->ruleId,
            'fingerprint' => $this->fingerprint,
            'count' => $this->count,
        ];
    }
}
