<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast;

use Egircys\DoctrineSafeMigrations\Ast\Model\InlineSuppression;
use Egircys\DoctrineSafeMigrations\Ast\Model\InvalidSuppression;
use PhpParser\Lexer;

/**
 * @internal
 */
final readonly class SuppressionParser
{
    public function __construct(
        private Lexer $lexer,
    ) {
    }

    /**
     * @param list<string> $knownRuleIds
     *
     * @return array{suppressions: list<InlineSuppression>, invalid: list<InvalidSuppression>}
     */
    public function parse(string $source, array $knownRuleIds = []): array
    {
        $tokens = $this->lexer->tokenize($source);

        /** @var array<int, true> $codeLines */
        $codeLines = [];
        /** @var list<array{line: int, text: string, hasCodeBeforeOnLine: bool}> $comments */
        $comments = [];

        /** @var array<int, true> $seenCodeOnLine */
        $seenCodeOnLine = [];

        foreach ($tokens as $token) {
            $tokenName = $token->getTokenName();
            $line = $token->line;
            $text = $token->text;

            if ('T_COMMENT' === $tokenName || 'T_DOC_COMMENT' === $tokenName) {
                $comments[] = [
                    'line' => $line,
                    'text' => $text,
                    'hasCodeBeforeOnLine' => isset($seenCodeOnLine[$line]),
                ];
                continue;
            }

            if ('T_WHITESPACE' === $tokenName || 'T_OPEN_TAG' === $tokenName) {
                continue;
            }

            $spanLines = substr_count($text, "\n");
            for ($i = 0; $i <= $spanLines; ++$i) {
                $codeLines[$line + $i] = true;
                $seenCodeOnLine[$line + $i] = true;
            }
        }

        $suppressions = [];
        $invalid = [];
        $totalLines = substr_count($source, "\n") + 1;

        foreach ($comments as $comment) {
            $commentLines = preg_split("/\r\n|\n|\r/", $comment['text']);
            if (false === $commentLines) {
                continue;
            }

            foreach ($commentLines as $offset => $rawLine) {
                $lineNumber = $comment['line'] + $offset;
                $cleaned = $this->stripCommentDelimiters($rawLine);

                if (1 !== preg_match('/safe-migrations:(ignore(?:-next-line|-file)?)\b(.*)$/i', $cleaned, $matches)) {
                    continue;
                }

                $directive = strtolower($matches[1]);
                $payload = trim($matches[2]);

                if ('' === $payload) {
                    $invalid[] = new InvalidSuppression(
                        line: $lineNumber,
                        rawComment: trim($rawLine),
                        message: 'Inline suppression must specify a rule ID and a mandatory reason: "// safe-migrations:ignore <rule-id> -- <reason>".',
                    );
                    continue;
                }

                $parts = preg_split('/\s+--(?:\s+|$)/', $payload, 2);
                if (false === $parts || \count($parts) < 2) {
                    $invalid[] = new InvalidSuppression(
                        line: $lineNumber,
                        rawComment: trim($rawLine),
                        message: 'Bare inline suppression rejected: you must provide an explanation after "--", e.g. "// safe-migrations:ignore <rule-id> -- <reason>".',
                    );
                    continue;
                }

                $rulesPart = trim($parts[0]);
                $reason = trim($parts[1]);

                if ('' === $reason) {
                    $invalid[] = new InvalidSuppression(
                        line: $lineNumber,
                        rawComment: trim($rawLine),
                        message: 'Inline suppression reason after "--" cannot be empty.',
                    );
                    continue;
                }

                if ('' === $rulesPart) {
                    $invalid[] = new InvalidSuppression(
                        line: $lineNumber,
                        rawComment: trim($rawLine),
                        message: 'Inline suppression must specify at least one rule ID before "--".',
                    );
                    continue;
                }

                $rawRuleIds = preg_split('/[\s,]+/', $rulesPart);
                if (false === $rawRuleIds) {
                    continue;
                }

                $ruleIds = [];
                $unknownRules = [];

                foreach ($rawRuleIds as $rawRuleId) {
                    $ruleId = strtolower(trim($rawRuleId));
                    if ('' === $ruleId) {
                        continue;
                    }

                    if ([] !== $knownRuleIds && !\in_array($ruleId, $knownRuleIds, true)) {
                        $unknownRules[] = $ruleId;
                        continue;
                    }

                    $ruleIds[] = $ruleId;
                }

                if ([] !== $unknownRules) {
                    $invalid[] = new InvalidSuppression(
                        line: $lineNumber,
                        rawComment: trim($rawLine),
                        message: \sprintf(
                            'Unknown rule ID(s) in inline suppression: %s.',
                            implode(', ', $unknownRules),
                        ),
                    );
                    continue;
                }

                if ([] === $ruleIds) {
                    $invalid[] = new InvalidSuppression(
                        line: $lineNumber,
                        rawComment: trim($rawLine),
                        message: 'Inline suppression must specify at least one valid rule ID before "--".',
                    );
                    continue;
                }

                if ('ignore-file' === $directive) {
                    $suppressions[] = new InlineSuppression(
                        targetLine: $lineNumber,
                        ruleIds: $ruleIds,
                        reason: $reason,
                        fileWide: true,
                    );
                    continue;
                }

                $isTrailingInline = 0 === $offset && $comment['hasCodeBeforeOnLine'];

                if ('ignore-next-line' === $directive || !$isTrailingInline) {
                    $targetLine = $this->findNextCodeLine($lineNumber, $totalLines, $codeLines);
                } else {
                    $targetLine = $lineNumber;
                }

                $suppressions[] = new InlineSuppression(
                    targetLine: $targetLine,
                    ruleIds: $ruleIds,
                    reason: $reason,
                );
            }
        }

        return [
            'suppressions' => $suppressions,
            'invalid' => $invalid,
        ];
    }

    private function stripCommentDelimiters(string $line): string
    {
        $trimmed = trim($line);
        $trimmed = (string) preg_replace('#^(?://|\#|/\*\*?|\*+)\s*#', '', $trimmed);
        $trimmed = (string) preg_replace('#\s*\*/$#', '', $trimmed);

        return trim($trimmed);
    }

    /**
     * @param array<int, true> $codeLines
     */
    private function findNextCodeLine(int $afterLine, int $totalLines, array $codeLines): int
    {
        for ($line = $afterLine + 1; $line <= $totalLines; ++$line) {
            if (isset($codeLines[$line])) {
                return $line;
            }
        }

        return $afterLine + 1;
    }
}
