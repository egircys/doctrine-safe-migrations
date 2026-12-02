<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast\Model;

/**
 * Possible object references retained by the same migration instance across lifecycle methods.
 *
 * These facts only trigger coverage diagnostics; they never establish executed SQL or safety.
 *
 * @internal
 */
final readonly class MigrationPropertyReferences
{
    /**
     * @param array<string, true> $connections
     * @param array<string, true> $schemas
     * @param array<string, true> $schemaCollections
     * @param array<string, true> $migrations
     * @param array<string, true> $sqlCallables
     */
    public function __construct(
        public array $connections = [],
        public array $schemas = [],
        public array $schemaCollections = [],
        public array $migrations = [],
        public array $sqlCallables = [],
    ) {
    }
}
