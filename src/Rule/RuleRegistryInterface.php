<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;

/**
 * Resolves built-in and custom rules for a target SQL dialect and disabled rule list.
 *
 * @internal
 */
interface RuleRegistryInterface
{
    /**
     * @param list<RuleInterface> $customRules
     */
    public function withAdditionalRules(array $customRules): self;

    /**
     * @return list<RuleInterface>
     */
    public function all(): array;

    /**
     * @param list<string> $disabledRules
     *
     * @return list<RuleInterface>
     */
    public function forDialect(Dialect $dialect, array $disabledRules = []): array;

    /**
     * @return list<string>
     */
    public function suppressibleRuleIds(): array;
}
