<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Exception;

/**
 * Thrown when a doctrine-safe-migrations.php configuration file or Config builder call is invalid.
 *
 * @api
 */
final class InvalidConfigurationException extends \RuntimeException implements SafeMigrationsExceptionInterface
{
}
