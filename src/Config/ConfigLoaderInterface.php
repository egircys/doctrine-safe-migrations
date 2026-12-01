<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Config;

/**
 * @internal
 */
interface ConfigLoaderInterface
{
    public function load(string $filePath): Config;
}
