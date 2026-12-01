<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Exception;

/**
 * Thrown when an invalid CLI argument, dialect, severity, or format value is supplied.
 *
 * @api
 */
final class InvalidInputException extends \InvalidArgumentException implements SafeMigrationsExceptionInterface
{
}
