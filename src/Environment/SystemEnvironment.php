<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Environment;

/**
 * @internal
 */
final readonly class SystemEnvironment implements EnvironmentInterface
{
    public function get(string $name): ?string
    {
        $value = getenv($name);

        return false !== $value ? $value : null;
    }
}
