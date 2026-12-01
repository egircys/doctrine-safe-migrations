<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Cli;

use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;

/**
 * Registers commands across Symfony Console 5.4, 6.4, 7.x, and 8.x.
 *
 * Calls Application::addCommand() when available (Symfony 7.4+ / 8.x)
 * and falls back to Application::add() on Symfony 5.4-7.3.
 *
 * @internal
 */
final readonly class CommandRegistrar
{
    public static function register(ConsoleApplication $application, Command $command): void
    {
        $method = self::hasMethod($application, 'addCommand') ? 'addCommand' : 'add';
        (new \ReflectionMethod($application, $method))->invoke($application, $command);
    }

    private static function hasMethod(object $object, string $method): bool
    {
        return method_exists($object, $method);
    }
}
