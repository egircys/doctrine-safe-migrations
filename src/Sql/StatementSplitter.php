<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;

/**
 * @internal
 */
final readonly class StatementSplitter
{
    public function __construct(
        private SqlLexer $lexer,
    ) {
    }

    /**
     * Splits a SQL string (which may contain multiple semicolon-separated statements) into chunks.
     *
     * @return list<array{rawSql: string, normalizedSql: string, tokens: list<Token>, unanalyzedReasons: list<string>}>
     */
    public function split(string $sql, Dialect $dialect = Dialect::PostgreSQL): array
    {
        $allTokens = $this->lexer->tokenize($sql, $dialect);
        if ([] === $allTokens) {
            return [];
        }

        $chunks = [];
        /** @var list<Token> $current */
        $current = [];
        $depth = 0;

        foreach ($allTokens as $token) {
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

            if (TokenType::Semicolon === $token->type && 0 === $depth) {
                if ([] !== $current) {
                    $chunks[] = $this->buildChunk($sql, $current, $dialect);
                    $current = [];
                }
                continue;
            }

            $current[] = $token;
        }

        if ([] !== $current) {
            $chunks[] = $this->buildChunk($sql, $current, $dialect);
        }

        return $chunks;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return array{rawSql: string, normalizedSql: string, tokens: list<Token>, unanalyzedReasons: list<string>}
     */
    private function buildChunk(string $sourceSql, array $tokens, Dialect $dialect): array
    {
        $first = $tokens[0];
        $last = $tokens[\count($tokens) - 1];
        $rawSlice = trim(substr($sourceSql, $first->startOffset, $last->endOffset - $first->startOffset));
        $reasons = [];
        $depth = 0;
        foreach ($tokens as $token) {
            if (null !== $token->unanalyzedReason) {
                $reasons[] = $token->unanalyzedReason;
            }
            if (TokenType::LParen === $token->type) {
                ++$depth;
            } elseif (TokenType::RParen === $token->type) {
                --$depth;
                if ($depth < 0) {
                    $reasons[] = 'Unbalanced SQL parentheses.';
                }
            }
        }
        if (0 !== $depth) {
            $reasons[] = 'Unbalanced SQL parentheses.';
        }

        return [
            'rawSql' => $rawSlice,
            'normalizedSql' => SqlLexer::normalizeTokens($tokens, $dialect),
            'tokens' => $tokens,
            'unanalyzedReasons' => array_values(array_unique($reasons)),
        ];
    }
}
