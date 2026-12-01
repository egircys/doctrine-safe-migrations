<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Enum;

use Egircys\DoctrineSafeMigrations\Exception\InvalidInputException;

/**
 * Severity level of a migration safety violation.
 *
 * @api
 */
enum Severity: string
{
    case Warning = 'warning';
    case High = 'high';
    case Critical = 'critical';

    public static function fromInput(string $value): self
    {
        $normalized = strtolower(trim($value));

        return match ($normalized) {
            'warning' => self::Warning,
            'high' => self::High,
            'critical' => self::Critical,
            default => throw new InvalidInputException(\sprintf('Unsupported severity/fail-level "%s". Allowed values: critical, high, warning.', $value)),
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Warning => 1,
            self::High => 2,
            self::Critical => 3,
        };
    }

    public function meetsOrExceeds(self $threshold): bool
    {
        return $this->rank() >= $threshold->rank();
    }

    /**
     * @internal
     */
    public function sarifLevel(): string
    {
        return match ($this) {
            self::Warning => 'warning',
            self::High, self::Critical => 'error',
        };
    }

    /**
     * @internal
     */
    public function githubCommand(): string
    {
        return match ($this) {
            self::Warning => 'warning',
            self::High, self::Critical => 'error',
        };
    }
}
