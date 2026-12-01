<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;

/**
 * @internal
 */
final readonly class SqlLexer
{
    /**
     * Tokenizes SQL while stripping comments safely and preserving quoted strings/identifiers.
     *
     * @return list<Token>
     */
    public function tokenize(string $sql, Dialect $dialect = Dialect::PostgreSQL): array
    {
        $tokens = [];
        $length = \strlen($sql);
        $i = 0;

        while ($i < $length) {
            $ch = $sql[$i];

            // Whitespace
            if (\in_array($ch, [' ', "\t", "\n", "\r", "\f"], true)) {
                ++$i;
                continue;
            }

            // Line comment: --
            if ('-' === $ch && $i + 1 < $length && '-' === $sql[$i + 1]) {
                $i += 2;
                while ($i < $length && "\n" !== $sql[$i]) {
                    ++$i;
                }
                continue;
            }

            // MySQL/MariaDB line comment: #
            if ('#' === $ch && $dialect->isMysqlFamily()) {
                ++$i;
                while ($i < $length && "\n" !== $sql[$i]) {
                    ++$i;
                }
                continue;
            }

            // Block comment: /* ... */ (supports nesting in PostgreSQL)
            if ('/' === $ch && $i + 1 < $length && '*' === $sql[$i + 1]) {
                $i += 2;
                $depth = 1;
                while ($i < $length && $depth > 0) {
                    if (
                        Dialect::PostgreSQL === $dialect
                        && '/' === $sql[$i]
                        && $i + 1 < $length
                        && '*' === $sql[$i + 1]
                    ) {
                        ++$depth;
                        $i += 2;
                        continue;
                    }
                    if ('*' === $sql[$i] && $i + 1 < $length && '/' === $sql[$i + 1]) {
                        --$depth;
                        $i += 2;
                        continue;
                    }
                    ++$i;
                }
                continue;
            }

            // PostgreSQL E'...' escaped string literal
            if (
                Dialect::PostgreSQL === $dialect
                && ('E' === $ch || 'e' === $ch)
                && $i + 1 < $length
                && "'" === $sql[$i + 1]
            ) {
                $start = $i;
                $i += 2;
                $value = '';
                while ($i < $length) {
                    if ('\\' === $sql[$i] && $i + 1 < $length) {
                        $value .= $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ("'" === $sql[$i]) {
                        if ($i + 1 < $length && "'" === $sql[$i + 1]) {
                            $value .= "'";
                            $i += 2;
                            continue;
                        }
                        ++$i;
                        break;
                    }
                    $value .= $sql[$i];
                    ++$i;
                }
                $tokens[] = new Token(
                    TokenType::StringLiteral,
                    $value,
                    substr($sql, $start, $i - $start),
                    $start,
                    $i,
                );
                continue;
            }

            // Single-quoted string literal
            if ("'" === $ch) {
                $start = $i;
                ++$i;
                $value = '';
                $allowBackslashEscape = $dialect->isMysqlFamily();
                while ($i < $length) {
                    if ($allowBackslashEscape && '\\' === $sql[$i] && $i + 1 < $length) {
                        $value .= $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ("'" === $sql[$i]) {
                        if ($i + 1 < $length && "'" === $sql[$i + 1]) {
                            $value .= "'";
                            $i += 2;
                            continue;
                        }
                        ++$i;
                        break;
                    }
                    $value .= $sql[$i];
                    ++$i;
                }
                $tokens[] = new Token(
                    TokenType::StringLiteral,
                    $value,
                    substr($sql, $start, $i - $start),
                    $start,
                    $i,
                );
                continue;
            }

            // PostgreSQL dollar-quoted string: $$...$$ or $tag$...$tag$
            if ('$' === $ch && Dialect::PostgreSQL === $dialect) {
                if (1 === preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)?\$/', substr($sql, $i), $m)) {
                    $start = $i;
                    $tag = $m[0];
                    $tagLen = \strlen($tag);
                    $i += $tagLen;
                    $endPos = strpos($sql, $tag, $i);
                    if (false === $endPos) {
                        $value = substr($sql, $i);
                        $i = $length;
                    } else {
                        $value = substr($sql, $i, $endPos - $i);
                        $i = $endPos + $tagLen;
                    }
                    $tokens[] = new Token(
                        TokenType::StringLiteral,
                        $value,
                        substr($sql, $start, $i - $start),
                        $start,
                        $i,
                    );
                    continue;
                }
            }

            // Double-quoted identifier ("...") or backtick-quoted identifier (`...`)
            if ('"' === $ch || '`' === $ch) {
                $quote = $ch;
                $start = $i;
                ++$i;
                $value = '';
                while ($i < $length) {
                    if ($sql[$i] === $quote) {
                        if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                            $value .= $quote;
                            $i += 2;
                            continue;
                        }
                        ++$i;
                        break;
                    }
                    $value .= $sql[$i];
                    ++$i;
                }
                $tokens[] = new Token(
                    TokenType::Identifier,
                    $value,
                    substr($sql, $start, $i - $start),
                    $start,
                    $i,
                );
                continue;
            }

            // Punctuation
            if ('(' === $ch) {
                $tokens[] = new Token(TokenType::LParen, '(', '(', $i, $i + 1);
                ++$i;
                continue;
            }
            if (')' === $ch) {
                $tokens[] = new Token(TokenType::RParen, ')', ')', $i, $i + 1);
                ++$i;
                continue;
            }
            if (',' === $ch) {
                $tokens[] = new Token(TokenType::Comma, ',', ',', $i, $i + 1);
                ++$i;
                continue;
            }
            if (';' === $ch) {
                $tokens[] = new Token(TokenType::Semicolon, ';', ';', $i, $i + 1);
                ++$i;
                continue;
            }
            if ('.' === $ch) {
                $tokens[] = new Token(TokenType::Dot, '.', '.', $i, $i + 1);
                ++$i;
                continue;
            }
            if ('=' === $ch) {
                $tokens[] = new Token(TokenType::Equals, '=', '=', $i, $i + 1);
                ++$i;
                continue;
            }

            // Numbers
            if ($this->isAsciiDigit($ch)) {
                $start = $i;
                while ($i < $length && ($this->isAsciiDigit($sql[$i]) || ('.' === $sql[$i] && $i + 1 < $length && $this->isAsciiDigit($sql[$i + 1])))) {
                    ++$i;
                }
                $raw = substr($sql, $start, $i - $start);
                $tokens[] = new Token(TokenType::Number, $raw, $raw, $start, $i);
                continue;
            }

            // Words (keywords or unquoted identifiers)
            if ($this->isAsciiAlpha($ch) || '_' === $ch) {
                $start = $i;
                while ($i < $length && ($this->isAsciiAlnum($sql[$i]) || '_' === $sql[$i] || '$' === $sql[$i])) {
                    ++$i;
                }
                $raw = substr($sql, $start, $i - $start);
                $tokens[] = new Token(TokenType::Word, $raw, $raw, $start, $i);
                continue;
            }

            // Two-character operators (::, <>, !=, <=, >=)
            if ($i + 1 < $length) {
                $two = $ch.$sql[$i + 1];
                if (\in_array($two, ['::', '<>', '!=', '<=', '>=', '||', '->', '#>'], true)) {
                    $tokens[] = new Token(TokenType::Operator, $two, $two, $i, $i + 2);
                    $i += 2;
                    continue;
                }
            }

            // Single-character operator / misc
            $tokens[] = new Token(TokenType::Operator, $ch, $ch, $i, $i + 1);
            ++$i;
        }

        return $tokens;
    }

    /**
     * Produces a whitespace-normalized string from tokens for deterministic display and fingerprinting.
     *
     * @param list<Token> $tokens
     */
    public static function normalizeTokens(array $tokens): string
    {
        if ([] === $tokens) {
            return '';
        }

        $parts = [];
        foreach ($tokens as $index => $token) {
            $text = match ($token->type) {
                TokenType::Word => $token->upper,
                TokenType::Identifier => strtolower($token->value),
                default => $token->raw,
            };

            if (0 === $index) {
                $parts[] = $text;
                continue;
            }

            $prev = $tokens[$index - 1];
            $noSpaceBefore = \in_array($token->type, [TokenType::Comma, TokenType::RParen, TokenType::Semicolon, TokenType::Dot], true);
            $noSpaceAfterPrev = \in_array($prev->type, [TokenType::LParen, TokenType::Dot], true);

            if ($noSpaceBefore || $noSpaceAfterPrev) {
                $parts[] = $text;
            } else {
                $parts[] = ' '.$text;
            }
        }

        return implode('', $parts);
    }

    /**
     * Normalizes a table name (stripping quotes, lowercasing, removing default `public.` prefix).
     */
    public static function normalizeTableName(string $name): string
    {
        $parts = array_map(
            static fn (string $part): string => strtolower(trim($part, " \t\n\r\"`")),
            explode('.', $name),
        );
        $normalized = implode('.', $parts);
        if (str_starts_with($normalized, 'public.')) {
            $normalized = substr($normalized, 7);
        }

        return $normalized;
    }

    private function isAsciiDigit(string $ch): bool
    {
        return $ch >= '0' && $ch <= '9';
    }

    private function isAsciiAlpha(string $ch): bool
    {
        return ($ch >= 'a' && $ch <= 'z') || ($ch >= 'A' && $ch <= 'Z');
    }

    private function isAsciiAlnum(string $ch): bool
    {
        return $this->isAsciiAlpha($ch) || $this->isAsciiDigit($ch);
    }
}
