<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\Violation;

/**
 * Contract for built-in and custom migration safety rules.
 *
 * @api
 */
interface RuleInterface
{
    public function id(): string;

    public function title(): string;

    public function description(): string;

    public function defaultSeverity(): Severity;

    public function supports(Dialect $dialect): bool;

    /**
     * @return iterable<Violation>
     */
    public function analyze(MigrationContext $context): iterable;
}
