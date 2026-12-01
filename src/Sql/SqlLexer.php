<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;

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
            if (
                '-' === $ch && $i + 1 < $length && '-' === $sql[$i + 1]
                && (!$dialect->isMysqlFamily() || $i + 2 >= $length || \ord($sql[$i + 2]) <= 32)
            ) {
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
                $start = $i;
                $executablePrefixLength = $dialect->isMysqlFamily() && '/*!' === substr($sql, $i, 3) ? 3 : 0;
                if (Dialect::MariaDB === $dialect && '/*M!' === substr($sql, $i, 4)) {
                    $executablePrefixLength = 4;
                }
                if ($executablePrefixLength > 0) {
                    $bodyStart = $i + $executablePrefixLength;
                    $end = $this->findExecutableCommentEnd($sql, $bodyStart, $dialect);
                    if (null === $end) {
                        $tokens[] = new Token(TokenType::Unanalyzed, '', substr($sql, $start), $start, $length, unanalyzedReason: 'Unterminated executable SQL comment.');
                        break;
                    }
                    $isConditional = false;
                    if (1 === preg_match('/^[0-9]{5,6}/', substr($sql, $bodyStart, $end - $bodyStart), $version)) {
                        $isConditional = true;
                        $bodyStart += \strlen($version[0]);
                    }
                    foreach ($this->tokenize(substr($sql, $bodyStart, $end - $bodyStart), $dialect) as $token) {
                        $tokens[] = new Token(
                            $token->type,
                            $token->value,
                            $token->raw,
                            $bodyStart + $token->startOffset,
                            $bodyStart + $token->endOffset,
                            $isConditional || $token->isConditional,
                            $isConditional ? 'Version-qualified executable SQL depends on the database server version.' : $token->unanalyzedReason,
                        );
                    }
                    $i = $end + 2;
                    continue;
                }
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
                if ($depth > 0) {
                    $tokens[] = new Token(TokenType::Unanalyzed, '', substr($sql, $start), $start, $length, unanalyzedReason: 'Unterminated SQL block comment.');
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
                $closed = false;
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
                        $closed = true;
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
                    unanalyzedReason: $closed ? null : 'Unterminated escaped SQL string literal.',
                );
                continue;
            }

            // Single-quoted string literal
            if ("'" === $ch) {
                $start = $i;
                ++$i;
                $value = '';
                $closed = false;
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
                        $closed = true;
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
                    unanalyzedReason: $closed ? null : 'Unterminated SQL string literal.',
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
                        unanalyzedReason: false === $endPos ? 'Unterminated dollar-quoted SQL string literal.' : null,
                    );
                    continue;
                }
            }

            // Double-quoted identifier/string ("...") or MySQL/MariaDB backtick-quoted identifier (`...`)
            if ('"' === $ch || ('`' === $ch && $dialect->isMysqlFamily())) {
                $quote = $ch;
                $start = $i;
                ++$i;
                $value = '';
                $closed = false;
                // In default MySQL/MariaDB SQL mode, "..." is a string literal supporting backslash escapes.
                $allowBackslashEscape = '"' === $quote && $dialect->isMysqlFamily();
                while ($i < $length) {
                    if ($allowBackslashEscape && '\\' === $sql[$i] && $i + 1 < $length) {
                        $value .= $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === $quote) {
                        if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                            $value .= $quote;
                            $i += 2;
                            continue;
                        }
                        ++$i;
                        $closed = true;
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
                    unanalyzedReason: $closed ? null : 'Unterminated quoted SQL identifier.',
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

            // Three-character operator (<=> null-safe equals in MySQL/MariaDB)
            if ($i + 2 < $length && '<=>' === substr($sql, $i, 3)) {
                $tokens[] = new Token(TokenType::Operator, '<=>', '<=>', $i, $i + 3);
                $i += 3;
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
    public static function normalizeTokens(array $tokens, Dialect $dialect = Dialect::PostgreSQL): string
    {
        if ([] === $tokens) {
            return '';
        }

        $parts = [];
        foreach ($tokens as $index => $token) {
            $text = match ($token->type) {
                // MySQL identifier case depends on server/filesystem settings.
                // Keeping word case avoids merging distinct unquoted tables.
                TokenType::Word => $dialect->isMysqlFamily() ? $token->raw : $token->upper,
                TokenType::Identifier => $token->raw,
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
     * Normalizes an identifier without losing dialect-specific name identity.
     */
    public static function normalizeTableName(string $name, Dialect $dialect = Dialect::PostgreSQL): string
    {
        return MigrationContext::normalizeTableName($name, $dialect);
    }

    private function findExecutableCommentEnd(string $sql, int $bodyStart, Dialect $dialect): ?int
    {
        $length = \strlen($sql);
        $i = $bodyStart;

        while ($i < $length) {
            $ch = $sql[$i];
            if ("'" === $ch || '"' === $ch || ('`' === $ch && $dialect->isMysqlFamily())) {
                $quote = $ch;
                $allowBackslash = '`' !== $quote && $dialect->isMysqlFamily();
                ++$i;
                while ($i < $length) {
                    if ($allowBackslash && '\\' === $sql[$i] && $i + 1 < $length) {
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === $quote) {
                        if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                            $i += 2;
                            continue;
                        }
                        ++$i;
                        break;
                    }
                    ++$i;
                }
                continue;
            }
            if ('*' === $ch && $i + 1 < $length && '/' === $sql[$i + 1]) {
                return $i;
            }
            ++$i;
        }

        return null;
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
