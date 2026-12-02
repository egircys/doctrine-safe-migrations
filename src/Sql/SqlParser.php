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
    private const VALID_ALGORITHMS = ['INSTANT', 'INPLACE', 'COPY', 'NOCOPY', 'DEFAULT'];
    private const VALID_LOCKS = ['NONE', 'SHARED', 'EXCLUSIVE', 'DEFAULT'];

    public function __construct(
        private StatementSplitter $splitter,
        private AlterTableParser $alterTableParser,
        private WhereClauseAnalyzer $whereClauseAnalyzer,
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
            $statement = $this->parseSingleStatement(
                tokens: $chunk['tokens'],
                dialect: $dialect,
                sourceSql: $sql,
                rawSql: $chunk['rawSql'],
                normalizedSql: $chunk['normalizedSql'],
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndexStart + $offset,
            );
            $reasons = array_values(array_unique([...$chunk['unanalyzedReasons'], ...$statement->unanalyzedReasons]));
            $statements[] = new SqlStatement(
                rawSql: $statement->rawSql,
                normalizedSql: $statement->normalizedSql,
                method: $statement->method,
                startLine: $statement->startLine,
                endLine: $statement->endLine,
                statementIndex: $statement->statementIndex,
                isDdl: $statement->isDdl,
                actions: $statement->actions,
                isAlterTable: $statement->isAlterTable,
                tableName: $statement->tableName,
                normalizedTableName: $statement->normalizedTableName,
                algorithm: $statement->algorithm,
                lock: $statement->lock,
                unanalyzedReasons: $reasons,
                callIndex: $statement->callIndex,
                inMultiStatementCall: $statement->inMultiStatementCall,
                conditionalAlgorithm: $statement->conditionalAlgorithm,
                conditionalLock: $statement->conditionalLock,
            );
        }

        return $statements;
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseSingleStatement(
        array $tokens,
        Dialect $dialect,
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
            $alter = $this->alterTableParser->parse($tokens, $sourceSql, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
            if ($alter instanceof SqlStatement) {
                return $alter;
            }

            $isSequence = isset($tokens[1]) && $tokens[1]->isKeyword('SEQUENCE');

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
                isRecognized: $isSequence,
            );
        }

        if ($first->isKeyword('CREATE')) {
            return $this->parseCreate($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
        }

        if ($first->isKeyword('DROP')) {
            return $this->parseDrop($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
        }

        if ($first->isKeyword('TRUNCATE')) {
            return $this->parseTruncate($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('RENAME')) {
            return $this->parseRenameTable($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('SET') || $first->isKeyword('RESET')) {
            return $this->parseSet($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
        }

        if ($first->isKeyword('SELECT')) {
            $setConfig = $this->tryParseSelectSetConfigLockTimeout($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex);
            if ($setConfig instanceof SqlStatement) {
                return $setConfig;
            }
        }

        if ($first->isKeyword('DELETE') || $first->isKeyword('UPDATE') || $first->isKeyword('INSERT') || $first->isKeyword('WITH') || $first->isKeyword('SELECT')) {
            return $this->parseQuery($tokens, $sourceSql, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
        }

        if ($first->isKeyword('REINDEX')) {
            return $this->parseReindex($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
        }

        if ($first->isKeyword('VACUUM')) {
            return $this->parseVacuum($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
        }

        if ($first->isKeyword('CLUSTER')) {
            return $this->parseCluster($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
        }

        if ($first->isKeyword('REFRESH')) {
            return $this->parseRefreshMaterializedView($tokens, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, $dialect);
        }

        if ($first->isKeyword('COMMENT') && isset($tokens[1]) && $tokens[1]->isKeyword('ON')) {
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
                    isDdl: false,
                ),
                $rawSql,
                $normalizedSql,
                isRecognized: true,
            );
        }

        $isDdl = $first->isKeyword('LOCK');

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
        Dialect $dialect,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;

        $isUnique = false;
        $indexType = null;
        if ($i < $count && $tokens[$i]->isKeyword('UNIQUE')) {
            $isUnique = true;
            ++$i;
        } elseif ($i < $count && $tokens[$i]->isKeyword('FULLTEXT')) {
            $indexType = 'FULLTEXT';
            ++$i;
        } elseif ($i < $count && $tokens[$i]->isKeyword('SPATIAL')) {
            $indexType = 'SPATIAL';
            ++$i;
        }

        if ($i < $count && $tokens[$i]->isKeyword('INDEX')) {
            ++$i;
            $isIfNotExists = false;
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
                $isIfNotExists = true;
                $i += 3;
            }

            $indexName = null;
            if ($i < $count && !$tokens[$i]->isKeyword('ON')) {
                [$indexName, $i] = $this->readQualifiedName($tokens, $i);
            }

            $hasOn = $i < $count && $tokens[$i]->isKeyword('ON');
            if ($hasOn) {
                ++$i;
            }
            $isOnOnly = false;
            if ($i < $count && $tokens[$i]->isKeyword('ONLY')) {
                $isOnOnly = true;
                ++$i;
            }

            [$tableName, $i] = $this->readQualifiedName($tokens, $i);
            $tableName ??= '';

            $tailOptions = $dialect->isMysqlFamily()
                ? $this->extractIndexAlgorithmAndLock(\array_slice($tokens, $i))
                : ['algorithm' => null, 'lock' => null, 'conditionalAlgorithm' => null, 'conditionalLock' => null];

            return new SqlStatement(
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                actions: [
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
                        normalizedTableName: MigrationContext::normalizeTableName($tableName, $dialect),
                        indexName: $indexName,
                        algorithm: $tailOptions['algorithm'],
                        lock: $tailOptions['lock'],
                        isUnique: $isUnique,
                        isConcurrently: $isConcurrently,
                        containsConcurrently: $isConcurrently,
                        isIfNotExists: $isIfNotExists,
                        indexType: $indexType,
                        conditionalAlgorithm: $tailOptions['conditionalAlgorithm'],
                        conditionalLock: $tailOptions['conditionalLock'],
                        isOnOnly: $isOnOnly,
                    ),
                ],
                isAlterTable: false,
                tableName: $tableName,
                normalizedTableName: MigrationContext::normalizeTableName($tableName, $dialect),
                algorithm: $tailOptions['algorithm'],
                lock: $tailOptions['lock'],
                unanalyzedReasons: $hasOn && '' !== $tableName && $i < $count ? [] : ['Incomplete CREATE INDEX statement.'],
                conditionalAlgorithm: $tailOptions['conditionalAlgorithm'],
                conditionalLock: $tailOptions['conditionalLock'],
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
                $isTemporary = !$tokens[$i]->isConditional;
            }
            ++$i;
        }

        if ($i < $count && $tokens[$i]->isKeyword('TABLE')) {
            ++$i;
            $isIfNotExists = false;
            if (
                $i + 2 < $count
                && $tokens[$i]->isKeyword('IF')
                && $tokens[$i + 1]->isKeyword('NOT')
                && $tokens[$i + 2]->isKeyword('EXISTS')
            ) {
                $isIfNotExists = true;
                $i += 3;
            }

            [$tableName, $i] = $this->readQualifiedName($tokens, $i);
            if (null !== $tableName) {
                $reasons = [];
                $isPartitionOf = isset($tokens[$i], $tokens[$i + 1])
                    && $tokens[$i]->isKeyword('PARTITION')
                    && $tokens[$i + 1]->isKeyword('OF');

                $hasExplicitColumnDef = isset($tokens[$i]) && TokenType::LParen === $tokens[$i]->type;
                $hasQueryExpression = false;

                if ($hasExplicitColumnDef) {
                    $parenEnd = $this->matchingParenthesis($tokens, $i);
                    $insideColumnDef = null !== $parenEnd ? \array_slice($tokens, $i + 1, $parenEnd - $i - 1) : [];
                    // MySQL accepts `CREATE TABLE t (SELECT ...)` where the first parenthesized body is a query.
                    if (isset($insideColumnDef[0]) && ($insideColumnDef[0]->isKeyword('SELECT') || $insideColumnDef[0]->isKeyword('WITH') || $insideColumnDef[0]->isKeyword('TABLE') || $insideColumnDef[0]->isKeyword('VALUES'))) {
                        $hasQueryExpression = true;
                    }
                    $afterColumnDef = null !== $parenEnd ? \array_slice($tokens, $parenEnd + 1) : [];
                } else {
                    $afterColumnDef = \array_slice($tokens, $i);
                }

                if (!$isPartitionOf) {
                    // Only inspect tokens OUTSIDE column definition parentheses so columns named `values`/`select`/`table` do not trigger false positives.
                    $topLevelAfter = [];
                    $depth = 0;
                    foreach ($afterColumnDef as $tok) {
                        if (TokenType::LParen === $tok->type) {
                            ++$depth;
                            continue;
                        }
                        if (TokenType::RParen === $tok->type) {
                            $depth = max(0, $depth - 1);
                            continue;
                        }
                        if (0 === $depth) {
                            $topLevelAfter[] = $tok;
                        }
                    }

                    foreach ($topLevelAfter as $token) {
                        if ($token->isKeyword('AS') || $token->isKeyword('SELECT') || $token->isKeyword('TABLE') || $token->isKeyword('VALUES') || $token->isKeyword('WITH')) {
                            $hasQueryExpression = true;
                            break;
                        }
                    }
                    // MySQL parenthesized query after column definitions: `CREATE TABLE users (id INT) (SELECT id FROM old_users)`
                    if ($hasExplicitColumnDef && isset($afterColumnDef[0]) && TokenType::LParen === $afterColumnDef[0]->type) {
                        $queryParenEnd = $this->matchingParenthesis($afterColumnDef, 0);
                        $inner = null !== $queryParenEnd ? \array_slice($afterColumnDef, 1, $queryParenEnd - 1) : [];
                        if (isset($inner[0]) && ($inner[0]->isKeyword('SELECT') || $inner[0]->isKeyword('WITH') || $inner[0]->isKeyword('TABLE') || $inner[0]->isKeyword('VALUES'))) {
                            $hasQueryExpression = true;
                        }
                    }
                }

                if ($isPartitionOf) {
                    $reasons[] = 'CREATE TABLE ... PARTITION OF acquires locks on the parent table and is not fully analyzed.';
                } else {
                    if ($hasQueryExpression) {
                        $reasons[] = 'CREATE TABLE from a query does not establish an empty table.';
                    }
                    if (Dialect::PostgreSQL === $dialect && $this->hasTopLevelKeyword($afterColumnDef, 'INHERITS')) {
                        $reasons[] = 'CREATE TABLE ... INHERITS acquires locks on parent tables and is not fully analyzed.';
                    }
                    if (!$hasExplicitColumnDef) {
                        $reasons[] = 'Only CREATE TABLE with an explicit column definition is fully analyzed.';
                    }
                }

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
                        normalizedTableName: MigrationContext::normalizeTableName($tableName, $dialect),
                        isTemporary: $isTemporary,
                        isIfNotExists: $isIfNotExists,
                        isPopulatedCreate: $hasQueryExpression,
                    ),
                    $rawSql,
                    $normalizedSql,
                    $reasons,
                );
            }
        }

        $isSequence = $i < $count && $tokens[$i]->isKeyword('SEQUENCE');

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
            isRecognized: $isSequence,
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
        Dialect $dialect,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;

        $isTemporary = false;
        if ($i < $count && ($tokens[$i]->isKeyword('TEMPORARY') || $tokens[$i]->isKeyword('TEMP'))) {
            $isTemporary = !$tokens[$i]->isConditional;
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

            $hasCascade = $i < $count && $tokens[$i]->isKeyword('CASCADE');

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
                    hasCascade: $hasCascade,
                ),
                $rawSql,
                $normalizedSql,
                [] !== $tableNames && ($i === $count || ($i + 1 === $count && ($tokens[$i]->isKeyword('CASCADE') || $tokens[$i]->isKeyword('RESTRICT'))))
                    ? [] : ['DROP TABLE was only partially parsed.'],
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
            // PostgreSQL supports dropping multiple indexes: DROP INDEX idx1, idx2 [CASCADE|RESTRICT]
            if (Dialect::PostgreSQL === $dialect) {
                while ($i < $count && TokenType::Comma === $tokens[$i]->type) {
                    ++$i;
                    [$extraIndex, $nextIndex] = $this->readQualifiedName($tokens, $i);
                    if (null === $extraIndex) {
                        break;
                    }
                    $i = $nextIndex;
                }
            }

            $tableName = null;
            if ($i < $count && $tokens[$i]->isKeyword('ON')) {
                [$tableName, $i] = $this->readQualifiedName($tokens, $i + 1);
            }

            $tailOptions = ['algorithm' => null, 'lock' => null, 'conditionalAlgorithm' => null, 'conditionalLock' => null];
            if ($dialect->isMysqlFamily() && $i < $count) {
                $consumed = $this->consumeIndexAlgorithmAndLock($tokens, $i);
                $tailOptions = $consumed['options'];
                $i = $consumed['nextIndex'];
            }

            $hasCascade = $i < $count && $tokens[$i]->isKeyword('CASCADE');
            $fullyParsed = null !== $indexName
                && ($i === $count || ($i + 1 === $count && ($tokens[$i]->isKeyword('CASCADE') || $tokens[$i]->isKeyword('RESTRICT'))));

            return new SqlStatement(
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                actions: [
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
                        normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName, $dialect) : null,
                        indexName: $indexName ?? '',
                        algorithm: $tailOptions['algorithm'],
                        lock: $tailOptions['lock'],
                        isConcurrently: $isConcurrently,
                        containsConcurrently: $isConcurrently,
                        hasCascade: $hasCascade,
                        conditionalAlgorithm: $tailOptions['conditionalAlgorithm'],
                        conditionalLock: $tailOptions['conditionalLock'],
                    ),
                ],
                isAlterTable: false,
                tableName: $tableName,
                normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName, $dialect) : null,
                algorithm: $tailOptions['algorithm'],
                lock: $tailOptions['lock'],
                unanalyzedReasons: $fullyParsed ? [] : ['DROP INDEX was only partially parsed.'],
                conditionalAlgorithm: $tailOptions['conditionalAlgorithm'],
                conditionalLock: $tailOptions['conditionalLock'],
            );
        }

        $isSequence = $i < $count && $tokens[$i]->isKeyword('SEQUENCE');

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
                hasCascade: $this->hasTopLevelKeyword($tokens, 'CASCADE'),
            ),
            $rawSql,
            $normalizedSql,
            isRecognized: $isSequence,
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
                hasCascade: $this->hasTopLevelKeyword($tokens, 'CASCADE'),
            ),
            $rawSql,
            $normalizedSql,
            [] === $tableNames ? ['TRUNCATE table could not be determined.'] : [],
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
            [] !== $renames && $i === $count ? [] : ['RENAME TABLE was only partially parsed.'],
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
        $isLocal = isset($tokens[$i]) && $tokens[$i]->isKeyword('LOCAL');
        if (
            $i < $count
            && ($isLocal || $tokens[$i]->isKeyword('SESSION') || $tokens[$i]->isKeyword('GLOBAL') || $tokens[$i]->isKeyword('PERSIST') || $tokens[$i]->isKeyword('PERSIST_ONLY'))
        ) {
            ++$i;
        }
        // Handle MySQL/MariaDB @@var, @@SESSION.var, @@LOCAL.var, @@GLOBAL.var
        while ($i < $count && TokenType::Operator === $tokens[$i]->type && '@' === $tokens[$i]->value) {
            ++$i;
        }
        if (
            $i + 2 < $count
            && ($tokens[$i]->isKeyword('SESSION') || $tokens[$i]->isKeyword('LOCAL') || $tokens[$i]->isKeyword('GLOBAL'))
            && TokenType::Dot === $tokens[$i + 1]->type
        ) {
            $i += 2;
        }
        $parameter = isset($tokens[$i]) ? strtolower($tokens[$i]->value) : '';
        ++$i;
        $isReset = $tokens[0]->isKeyword('RESET');
        $isLockTimeout = 'lock_timeout' === $parameter || ($isReset && 'all' === $parameter);
        $reasons = [];
        $sessionChangingParameters = ['search_path', 'schema', 'role', 'authorization', 'autocommit'];
        if (\in_array($parameter, $sessionChangingParameters, true) || ($isReset && 'all' === $parameter)) {
            $reasons[] = 'Session name resolution or transaction mode changes cannot be tracked safely.';
        }
        // Check additional comma-separated assignments in MySQL/MariaDB SET (e.g. `SET sql_mode = '', autocommit = 0`).
        if (!$isReset && [] === $reasons) {
            foreach ($this->extractAdditionalSetParameters($tokens, $i) as $extraParam) {
                if (\in_array($extraParam, $sessionChangingParameters, true)) {
                    $reasons[] = 'Session name resolution or transaction mode changes cannot be tracked safely.';
                    break;
                }
            }
        }
        if (!$isLockTimeout) {
            return $this->makeSingleActionStatement(
                new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: false),
                $rawSql,
                $normalizedSql,
                $reasons,
                isRecognized: $count >= 2,
            );
        }
        if ($i < $count && (TokenType::Equals === $tokens[$i]->type || $tokens[$i]->isKeyword('TO'))) {
            ++$i;
        }
        $value = $tokens[$i] ?? null;
        $isValid = !$isReset && $i + 1 === $count && null !== $value
            && \in_array($value->type, [TokenType::StringLiteral, TokenType::Number], true)
            && !$this->hasConditionalTokens($tokens)
            && $this->isNonZeroTimeoutValue($value->value);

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
                isValidLockTimeout: $isValid,
                isLocalLockTimeout: $isLocal,
            ),
            $rawSql,
            $normalizedSql,
            $reasons,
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
        foreach ($tokens as $index => $token) {
            if (!$token->isKeyword('SET_CONFIG')) {
                continue;
            }
            $parameter = $tokens[$index + 2] ?? null;
            if (null === $parameter || TokenType::StringLiteral !== $parameter->type) {
                return $this->makeSingleActionStatement(
                    new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: false),
                    $rawSql,
                    $normalizedSql,
                    ['Dynamic set_config parameters cannot be analyzed.'],
                );
            }
            if ('lock_timeout' !== strtolower($parameter->value)) {
                return $this->makeSingleActionStatement(
                    new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: false),
                    $rawSql,
                    $normalizedSql,
                    ['Session state changed through set_config cannot be tracked safely.'],
                );
            }
            $isExactCall = 1 === $index && 9 === \count($tokens)
                && TokenType::LParen === $tokens[2]->type
                && TokenType::Comma === $tokens[4]->type
                && TokenType::StringLiteral === $tokens[5]->type
                && TokenType::Comma === $tokens[6]->type
                && ($tokens[7]->isKeyword('TRUE') || $tokens[7]->isKeyword('FALSE'))
                && TokenType::RParen === $tokens[8]->type;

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
                    isValidLockTimeout: $isExactCall && $this->isNonZeroTimeoutValue($tokens[5]->value),
                    isLocalLockTimeout: $isExactCall && $tokens[7]->isKeyword('TRUE'),
                ),
                $rawSql,
                $normalizedSql,
                $isExactCall ? [] : ['Conditional or complex set_config calls cannot establish a lock timeout.'],
            );
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseQuery(
        array $tokens,
        string $sourceSql,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        Dialect $dialect,
    ): SqlStatement {
        $actions = [];
        $reasons = [];
        $this->collectQueryActions($tokens, $sourceSql, $method, $startLine, $endLine, $statementIndex, $dialect, $actions, $reasons);
        if ([] === $actions) {
            $actions[] = new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: false);
        }

        return new SqlStatement(
            rawSql: $rawSql,
            normalizedSql: $normalizedSql,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: false,
            actions: $actions,
            unanalyzedReasons: array_values(array_unique($reasons)),
        );
    }

    /**
     * Each CTE and subquery has its own WHERE scope. Only the command at the
     * head of that scope can be classified as DML; ON CONFLICT DO UPDATE and
     * SELECT ... FOR UPDATE are not separate writes.
     *
     * @param list<Token>     $tokens
     * @param list<SqlAction> $actions
     * @param list<string>    $reasons
     */
    private function collectQueryActions(
        array $tokens,
        string $sourceSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        Dialect $dialect,
        array &$actions,
        array &$reasons,
    ): void {
        if ([] === $tokens) {
            $reasons[] = 'Empty query body.';

            return;
        }
        $count = \count($tokens);
        $i = 0;
        if ($tokens[0]->isKeyword('WITH')) {
            ++$i;
            if (isset($tokens[$i]) && $tokens[$i]->isKeyword('RECURSIVE')) {
                ++$i;
            }
            do {
                if (!isset($tokens[$i]) || !$tokens[$i]->isWordOrIdentifier()) {
                    $reasons[] = 'Unrecognized common table expression name.';

                    return;
                }
                ++$i;
                if (isset($tokens[$i]) && TokenType::LParen === $tokens[$i]->type) {
                    $end = $this->matchingParenthesis($tokens, $i);
                    if (null === $end) {
                        $reasons[] = 'Unbalanced common table expression column list.';

                        return;
                    }
                    $i = $end + 1;
                }
                if (!isset($tokens[$i]) || !$tokens[$i]->isKeyword('AS')) {
                    $reasons[] = 'Unrecognized common table expression syntax.';

                    return;
                }
                ++$i;
                if (isset($tokens[$i]) && $tokens[$i]->isKeyword('NOT')) {
                    ++$i;
                }
                if (isset($tokens[$i]) && $tokens[$i]->isKeyword('MATERIALIZED')) {
                    ++$i;
                }
                $end = $this->matchingParenthesis($tokens, $i);
                if (null === $end) {
                    $reasons[] = 'Unrecognized common table expression body.';

                    return;
                }
                $this->collectQueryActions(\array_slice($tokens, $i + 1, $end - $i - 1), $sourceSql, $method, $startLine, $endLine, $statementIndex, $dialect, $actions, $reasons);
                $i = $end + 1;
                if (!isset($tokens[$i]) || TokenType::Comma !== $tokens[$i]->type) {
                    break;
                }
                ++$i;
            } while ($i < $count);
        }
        $queryTokens = \array_slice($tokens, $i);
        $first = $queryTokens[0] ?? null;
        if (null === $first) {
            $reasons[] = 'Common table expression has no final query.';

            return;
        }
        foreach ($queryTokens as $token) {
            if ($token->isKeyword('SET_CONFIG')) {
                $reasons[] = 'Session state changed inside a query cannot be tracked safely.';
            }
        }
        if ($first->isKeyword('SELECT') && $this->hasTopLevelKeyword($queryTokens, 'INTO')) {
            $reasons[] = 'SELECT INTO creates a table and is not fully analyzed.';
        }
        if ($first->isKeyword('UPDATE') || $first->isKeyword('DELETE') || $first->isKeyword('INSERT')) {
            $tableName = $this->extractDmlTableName($queryTokens, 0, $first->upper);
            if (null === $tableName) {
                $reasons[] = 'DML target table could not be determined.';
            }
            if ($first->isKeyword('UPDATE') && !$this->hasTopLevelKeyword($queryTokens, 'SET')) {
                $reasons[] = 'UPDATE has no understood SET clause.';
            }
            if ($first->isKeyword('DELETE') && !$this->hasTopLevelKeyword($queryTokens, 'FROM')) {
                $reasons[] = 'DELETE has no understood FROM clause.';
            }
            $last = $queryTokens[\count($queryTokens) - 1];
            $hasTopLevelWhere = $this->hasTopLevelKeyword($queryTokens, 'WHERE');
            $hasIneffectiveWhere = $hasTopLevelWhere
                && ($first->isKeyword('UPDATE') || $first->isKeyword('DELETE'))
                && $this->whereClauseAnalyzer->isProvablyTautological($queryTokens, $dialect);
            $hasRowLimit = $this->hasSupportedDmlRowLimit($queryTokens, $dialect);
            if (($first->isKeyword('UPDATE') || $first->isKeyword('DELETE')) && $this->hasTopLevelKeyword($queryTokens, 'LIMIT') && !$hasRowLimit) {
                $reasons[] = 'DML LIMIT is not a supported unconditional single-table integer row bound.';
            }
            $actions[] = new SqlAction(
                type: SqlActionType::Dml,
                actionIndex: \count($actions),
                rawSql: trim(substr($sourceSql, $first->startOffset, $last->endOffset - $first->startOffset)),
                normalizedSql: SqlLexer::normalizeTokens($queryTokens, $dialect),
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: false,
                tableName: $tableName,
                normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName, $dialect) : null,
                dmlOperation: $first->upper,
                hasTopLevelWhere: $hasTopLevelWhere,
                hasIneffectiveWhere: $hasIneffectiveWhere,
                hasRowLimit: $hasRowLimit,
            );
        } elseif (!$first->isKeyword('SELECT') && !$first->isKeyword('VALUES') && !$first->isKeyword('TABLE')) {
            $reasons[] = 'Unsupported query command: '.$first->upper.'.';
        }
        for ($j = 0; $j < \count($queryTokens); ++$j) {
            if (TokenType::LParen !== $queryTokens[$j]->type) {
                continue;
            }
            $end = $this->matchingParenthesis($queryTokens, $j);
            if (null === $end) {
                $reasons[] = 'Unbalanced query parentheses.';
                break;
            }
            $nested = \array_slice($queryTokens, $j + 1, $end - $j - 1);
            $nestedFirst = $nested[0] ?? null;
            if (null !== $nestedFirst && ($nestedFirst->isKeyword('WITH') || $nestedFirst->isKeyword('SELECT'))) {
                $this->collectQueryActions($nested, $sourceSql, $method, $startLine, $endLine, $statementIndex, $dialect, $actions, $reasons);
                $j = $end;
            }
        }
    }

    /**
     * @param list<Token> $tokens
     */
    private function matchingParenthesis(array $tokens, int $start): ?int
    {
        if (!isset($tokens[$start]) || TokenType::LParen !== $tokens[$start]->type) {
            return null;
        }
        $depth = 0;
        for ($i = $start; $i < \count($tokens); ++$i) {
            if (TokenType::LParen === $tokens[$i]->type) {
                ++$depth;
            } elseif (TokenType::RParen === $tokens[$i]->type && 0 === --$depth) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<string> $unanalyzedReasons
     */
    private function makeSingleActionStatement(SqlAction $action, string $rawSql, string $normalizedSql, array $unanalyzedReasons = [], bool $isRecognized = false): SqlStatement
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
            unanalyzedReasons: [] === $unanalyzedReasons && SqlActionType::Other === $action->type && !$isRecognized
                ? ['Unsupported SQL statement.'] : $unanalyzedReasons,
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
                || $tokens[$i]->isKeyword('HIGH_PRIORITY')
                || $tokens[$i]->isKeyword('DELAYED')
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

        if ('INSERT' === $operation && isset($tokens[$i]) && $tokens[$i]->isKeyword('INTO')) {
            ++$i;
        }
        [$name] = $this->readQualifiedName($tokens, $i);

        return $name;
    }

    /**
     * A LIMIT bounds supported single-table MySQL/MariaDB writes independently
     * of whether they have a WHERE clause. LIMIT inside a subquery, a versioned
     * comment, or unsupported multi-table DML cannot establish this fact.
     *
     * @param list<Token> $tokens
     */
    private function hasSupportedDmlRowLimit(array $tokens, Dialect $dialect): bool
    {
        $operation = $tokens[0]->upper ?? '';
        if (!$dialect->isMysqlFamily() || !\in_array($operation, ['UPDATE', 'DELETE'], true) || $this->hasConditionalTokens($tokens)) {
            return false;
        }

        $i = 1;
        $modifiers = 'DELETE' === $operation ? ['LOW_PRIORITY', 'QUICK', 'IGNORE'] : ['LOW_PRIORITY', 'IGNORE'];
        while (isset($tokens[$i]) && TokenType::Word === $tokens[$i]->type && \in_array($tokens[$i]->upper, $modifiers, true)) {
            ++$i;
        }
        if ('DELETE' === $operation) {
            if (!isset($tokens[$i]) || !$tokens[$i]->isKeyword('FROM')) {
                return false;
            }
            ++$i;
        }

        [$table, $i] = $this->readQualifiedName($tokens, $i);
        if (null === $table) {
            return false;
        }
        if (isset($tokens[$i]) && $tokens[$i]->isKeyword('PARTITION')) {
            $partitionEnd = $this->matchingParenthesis($tokens, $i + 1);
            if (null === $partitionEnd) {
                return false;
            }
            $i = $partitionEnd + 1;
        }
        if (isset($tokens[$i]) && $tokens[$i]->isKeyword('AS')) {
            ++$i;
            if (!isset($tokens[$i]) || !$tokens[$i]->isWordOrIdentifier()) {
                return false;
            }
            ++$i;
        } elseif (isset($tokens[$i]) && $tokens[$i]->isWordOrIdentifier() && !\in_array($tokens[$i]->upper, ['SET', 'WHERE', 'ORDER', 'LIMIT', 'USING', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS', 'NATURAL', 'STRAIGHT_JOIN'], true)) {
            ++$i;
        }
        if (!isset($tokens[$i]) || ('UPDATE' === $operation ? !$tokens[$i]->isKeyword('SET') : !\in_array($tokens[$i]->upper, ['WHERE', 'ORDER', 'LIMIT'], true))) {
            return false;
        }

        $depth = 0;
        $limitIndex = null;
        for ($count = \count($tokens); $i < $count; ++$i) {
            if (TokenType::LParen === $tokens[$i]->type) {
                ++$depth;
            } elseif (TokenType::RParen === $tokens[$i]->type) {
                --$depth;
            } elseif (
                0 === $depth
                && $tokens[$i]->isKeyword('LIMIT')
                && TokenType::Dot !== ($tokens[$i - 1]->type ?? null)
                && TokenType::Dot !== ($tokens[$i + 1]->type ?? null)
            ) {
                if (null !== $limitIndex) {
                    return false;
                }
                $limitIndex = $i;
            }
        }
        if (null === $limitIndex) {
            return false;
        }

        $limit = $tokens[$limitIndex + 1] ?? null;
        if (null === $limit || TokenType::Number !== $limit->type || 1 !== preg_match('/^[0-9]+$/D', $limit->value)) {
            return false;
        }
        // MySQL/MariaDB parse row counts as unsigned 64-bit integers.
        $digits = ltrim($limit->value, '0');
        if (\strlen($digits) > 20 || (20 === \strlen($digits) && strcmp($digits, '18446744073709551615') > 0)) {
            return false;
        }
        $next = $tokens[$limitIndex + 2] ?? null;

        return null === $next || (Dialect::MariaDB === $dialect && 'DELETE' === $operation && $next->isKeyword('RETURNING'));
    }

    /**
     * @param list<Token> $tokens
     */
    private function hasConditionalTokens(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token->isConditional) {
                return true;
            }
        }

        return false;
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

        if (1 !== preg_match('/^([0-9]+(?:\.[0-9]+)?|\.[0-9]+)\s*(us|ms|s|min|h|d)?$/', $trimmed, $matches)) {
            return false;
        }
        $millisecondsPerUnit = match ($matches[2] ?? '') {
            'us' => 0.001,
            's' => 1000,
            'min' => 60000,
            'h' => 3600000,
            'd' => 86400000,
            default => 1,
        };

        return (float) $matches[1] * $millisecondsPerUnit >= 1;
    }

    /**
     * @param list<Token> $tokens
     */
    private function hasTopLevelKeyword(array $tokens, string $keyword): bool
    {
        $depth = 0;
        foreach ($tokens as $i => $token) {
            if (TokenType::LParen === $token->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $token->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (
                0 === $depth
                && !$token->isConditional
                && $token->isKeyword($keyword)
                && TokenType::Dot !== ($tokens[$i - 1]->type ?? null)
                && TokenType::Dot !== ($tokens[$i + 1]->type ?? null)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseReindex(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        Dialect $dialect,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;
        $isConcurrently = false;

        if ($i < $count && TokenType::LParen === $tokens[$i]->type) {
            $end = $this->matchingParenthesis($tokens, $i);
            if (null !== $end) {
                $optionTokens = \array_slice($tokens, $i + 1, $end - $i - 1);
                $isConcurrently = $this->hasEnabledParenthesizedOption($optionTokens, 'CONCURRENTLY');
                $i = $end + 1;
            }
        }

        $targetKind = null;
        if ($i < $count && ($tokens[$i]->isKeyword('INDEX') || $tokens[$i]->isKeyword('TABLE') || $tokens[$i]->isKeyword('SCHEMA') || $tokens[$i]->isKeyword('DATABASE') || $tokens[$i]->isKeyword('SYSTEM'))) {
            $targetKind = $tokens[$i]->upper;
            ++$i;
        }

        if ($i < $count && $tokens[$i]->isKeyword('CONCURRENTLY')) {
            $isConcurrently = true;
            ++$i;
        }

        [$targetName] = $this->readQualifiedName($tokens, $i);

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::Reindex,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                tableName: 'TABLE' === $targetKind ? $targetName : null,
                normalizedTableName: 'TABLE' === $targetKind && null !== $targetName ? MigrationContext::normalizeTableName($targetName, $dialect) : null,
                indexName: 'TABLE' !== $targetKind ? $targetName : null,
                isConcurrently: $isConcurrently,
                containsConcurrently: $isConcurrently,
            ),
            $rawSql,
            $normalizedSql,
            null !== $targetKind && null !== $targetName ? [] : ['REINDEX statement was only partially parsed.'],
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseVacuum(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        Dialect $dialect,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;
        $isFull = false;

        if ($i < $count && TokenType::LParen === $tokens[$i]->type) {
            $end = $this->matchingParenthesis($tokens, $i);
            if (null !== $end) {
                $optionTokens = \array_slice($tokens, $i + 1, $end - $i - 1);
                $isFull = $this->hasEnabledParenthesizedOption($optionTokens, 'FULL');
                $i = $end + 1;
            }
        } else {
            while ($i < $count && ($tokens[$i]->isKeyword('FULL') || $tokens[$i]->isKeyword('FREEZE') || $tokens[$i]->isKeyword('VERBOSE') || $tokens[$i]->isKeyword('ANALYZE') || $tokens[$i]->isKeyword('ANALYSE'))) {
                if ($tokens[$i]->isKeyword('FULL')) {
                    $isFull = true;
                }
                ++$i;
            }
        }

        [$tableName] = $this->readQualifiedName($tokens, $i);

        if ($isFull) {
            return $this->makeSingleActionStatement(
                new SqlAction(
                    type: SqlActionType::VacuumFull,
                    actionIndex: 0,
                    rawSql: $rawSql,
                    normalizedSql: $normalizedSql,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    tableName: $tableName,
                    normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName, $dialect) : null,
                ),
                $rawSql,
                $normalizedSql,
            );
        }

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::Vacuum,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: false,
                tableName: $tableName,
                normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName, $dialect) : null,
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseCluster(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        Dialect $dialect,
    ): SqlStatement {
        $count = \count($tokens);
        $i = 1;
        if ($i < $count && TokenType::LParen === $tokens[$i]->type) {
            $end = $this->matchingParenthesis($tokens, $i);
            if (null !== $end) {
                $i = $end + 1;
            }
        } elseif ($i < $count && $tokens[$i]->isKeyword('VERBOSE')) {
            ++$i;
        }

        [$tableName] = $this->readQualifiedName($tokens, $i);

        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::Cluster,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                tableName: $tableName,
                normalizedTableName: null !== $tableName ? MigrationContext::normalizeTableName($tableName, $dialect) : null,
            ),
            $rawSql,
            $normalizedSql,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseRefreshMaterializedView(
        array $tokens,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        Dialect $dialect,
    ): SqlStatement {
        $count = \count($tokens);
        if ($count < 4 || !$tokens[1]->isKeyword('MATERIALIZED') || !$tokens[2]->isKeyword('VIEW')) {
            return $this->makeSingleActionStatement(
                new SqlAction(SqlActionType::Other, 0, $rawSql, $normalizedSql, $method, $startLine, $endLine, $statementIndex, isDdl: true),
                $rawSql,
                $normalizedSql,
            );
        }

        $i = 3;
        $isConcurrently = false;
        if ($tokens[$i]->isKeyword('CONCURRENTLY')) {
            $isConcurrently = true;
            ++$i;
        }

        [$viewName] = $this->readQualifiedName($tokens, $i);

        // PostgreSQL permits REFRESH MATERIALIZED VIEW CONCURRENTLY inside a transaction block.
        return $this->makeSingleActionStatement(
            new SqlAction(
                type: SqlActionType::RefreshMaterializedView,
                actionIndex: 0,
                rawSql: $rawSql,
                normalizedSql: $normalizedSql,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                tableName: $viewName,
                normalizedTableName: null !== $viewName ? MigrationContext::normalizeTableName($viewName, $dialect) : null,
                isConcurrently: $isConcurrently,
                containsConcurrently: false,
            ),
            $rawSql,
            $normalizedSql,
            null !== $viewName ? [] : ['REFRESH MATERIALIZED VIEW target could not be determined.'],
        );
    }

    /**
     * @param list<Token> $optionTokens
     */
    private function hasEnabledParenthesizedOption(array $optionTokens, string $optionName): bool
    {
        $count = \count($optionTokens);
        for ($i = 0; $i < $count; ++$i) {
            if (!$optionTokens[$i]->isKeyword($optionName)) {
                continue;
            }
            $next = $optionTokens[$i + 1] ?? null;
            if (null === $next || TokenType::Comma === $next->type) {
                return true;
            }

            // PostgreSQL utility options accept unquoted or single-quoted boolean values ('false', 'off', '0', 'no', 'f').
            $normalized = strtoupper(trim($next->value));

            return !\in_array($normalized, ['FALSE', 'OFF', '0', 'NO', 'F'], true);
        }

        return false;
    }

    /**
     * Extracts additional variable names from comma-separated SET assignments (e.g. `SET a = 1, @@autocommit = 0`).
     *
     * @param list<Token> $tokens
     *
     * @return list<string>
     */
    private function extractAdditionalSetParameters(array $tokens, int $startIndex): array
    {
        $parameters = [];
        $count = \count($tokens);
        $depth = 0;

        for ($j = $startIndex; $j < $count; ++$j) {
            if (TokenType::LParen === $tokens[$j]->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $tokens[$j]->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 !== $depth || TokenType::Comma !== $tokens[$j]->type) {
                continue;
            }

            $k = $j + 1;
            if (
                $k < $count
                && ($tokens[$k]->isKeyword('LOCAL') || $tokens[$k]->isKeyword('SESSION') || $tokens[$k]->isKeyword('GLOBAL') || $tokens[$k]->isKeyword('PERSIST') || $tokens[$k]->isKeyword('PERSIST_ONLY'))
            ) {
                ++$k;
            }
            while ($k < $count && TokenType::Operator === $tokens[$k]->type && '@' === $tokens[$k]->value) {
                ++$k;
            }
            if (
                $k + 2 < $count
                && ($tokens[$k]->isKeyword('SESSION') || $tokens[$k]->isKeyword('LOCAL') || $tokens[$k]->isKeyword('GLOBAL'))
                && TokenType::Dot === $tokens[$k + 1]->type
            ) {
                $k += 2;
            }
            if ($k < $count && $tokens[$k]->isWordOrIdentifier()) {
                $parameters[] = strtolower($tokens[$k]->value);
            }
        }

        return $parameters;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return array{algorithm: ?string, lock: ?string, conditionalAlgorithm: ?string, conditionalLock: ?string}
     */
    private function extractIndexAlgorithmAndLock(array $tokens): array
    {
        $algorithm = null;
        $lock = null;
        $conditionalAlgorithm = null;
        $conditionalLock = null;
        $depth = 0;
        $count = \count($tokens);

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

            if ($tokens[$i]->isKeyword('ALGORITHM')) {
                $next = $i + 1;
                if ($next < $count && TokenType::Equals === $tokens[$next]->type) {
                    ++$next;
                }
                if ($next < $count && TokenType::Word === $tokens[$next]->type && \in_array($tokens[$next]->upper, self::VALID_ALGORITHMS, true)) {
                    if ($tokens[$i]->isConditional || $tokens[$next]->isConditional) {
                        $conditionalAlgorithm = $tokens[$next]->upper;
                    } else {
                        $algorithm = $tokens[$next]->upper;
                    }
                    $i = $next;
                }
            } elseif ($tokens[$i]->isKeyword('LOCK')) {
                $next = $i + 1;
                if ($next < $count && TokenType::Equals === $tokens[$next]->type) {
                    ++$next;
                }
                if ($next < $count && TokenType::Word === $tokens[$next]->type && \in_array($tokens[$next]->upper, self::VALID_LOCKS, true)) {
                    if ($tokens[$i]->isConditional || $tokens[$next]->isConditional) {
                        $conditionalLock = $tokens[$next]->upper;
                    } else {
                        $lock = $tokens[$next]->upper;
                    }
                    $i = $next;
                }
            }
        }

        return [
            'algorithm' => $algorithm,
            'lock' => $lock,
            'conditionalAlgorithm' => $conditionalAlgorithm,
            'conditionalLock' => $conditionalLock,
        ];
    }

    /**
     * @param list<Token> $tokens
     *
     * @return array{options: array{algorithm: ?string, lock: ?string, conditionalAlgorithm: ?string, conditionalLock: ?string}, nextIndex: int}
     */
    private function consumeIndexAlgorithmAndLock(array $tokens, int $startIndex): array
    {
        $algorithm = null;
        $lock = null;
        $conditionalAlgorithm = null;
        $conditionalLock = null;
        $count = \count($tokens);
        $i = $startIndex;

        while ($i < $count) {
            if ($tokens[$i]->isKeyword('ALGORITHM')) {
                $next = $i + 1;
                if ($next < $count && TokenType::Equals === $tokens[$next]->type) {
                    ++$next;
                }
                if ($next < $count && TokenType::Word === $tokens[$next]->type && \in_array($tokens[$next]->upper, self::VALID_ALGORITHMS, true)) {
                    if ($tokens[$i]->isConditional || $tokens[$next]->isConditional) {
                        $conditionalAlgorithm = $tokens[$next]->upper;
                    } else {
                        $algorithm = $tokens[$next]->upper;
                    }
                    $i = $next + 1;
                    continue;
                }
            } elseif ($tokens[$i]->isKeyword('LOCK')) {
                $next = $i + 1;
                if ($next < $count && TokenType::Equals === $tokens[$next]->type) {
                    ++$next;
                }
                if ($next < $count && TokenType::Word === $tokens[$next]->type && \in_array($tokens[$next]->upper, self::VALID_LOCKS, true)) {
                    if ($tokens[$i]->isConditional || $tokens[$next]->isConditional) {
                        $conditionalLock = $tokens[$next]->upper;
                    } else {
                        $lock = $tokens[$next]->upper;
                    }
                    $i = $next + 1;
                    continue;
                }
            }
            break;
        }

        return [
            'options' => [
                'algorithm' => $algorithm,
                'lock' => $lock,
                'conditionalAlgorithm' => $conditionalAlgorithm,
                'conditionalLock' => $conditionalLock,
            ],
            'nextIndex' => $i,
        ];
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

        $parts = [$tokens[$index]->identifierName()];
        ++$index;

        while (
            $index + 1 < $count
            && TokenType::Dot === $tokens[$index]->type
            && $tokens[$index + 1]->isWordOrIdentifier()
        ) {
            $parts[] = $tokens[$index + 1]->identifierName();
            $index += 2;
        }

        return [implode('.', $parts), $index];
    }
}
