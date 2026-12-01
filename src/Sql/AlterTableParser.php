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
final readonly class AlterTableParser
{
    private const VALID_ALGORITHMS = ['INSTANT', 'INPLACE', 'COPY', 'NOCOPY', 'DEFAULT'];
    private const VALID_LOCKS = ['NONE', 'SHARED', 'EXCLUSIVE', 'DEFAULT'];

    private const VOLATILE_PG_FUNCTIONS = [
        'RANDOM',
        'GEN_RANDOM_UUID',
        'UUID_GENERATE_V4',
        'UUID_GENERATE_V1',
        'UUID_GENERATE_V1MC',
        'UUID_GENERATE_V3',
        'UUID_GENERATE_V5',
        'UUIDV4',
        'UUIDV7',
        'CLOCK_TIMESTAMP',
        'TIMEOFDAY',
        'NEXTVAL',
        'SETVAL',
        'TXID_CURRENT',
        'PG_CURRENT_XACT_ID',
        'PG_RANDOM_UUID',
    ];

    private const COLUMN_DEF_STOP_KEYWORDS = [
        'NOT',
        'NULL',
        'PRIMARY',
        'UNIQUE',
        'CHECK',
        'REFERENCES',
        'CONSTRAINT',
        'COLLATE',
        'GENERATED',
        'COMMENT',
        'FIRST',
        'AFTER',
        'ON',
        'AUTO_INCREMENT',
        'STORAGE',
        'COMPRESSION',
        'DEFAULT',
    ];

    /**
     * Parses an `ALTER [IGNORE] TABLE ...` token list into a SqlStatement with independent SqlAction clauses.
     *
     * @param list<Token> $tokens
     */
    public function parse(
        array $tokens,
        string $sourceSql,
        string $rawSql,
        string $normalizedSql,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        Dialect $dialect = Dialect::PostgreSQL,
    ): ?SqlStatement {
        $count = \count($tokens);
        $i = 0;

        if ($i >= $count || !$tokens[$i]->isKeyword('ALTER')) {
            return null;
        }
        ++$i;

        $isOnline = false;
        if (Dialect::MariaDB === $dialect && $i < $count && $tokens[$i]->isKeyword('ONLINE')) {
            $isOnline = !$tokens[$i]->isConditional;
            ++$i;
        }
        if ($i < $count && $tokens[$i]->isKeyword('IGNORE')) {
            ++$i;
        }

        if ($i >= $count || !$tokens[$i]->isKeyword('TABLE')) {
            return null;
        }
        ++$i;

        if (
            $i + 1 < $count
            && $tokens[$i]->isKeyword('IF')
            && $tokens[$i + 1]->isKeyword('EXISTS')
        ) {
            $i += 2;
        }
        if ($i < $count && $tokens[$i]->isKeyword('ONLY')) {
            ++$i;
        }

        [$tableName, $i] = $this->readQualifiedName($tokens, $i);
        if (null === $tableName) {
            return null;
        }

        $normalizedTableName = MigrationContext::normalizeTableName($tableName, $dialect);
        if (isset($tokens[$i]) && '*' === $tokens[$i]->value) {
            ++$i;
        }
        // MariaDB supports optional WAIT <n> | NOWAIT immediately after the table name.
        if (Dialect::MariaDB === $dialect && isset($tokens[$i])) {
            if ($tokens[$i]->isKeyword('NOWAIT')) {
                ++$i;
            } elseif ($tokens[$i]->isKeyword('WAIT') && isset($tokens[$i + 1]) && TokenType::Number === $tokens[$i + 1]->type) {
                $i += 2;
            }
        }
        $remaining = \array_slice($tokens, $i);
        $rawClauses = $this->mergePartitionListClauses($this->splitTopLevelCommas($remaining));

        $algorithm = null;
        $lock = $isOnline ? 'NONE' : null;
        $conditionalAlgorithm = null;
        $conditionalLock = null;
        foreach ($rawClauses as $clauseTokens) {
            if ([] === $clauseTokens) {
                continue;
            }
            $extractedOptions = $this->extractAlgorithmAndLock($clauseTokens);
            if (null !== $extractedOptions['algorithm']) {
                $algorithm = $extractedOptions['algorithm'];
            }
            if (null !== $extractedOptions['lock']) {
                $lock = $extractedOptions['lock'];
            }
            if (null !== $extractedOptions['conditionalAlgorithm']) {
                $conditionalAlgorithm = $extractedOptions['conditionalAlgorithm'];
            }
            if (null !== $extractedOptions['conditionalLock']) {
                $conditionalLock = $extractedOptions['conditionalLock'];
            }
        }

        $actions = [];
        $reasons = [];
        foreach ($rawClauses as $actionIndex => $clauseTokens) {
            if ([] === $clauseTokens) {
                continue;
            }

            $first = $clauseTokens[0];
            $last = $clauseTokens[\count($clauseTokens) - 1];
            $rawClause = trim(substr($sourceSql, $first->startOffset, $last->endOffset - $first->startOffset));
            $normalizedClause = SqlLexer::normalizeTokens($clauseTokens, $dialect);

            $action = $this->parseClause(
                tokens: $clauseTokens,
                actionIndex: $actionIndex,
                rawClause: $rawClause,
                normalizedClause: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                dialect: $dialect,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
            $actions[] = $action;
            if (SqlActionType::Other === $action->type && !$this->isRecognizedOtherClause($clauseTokens, $dialect)) {
                $reasons[] = 'Unsupported ALTER TABLE clause: '.$normalizedClause.'.';
            }
            if (\in_array($action->type, [SqlActionType::AddColumn, SqlActionType::DropColumn, SqlActionType::ModifyColumn, SqlActionType::ChangeColumn], true) && null === $action->columnName) {
                $reasons[] = 'ALTER TABLE column could not be determined.';
            }
            if (\in_array($action->type, [SqlActionType::ValidateConstraint, SqlActionType::DropConstraint], true) && null === $action->constraintName) {
                $reasons[] = 'ALTER TABLE constraint could not be determined.';
            }
        }
        if ([] === $actions) {
            $reasons[] = 'ALTER TABLE has no supported action.';
        }

        return new SqlStatement(
            rawSql: $rawSql,
            normalizedSql: $normalizedSql,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            actions: $actions,
            isAlterTable: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            algorithm: $algorithm,
            lock: $lock,
            unanalyzedReasons: $reasons,
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    /**
     * @param list<Token> $tokens
     *
     * @return list<list<Token>>
     */
    private function splitTopLevelCommas(array $tokens): array
    {
        $clauses = [];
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

            if (TokenType::Comma === $token->type && 0 === $depth) {
                if ([] !== $current) {
                    $clauses[] = $current;
                    $current = [];
                }
                continue;
            }

            $current[] = $token;
        }

        if ([] !== $current) {
            $clauses[] = $current;
        }

        return $clauses;
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseClause(
        array $tokens,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        Dialect $dialect,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $first = $tokens[0];

        if ($first->isKeyword('ADD')) {
            return $this->parseAddClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $dialect, $conditionalAlgorithm, $conditionalLock);
        }

        if ($first->isKeyword('DROP')) {
            return $this->parseDropClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $conditionalAlgorithm, $conditionalLock);
        }

        if ($first->isKeyword('RENAME')) {
            return $this->parseRenameClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $dialect, $conditionalAlgorithm, $conditionalLock);
        }

        if ($first->isKeyword('ALTER')) {
            return $this->parseAlterColumnClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $conditionalAlgorithm, $conditionalLock);
        }

        if ($first->isKeyword('MODIFY')) {
            return $this->parseModifyClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $conditionalAlgorithm, $conditionalLock);
        }

        if ($first->isKeyword('CHANGE')) {
            return $this->parseChangeClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $conditionalAlgorithm, $conditionalLock);
        }

        if ($first->isKeyword('VALIDATE') && isset($tokens[1]) && $tokens[1]->isKeyword('CONSTRAINT')) {
            $constraintName = isset($tokens[2]) && $tokens[2]->isWordOrIdentifier() ? $tokens[2]->identifierName() : null;

            return new SqlAction(
                type: SqlActionType::ValidateConstraint,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                constraintName: $constraintName,
                algorithm: $algorithm,
                lock: $lock,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if ($first->isKeyword('ATTACH') && isset($tokens[1]) && $tokens[1]->isKeyword('PARTITION')) {
            [$partitionName] = $this->readQualifiedName($tokens, 2);

            return new SqlAction(
                type: SqlActionType::AttachPartition,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                partitionName: $partitionName,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if ($first->isKeyword('DETACH') && isset($tokens[1]) && $tokens[1]->isKeyword('PARTITION')) {
            [$partitionName, $afterName] = $this->readQualifiedName($tokens, 2);
            $tail = $this->topLevelTokens(\array_slice($tokens, $afterName));
            $isConcurrently = $this->hasTopLevelKeyword($tail, 'CONCURRENTLY');
            $isFinalize = $this->hasTopLevelKeyword($tail, 'FINALIZE');

            return new SqlAction(
                type: SqlActionType::DetachPartition,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                // FINALIZE takes SHARE UPDATE EXCLUSIVE (safe recovery step) and is permitted in a transaction.
                isConcurrently: $isConcurrently || $isFinalize,
                containsConcurrently: $isConcurrently,
                partitionName: $partitionName,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if ($first->isKeyword('TRUNCATE') && isset($tokens[1]) && $tokens[1]->isKeyword('PARTITION')) {
            $partitionName = isset($tokens[2]) && $tokens[2]->isWordOrIdentifier() ? $tokens[2]->identifierName() : null;

            return new SqlAction(
                type: SqlActionType::TruncatePartition,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                partitionName: $partitionName,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if (
            $first->isKeyword('CONVERT')
            && isset($tokens[1], $tokens[2])
            && $tokens[1]->isKeyword('TO')
            && ($tokens[2]->isKeyword('CHARACTER') || $tokens[2]->isKeyword('CHARSET'))
        ) {
            return new SqlAction(
                type: SqlActionType::TableRebuildOption,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                rebuildOptionType: 'CONVERT_CHARSET',
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if ($first->isKeyword('FORCE')) {
            return new SqlAction(
                type: SqlActionType::TableRebuildOption,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                rebuildOptionType: 'FORCE',
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if ($this->isTableOptionClause($tokens)) {
            $rebuildOptionType = $this->detectTableRebuildOptionType($tokens);
            if (null !== $rebuildOptionType) {
                return new SqlAction(
                    type: SqlActionType::TableRebuildOption,
                    actionIndex: $actionIndex,
                    rawSql: $rawClause,
                    normalizedSql: $normalizedClause,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    isAlterTableAction: true,
                    tableName: $tableName,
                    normalizedTableName: $normalizedTableName,
                    algorithm: $algorithm,
                    lock: $lock,
                    rebuildOptionType: $rebuildOptionType,
                    conditionalAlgorithm: $conditionalAlgorithm,
                    conditionalLock: $conditionalLock,
                );
            }

            return new SqlAction(
                type: SqlActionType::TableOption,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        return new SqlAction(
            type: SqlActionType::Other,
            actionIndex: $actionIndex,
            rawSql: $rawClause,
            normalizedSql: $normalizedClause,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            isAlterTableAction: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            algorithm: $algorithm,
            lock: $lock,
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseAddClause(
        array $tokens,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        Dialect $dialect,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
        }

        if ($tokens[$i]->isKeyword('CONSTRAINT')) {
            ++$i;
            $constraintName = null;
            if (
                $i < $count
                && $tokens[$i]->isWordOrIdentifier()
                && !$this->isConstraintTypeKeyword($tokens[$i])
            ) {
                $constraintName = $tokens[$i]->identifierName();
                ++$i;
            }

            return $this->parseConstraintTail($tokens, $i, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $constraintName, $conditionalAlgorithm, $conditionalLock);
        }

        if ($this->isConstraintTypeKeyword($tokens[$i])) {
            if (
                $tokens[$i]->isKeyword('UNIQUE')
                && isset($tokens[$i + 1])
                && ($tokens[$i + 1]->isKeyword('INDEX') || $tokens[$i + 1]->isKeyword('KEY'))
            ) {
                return new SqlAction(
                    type: SqlActionType::AddIndex,
                    actionIndex: $actionIndex,
                    rawSql: $rawClause,
                    normalizedSql: $normalizedClause,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    isAlterTableAction: true,
                    tableName: $tableName,
                    normalizedTableName: $normalizedTableName,
                    algorithm: $algorithm,
                    lock: $lock,
                    isUnique: true,
                    conditionalAlgorithm: $conditionalAlgorithm,
                    conditionalLock: $conditionalLock,
                );
            }

            return $this->parseConstraintTail($tokens, $i, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, null, $conditionalAlgorithm, $conditionalLock);
        }

        // MySQL/MariaDB allow ADD [FULLTEXT|SPATIAL] [INDEX|KEY] and ADD KEY; PostgreSQL uses "key" as a regular column name.
        $isMysqlAddKey = $dialect->isMysqlFamily() && $tokens[$i]->isKeyword('KEY');
        $isFulltextOrSpatial = ($tokens[$i]->isKeyword('FULLTEXT') || $tokens[$i]->isKeyword('SPATIAL'))
            && (
                (isset($tokens[$i + 1]) && ($tokens[$i + 1]->isKeyword('INDEX') || $tokens[$i + 1]->isKeyword('KEY')))
                || ($dialect->isMysqlFamily() && $this->hasParenthesizedColumnList(\array_slice($tokens, $i + 1)))
            );

        if ($tokens[$i]->isKeyword('INDEX') || $isMysqlAddKey || $isFulltextOrSpatial) {
            $indexType = null;
            if ($tokens[$i]->isKeyword('FULLTEXT')) {
                $indexType = 'FULLTEXT';
            } elseif ($tokens[$i]->isKeyword('SPATIAL')) {
                $indexType = 'SPATIAL';
            }

            return new SqlAction(
                type: SqlActionType::AddIndex,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                isUnique: false,
                indexType: $indexType,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if ($tokens[$i]->isKeyword('PARTITION')) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
        }

        if ($tokens[$i]->isKeyword('COLUMN')) {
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

        $columnName = ($i < $count && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->identifierName() : null;
        $rawDefinitionTokens = \array_slice($tokens, $i + 1);
        $definitionTokens = $this->topLevelTokens($rawDefinitionTokens);

        $isNotNull = false;
        $hasDefault = false;
        $isAutoOrGenerated = false;
        $isUnique = false;
        $isPrimaryKey = false;
        $isCheck = false;
        $hasInlineReferences = false;
        $isNoInherit = $this->hasNoInherit($definitionTokens);
        $hasGenerated = false;
        $hasStored = false;
        $hasIdentity = false;
        $hasSerialType = false;

        $defCount = \count($definitionTokens);
        for ($j = 0; $j < $defCount; ++$j) {
            $tok = $definitionTokens[$j];
            if ($tok->isKeyword('NOT') && isset($definitionTokens[$j + 1]) && $definitionTokens[$j + 1]->isKeyword('NULL')) {
                $isNotNull = true;
            }
            // Do not treat ON DELETE SET DEFAULT / ON UPDATE SET DEFAULT as a column DEFAULT value.
            if (
                !$tok->isConditional
                && $tok->isKeyword('DEFAULT')
                && (!isset($definitionTokens[$j - 1]) || !$definitionTokens[$j - 1]->isKeyword('SET'))
            ) {
                $hasDefault = true;
            }
            if (
                !$tok->isConditional && (
                    $tok->isKeyword('AUTO_INCREMENT')
                    || $tok->isKeyword('GENERATED')
                    || $tok->isKeyword('IDENTITY')
                    || $tok->isKeyword('SERIAL')
                    || $tok->isKeyword('BIGSERIAL')
                    || $tok->isKeyword('SMALLSERIAL')
                    || $tok->isKeyword('SERIAL2')
                    || $tok->isKeyword('SERIAL4')
                    || $tok->isKeyword('SERIAL8')
                )
            ) {
                $isAutoOrGenerated = true;
            }
            if ($tok->isKeyword('GENERATED')) {
                $hasGenerated = true;
            }
            if ($tok->isKeyword('STORED')) {
                $hasStored = true;
            }
            if ($tok->isKeyword('IDENTITY')) {
                $hasIdentity = true;
            }
            if (
                $tok->isKeyword('SERIAL')
                || $tok->isKeyword('BIGSERIAL')
                || $tok->isKeyword('SMALLSERIAL')
                || $tok->isKeyword('SERIAL2')
                || $tok->isKeyword('SERIAL4')
                || $tok->isKeyword('SERIAL8')
            ) {
                $hasSerialType = true;
            }
            if ($tok->isKeyword('UNIQUE')) {
                $isUnique = true;
            }
            if ($tok->isKeyword('PRIMARY') && isset($definitionTokens[$j + 1]) && $definitionTokens[$j + 1]->isKeyword('KEY')) {
                $isPrimaryKey = true;
            }
            if ($tok->isKeyword('CHECK')) {
                $isCheck = true;
            }
            if ($tok->isKeyword('REFERENCES')) {
                $hasInlineReferences = true;
            }
        }

        // Only treat NOT VALID as protecting inline REFERENCES/CHECK when ALL present inline constraints are marked NOT VALID.
        $isNotValid = $this->allInlineConstraintsNotValid($definitionTokens, $hasInlineReferences, $isCheck);
        $hasVolatileDefault = $this->hasVolatileDefaultExpression($rawDefinitionTokens);

        return new SqlAction(
            type: SqlActionType::AddColumn,
            actionIndex: $actionIndex,
            rawSql: $rawClause,
            normalizedSql: $normalizedClause,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            isAlterTableAction: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            columnName: $columnName,
            algorithm: $algorithm,
            lock: $lock,
            isNotNull: $isNotNull,
            hasDefault: $hasDefault,
            isAutoIncrementOrGenerated: $isAutoOrGenerated,
            isNotValid: $isNotValid,
            isUnique: $isUnique,
            hasInlineReferences: $hasInlineReferences,
            isCheck: $isCheck,
            isPrimaryKey: $isPrimaryKey,
            isNoInherit: $isNoInherit,
            hasVolatileDefault: $hasVolatileDefault,
            isStoredGenerated: $hasGenerated && $hasStored && !$hasIdentity,
            isIdentityOrSerial: $hasSerialType || ($hasGenerated && $hasIdentity),
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseConstraintTail(
        array $tokens,
        int $offset,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        ?string $constraintName,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $count = \count($tokens);
        if ($offset >= $count || !$this->isConstraintTypeKeyword($tokens[$offset])) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        $tailTokens = \array_slice($tokens, $offset);
        $topLevel = $this->topLevelTokens($tailTokens);
        $isNotValid = $this->hasNotValid($topLevel);
        $isNoInherit = $this->hasNoInherit($topLevel);
        $usesExistingIndex = $this->hasUsingIndex($topLevel) && !$this->hasParenthesizedColumnList($tailTokens);
        $isForeignKey = $tokens[$offset]->isKeyword('FOREIGN')
            && isset($tokens[$offset + 1])
            && $tokens[$offset + 1]->isKeyword('KEY');
        $isUnique = $tokens[$offset]->isKeyword('UNIQUE');
        $isPrimaryKey = $tokens[$offset]->isKeyword('PRIMARY')
            && isset($tokens[$offset + 1])
            && $tokens[$offset + 1]->isKeyword('KEY');
        $isExclude = $tokens[$offset]->isKeyword('EXCLUDE');
        $isCheck = $tokens[$offset]->isKeyword('CHECK');

        $isCheckNotNull = false;
        $checkedNotNullColumn = null;
        if ($isCheck) {
            $checkedNotNullColumn = $this->extractCheckIsNotNullColumn($tokens, $offset + 1);
            $isCheckNotNull = null !== $checkedNotNullColumn;
        }

        return new SqlAction(
            type: SqlActionType::AddConstraint,
            actionIndex: $actionIndex,
            rawSql: $rawClause,
            normalizedSql: $normalizedClause,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            isAlterTableAction: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            constraintName: $constraintName,
            algorithm: $algorithm,
            lock: $lock,
            isForeignKey: $isForeignKey,
            isNotValid: $isNotValid,
            isUnique: $isUnique,
            isCheckNotNull: $isCheckNotNull,
            checkedNotNullColumn: $checkedNotNullColumn,
            isCheck: $isCheck,
            isPrimaryKey: $isPrimaryKey,
            isExclude: $isExclude,
            usesExistingIndex: $usesExistingIndex,
            isNoInherit: $isNoInherit,
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseDropClause(
        array $tokens,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
        }

        $topLevel = $this->topLevelTokens($tokens);
        $hasCascade = $this->hasTopLevelKeyword($topLevel, 'CASCADE');

        if ($tokens[$i]->isKeyword('CONSTRAINT')) {
            ++$i;
            if (isset($tokens[$i + 1]) && $tokens[$i]->isKeyword('IF') && $tokens[$i + 1]->isKeyword('EXISTS')) {
                $i += 2;
            }
            $constraintName = isset($tokens[$i]) && $tokens[$i]->isWordOrIdentifier() ? $tokens[$i]->identifierName() : null;

            return new SqlAction(
                type: SqlActionType::DropConstraint,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                constraintName: $constraintName,
                algorithm: $algorithm,
                lock: $lock,
                hasCascade: $hasCascade,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if ($tokens[$i]->isKeyword('PARTITION')) {
            ++$i;
            if (isset($tokens[$i + 1]) && $tokens[$i]->isKeyword('IF') && $tokens[$i + 1]->isKeyword('EXISTS')) {
                $i += 2;
            }
            $partitionName = isset($tokens[$i]) && $tokens[$i]->isWordOrIdentifier() ? $tokens[$i]->identifierName() : null;

            return new SqlAction(
                type: SqlActionType::DropPartition,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                algorithm: $algorithm,
                lock: $lock,
                partitionName: $partitionName,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        $nonColumnTargets = [
            'INDEX',
            'KEY',
            'PRIMARY',
            'FOREIGN',
            'CHECK',
            'DEFAULT',
            'TRIGGER',
            'RULE',
            'POLICY',
        ];

        foreach ($nonColumnTargets as $keyword) {
            if ($tokens[$i]->isKeyword($keyword)) {
                return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
            }
        }

        if ($tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        }

        if (
            $i + 1 < $count
            && $tokens[$i]->isKeyword('IF')
            && $tokens[$i + 1]->isKeyword('EXISTS')
        ) {
            $i += 2;
        }

        $columnName = ($i < $count && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->identifierName() : null;

        return new SqlAction(
            type: SqlActionType::DropColumn,
            actionIndex: $actionIndex,
            rawSql: $rawClause,
            normalizedSql: $normalizedClause,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            isAlterTableAction: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            columnName: $columnName,
            algorithm: $algorithm,
            lock: $lock,
            hasCascade: $hasCascade,
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseRenameClause(
        array $tokens,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        Dialect $dialect,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
        }

        if ($tokens[$i]->isKeyword('TO') || $tokens[$i]->isKeyword('AS')) {
            [$newTable] = $this->readQualifiedName($tokens, $i + 1);

            return new SqlAction(
                type: SqlActionType::RenameTable,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                newName: $newTable,
                algorithm: $algorithm,
                lock: $lock,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if (
            $tokens[$i]->isKeyword('CONSTRAINT')
            || $tokens[$i]->isKeyword('INDEX')
            || $tokens[$i]->isKeyword('KEY')
        ) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
        }

        if ($tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        } elseif ($dialect->isMysqlFamily()) {
            // MySQL/MariaDB allow `ALTER TABLE old_t RENAME new_t` without TO/AS.
            [$maybeNewTable, $afterNewTable] = $this->readQualifiedName($tokens, $i);
            if (null !== $maybeNewTable && $afterNewTable === $count) {
                return new SqlAction(
                    type: SqlActionType::RenameTable,
                    actionIndex: $actionIndex,
                    rawSql: $rawClause,
                    normalizedSql: $normalizedClause,
                    method: $method,
                    startLine: $startLine,
                    endLine: $endLine,
                    statementIndex: $statementIndex,
                    isDdl: true,
                    isAlterTableAction: true,
                    tableName: $tableName,
                    normalizedTableName: $normalizedTableName,
                    newName: $maybeNewTable,
                    algorithm: $algorithm,
                    lock: $lock,
                    conditionalAlgorithm: $conditionalAlgorithm,
                    conditionalLock: $conditionalLock,
                );
            }
        }

        if (
            $i + 2 < $count
            && $tokens[$i]->isWordOrIdentifier()
            && $tokens[$i + 1]->isKeyword('TO')
            && $tokens[$i + 2]->isWordOrIdentifier()
        ) {
            return new SqlAction(
                type: SqlActionType::RenameColumn,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                columnName: $tokens[$i]->identifierName(),
                newName: $tokens[$i + 2]->identifierName(),
                algorithm: $algorithm,
                lock: $lock,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseAlterColumnClause(
        array $tokens,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i < $count && $tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        }

        if ($i >= $count || !$tokens[$i]->isWordOrIdentifier()) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, conditionalAlgorithm: $conditionalAlgorithm, conditionalLock: $conditionalLock);
        }

        $columnName = $tokens[$i]->identifierName();
        ++$i;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $columnName, $conditionalAlgorithm, $conditionalLock);
        }

        if (
            $tokens[$i]->isKeyword('TYPE')
            || (
                $i + 2 < $count
                && $tokens[$i]->isKeyword('SET')
                && $tokens[$i + 1]->isKeyword('DATA')
                && $tokens[$i + 2]->isKeyword('TYPE')
            )
        ) {
            return new SqlAction(
                type: SqlActionType::AlterColumnType,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                columnName: $columnName,
                algorithm: $algorithm,
                lock: $lock,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        if (
            $i + 2 < $count
            && $tokens[$i]->isKeyword('SET')
            && $tokens[$i + 1]->isKeyword('NOT')
            && $tokens[$i + 2]->isKeyword('NULL')
        ) {
            return new SqlAction(
                type: SqlActionType::AlterColumnSetNotNull,
                actionIndex: $actionIndex,
                rawSql: $rawClause,
                normalizedSql: $normalizedClause,
                method: $method,
                startLine: $startLine,
                endLine: $endLine,
                statementIndex: $statementIndex,
                isDdl: true,
                isAlterTableAction: true,
                tableName: $tableName,
                normalizedTableName: $normalizedTableName,
                columnName: $columnName,
                algorithm: $algorithm,
                lock: $lock,
                conditionalAlgorithm: $conditionalAlgorithm,
                conditionalLock: $conditionalLock,
            );
        }

        return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $columnName, $conditionalAlgorithm, $conditionalLock);
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseModifyClause(
        array $tokens,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $i = 1;
        if (isset($tokens[$i]) && $tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        }

        $columnName = (isset($tokens[$i]) && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->identifierName() : null;

        return new SqlAction(
            type: SqlActionType::ModifyColumn,
            actionIndex: $actionIndex,
            rawSql: $rawClause,
            normalizedSql: $normalizedClause,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            isAlterTableAction: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            columnName: $columnName,
            algorithm: $algorithm,
            lock: $lock,
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    /**
     * @param list<Token> $tokens
     */
    private function parseChangeClause(
        array $tokens,
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        $i = 1;
        if (isset($tokens[$i]) && $tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        }

        $oldName = (isset($tokens[$i]) && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->identifierName() : null;
        $newName = (isset($tokens[$i + 1]) && $tokens[$i + 1]->isWordOrIdentifier()) ? $tokens[$i + 1]->identifierName() : null;

        return new SqlAction(
            type: SqlActionType::ChangeColumn,
            actionIndex: $actionIndex,
            rawSql: $rawClause,
            normalizedSql: $normalizedClause,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            isAlterTableAction: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            columnName: $oldName,
            newName: $newName,
            algorithm: $algorithm,
            lock: $lock,
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    private function makeOtherAction(
        int $actionIndex,
        string $rawClause,
        string $normalizedClause,
        string $method,
        int $startLine,
        int $endLine,
        int $statementIndex,
        string $tableName,
        string $normalizedTableName,
        ?string $algorithm,
        ?string $lock,
        ?string $columnName = null,
        ?string $conditionalAlgorithm = null,
        ?string $conditionalLock = null,
    ): SqlAction {
        return new SqlAction(
            type: SqlActionType::Other,
            actionIndex: $actionIndex,
            rawSql: $rawClause,
            normalizedSql: $normalizedClause,
            method: $method,
            startLine: $startLine,
            endLine: $endLine,
            statementIndex: $statementIndex,
            isDdl: true,
            isAlterTableAction: true,
            tableName: $tableName,
            normalizedTableName: $normalizedTableName,
            columnName: $columnName,
            algorithm: $algorithm,
            lock: $lock,
            conditionalAlgorithm: $conditionalAlgorithm,
            conditionalLock: $conditionalLock,
        );
    }

    private function isConstraintTypeKeyword(Token $token): bool
    {
        return $token->isKeyword('FOREIGN')
            || $token->isKeyword('PRIMARY')
            || $token->isKeyword('UNIQUE')
            || $token->isKeyword('CHECK')
            || $token->isKeyword('EXCLUDE');
    }

    /**
     * These column/index/FK metadata changes have no dedicated rule, but their scope is
     * understood. Other unknown ALTER clauses remain explicit coverage gaps.
     *
     * @param list<Token> $tokens
     */
    private function isRecognizedOtherClause(array $tokens, Dialect $dialect): bool
    {
        if ($dialect->isMysqlFamily() && $tokens[0]->isKeyword('DROP')) {
            // Standard Doctrine MySQL/MariaDB DROP FOREIGN KEY / DROP INDEX / DROP KEY (excluding DROP PRIMARY KEY).
            if (isset($tokens[1], $tokens[2]) && ($tokens[1]->isKeyword('INDEX') || $tokens[1]->isKeyword('KEY')) && $tokens[2]->isWordOrIdentifier()) {
                return true;
            }
            if (isset($tokens[1], $tokens[2], $tokens[3]) && $tokens[1]->isKeyword('FOREIGN') && $tokens[2]->isKeyword('KEY') && $tokens[3]->isWordOrIdentifier()) {
                return true;
            }
        }

        if (!$tokens[0]->isKeyword('ALTER')) {
            return false;
        }
        $i = isset($tokens[1]) && $tokens[1]->isKeyword('COLUMN') ? 2 : 1;
        if (!isset($tokens[$i + 2]) || !$tokens[$i]->isWordOrIdentifier()) {
            return false;
        }
        ++$i;
        if ($tokens[$i]->isKeyword('SET') && $tokens[$i + 1]->isKeyword('DEFAULT')) {
            return isset($tokens[$i + 2]);
        }
        if (!$tokens[$i]->isKeyword('DROP')) {
            return false;
        }

        return ($tokens[$i + 1]->isKeyword('DEFAULT') && \count($tokens) === $i + 2)
            || ($tokens[$i + 1]->isKeyword('NOT') && isset($tokens[$i + 2]) && $tokens[$i + 2]->isKeyword('NULL') && \count($tokens) === $i + 3);
    }

    /**
     * Merges comma-separated partition names following DROP PARTITION / TRUNCATE PARTITION
     * (e.g. `DROP PARTITION p2023, p2024, ALGORITHM=INPLACE`) into a single clause.
     *
     * @param list<list<Token>> $clauses
     *
     * @return list<list<Token>>
     */
    private function mergePartitionListClauses(array $clauses): array
    {
        $merged = [];
        $count = \count($clauses);

        for ($i = 0; $i < $count; ++$i) {
            $clause = $clauses[$i];
            if (
                \count($clause) >= 3
                && ($clause[0]->isKeyword('DROP') || $clause[0]->isKeyword('TRUNCATE'))
                && $clause[1]->isKeyword('PARTITION')
            ) {
                while (
                    $i + 1 < $count
                    && 1 === \count($clauses[$i + 1])
                    && $clauses[$i + 1][0]->isWordOrIdentifier()
                    && !$clauses[$i + 1][0]->isKeyword('FORCE')
                ) {
                    $clause[] = new Token(TokenType::Comma, ',', ',', $clause[\count($clause) - 1]->endOffset, $clauses[$i + 1][0]->startOffset);
                    $clause[] = $clauses[$i + 1][0];
                    ++$i;
                }
            }
            $merged[] = $clause;
        }

        return $merged;
    }

    /**
     * @param list<Token> $tokens
     */
    private function hasParenthesizedColumnList(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (TokenType::LParen === $token->type) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Token> $topLevelTokens
     */
    private function allInlineConstraintsNotValid(array $topLevelTokens, bool $hasReferences, bool $hasCheck): bool
    {
        if (!$hasReferences && !$hasCheck) {
            return $this->hasNotValid($topLevelTokens);
        }

        // Partition the definition at each REFERENCES / CHECK constraint boundary and verify each has its own NOT VALID.
        $count = \count($topLevelTokens);
        $starts = [];
        for ($i = 0; $i < $count; ++$i) {
            if ($topLevelTokens[$i]->isKeyword('REFERENCES') || $topLevelTokens[$i]->isKeyword('CHECK')) {
                $starts[] = $i;
            }
        }
        if ([] === $starts) {
            return false;
        }

        foreach ($starts as $idx => $start) {
            $end = $starts[$idx + 1] ?? $count;
            $slice = \array_slice($topLevelTokens, $start, $end - $start);
            if (!$this->hasNotValid($slice)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<Token> $tokens
     */
    private function extractCheckIsNotNullColumn(array $tokens, int $offset): ?string
    {
        $count = \count($tokens);
        if ($offset >= $count || TokenType::LParen !== $tokens[$offset]->type) {
            return null;
        }

        $depth = 0;
        $inner = [];
        for ($i = $offset; $i < $count; ++$i) {
            if (TokenType::LParen === $tokens[$i]->type) {
                ++$depth;
                if (1 === $depth) {
                    continue;
                }
            } elseif (TokenType::RParen === $tokens[$i]->type) {
                --$depth;
                if (0 === $depth) {
                    break;
                }
            }
            $inner[] = $tokens[$i];
        }

        while (
            \count($inner) >= 2
            && TokenType::LParen === $inner[0]->type
            && TokenType::RParen === $inner[\count($inner) - 1]->type
        ) {
            $balanced = true;
            $d = 0;
            for ($k = 0; $k < \count($inner) - 1; ++$k) {
                if (TokenType::LParen === $inner[$k]->type) {
                    ++$d;
                } elseif (TokenType::RParen === $inner[$k]->type) {
                    --$d;
                }
                if (0 === $d) {
                    $balanced = false;
                    break;
                }
            }
            if (!$balanced) {
                break;
            }
            $inner = \array_slice($inner, 1, -1);
        }

        if (
            4 === \count($inner)
            && $inner[0]->isWordOrIdentifier()
            && $inner[1]->isKeyword('IS')
            && $inner[2]->isKeyword('NOT')
            && $inner[3]->isKeyword('NULL')
        ) {
            return $inner[0]->identifierName();
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     *
     * @return list<Token>
     */
    private function topLevelTokens(array $tokens): array
    {
        $result = [];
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
            if (0 === $depth) {
                $result[] = $token;
            }
        }

        return $result;
    }

    /**
     * @param list<Token> $topLevelTokens
     */
    private function hasNotValid(array $topLevelTokens): bool
    {
        $count = \count($topLevelTokens);
        for ($i = 0; $i + 1 < $count; ++$i) {
            if (!$topLevelTokens[$i]->isConditional && !$topLevelTokens[$i + 1]->isConditional && $topLevelTokens[$i]->isKeyword('NOT') && $topLevelTokens[$i + 1]->isKeyword('VALID')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Token> $topLevelTokens
     */
    private function hasNoInherit(array $topLevelTokens): bool
    {
        $count = \count($topLevelTokens);
        for ($i = 0; $i + 1 < $count; ++$i) {
            if ($topLevelTokens[$i]->isKeyword('NO') && $topLevelTokens[$i + 1]->isKeyword('INHERIT')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Token> $topLevelTokens
     */
    private function hasUsingIndex(array $topLevelTokens): bool
    {
        $count = \count($topLevelTokens);
        for ($i = 0; $i + 1 < $count; ++$i) {
            if (
                !$topLevelTokens[$i]->isConditional
                && !$topLevelTokens[$i + 1]->isConditional
                && $topLevelTokens[$i]->isKeyword('USING')
                && $topLevelTokens[$i + 1]->isKeyword('INDEX')
                && (!isset($topLevelTokens[$i + 2]) || !$topLevelTokens[$i + 2]->isKeyword('TABLESPACE'))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Token> $topLevelTokens
     */
    private function hasTopLevelKeyword(array $topLevelTokens, string $keyword): bool
    {
        foreach ($topLevelTokens as $token) {
            if ($token->isKeyword($keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inspects the DEFAULT expression (if present) of an ADD COLUMN definition for known volatile PostgreSQL functions.
     *
     * @param list<Token> $rawDefinitionTokens
     */
    private function hasVolatileDefaultExpression(array $rawDefinitionTokens): bool
    {
        $count = \count($rawDefinitionTokens);
        $depth = 0;
        $defaultStart = null;

        for ($i = 0; $i < $count; ++$i) {
            $token = $rawDefinitionTokens[$i];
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
                && $token->isKeyword('DEFAULT')
                && (!isset($rawDefinitionTokens[$i - 1]) || !$rawDefinitionTokens[$i - 1]->isKeyword('SET'))
            ) {
                $defaultStart = $i + 1;
                break;
            }
        }

        if (null === $defaultStart) {
            return false;
        }

        $depth = 0;
        for ($i = $defaultStart; $i < $count; ++$i) {
            $token = $rawDefinitionTokens[$i];
            if (TokenType::LParen === $token->type) {
                ++$depth;
                continue;
            }
            if (TokenType::RParen === $token->type) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if (0 === $depth && TokenType::Word === $token->type && \in_array($token->upper, self::COLUMN_DEF_STOP_KEYWORDS, true)) {
                break;
            }
            if (
                $token->isWordOrIdentifier()
                && \in_array($token->upper, self::VOLATILE_PG_FUNCTIONS, true)
                && isset($rawDefinitionTokens[$i + 1])
                && TokenType::LParen === $rawDefinitionTokens[$i + 1]->type
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts ALGORITHM / LOCK from explicit option clauses (with or without "="),
     * or trailing space-separated "ALGORITHM=<valid>" / "LOCK=<valid>" options (requiring "=")
     * so column names like "algorithm" or "lock" are never misparsed as DDL options.
     *
     * @param list<Token> $clauseTokens
     *
     * @return array{algorithm: ?string, lock: ?string, conditionalAlgorithm: ?string, conditionalLock: ?string}
     */
    private function extractAlgorithmAndLock(array $clauseTokens): array
    {
        $isOptionClause = $clauseTokens[0]->isKeyword('ALGORITHM') || $clauseTokens[0]->isKeyword('LOCK');
        $top = $this->topLevelTokens($clauseTokens);
        $count = \count($top);
        $algorithm = null;
        $lock = null;
        $conditionalAlgorithm = null;
        $conditionalLock = null;

        for ($i = 0; $i < $count; ++$i) {
            if ($top[$i]->isKeyword('ALGORITHM')) {
                $hasEquals = isset($top[$i + 1]) && TokenType::Equals === $top[$i + 1]->type;
                if (!$isOptionClause && !$hasEquals) {
                    continue;
                }
                $next = $hasEquals ? $i + 2 : $i + 1;
                if ($next < $count && TokenType::Word === $top[$next]->type && \in_array($top[$next]->upper, self::VALID_ALGORITHMS, true)) {
                    if ($top[$i]->isConditional || $top[$next]->isConditional) {
                        $conditionalAlgorithm = $top[$next]->upper;
                    } else {
                        $algorithm = $top[$next]->upper;
                    }
                    $i = $next;
                }
                continue;
            }

            if ($top[$i]->isKeyword('LOCK')) {
                $hasEquals = isset($top[$i + 1]) && TokenType::Equals === $top[$i + 1]->type;
                if (!$isOptionClause && !$hasEquals) {
                    continue;
                }
                $next = $hasEquals ? $i + 2 : $i + 1;
                if ($next < $count && TokenType::Word === $top[$next]->type && \in_array($top[$next]->upper, self::VALID_LOCKS, true)) {
                    if ($top[$i]->isConditional || $top[$next]->isConditional) {
                        $conditionalLock = $top[$next]->upper;
                    } else {
                        $lock = $top[$next]->upper;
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
     * @param list<Token> $clauseTokens
     */
    private function detectTableRebuildOptionType(array $clauseTokens): ?string
    {
        foreach ($this->topLevelTokens($clauseTokens) as $token) {
            if ($token->isKeyword('ENGINE')) {
                return 'ENGINE';
            }
            if ($token->isKeyword('ROW_FORMAT')) {
                return 'ROW_FORMAT';
            }
            if ($token->isKeyword('FORCE')) {
                return 'FORCE';
            }
        }

        return null;
    }

    /**
     * @param list<Token> $clauseTokens
     */
    private function isTableOptionClause(array $clauseTokens): bool
    {
        $first = $clauseTokens[0];

        return $first->isKeyword('ALGORITHM')
            || $first->isKeyword('LOCK')
            || $first->isKeyword('ENGINE')
            || $first->isKeyword('DEFAULT')
            || $first->isKeyword('CHARACTER')
            || $first->isKeyword('CHARSET')
            || $first->isKeyword('COLLATE')
            || $first->isKeyword('COMMENT')
            || $first->isKeyword('ROW_FORMAT')
            || $first->isKeyword('AUTO_INCREMENT');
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
