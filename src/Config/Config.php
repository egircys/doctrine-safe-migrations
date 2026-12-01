<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Config;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Exception\InvalidConfigurationException;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;

/**
 * Immutable, strongly typed PHP configuration builder for doctrine-safe-migrations.php.
 *
 * @api
 */
final readonly class Config
{
    /**
     * @param non-empty-list<string>|null $paths
     * @param list<string>                $disabledRules
     * @param list<RuleInterface>         $customRules
     */
    private function __construct(
        private ?array $paths = null,
        private ?Dialect $dialect = null,
        private ?Severity $failLevel = null,
        private ?string $baselinePath = null,
        private bool $hasExplicitBaseline = false,
        private ?bool $failOnUnanalyzed = null,
        private array $disabledRules = [],
        private array $customRules = [],
    ) {
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * @param list<string> $paths
     */
    public function withPaths(array $paths): self
    {
        $normalized = [];
        foreach ($paths as $path) {
            $trimmed = trim($path);
            if ('' === $trimmed) {
                throw new InvalidConfigurationException('Config::withPaths() entries must be non-empty path strings.');
            }
            $normalized[] = $trimmed;
        }

        if ([] === $normalized) {
            throw new InvalidConfigurationException('Config::withPaths() requires at least one path.');
        }

        return new self(
            paths: $normalized,
            dialect: $this->dialect,
            failLevel: $this->failLevel,
            baselinePath: $this->baselinePath,
            hasExplicitBaseline: $this->hasExplicitBaseline,
            failOnUnanalyzed: $this->failOnUnanalyzed,
            disabledRules: $this->disabledRules,
            customRules: $this->customRules,
        );
    }

    public function withDialect(Dialect $dialect): self
    {
        return new self(
            paths: $this->paths,
            dialect: $dialect,
            failLevel: $this->failLevel,
            baselinePath: $this->baselinePath,
            hasExplicitBaseline: $this->hasExplicitBaseline,
            failOnUnanalyzed: $this->failOnUnanalyzed,
            disabledRules: $this->disabledRules,
            customRules: $this->customRules,
        );
    }

    public function withFailLevel(Severity $severity): self
    {
        return new self(
            paths: $this->paths,
            dialect: $this->dialect,
            failLevel: $severity,
            baselinePath: $this->baselinePath,
            hasExplicitBaseline: $this->hasExplicitBaseline,
            failOnUnanalyzed: $this->failOnUnanalyzed,
            disabledRules: $this->disabledRules,
            customRules: $this->customRules,
        );
    }

    public function withBaseline(?string $baselinePath): self
    {
        $normalized = null !== $baselinePath ? trim($baselinePath) : null;
        if ('' === $normalized) {
            throw new InvalidConfigurationException('Config::withBaseline() path must be a non-empty string or null.');
        }

        return new self(
            paths: $this->paths,
            dialect: $this->dialect,
            failLevel: $this->failLevel,
            baselinePath: $normalized,
            hasExplicitBaseline: true,
            failOnUnanalyzed: $this->failOnUnanalyzed,
            disabledRules: $this->disabledRules,
            customRules: $this->customRules,
        );
    }

    public function withFailOnUnanalyzed(bool $fail = true): self
    {
        return new self(
            paths: $this->paths,
            dialect: $this->dialect,
            failLevel: $this->failLevel,
            baselinePath: $this->baselinePath,
            hasExplicitBaseline: $this->hasExplicitBaseline,
            failOnUnanalyzed: $fail,
            disabledRules: $this->disabledRules,
            customRules: $this->customRules,
        );
    }

    /**
     * @param list<string> $ruleIds
     */
    public function disableRules(array $ruleIds): self
    {
        $merged = $this->disabledRules;
        foreach ($ruleIds as $ruleId) {
            $normalized = strtolower(trim($ruleId));
            if ('' === $normalized) {
                throw new InvalidConfigurationException('Config::disableRules() entries must be non-empty rule IDs.');
            }
            if (!\in_array($normalized, $merged, true)) {
                $merged[] = $normalized;
            }
        }

        return new self(
            paths: $this->paths,
            dialect: $this->dialect,
            failLevel: $this->failLevel,
            baselinePath: $this->baselinePath,
            hasExplicitBaseline: $this->hasExplicitBaseline,
            failOnUnanalyzed: $this->failOnUnanalyzed,
            disabledRules: $merged,
            customRules: $this->customRules,
        );
    }

    public function addRules(RuleInterface ...$rules): self
    {
        $merged = $this->customRules;
        foreach ($rules as $rule) {
            if ('' === trim($rule->id())) {
                throw new InvalidConfigurationException('Custom rules added via Config::addRules() must return a non-empty rule ID.');
            }
            $merged[] = $rule;
        }

        return new self(
            paths: $this->paths,
            dialect: $this->dialect,
            failLevel: $this->failLevel,
            baselinePath: $this->baselinePath,
            hasExplicitBaseline: $this->hasExplicitBaseline,
            failOnUnanalyzed: $this->failOnUnanalyzed,
            disabledRules: $this->disabledRules,
            customRules: $merged,
        );
    }

    /**
     * @return non-empty-list<string>|null
     */
    public function paths(): ?array
    {
        return $this->paths;
    }

    public function dialect(): ?Dialect
    {
        return $this->dialect;
    }

    public function failLevel(): ?Severity
    {
        return $this->failLevel;
    }

    public function baselinePath(): ?string
    {
        return $this->baselinePath;
    }

    public function hasExplicitBaseline(): bool
    {
        return $this->hasExplicitBaseline;
    }

    public function failOnUnanalyzed(): ?bool
    {
        return $this->failOnUnanalyzed;
    }

    /**
     * @return list<string>
     */
    public function disabledRules(): array
    {
        return $this->disabledRules;
    }

    /**
     * @return list<RuleInterface>
     */
    public function customRules(): array
    {
        return $this->customRules;
    }
}
