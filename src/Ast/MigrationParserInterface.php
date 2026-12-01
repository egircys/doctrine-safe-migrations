<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast;

use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedMigration;

/**
 * Parses a Doctrine migration PHP file or source string into extracted SQL calls and metadata.
 *
 * @internal
 */
interface MigrationParserInterface
{
    /**
     * @param list<string> $knownRuleIds
     */
    public function parseFile(string $filePath, array $knownRuleIds = []): ?ExtractedMigration;

    /**
     * @param list<string> $knownRuleIds
     */
    public function parseSource(string $source, string $filePath, array $knownRuleIds = []): ?ExtractedMigration;
}
