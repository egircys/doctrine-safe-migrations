<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;

/**
 * Conservatively detects provably always-true (tautological) WHERE predicates on UPDATE/DELETE.
 *
 * Uses SQL 3-valued logic ('true', 'false', 'unknown', or null for data-dependent) so NULL/UNKNOWN
 * predicates like `WHERE NOT NULL` or `WHERE NOT (1 = NULL)` never falsely flip to 'true'.
 * Mixed conjunctive predicates like `WHERE 1 = 1 AND user_id = 42` return false because
 * `user_id = 42` still bounds the rows.
 *
 * @internal
 */
final readonly class WhereClauseAnalyzer
{
    private const TERMINATING_KEYWORDS = [
        'RETURNING',
        'ORDER',
        'LIMIT',
        'GROUP',
        'HAVING',
        'FOR',
        'INTO',
        'UNION',
        'INTERSECT',
        'EXCEPT',
        'OFFSET',
        'FETCH',
        'WINDOW',
    ];

    /**
     * @param list<Token> $queryTokens
     */
    public function isProvablyTautological(array $queryTokens, Dialect $dialect = Dialect::PostgreSQL): bool
    {
        $predicate = $this->extractWherePredicate($queryTokens);
        if ([] === $predicate) {
            return false;
        }

        return 'true' === $this->evaluateOr($predicate, $dialect);
    }

    /**
     * @param list<Token> $tokens
     *
     * @return list<Token>
     */
    private function extractWherePredicate(array $tokens): array
    {
        $count = \count($tokens);
        $depth = 0;
        $whereIndex = null;

        for ($i = 0; $i < $count; ++$i) {
            if (TokenType::LParen === $tokens[$i]->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $tokens[$i]->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 === $depth && !$tokens[$i]->isConditional && $tokens[$i]->isKeyword('WHERE')) {
                $whereIndex = $i;
                break;
            }
        }

        if (null === $whereIndex) {
            return [];
        }

        $predicate = [];
        $depth = 0;
        for ($i = $whereIndex + 1; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (TokenType::LParen === $token->type) {
                ++$depth;
                $predicate[] = $token;
                continue;
            }
            if (TokenType::RParen === $token->type) {
                $depth = max(0, $depth - 1);
                $predicate[] = $token;
                continue;
            }
            if (0 === $depth && TokenType::Word === $token->type && \in_array($token->upper, self::TERMINATING_KEYWORDS, true)) {
                break;
            }
            $predicate[] = $token;
        }

        return $predicate;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return 'true'|'false'|'unknown'|null
     */
    private function evaluateOr(array $tokens, Dialect $dialect): ?string
    {
        $tokens = $this->stripOuterParentheses($tokens);
        if ([] === $tokens) {
            return null;
        }

        $branches = $this->splitTopLevelKeyword($tokens, 'OR');
        if (\count($branches) > 1) {
            $allFalse = true;
            $hasUnknown = false;
            /** @var array<string, array{null: bool, notNull: bool}> $nullChecks */
            $nullChecks = [];

            foreach ($branches as $branch) {
                $result = $this->evaluateAnd($branch, $dialect);
                if ('true' === $result) {
                    return 'true';
                }
                if ('unknown' === $result) {
                    $hasUnknown = true;
                    $allFalse = false;
                } elseif ('false' !== $result) {
                    $allFalse = false;
                }

                $nullCheck = $this->matchColumnNullCheck($branch, $dialect);
                if (null !== $nullCheck) {
                    $col = $nullCheck['column'];
                    $nullChecks[$col] ??= ['null' => false, 'notNull' => false];
                    if ($nullCheck['isNotNull']) {
                        $nullChecks[$col]['notNull'] = true;
                    } else {
                        $nullChecks[$col]['null'] = true;
                    }
                    if ($nullChecks[$col]['null'] && $nullChecks[$col]['notNull']) {
                        return 'true';
                    }
                }
            }

            if ($allFalse) {
                return 'false';
            }

            return $hasUnknown ? null : null;
        }

        return $this->evaluateAnd($tokens, $dialect);
    }

    /**
     * @param list<Token> $tokens
     *
     * @return 'true'|'false'|'unknown'|null
     */
    private function evaluateAnd(array $tokens, Dialect $dialect): ?string
    {
        $tokens = $this->stripOuterParentheses($tokens);
        if ([] === $tokens) {
            return null;
        }

        $branches = $this->splitTopLevelKeyword($tokens, 'AND');
        if (\count($branches) > 1) {
            $allTrue = true;
            $hasUnknown = false;
            foreach ($branches as $branch) {
                $result = $this->evaluateUnary($branch, $dialect);
                if ('false' === $result) {
                    return 'false';
                }
                if ('unknown' === $result) {
                    $hasUnknown = true;
                    $allTrue = false;
                } elseif ('true' !== $result) {
                    $allTrue = false;
                }
            }

            if ($allTrue) {
                return 'true';
            }

            return $hasUnknown ? null : null;
        }

        return $this->evaluateUnary($tokens, $dialect);
    }

    /**
     * @param list<Token> $tokens
     *
     * @return 'true'|'false'|'unknown'|null
     */
    private function evaluateUnary(array $tokens, Dialect $dialect): ?string
    {
        $hadOuterParens = $this->hasWrappingParentheses($tokens);
        $stripped = $this->stripOuterParentheses($tokens);
        if ([] === $stripped) {
            return null;
        }

        // Parenthesized expression may contain OR / AND inside AND (e.g. `(1 = 1 OR id = 5) AND TRUE`).
        if ($hadOuterParens) {
            return $this->evaluateOr($stripped, $dialect);
        }

        if ($stripped[0]->isKeyword('NOT') && \count($stripped) > 1) {
            return $this->negate($this->evaluateOr(\array_slice($stripped, 1), $dialect));
        }

        if ($dialect->isMysqlFamily() && TokenType::Operator === $stripped[0]->type && '!' === $stripped[0]->value && \count($stripped) > 1) {
            $operand = \array_slice($stripped, 1);
            // ! binds more tightly than comparisons; do not treat !a = b as !(a = b).
            if (!$this->hasWrappingParentheses($operand) && null === $this->parseConstantLiteral($operand)) {
                return null;
            }

            return $this->negate($this->evaluateUnary($operand, $dialect));
        }

        return $this->evaluateAtom($stripped, $dialect);
    }

    /**
     * @param 'true'|'false'|'unknown'|null $value
     *
     * @return 'true'|'false'|'unknown'|null
     */
    private function negate(?string $value): ?string
    {
        return match ($value) {
            'true' => 'false',
            'false' => 'true',
            'unknown' => 'unknown',
            default => null,
        };
    }

    /**
     * @param list<Token> $tokens
     *
     * @return 'true'|'false'|'unknown'|null
     */
    private function evaluateAtom(array $tokens, Dialect $dialect): ?string
    {
        $tokens = $this->stripOuterParentheses($tokens);
        $count = \count($tokens);
        if (0 === $count) {
            return null;
        }

        // Single boolean, numeric, or NULL literal: WHERE TRUE, WHERE FALSE, WHERE 1, WHERE 0, WHERE NULL
        $singleLiteral = $this->parseConstantLiteral($tokens);
        if (null !== $singleLiteral) {
            return match ($singleLiteral['kind']) {
                'bool' => $singleLiteral['value'] ? 'true' : 'false',
                'number' => '0' !== $singleLiteral['value'] ? 'true' : 'false',
                'null' => 'unknown',
                default => null,
            };
        }

        // Constant IS [NOT] NULL / TRUE / FALSE
        $isPos = $this->findTopLevelKeyword($tokens, 'IS');
        if (null !== $isPos && $isPos > 0) {
            $left = $this->parseConstantLiteral(\array_slice($tokens, 0, $isPos));
            if (null !== $left) {
                $rhsIndex = $isPos + 1;
                $negated = false;
                if (isset($tokens[$rhsIndex]) && $tokens[$rhsIndex]->isKeyword('NOT')) {
                    $negated = true;
                    ++$rhsIndex;
                }
                if ($rhsIndex + 1 === $count) {
                    $rhs = $tokens[$rhsIndex];
                    if ($rhs->isKeyword('NULL')) {
                        $isNull = 'null' === $left['kind'];

                        return ($negated ? !$isNull : $isNull) ? 'true' : 'false';
                    }
                    if ($rhs->isKeyword('TRUE') || $rhs->isKeyword('FALSE')) {
                        $leftBool = $this->literalAsBoolean($left, $dialect);
                        if (null === $leftBool) {
                            return null;
                        }
                        $expected = $rhs->isKeyword('TRUE');
                        $matches = 'null' !== $left['kind'] && $leftBool === $expected;

                        return ($negated ? !$matches : $matches) ? 'true' : 'false';
                    }
                }
            }
        }

        // Binary constant comparison: 1 = 1, 'a' = 'a', 1 <=> 1, NULL <=> NULL, 1 <> 2, 2 > 1, etc.
        $opInfo = $this->findTopLevelComparisonOperator($tokens);
        if (null === $opInfo) {
            return null;
        }

        $left = $this->parseConstantLiteral(\array_slice($tokens, 0, $opInfo['index']));
        $right = $this->parseConstantLiteral(\array_slice($tokens, $opInfo['index'] + 1));
        if (null === $left || null === $right) {
            return null;
        }

        if ('<=>' === $opInfo['operator']) {
            if ('null' === $left['kind'] && 'null' === $right['kind']) {
                return 'true';
            }
            if ('null' === $left['kind'] || 'null' === $right['kind']) {
                return 'false';
            }
        }

        if ('null' === $left['kind'] || 'null' === $right['kind']) {
            // SQL 3-valued logic: any =/<>/< comparison with NULL yields UNKNOWN, NOT FALSE.
            return 'unknown';
        }

        if ($left['kind'] !== $right['kind']) {
            return null;
        }

        if ('string' === $left['kind'] && 'string' === $right['kind']) {
            // Different literals can compare equally under the server's collation. Only
            // identical SQL spelling establishes equality without knowing that setting.
            if ($left['value'] !== $right['value']) {
                return null;
            }
            $comparison = 0;
        } elseif ('number' === $left['kind'] && 'number' === $right['kind']) {
            $comparison = $this->compareExactNumbers($left['value'], $right['value']);
        } elseif ('bool' === $left['kind'] && 'bool' === $right['kind']) {
            $comparison = $left['value'] <=> $right['value'];
        } else {
            return null;
        }

        $boolResult = match ($opInfo['operator']) {
            '=', '<=>' => 0 === $comparison,
            '<>', '!=' => 0 !== $comparison,
            '<' => $comparison < 0,
            '<=' => $comparison <= 0,
            '>' => $comparison > 0,
            '>=' => $comparison >= 0,
            default => null,
        };

        return null === $boolResult ? null : ($boolResult ? 'true' : 'false');
    }

    /**
     * @param array{kind: 'bool', value: bool}|array{kind: 'number', value: string}|array{kind: 'string', value: string}|array{kind: 'null', value: null} $literal
     */
    private function literalAsBoolean(array $literal, Dialect $dialect): ?bool
    {
        return match ($literal['kind']) {
            'bool' => $literal['value'],
            'null' => false,
            'number' => $dialect->isMysqlFamily() ? '0' !== $literal['value'] : null,
            default => null,
        };
    }

    /**
     * @param list<Token> $tokens
     *
     * @return array{column: string, isNotNull: bool}|null
     */
    private function matchColumnNullCheck(array $tokens, Dialect $dialect): ?array
    {
        $tokens = $this->stripOuterParentheses($tokens);
        $count = \count($tokens);
        if ($count < 3) {
            return null;
        }

        $isPos = $this->findTopLevelKeyword($tokens, 'IS');
        if (null === $isPos || $isPos < 1) {
            return null;
        }

        $isNotNull = false;
        if ($isPos + 2 === $count && $tokens[$isPos + 1]->isKeyword('NULL')) {
            $isNotNull = false;
        } elseif ($isPos + 3 === $count && $tokens[$isPos + 1]->isKeyword('NOT') && $tokens[$isPos + 2]->isKeyword('NULL')) {
            $isNotNull = true;
        } else {
            return null;
        }

        $lhs = \array_slice($tokens, 0, $isPos);
        $parts = [];
        foreach ($lhs as $index => $token) {
            if (0 === $index % 2) {
                if (!$token->isWordOrIdentifier() || $token->isKeyword('NULL') || $token->isKeyword('TRUE') || $token->isKeyword('FALSE')) {
                    return null;
                }
                $parts[] = $token->identifierName();
            } elseif (TokenType::Dot !== $token->type) {
                return null;
            }
        }
        if ([] === $parts || 0 === \count($lhs) % 2) {
            return null;
        }

        $normalized = MigrationContext::normalizeTableName(implode('.', $parts), $dialect);
        if ($dialect->isMysqlFamily()) {
            $normalized = strtolower($normalized);
        }

        return [
            'column' => $normalized,
            'isNotNull' => $isNotNull,
        ];
    }

    /**
     * @param list<Token> $tokens
     *
     * @return array{kind: 'bool', value: bool}|array{kind: 'number', value: string}|array{kind: 'string', value: string}|array{kind: 'null', value: null}|null
     */
    private function parseConstantLiteral(array $tokens): ?array
    {
        $tokens = $this->stripOuterParentheses($tokens);
        $count = \count($tokens);
        if (1 === $count) {
            $token = $tokens[0];
            if ($token->isKeyword('TRUE')) {
                return ['kind' => 'bool', 'value' => true];
            }
            if ($token->isKeyword('FALSE')) {
                return ['kind' => 'bool', 'value' => false];
            }
            if ($token->isKeyword('NULL')) {
                return ['kind' => 'null', 'value' => null];
            }
            if (TokenType::Number === $token->type) {
                $number = $this->normalizeExactNumber($token->value);

                return null === $number ? null : ['kind' => 'number', 'value' => $number];
            }
            if (TokenType::StringLiteral === $token->type) {
                return ['kind' => 'string', 'value' => $token->raw];
            }

            return null;
        }

        if (
            2 === $count
            && TokenType::Operator === $tokens[0]->type
            && ('-' === $tokens[0]->value || '+' === $tokens[0]->value)
            && TokenType::Number === $tokens[1]->type
        ) {
            $number = $this->normalizeExactNumber($tokens[0]->value.$tokens[1]->value);

            return null === $number ? null : ['kind' => 'number', 'value' => $number];
        }

        return null;
    }

    private function normalizeExactNumber(string $number): ?string
    {
        if (1 !== preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]+))?$/D', $number, $parts)) {
            return null;
        }

        $integer = ltrim($parts[2], '0');
        $integer = '' === $integer ? '0' : $integer;
        $fraction = rtrim($parts[3] ?? '', '0');
        $negative = '-' === $parts[1] && ('0' !== $integer || '' !== $fraction);

        return ($negative ? '-' : '').$integer.('' === $fraction ? '' : '.'.$fraction);
    }

    private function compareExactNumbers(string $left, string $right): int
    {
        $leftNegative = str_starts_with($left, '-');
        $rightNegative = str_starts_with($right, '-');
        if ($leftNegative !== $rightNegative) {
            return $leftNegative ? -1 : 1;
        }

        $leftParts = explode('.', ltrim($left, '-'), 2);
        $rightParts = explode('.', ltrim($right, '-'), 2);
        $comparison = \strlen($leftParts[0]) <=> \strlen($rightParts[0]);
        if (0 === $comparison) {
            $comparison = strcmp($leftParts[0], $rightParts[0]);
        }
        if (0 === $comparison) {
            $leftFraction = $leftParts[1] ?? '';
            $rightFraction = $rightParts[1] ?? '';
            $length = max(\strlen($leftFraction), \strlen($rightFraction));
            $comparison = strcmp(str_pad($leftFraction, $length, '0'), str_pad($rightFraction, $length, '0'));
        }

        return $leftNegative ? -$comparison : $comparison;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return array{index: int, operator: string}|null
     */
    private function findTopLevelComparisonOperator(array $tokens): ?array
    {
        $depth = 0;
        $found = null;

        foreach ($tokens as $index => $token) {
            if (TokenType::LParen === $token->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $token->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 !== $depth) {
                continue;
            }

            if (TokenType::Equals === $token->type) {
                if (null !== $found) {
                    return null;
                }
                $found = ['index' => $index, 'operator' => '='];
            } elseif (TokenType::Operator === $token->type && \in_array($token->value, ['<=>', '<>', '!=', '<', '<=', '>', '>='], true)) {
                if (null !== $found) {
                    return null;
                }
                $found = ['index' => $index, 'operator' => $token->value];
            }
        }

        return $found;
    }

    /**
     * @param list<Token> $tokens
     */
    private function findTopLevelKeyword(array $tokens, string $keyword): ?int
    {
        $depth = 0;
        foreach ($tokens as $index => $token) {
            if (TokenType::LParen === $token->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $token->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 === $depth && $token->isKeyword($keyword)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return list<list<Token>>
     */
    private function splitTopLevelKeyword(array $tokens, string $keyword): array
    {
        $parts = [];
        /** @var list<Token> $current */
        $current = [];
        $depth = 0;

        foreach ($tokens as $token) {
            if (TokenType::LParen === $token->type) {
                ++$depth;
                $current[] = $token;
                continue;
            }
            if (TokenType::RParen === $token->type) {
                $depth = max(0, $depth - 1);
                $current[] = $token;
                continue;
            }
            if (0 === $depth && $token->isKeyword($keyword)) {
                $parts[] = $current;
                $current = [];
                continue;
            }
            $current[] = $token;
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * @param list<Token> $tokens
     */
    private function hasWrappingParentheses(array $tokens): bool
    {
        $count = \count($tokens);
        if ($count < 2 || TokenType::LParen !== $tokens[0]->type || TokenType::RParen !== $tokens[$count - 1]->type) {
            return false;
        }

        $depth = 0;
        for ($i = 0; $i < $count - 1; ++$i) {
            if (TokenType::LParen === $tokens[$i]->type) {
                ++$depth;
            } elseif (TokenType::RParen === $tokens[$i]->type) {
                --$depth;
            }
            if (0 === $depth) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return list<Token>
     */
    private function stripOuterParentheses(array $tokens): array
    {
        while ($this->hasWrappingParentheses($tokens)) {
            $tokens = \array_slice($tokens, 1, -1);
        }

        return $tokens;
    }
}
