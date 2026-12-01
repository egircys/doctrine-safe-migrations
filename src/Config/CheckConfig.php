<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Config;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * @internal
 */
final readonly class CheckConfig
{
    /**
     * @param list<string>        $disabledRules
     * @param list<RuleInterface> $customRules
     */
    public function __construct(
        public Dialect $dialect = Dialect::PostgreSQL,
        public Severity $failLevel = Severity::High,
        public bool $failOnUnanalyzed = false,
        public ?string $workingDirectory = null,
        public array $disabledRules = [],
        public array $customRules = [],
    ) {
    }
}
