<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast;

/**
 * Conservatively proves whether a static SQL string passed to a DBAL fetch/iterate
 * method is a single, side-effect-free literal or system-catalog read-only SELECT query.
 *
 * Arbitrary user table/view queries (which may scan large production tables or invoke
 * volatile views) and anything ambiguous (stacked statements, writable CTEs, locking
 * clauses, SELECT INTO, unknown/schema-qualified function calls, backslash-escaped
 * strings, dollar-quoted strings, MySQL executable comments, or session-variable
 * assignments) return false so callers fail closed with analysis.unanalyzed-sql.
 *
 * @internal
 */
final readonly class ReadOnlySelectChecker
{
    /**
     * Keywords that can mutate data/schema, acquire row/table locks, or execute side effects.
     *
     * @var array<string, true>
     */
    private const FORBIDDEN_KEYWORDS = [
        'ALTER' => true,
        'ANALYZE' => true,
        'APPLY' => true,
        'CALL' => true,
        'CLUSTER' => true,
        'COPY' => true,
        'CREATE' => true,
        'DEALLOCATE' => true,
        'DELETE' => true,
        'DISCARD' => true,
        'DO' => true,
        'DROP' => true,
        'DUMPFILE' => true,
        'EXEC' => true,
        'EXECUTE' => true,
        'GRANT' => true,
        'INSERT' => true,
        'INTO' => true,
        'LATERAL' => true,
        'LISTEN' => true,
        'LOAD' => true,
        'LOCK' => true,
        'MERGE' => true,
        'NOTIFY' => true,
        'NOWAIT' => true,
        'OUTFILE' => true,
        'PERFORM' => true,
        'PREPARE' => true,
        'REFRESH' => true,
        'REINDEX' => true,
        'RESET' => true,
        'RETURNING' => true,
        'REVOKE' => true,
        'SET' => true,
        'SHARE' => true,
        'SKIP' => true,
        'TABLE' => true,
        'TABLESAMPLE' => true,
        'TRUNCATE' => true,
        'UNLISTEN' => true,
        'UPDATE' => true,
        'VACUUM' => true,
    ];

    /**
     * SQL grammar keywords that legitimately precede an opening parenthesis.
     *
     * @var array<string, true>
     */
    private const CALL_SAFE_KEYWORDS = [
        'ALL' => true,
        'AND' => true,
        'ANY' => true,
        'AS' => true,
        'BETWEEN' => true,
        'CASE' => true,
        'CAST' => true,
        'DISTINCT' => true,
        'ELSE' => true,
        'EXCEPT' => true,
        'EXISTS' => true,
        'FROM' => true,
        'HAVING' => true,
        'ILIKE' => true,
        'IN' => true,
        'INTERSECT' => true,
        'IS' => true,
        'JOIN' => true,
        'LIKE' => true,
        'NOT' => true,
        'ON' => true,
        'OR' => true,
        'OVER' => true,
        'PARTITION' => true,
        'SELECT' => true,
        'SOME' => true,
        'THEN' => true,
        'UNION' => true,
        'USING' => true,
        'VALUES' => true,
        'WHEN' => true,
        'WHERE' => true,
    ];

    /**
     * Pure, side-effect-free built-in SQL aggregates, scalar helpers, and catalog metadata probes.
     *
     * @var array<string, true>
     */
    private const PURE_READ_FUNCTIONS = [
        'ABS' => true,
        'AVG' => true,
        'BTRIM' => true,
        'CEIL' => true,
        'CEILING' => true,
        'CHAR_LENGTH' => true,
        'CHARACTER_LENGTH' => true,
        'COALESCE' => true,
        'CONCAT' => true,
        'CONCAT_WS' => true,
        'COUNT' => true,
        'CURRENT_DATABASE' => true,
        'CURRENT_SCHEMA' => true,
        'DATABASE' => true,
        'FLOOR' => true,
        'LEFT' => true,
        'LENGTH' => true,
        'LOWER' => true,
        'LTRIM' => true,
        'MAX' => true,
        'MIN' => true,
        'NULLIF' => true,
        'OCTET_LENGTH' => true,
        'POSITION' => true,
        'REPLACE' => true,
        'RIGHT' => true,
        'ROUND' => true,
        'RTRIM' => true,
        'SCHEMA' => true,
        'STRPOS' => true,
        'SUBSTR' => true,
        'SUBSTRING' => true,
        'SUM' => true,
        'TRIM' => true,
        'UPPER' => true,
        'VERSION' => true,
    ];

    /**
     * Built-in functions whose SQL argument syntax allows a non-table FROM keyword.
     *
     * @var array<string, true>
     */
    private const SPECIAL_FROM_FUNCTIONS = [
        'SUBSTRING' => true,
        'TRIM' => true,
    ];

    /**
     * Keywords that end a FROM table-reference list at the current parenthesis depth.
     *
     * @var array<string, true>
     */
    private const FROM_CLAUSE_TERMINATORS = [
        'EXCEPT' => true,
        'FETCH' => true,
        'GROUP' => true,
        'HAVING' => true,
        'INTERSECT' => true,
        'LIMIT' => true,
        'OFFSET' => true,
        'ORDER' => true,
        'UNION' => true,
        'WHERE' => true,
        'WINDOW' => true,
    ];

    /**
     * Read-only database system catalog schemas.
     *
     * @var array<string, true>
     */
    private const CATALOG_SCHEMAS = [
        'INFORMATION_SCHEMA' => true,
        'PERFORMANCE_SCHEMA' => true,
        'PG_CATALOG' => true,
    ];

    /**
     * Known read-only database system catalog relations when referenced without a schema prefix.
     *
     * @var array<string, true>
     */
    private const UNQUALIFIED_CATALOG_RELATIONS = [
        'DUAL' => true,
        'PG_AM' => true,
        'PG_AMOP' => true,
        'PG_AMPROC' => true,
        'PG_ATTRDEF' => true,
        'PG_ATTRIBUTE' => true,
        'PG_CAST' => true,
        'PG_CLASS' => true,
        'PG_COLLATION' => true,
        'PG_CONSTRAINT' => true,
        'PG_DATABASE' => true,
        'PG_DEPEND' => true,
        'PG_DESCRIPTION' => true,
        'PG_ENUM' => true,
        'PG_EXTENSION' => true,
        'PG_FOREIGN_TABLE' => true,
        'PG_INDEX' => true,
        'PG_INDEXES' => true,
        'PG_INHERITS' => true,
        'PG_LANGUAGE' => true,
        'PG_LOCKS' => true,
        'PG_MATVIEWS' => true,
        'PG_NAMESPACE' => true,
        'PG_OPCLASS' => true,
        'PG_OPERATOR' => true,
        'PG_PARTITIONED_TABLE' => true,
        'PG_POLICIES' => true,
        'PG_PROC' => true,
        'PG_PUBLICATION' => true,
        'PG_PUBLICATION_TABLES' => true,
        'PG_RANGE' => true,
        'PG_REWRITE' => true,
        'PG_ROLES' => true,
        'PG_RULES' => true,
        'PG_SEQUENCE' => true,
        'PG_SEQUENCES' => true,
        'PG_SETTINGS' => true,
        'PG_SHDEPEND' => true,
        'PG_SHDESCRIPTION' => true,
        'PG_STAT_ACTIVITY' => true,
        'PG_STAT_ALL_INDEXES' => true,
        'PG_STAT_ALL_TABLES' => true,
        'PG_STAT_USER_INDEXES' => true,
        'PG_STAT_USER_TABLES' => true,
        'PG_TABLES' => true,
        'PG_TABLESPACE' => true,
        'PG_TRIGGER' => true,
        'PG_TYPE' => true,
        'PG_USER' => true,
        'PG_VIEWS' => true,
        'SQLITE_MASTER' => true,
        'SQLITE_SCHEMA' => true,
        'SQLITE_TEMP_MASTER' => true,
        'SQLITE_TEMP_SCHEMA' => true,
    ];

    public function isProvenReadOnlySelect(string $sql): bool
    {
        $tokens = $this->tokenize($sql);
        if (null === $tokens || [] === $tokens) {
            return false;
        }

        $lastIndex = \count($tokens) - 1;
        if ('punct' === $tokens[$lastIndex]['type'] && ';' === $tokens[$lastIndex]['value']) {
            array_pop($tokens);
        }

        if ([] === $tokens) {
            return false;
        }

        if ('word' !== $tokens[0]['type'] || 'SELECT' !== $tokens[0]['value']) {
            return false;
        }

        $parenDepth = 0;
        $tokenCount = \count($tokens);
        /** @var array<int, bool> $inFromClause */
        $inFromClause = [];
        /** @var array<int, bool> $specialFromCallDepths */
        $specialFromCallDepths = [];

        for ($i = 0; $i < $tokenCount; ++$i) {
            $token = $tokens[$i];
            $type = $token['type'];
            $value = $token['value'];

            if ('punct' === $type) {
                if (';' === $value) {
                    return false;
                }
                if ('(' === $value) {
                    ++$parenDepth;
                    if (
                        $i > 0
                        && 'word' === $tokens[$i - 1]['type']
                        && isset(self::SPECIAL_FROM_FUNCTIONS[$tokens[$i - 1]['value']])
                    ) {
                        $specialFromCallDepths[$parenDepth] = true;
                    }
                    continue;
                }
                if (')' === $value) {
                    unset($inFromClause[$parenDepth], $specialFromCallDepths[$parenDepth]);
                    --$parenDepth;
                    if ($parenDepth < 0) {
                        return false;
                    }
                    continue;
                }
                if (',' === $value && ($inFromClause[$parenDepth] ?? false)) {
                    $consumed = $this->validateCatalogTableRef($tokens, $i + 1);
                    if (null === $consumed) {
                        return false;
                    }
                    $i = $consumed;
                }
                continue;
            }

            if ('word' === $type && isset(self::FORBIDDEN_KEYWORDS[$value])) {
                return false;
            }

            if (
                'word' === $type
                && 'FOR' === $value
                && isset($tokens[$i + 1])
                && 'word' === $tokens[$i + 1]['type']
                && \in_array($tokens[$i + 1]['value'], ['KEY', 'NO', 'SHARE', 'UPDATE'], true)
            ) {
                return false;
            }

            $followedByOpenParen = isset($tokens[$i + 1])
                && 'punct' === $tokens[$i + 1]['type']
                && '(' === $tokens[$i + 1]['value'];

            if ($followedByOpenParen) {
                if ('ident' === $type) {
                    return false;
                }

                if ('word' === $type) {
                    if (isset(self::CALL_SAFE_KEYWORDS[$value])) {
                        // Fall through so FROM/JOIN/UNION still validate their operands.
                    } else {
                        // Parameterized type cast such as ::varchar(255) or CAST(x AS NUMERIC(10, 2)).
                        $isCastType = $i > 0 && (
                            'cast' === $tokens[$i - 1]['type']
                            || ('word' === $tokens[$i - 1]['type'] && 'AS' === $tokens[$i - 1]['value'])
                        );
                        if (!$isCastType) {
                            // Reject schema-qualified calls like pg_catalog.setval(...).
                            if ($i > 0 && 'punct' === $tokens[$i - 1]['type'] && '.' === $tokens[$i - 1]['value']) {
                                return false;
                            }

                            if (!isset(self::PURE_READ_FUNCTIONS[$value])) {
                                return false;
                            }
                        }
                    }
                }
            }

            if ('word' !== $type) {
                continue;
            }

            if (\in_array($value, ['UNION', 'INTERSECT', 'EXCEPT'], true)) {
                $inFromClause[$parenDepth] = false;
                if (!$this->isFollowedBySelect($tokens, $i + 1)) {
                    return false;
                }
                continue;
            }

            if (isset(self::FROM_CLAUSE_TERMINATORS[$value])) {
                $inFromClause[$parenDepth] = false;
                continue;
            }

            if ('FROM' === $value) {
                if (($specialFromCallDepths[$parenDepth] ?? false) || $this->isDistinctFromOperator($tokens, $i)) {
                    continue;
                }

                $inFromClause[$parenDepth] = true;
                $consumed = $this->validateCatalogTableRef($tokens, $i + 1);
                if (null === $consumed) {
                    return false;
                }
                $i = $consumed;
                continue;
            }

            if ('JOIN' === $value || 'STRAIGHT_JOIN' === $value) {
                if (!($inFromClause[$parenDepth] ?? false)) {
                    return false;
                }

                $consumed = $this->validateCatalogTableRef($tokens, $i + 1);
                if (null === $consumed) {
                    return false;
                }
                $i = $consumed;
            }
        }

        return 0 === $parenDepth;
    }

    /**
     * Validates a table reference after FROM, JOIN, or a FROM-list comma.
     *
     * Returns the index of the last consumed token (or $startIndex - 1 when handing off
     * to a parenthesized SELECT subquery so the main loop enters the parenthesis), or null
     * when the target is not a proven read-only system catalog or SELECT subquery.
     *
     * @param list<array{type: string, value: string}> $tokens
     */
    private function validateCatalogTableRef(array $tokens, int $startIndex): ?int
    {
        if (!isset($tokens[$startIndex])) {
            return null;
        }

        $first = $tokens[$startIndex];

        // Derived table subquery: (SELECT ...)
        if ('punct' === $first['type'] && '(' === $first['value']) {
            if (
                isset($tokens[$startIndex + 1])
                && 'word' === $tokens[$startIndex + 1]['type']
                && 'SELECT' === $tokens[$startIndex + 1]['value']
            ) {
                return $startIndex - 1;
            }

            return null;
        }

        if ('word' !== $first['type'] && 'ident' !== $first['type']) {
            return null;
        }

        // Schema-qualified relation: <catalog_schema>.<relation>
        if (
            isset($tokens[$startIndex + 1], $tokens[$startIndex + 2])
            && 'punct' === $tokens[$startIndex + 1]['type']
            && '.' === $tokens[$startIndex + 1]['value']
        ) {
            $schema = $first['value'];
            $relation = $tokens[$startIndex + 2];
            if (!isset(self::CATALOG_SCHEMAS[$schema])) {
                return null;
            }
            if ('word' !== $relation['type'] && 'ident' !== $relation['type']) {
                return null;
            }
            if ('PG_CATALOG' === $schema && !str_starts_with($relation['value'], 'PG_')) {
                return null;
            }

            $endIndex = $startIndex + 2;
            if ($this->isFollowedByDotOrCall($tokens, $endIndex)) {
                return null;
            }

            return $endIndex;
        }

        // Unqualified system catalog relation
        if (!isset(self::UNQUALIFIED_CATALOG_RELATIONS[$first['value']])) {
            return null;
        }

        if ($this->isFollowedByDotOrCall($tokens, $startIndex)) {
            return null;
        }

        return $startIndex;
    }

    /**
     * @param list<array{type: string, value: string}> $tokens
     */
    private function isFollowedByDotOrCall(array $tokens, int $index): bool
    {
        return isset($tokens[$index + 1])
            && 'punct' === $tokens[$index + 1]['type']
            && \in_array($tokens[$index + 1]['value'], ['.', '('], true);
    }

    /**
     * @param list<array{type: string, value: string}> $tokens
     */
    private function isFollowedBySelect(array $tokens, int $startIndex): bool
    {
        $index = $startIndex;
        if (
            isset($tokens[$index])
            && 'word' === $tokens[$index]['type']
            && \in_array($tokens[$index]['value'], ['ALL', 'DISTINCT'], true)
        ) {
            ++$index;
        }

        if (!isset($tokens[$index])) {
            return false;
        }

        if ('word' === $tokens[$index]['type'] && 'SELECT' === $tokens[$index]['value']) {
            return true;
        }

        return 'punct' === $tokens[$index]['type']
            && '(' === $tokens[$index]['value']
            && isset($tokens[$index + 1])
            && 'word' === $tokens[$index + 1]['type']
            && 'SELECT' === $tokens[$index + 1]['value'];
    }

    /**
     * @param list<array{type: string, value: string}> $tokens
     */
    private function isDistinctFromOperator(array $tokens, int $fromIndex): bool
    {
        if (
            $fromIndex >= 2
            && 'word' === $tokens[$fromIndex - 1]['type']
            && 'DISTINCT' === $tokens[$fromIndex - 1]['value']
            && 'word' === $tokens[$fromIndex - 2]['type']
            && 'IS' === $tokens[$fromIndex - 2]['value']
        ) {
            return true;
        }

        return $fromIndex >= 3
            && 'word' === $tokens[$fromIndex - 1]['type']
            && 'DISTINCT' === $tokens[$fromIndex - 1]['value']
            && 'word' === $tokens[$fromIndex - 2]['type']
            && 'NOT' === $tokens[$fromIndex - 2]['value']
            && 'word' === $tokens[$fromIndex - 3]['type']
            && 'IS' === $tokens[$fromIndex - 3]['value'];
    }

    /**
     * @return list<array{type: string, value: string}>|null
     */
    private function tokenize(string $sql): ?array
    {
        $length = \strlen($sql);
        $i = 0;
        $tokens = [];

        while ($i < $length) {
            $ch = $sql[$i];

            if (' ' === $ch || "\t" === $ch || "\n" === $ch || "\r" === $ch) {
                ++$i;
                continue;
            }

            // Single-line comment: -- ...
            if ('-' === $ch && $i + 1 < $length && '-' === $sql[$i + 1]) {
                $newlinePos = strpos($sql, "\n", $i + 2);
                $i = false === $newlinePos ? $length : $newlinePos + 1;
                continue;
            }

            // Block comment: /* ... */ (reject MySQL executable comments /*! ... */)
            if ('/' === $ch && $i + 1 < $length && '*' === $sql[$i + 1]) {
                if ($i + 2 < $length && '!' === $sql[$i + 2]) {
                    return null;
                }
                $endPos = strpos($sql, '*/', $i + 2);
                if (false === $endPos) {
                    return null;
                }
                $i = $endPos + 2;
                continue;
            }

            // Single-quoted string literal (reject backslash escapes to stay dialect-safe)
            if ("'" === $ch) {
                ++$i;
                $closed = false;
                while ($i < $length) {
                    $c = $sql[$i];
                    if ('\\' === $c) {
                        return null;
                    }
                    if ("'" === $c) {
                        if ($i + 1 < $length && "'" === $sql[$i + 1]) {
                            $i += 2;
                            continue;
                        }
                        ++$i;
                        $closed = true;
                        break;
                    }
                    ++$i;
                }
                if (!$closed) {
                    return null;
                }
                $tokens[] = ['type' => 'string', 'value' => ''];
                continue;
            }

            // Quoted identifier: "..." or `...`
            if ('"' === $ch || '`' === $ch) {
                $quote = $ch;
                ++$i;
                $closed = false;
                $decoded = '';
                while ($i < $length) {
                    $c = $sql[$i];
                    if ('\\' === $c) {
                        return null;
                    }
                    if ($quote === $c) {
                        if ($i + 1 < $length && $quote === $sql[$i + 1]) {
                            $decoded .= $quote;
                            $i += 2;
                            continue;
                        }
                        ++$i;
                        $closed = true;
                        break;
                    }
                    $decoded .= $c;
                    ++$i;
                }
                if (!$closed || '' === $decoded) {
                    return null;
                }
                $tokens[] = ['type' => 'ident', 'value' => strtoupper($decoded)];
                continue;
            }

            // PostgreSQL type cast "::"
            if (':' === $ch && $i + 1 < $length && ':' === $sql[$i + 1]) {
                $tokens[] = ['type' => 'cast', 'value' => '::'];
                $i += 2;
                continue;
            }

            // Named bind parameter ":name"
            if (':' === $ch && 1 === preg_match('/\G:[a-zA-Z_][a-zA-Z0-9_]*/', $sql, $match, 0, $i)) {
                $tokens[] = ['type' => 'placeholder', 'value' => $match[0]];
                $i += \strlen($match[0]);
                continue;
            }

            // Positional bind parameter "$1" (reject dollar-quoted strings like $$ or $tag$)
            if ('$' === $ch) {
                if (1 === preg_match('/\G\$[0-9]+/', $sql, $match, 0, $i)) {
                    $tokens[] = ['type' => 'placeholder', 'value' => $match[0]];
                    $i += \strlen($match[0]);
                    continue;
                }

                return null;
            }

            if ('?' === $ch) {
                $tokens[] = ['type' => 'placeholder', 'value' => '?'];
                ++$i;
                continue;
            }

            // Number literal
            if ($ch >= '0' && $ch <= '9') {
                if (1 !== preg_match('/\G[0-9]+(?:\.[0-9]+)?/', $sql, $match, 0, $i)) {
                    return null;
                }
                $tokens[] = ['type' => 'number', 'value' => $match[0]];
                $i += \strlen($match[0]);
                continue;
            }

            // Unquoted word (keyword or identifier)
            if (($ch >= 'a' && $ch <= 'z') || ($ch >= 'A' && $ch <= 'Z') || '_' === $ch) {
                if (1 !== preg_match('/\G[a-zA-Z_][a-zA-Z0-9_]*/', $sql, $match, 0, $i)) {
                    return null;
                }
                $tokens[] = ['type' => 'word', 'value' => strtoupper($match[0])];
                $i += \strlen($match[0]);
                continue;
            }

            // Two-char safe operators
            if ($i + 1 < $length) {
                $two = $ch.$sql[$i + 1];
                if (\in_array($two, ['<>', '!=', '<=', '>=', '||'], true)) {
                    $tokens[] = ['type' => 'op', 'value' => $two];
                    $i += 2;
                    continue;
                }
            }

            // Single-char safe punctuation / operators
            if (\in_array($ch, ['(', ')', ',', '.', ';', '=', '<', '>', '+', '-', '*', '/', '[', ']'], true)) {
                $tokens[] = ['type' => 'punct', 'value' => $ch];
                ++$i;
                continue;
            }

            // Reject anything else (e.g. '@', '\\', etc.)
            return null;
        }

        return $tokens;
    }
}
