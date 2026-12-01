<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

use Egircys\DoctrineSafeMigrations\Enum\SqlActionType;
use Egircys\DoctrineSafeMigrations\Result\MigrationContext;
use Egircys\DoctrineSafeMigrations\Result\SqlAction;
use Egircys\DoctrineSafeMigrations\Result\SqlStatement;

/**
 * @internal
 */
final readonly class AlterTableParser
{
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
    ): ?SqlStatement {
        $count = \count($tokens);
        $i = 0;

        if ($i >= $count || !$tokens[$i]->isKeyword('ALTER')) {
            return null;
        }
        ++$i;

        if ($i < $count && $tokens[$i]->isKeyword('IGNORE')) {
            ++$i;
        }

        if ($i >= $count || !$tokens[$i]->isKeyword('TABLE')) {
            return null;
        }
        ++$i;

        if ($i < $count && $tokens[$i]->isKeyword('ONLY')) {
            ++$i;
        }

        if (
            $i + 1 < $count
            && $tokens[$i]->isKeyword('IF')
            && $tokens[$i + 1]->isKeyword('EXISTS')
        ) {
            $i += 2;
        }

        [$tableName, $i] = $this->readQualifiedName($tokens, $i);
        if (null === $tableName) {
            return null;
        }

        $normalizedTableName = MigrationContext::normalizeTableName($tableName);
        $remaining = \array_slice($tokens, $i);
        $rawClauses = $this->splitTopLevelCommas($remaining);

        $algorithm = null;
        $lock = null;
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
        }

        $actions = [];
        foreach ($rawClauses as $actionIndex => $clauseTokens) {
            if ([] === $clauseTokens) {
                continue;
            }

            $first = $clauseTokens[0];
            $last = $clauseTokens[\count($clauseTokens) - 1];
            $rawClause = trim(substr($sourceSql, $first->startOffset, $last->endOffset - $first->startOffset));
            $normalizedClause = SqlLexer::normalizeTokens($clauseTokens);

            $actions[] = $this->parseClause(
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
            );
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
    ): SqlAction {
        $first = $tokens[0];

        if ($first->isKeyword('ADD')) {
            return $this->parseAddClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($first->isKeyword('DROP')) {
            return $this->parseDropClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($first->isKeyword('RENAME')) {
            return $this->parseRenameClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($first->isKeyword('ALTER')) {
            return $this->parseAlterColumnClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($first->isKeyword('MODIFY')) {
            return $this->parseModifyClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($first->isKeyword('CHANGE')) {
            return $this->parseChangeClause($tokens, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($first->isKeyword('VALIDATE') && isset($tokens[1]) && $tokens[1]->isKeyword('CONSTRAINT')) {
            $constraintName = isset($tokens[2]) && $tokens[2]->isWordOrIdentifier() ? $tokens[2]->value : null;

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
            );
        }

        $type = $this->isTableOptionClause($tokens) ? SqlActionType::TableOption : SqlActionType::Other;

        return new SqlAction(
            type: $type,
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
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($tokens[$i]->isKeyword('CONSTRAINT')) {
            ++$i;
            $constraintName = null;
            if (
                $i < $count
                && $tokens[$i]->isWordOrIdentifier()
                && !$this->isConstraintTypeKeyword($tokens[$i])
            ) {
                $constraintName = $tokens[$i]->value;
                ++$i;
            }

            return $this->parseConstraintTail($tokens, $i, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $constraintName);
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
                );
            }

            return $this->parseConstraintTail($tokens, $i, $actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, null);
        }

        if (
            $tokens[$i]->isKeyword('INDEX')
            || $tokens[$i]->isKeyword('KEY')
            || (
                ($tokens[$i]->isKeyword('FULLTEXT') || $tokens[$i]->isKeyword('SPATIAL'))
                && isset($tokens[$i + 1])
                && ($tokens[$i + 1]->isKeyword('INDEX') || $tokens[$i + 1]->isKeyword('KEY'))
            )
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
                isUnique: false,
            );
        }

        if ($tokens[$i]->isKeyword('PARTITION')) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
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

        $columnName = ($i < $count && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->value : null;
        $definitionTokens = $this->topLevelTokens(\array_slice($tokens, $i + 1));

        $isNotNull = false;
        $hasDefault = false;
        $isAutoOrGenerated = false;
        $isUnique = false;
        $hasInlineReferences = false;
        $isNotValid = $this->hasNotValid($definitionTokens);

        $defCount = \count($definitionTokens);
        for ($j = 0; $j < $defCount; ++$j) {
            $tok = $definitionTokens[$j];
            if ($tok->isKeyword('NOT') && isset($definitionTokens[$j + 1]) && $definitionTokens[$j + 1]->isKeyword('NULL')) {
                $isNotNull = true;
            }
            if ($tok->isKeyword('DEFAULT')) {
                $hasDefault = true;
            }
            if (
                $tok->isKeyword('AUTO_INCREMENT')
                || $tok->isKeyword('GENERATED')
                || $tok->isKeyword('IDENTITY')
                || $tok->isKeyword('SERIAL')
                || $tok->isKeyword('BIGSERIAL')
                || $tok->isKeyword('SMALLSERIAL')
                || $tok->isKeyword('SERIAL2')
                || $tok->isKeyword('SERIAL4')
                || $tok->isKeyword('SERIAL8')
            ) {
                $isAutoOrGenerated = true;
            }
            if ($tok->isKeyword('UNIQUE')) {
                $isUnique = true;
            }
            if ($tok->isKeyword('REFERENCES')) {
                $hasInlineReferences = true;
            }
        }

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
    ): SqlAction {
        $count = \count($tokens);
        if ($offset >= $count) {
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
            );
        }

        $topLevel = $this->topLevelTokens(\array_slice($tokens, $offset));
        $isNotValid = $this->hasNotValid($topLevel);
        $isForeignKey = $tokens[$offset]->isKeyword('FOREIGN')
            && isset($tokens[$offset + 1])
            && $tokens[$offset + 1]->isKeyword('KEY');
        $isUnique = $tokens[$offset]->isKeyword('UNIQUE');

        $isCheckNotNull = false;
        $checkedNotNullColumn = null;
        if ($tokens[$offset]->isKeyword('CHECK')) {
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
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        $nonColumnTargets = [
            'CONSTRAINT',
            'INDEX',
            'KEY',
            'PRIMARY',
            'FOREIGN',
            'CHECK',
            'DEFAULT',
            'PARTITION',
            'TRIGGER',
            'RULE',
            'POLICY',
        ];

        foreach ($nonColumnTargets as $keyword) {
            if ($tokens[$i]->isKeyword($keyword)) {
                return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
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

        $columnName = ($i < $count && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->value : null;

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
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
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
            );
        }

        if (
            $tokens[$i]->isKeyword('CONSTRAINT')
            || $tokens[$i]->isKeyword('INDEX')
            || $tokens[$i]->isKeyword('KEY')
        ) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        if ($tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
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
                columnName: $tokens[$i]->value,
                newName: $tokens[$i + 2]->value,
                algorithm: $algorithm,
                lock: $lock,
            );
        }

        return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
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
    ): SqlAction {
        $count = \count($tokens);
        $i = 1;

        if ($i < $count && $tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        }

        if ($i >= $count || !$tokens[$i]->isWordOrIdentifier()) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock);
        }

        $columnName = $tokens[$i]->value;
        ++$i;

        if ($i >= $count) {
            return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $columnName);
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
            );
        }

        return $this->makeOtherAction($actionIndex, $rawClause, $normalizedClause, $method, $startLine, $endLine, $statementIndex, $tableName, $normalizedTableName, $algorithm, $lock, $columnName);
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
    ): SqlAction {
        $i = 1;
        if (isset($tokens[$i]) && $tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        }

        $columnName = (isset($tokens[$i]) && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->value : null;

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
    ): SqlAction {
        $i = 1;
        if (isset($tokens[$i]) && $tokens[$i]->isKeyword('COLUMN')) {
            ++$i;
        }

        $oldName = (isset($tokens[$i]) && $tokens[$i]->isWordOrIdentifier()) ? $tokens[$i]->value : null;
        $newName = (isset($tokens[$i + 1]) && $tokens[$i + 1]->isWordOrIdentifier()) ? $tokens[$i + 1]->value : null;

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
            return strtolower($inner[0]->value);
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
            if ($topLevelTokens[$i]->isKeyword('NOT') && $topLevelTokens[$i + 1]->isKeyword('VALID')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Token> $clauseTokens
     *
     * @return array{algorithm: ?string, lock: ?string}
     */
    private function extractAlgorithmAndLock(array $clauseTokens): array
    {
        $top = $this->topLevelTokens($clauseTokens);
        $count = \count($top);
        $algorithm = null;
        $lock = null;

        for ($i = 0; $i < $count; ++$i) {
            if ($top[$i]->isKeyword('ALGORITHM')) {
                $next = $i + 1;
                if ($next < $count && TokenType::Equals === $top[$next]->type) {
                    ++$next;
                }
                if ($next < $count && $top[$next]->isWordOrIdentifier()) {
                    $algorithm = strtoupper($top[$next]->value);
                }
            }

            if ($top[$i]->isKeyword('LOCK')) {
                $next = $i + 1;
                if ($next < $count && TokenType::Equals === $top[$next]->type) {
                    ++$next;
                }
                if ($next < $count && $top[$next]->isWordOrIdentifier()) {
                    $lock = strtoupper($top[$next]->value);
                }
            }
        }

        return ['algorithm' => $algorithm, 'lock' => $lock];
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
