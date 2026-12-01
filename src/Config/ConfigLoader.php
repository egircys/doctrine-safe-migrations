<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Config;

use Egircys\DoctrineSafeMigrations\Exception\InvalidConfigurationException;

/**
 * @internal
 */
final readonly class ConfigLoader implements ConfigLoaderInterface
{
    public function load(string $filePath): Config
    {
        if (!is_file($filePath)) {
            throw new InvalidConfigurationException(\sprintf('Configuration file does not exist: "%s".', $filePath));
        }

        try {
            $loaded = (static fn (string $path): mixed => require $path)($filePath);
        } catch (InvalidConfigurationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new InvalidConfigurationException(\sprintf('Failed to load configuration file "%s": %s', $filePath, $e->getMessage()), 0, $e);
        }

        if (!$loaded instanceof Config) {
            throw new InvalidConfigurationException(\sprintf('Configuration file "%s" must return an instance of %s, got %s.', $filePath, Config::class, get_debug_type($loaded)));
        }

        return $loaded;
    }
}
