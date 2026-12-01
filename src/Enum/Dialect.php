<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Enum;

use Egircys\DoctrineSafeMigrations\Exception\InvalidInputException;

/**
 * Target SQL dialect for static migration analysis.
 *
 * @api
 */
enum Dialect: string
{
    case PostgreSQL = 'postgresql';
    case MySQL = 'mysql';
    case MariaDB = 'mariadb';

    public static function fromInput(string $value): self
    {
        $normalized = strtolower(trim($value));

        return match ($normalized) {
            'postgresql', 'postgres', 'pgsql', 'pg' => self::PostgreSQL,
            'mysql' => self::MySQL,
            'mariadb' => self::MariaDB,
            default => throw new InvalidInputException(\sprintf('Unsupported dialect "%s". Allowed values: postgresql, mysql, mariadb.', $value)),
        };
    }

    public function isMysqlFamily(): bool
    {
        return self::MySQL === $this || self::MariaDB === $this;
    }
}
