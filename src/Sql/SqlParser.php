<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\SqlAction;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;

/**
 * @internal
 */
final readonly class SqlParser implements SqlSplitterInterface
{
    public function __construct(
        private StatementSplitter $splitter,
        private AlterTableParser $alterTableParser,
    ) {
    }

    public function split(
        string $sql,
        Dialect $dialect,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndexStart = 0,
    ): array {
        $chunks = $this->splitter->split($sql, $dialect);
        $statements = [];

        foreach ($chunks as $offset => $chunk) {
            $statements[] = $this->parseSingleStatement(
                tokens: $chunk['tokens'],
                sourceSql: $sql,
                rawSql: $chunk['rawSql'],
                normalizedSql: $chunk['normalizedSql'],
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndexStart + $offset,
            );
        }

        return $statements;
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseSingleStatement(
        array $tokens,
        string $sourceSql,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): SqlStatement {
        if ([] === $tokens) {
            return $this->makeSingleActionStatement(
                new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: false),
                $rawSql,
                $normalizedSql,
            );
        }

        $first = $tokens[0];

        if ($first->isKeyword('ALTER')) {
            $alter = $this->alterTableParser->parse($tokens, $sourceSql, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
            if ($alter instanceof SqlStatement) {
                return $alter;
            }

            return $this->makeSingleActionStatement(
                new SqlAction(
                    type: SqlActionType::Other,
                    actionIndex: 0,
                    rawSql: $rawSql,
                    normalizedSql: $normalizedSql,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    containsConcurrently: $this->hasTopLevelKeyword($tokens, 'CONCURRENTLY'),
                ),
                $rawSql,
                $normalizedSql,
            );
        }

        if ($first->isKeyword('CREATE')) {
            return $this->parseCreate($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('DROP')) {
            return $this->parseDrop($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('TRUNCATE')) {
            return $this->parseTruncate($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('RENAME')) {
            return $this->parseRenameTable($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('SET')) {
            return $this->parseSet($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('SELECT')) {
            $setConfig = $this->tryParseSelectSetConfigLockTimeout($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
            if ($setConfig instanceof SqlStatement) {
                return $setConfig;
            }

            return $this->makeSingleActionStatement(
                new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: false),
                $rawSql,
                $normalizedSql,
            );
        }

        if ($first->isKeyword('DELETE') || $first->isKeyword('UPDATE') || $first->isKeyword('WITH')) {
            $dml = $this->tryParseDml($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
            if ($dml instanceof SqlStatement) {
                return $dml;
            }

            return $this->makeSingleActionStatement(
                new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: false),
                $rawSql,
                $normalizedSql,
            );
        }

        $isDdl = $first->isKeyword('REINDEX')
            || $first->isKeyword('CLUSTER')
            || $first->isKeyword('LOCK')
            || $first->isKeyword('REFRESH');

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::Other,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: $isDdl,
                containsConcurrently: $this->hasTopLevelKeyword($tokens, 'CONCURRENTLY'),
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseCreate(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;

        $isUnique = false;
        if ($i < $count && $tokens[$i]->isKeyword('UNIQUE')) {
            $isUnique = true;
            ++$i;
        }

        if ($i < $count && $tokens[$i]->isKeyword('INDEX')) {
            ++$i;
            $isConcurrently = false;
            if ($i < $count && $tokens[$i]->isKeyword('CONCURRENTLY')) {
                $isConcurrently = true;
                ++$i;
            }

            if (
                $i + 2 < $count
                && $tokens[$i]->isKeyword('IF')
                && $tokens[$i + 1]->isKeyword('NOT')
                && $tokens[$i + 2]->isKeyword('EXISTS')
            ) {
                $i += 3;
            }

            $indexName = null;
            if ($i < $count && !$tokens[$i]->isKeyword('ON')) {
                [$indexName, $i] = $this->readQualifiedName($tokens, $i);
            }

            if ($i < $count && $tokens[$i]->isKeyword('ON')) {
                ++$i;
            }
            if ($i < $count && $tokens[$i]->isKeyword('ONLY')) {
                ++$i;
            }

            [$tableName] = $this->readQualifiedName($tokens, $i);
            $tableName ??= '';

            return $this->makeSingleActionStatement(
                new SqlAction(
                    type: SqlActionType::CreateIndex,
                    actionIndex: 0,
                    rawSql: $rawSql,
                    normalizedSql: $normalizedSql,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    tableName: $tableName,
                    normalizedTableName: MigrationContext::normalizeTableName($tableName),
                    indexName: $indexName,
                    isUnique: $isUnique,
                    isConcurrently: $isConcurrently,
                    containsConcurrently: $isConcurrently,
                ),
                $rawSql,
                $normalizedSql,
            );
        }

        $i = 1;
        $isTemporary = false;
        while (
            $i < $count
            && (
                $tokens[$i]->isKeyword('TEMPORARY')
                || $tokens[$i]->isKeyword('TEMP')
                || $tokens[$i]->isKeyword('UNLOGGED')
                || $tokens[$i]->isKeyword('GLOBAL')
                || $tokens[$i]->isKeyword('LOCAL')
            )
        ) {
            if ($tokens[$i]->isKeyword('TEMPORARY') || $tokens[$i]->isKeyword('TEMP')) {
                $isTemporary = true;
            }
            ++$i;
        }

        if ($i < $count && $tokens[$i]->isKeyword('TABLE')) {
            ++$i;
            if (
                $i + 2 < $count
                && $tokens[$i]->isKeyword('IF')
                && $tokens[$i + 1]->isKeyword('NOT')
                && $tokens[$i + 2]->isKeyword('EXISTS')
            ) {
                $i += 3;
            }

            [$tableName] = $this->readQualifiedName($tokens, $i);
            if (null !== $tableName) {
                return $this->makeSingleActionStatement(
                    new SqlAction(
                        type: SqlActionType::CreateTable,
                        actionIndex: 0,
                        rawSql: $rawSql,
                        normalizedSql: $normalizedSql,
                        method: $method,
                        startLine: $startLine,
                        endLine: $endLine,
                        statementIndex: $statementIndex,
                        isDdl: true,
                        tableName: $tableName,
                        normalizedTableName: MigrationContext::normalizeTableName($tableName),
                        isTemporary: $isTemporary,
                    ),
                    $rawSql,
                    $normalizedSql,
                );
            }
        }

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::Other,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                containsConcurrently: $this->hasTopLevelKeyword($tokens, 'CONCURRENTLY'),
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseDrop(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;

        $isTemporary = false;
        if ($i < $count && ($tokens[$i]->isKeyword('TEMPORARY') || $tokens[$i]->isKeyword('TEMP'))) {
            $isTemporary = true;
            ++$i;
        }

        if ($i < $count && $tokens[$i]->isKeyword('TABLE')) {
            ++$i;
            if (
                $i + 1 < $count
                && $tokens[$i]->isKeyword('IF')
                && $tokens[$i + 1]->isKeyword('EXISTS')
            ) {
                $i += 2;
            }

            $tableNames = [];
            while ($i < $count) {
                if ($tokens[$i]->isKeyword('CASCADE') || $tokens[$i]->isKeyword('RESTRICT')) {
                    break;
                }
                [$name, $next] = $this->readQualifiedName($tokens, $i);
                if (null === $name) {
                    break;
                }
                $tableNames[] = $name;
                $i = $next;
                if ($i < $count && TokenType::Comma === $tokens[$i]->type) {
                    ++$i;
                    continue;
                }
                break;
            }

            return $this->makeSingleActionStatement(
                new SqlAction(
                    type: SqlActionType::DropTable,
                    actionIndex: 0,
                    rawSql: $rawSql,
                    normalizedSql: $normalizedSql,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    isTemporary: $isTemporary,
                    tableNames: $tableNames,
                ),
                $rawSql,
                $normalizedSql,
            );
        }

        if ($i < $count && $tokens[$i]->isKeyword('INDEX')) {
            ++$i;
            $isConcurrently = false;
            if ($i < $count && $tokens[$i]->isKeyword('CONCURRENTLY')) {
                $isConcurrently = true;
                ++$i;
            }

            if (
                $i + 1 < $count
                && $tokens[$i]->isKeyword('IF')
                && $tokens[$i + 1]->isKeyword('EXISTS')
            ) {
                $i += 2;
            }

            [$indexName, $i] = $this->readQualifiedName($tokens, $i);
            $tableName = null;
            if ($i < $count && $tokens[$i]->isKeyword('ON')) {
                [$tableName] = $this->readQualifiedName($tokens, $i + 1);
            }

            return $this->makeSingleActionStatement(
                new SqlAction(
                    type: SqlActionType::DropIndex,
                    actionIndex: 0,
                    rawSql: $rawSql,
                    normalizedSql: $normalizedSql,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    tableName: $tableName,
                    normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName) : null,
                    indexName: $indexName ?? '',
                    isConcurrently: $isConcurrently,
                    containsConcurrently: $isConcurrently,
                ),
                $rawSql,
                $normalizedSql,
            );
        }

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::Other,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                containsConcurrently: $this->hasTopLevelKeyword($tokens, 'CONCURRENTLY'),
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseTruncate(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;

        if ($i < $count && $tokens[$i]->isKeyword('TABLE')) {
            ++$i;
        }
        if ($i < $count && $tokens[$i]->isKeyword('ONLY')) {
            ++$i;
        }

        $tableNames = [];
        while ($i < $count) {
            if (
                $tokens[$i]->isKeyword('RESTART')
                || $tokens[$i]->isKeyword('CONTINUE')
                || $tokens[$i]->isKeyword('CASCADE')
                || $tokens[$i]->isKeyword('RESTRICT')
            ) {
                break;
            }
            [$name, $next] = $this->readQualifiedName($tokens, $i);
            if (null === $name) {
                break;
            }
            $tableNames[] = $name;
            $i = $next;
            if ($i < $count && TokenType::Comma === $tokens[$i]->type) {
                ++$i;
                if ($i < $count && $tokens[$i]->isKeyword('ONLY')) {
                    ++$i;
                }
                continue;
            }
            break;
        }

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::TruncateTable,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                tableNames: $tableNames,
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseRenameTable(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;
        if ($i >= $count || !$tokens[$i]->isKeyword('TABLE')) {
            return $this->makeSingleActionStatement(
                new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: true),
                $rawSql,
                $normalizedSql,
            );
        }
        ++$i;

        $renames = [];
        while ($i < $count) {
            [$from, $i] = $this->readQualifiedName($tokens, $i);
            if (null === $from || $i >= $count || !$tokens[$i]->isKeyword('TO')) {
                break;
            }
            ++$i;
            [$to, $i] = $this->readQualifiedName($tokens, $i);
            if (null === $to) {
                break;
            }
            $renames[] = ['from' => $from, 'to' => $to];
            if ($i < $count && TokenType::Comma === $tokens[$i]->type) {
                ++$i;
                continue;
            }
            break;
        }

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::RenameTable,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                renames: $renames,
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseSet(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;

        if ($i < $count && ($tokens[$i]->isKeyword('LOCAL') || $tokens[$i]->isKeyword('SESSION'))) {
            ++$i;
        }

        $parameter = '';
        if ($i < $count && $tokens[$i]->isWordOrIdentifier()) {
            $parameter = strtolower($tokens[$i]->value);
            ++$i;
        }

        if ($i < $count && (TokenType::Equals === $tokens[$i]->type || $tokens[$i]->isKeyword('TO'))) {
            ++$i;
        }

        $value = null;
        if ($i < $count) {
            $value = $tokens[$i]->value;
        }

        $isValidLockTimeout = 'lock_timeout' === $parameter && $this->isNonZeroTimeoutValue($value);

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::SetLockTimeout,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: false,
                isValidLockTimeout: $isValidLockTimeout,
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function tryParseSelectSetConfigLockTimeout(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): ?SqlStatement {
        $count = \count($tokens);
        for ($i = 1; $i + 4 < $count; ++$i) {
            if (
                $tokens[$i]->isKeyword('SET_CONFIG')
                && TokenType::LParen === $tokens[$i + 1]->type
                && TokenType::StringLiteral === $tokens[$i + 2]->type
                && 'lock_timeout' === strtolower($tokens[$i + 2]->value)
                && TokenType::Comma === $tokens[$i + 3]->type
            ) {
                $valToken = $tokens[$i + 4];

                return $this->makeSingleActionStatement(
                    new SqlAction(
                        type: SqlActionType::SetLockTimeout,
                        actionIndex: 0,
                        rawSql: $rawSql,
                        normalizedSql: $normalizedSql,
                        method: $method,
                        startLine: $startLine,
                        endLine: $endLine,
                        statementIndex: $statementIndex,
                        isDdl: false,
                        isValidLockTimeout: $this->isNonZeroTimeoutValue($valToken->value),
                    ),
                    $rawSql,
                    $normalizedSql,
                );
            }
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     */
    private function tryParseDml(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
    ): ?SqlStatement {
        $count = \count($tokens);
        $depth = 0;
        $dmlIndex = null;
        $operation = null;

        for ($i = 0; $i < $count; ++$i) {
            if (TokenType::LParen === $tokens[$i]->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $tokens[$i]->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 !== $depth) {
                continue;
            }

            if ($tokens[$i]->isKeyword('DELETE') || $tokens[$i]->isKeyword('UPDATE')) {
                $dmlIndex = $i;
                $operation = $tokens[$i]->upper;
                break;
            }

            if ($tokens[$i]->isKeyword('SELECT') || $tokens[$i]->isKeyword('INSERT')) {
                return null;
            }
        }

        if (null === $dmlIndex || null === $operation) {
            return null;
        }

        $tableName = $this->extractDmlTableName($tokens, $dmlIndex, $operation);

        $hasTopLevelWhere = false;
        $depth = 0;
        for ($i = $dmlIndex + 1; $i < $count; ++$i) {
            if (TokenType::LParen === $tokens[$i]->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $tokens[$i]->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 === $depth && $tokens[$i]->isKeyword('WHERE')) {
                $hasTopLevelWhere = true;
                break;
            }
        }

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::Dml,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: false,
                tableName: $tableName,
                normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName) : null,
                dmlOperation: $operation,
                hasTopLevelWhere: $hasTopLevelWhere,
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    private function makeSingleActionStatement(SqlAction $action, string $rawSql, string $normalizedSql): SqlStatement
    {
        return new SqlStatement(
            rawSql: $rawSql,
            normalizedSql: $normalizedSql,
            method: $action->method,
            startLine: $action->startLine,
            endLine: $action->endLine,
            statementIndex: $action->statementIndex,
            isDdl: $action->isDdl,
            actions: [$action],
            isAlterTable: false,
            tableName: $action->tableName,
            normalizedTableName: $action->normalizedTableName,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function extractDmlTableName(array $tokens, int $dmlIndex, string $operation): ?string
    {
        $count = \count($tokens);
        $i = $dmlIndex + 1;

        while (
            $i < $count
            && (
                $tokens[$i]->isKeyword('LOW_PRIORITY')
                || $tokens[$i]->isKeyword('QUICK')
                || $tokens[$i]->isKeyword('IGNORE')
                || $tokens[$i]->isKeyword('ONLY')
            )
        ) {
            ++$i;
        }

        if ('DELETE' === $operation) {
            while ($i < $count && !$tokens[$i]->isKeyword('FROM')) {
                ++$i;
            }
            if ($i < $count && $tokens[$i]->isKeyword('FROM')) {
                ++$i;
                if ($i < $count && $tokens[$i]->isKeyword('ONLY')) {
                    ++$i;
                }
                [$name] = $this->readQualifiedName($tokens, $i);

                return $name;
            }

            return null;
        }

        [$name] = $this->readQualifiedName($tokens, $i);

        return $name;
    }

    private function isNonZeroTimeoutValue(?string $value): bool
    {
        if (null === $value) {
            return false;
        }

        $trimmed = strtolower(trim($value));
        if ('' === $trimmed || 'default' === $trimmed || '0' === $trimmed) {
            return false;
        }

        return 1 !== preg_match('/^0+(?:\.0+)?\s*(?:us|ms|s|min|h|d)?$/', $trimmed);
    }

    /**
     * @param list<Token> $tokens
     */
    private function hasTopLevelKeyword(array $tokens, string $keyword): bool
    {
        $depth = 0;
        foreach ($tokens as $token) {
            if (TokenType::LParen === $token->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $token->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 === $depth && $token->isKeyword($keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return array{0: ?string, 1: int}
     */
    private function readQualifiedName(array $tokens, int $index): array
    {
        $count = \count($tokens);
        if ($index >= $count || !$tokens[$index]->isWordOrIdentifier()) {
            return [null, $index];
        }

        $parts = [$tokens[$index]->value];
        ++$index;

        while (
            $index + 1 < $count
            && TokenType::Dot === $tokens[$index]->type
            && $tokens[$index + 1]->isWordOrIdentifier()
        ) {
            $parts[] = $tokens[$index + 1]->value;
            $index += 2;
        }

        return [implode('.', $parts), $index];
    }
}
