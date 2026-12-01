<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast\Model;

use Egircys\DoctrineSafeMigrations\Ast\TransactionalState;

/**
 * @internal
 */
final readonly class ExtractedMigration
{
    /**
     * @param list<ExtractedSqlCall>   $sqlCalls
     * @param list<InlineSuppression>  $suppressions
     * @param list<InvalidSuppression> $invalidSuppressions
     */
    public function __construct(
        public string $className,
        public int $classLine,
        public int $upMethodLine,
        public TransactionalState $transactionalState,
        public array $sqlCalls,
        public array $suppressions,
        public array $invalidSuppressions,
    ) {
    }
}
