<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Environment;

/**
 * @internal
 */
interface EnvironmentInterface
{
    public function get(string $name): ?string;
}
