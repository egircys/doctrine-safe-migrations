<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;

/**
 * @internal
 */
final readonly class RuleRegistry implements RuleRegistryInterface
{
    /** @var list<RuleInterface> */
    private array $rules;

    /**
     * @param iterable<RuleInterface> $rules
     */
    public function __construct(iterable $rules)
    {
        $list = [];
        foreach ($rules as $rule) {
            $list[] = $rule;
        }
        $this->rules = $list;
    }

    public function withAdditionalRules(array $customRules): self
    {
        if ([] === $customRules) {
            return $this;
        }

        return new self(array_merge($this->rules, $customRules));
    }

    public function all(): array
    {
        return $this->rules;
    }

    public function forDialect(Dialect $dialect, array $disabledRules = []): array
    {
        $disabledSet = array_flip(array_map(strtolower(...), $disabledRules));

        return array_values(array_filter(
            $this->rules,
            static fn (RuleInterface $rule): bool => $rule->supports($dialect)
                && !isset($disabledSet[strtolower($rule->id())]),
        ));
    }

    public function suppressibleRuleIds(): array
    {
        $ids = array_map(
            static fn (RuleInterface $rule): string => strtolower($rule->id()),
            $this->rules,
        );

        $ids[] = DiagnosticRules::UNANALYZED_SQL;

        return array_values(array_unique($ids));
    }
}
