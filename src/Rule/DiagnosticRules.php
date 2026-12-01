<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Rule;

use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Result\RuleMetadata;

/**
 * @internal
 */
final readonly class DiagnosticRules
{
    public const UNANALYZED_SQL = 'analysis.unanalyzed-sql';
    public const INVALID_SUPPRESSION = 'analysis.invalid-suppression';

    /**
     * @return list<RuleMetadata>
     */
    public static function metadata(): array
    {
        return [
            new RuleMetadata(
                id: self::UNANALYZED_SQL,
                title: 'Incomplete analysis of SQL or migration execution',
                description: 'Dynamic SQL, unsupported SQL syntax, or an unexamined execution path prevents complete static analysis. Recognized operations are still checked.',
                defaultSeverity: Severity::Warning,
            ),
            new RuleMetadata(
                id: self::INVALID_SUPPRESSION,
                title: 'Invalid inline suppression comment',
                description: 'Inline suppression directive is missing a mandatory "-- <reason>" explanation or references an unknown rule ID.',
                defaultSeverity: Severity::High,
            ),
        ];
    }
}
