<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast;

use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedMigration;
use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedSqlCall;
use Egircys\DoctrineSafeMigrations\Ast\Model\MigrationPropertyReferences;
use Egircys\DoctrineSafeMigrations\Exception\MigrationParseException;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Goto_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\PrettyPrinter\Standard;

/**
 * @internal
 */
final readonly class MigrationAstExtractor implements MigrationParserInterface
{
    private const INSPECTED_METHODS = ['preup', 'up', 'postup'];

    public function __construct(
        private Parser $parser,
        private StaticStringEvaluator $stringEvaluator,
        private SuppressionParser $suppressionParser,
        private Standard $prettyPrinter,
    ) {
    }

    public function parseFile(string $filePath, array $knownRuleIds = []): ?ExtractedMigration
    {
        $source = @file_get_contents($filePath);
        if (false === $source) {
            throw new MigrationParseException(\sprintf('Unable to read file "%s".', $filePath));
        }

        return $this->parseSource($source, $filePath, $knownRuleIds);
    }

    public function parseSource(string $source, string $filePath, array $knownRuleIds = []): ?ExtractedMigration
    {
        try {
            $ast = $this->parser->parse($source);
        } catch (Error $error) {
            throw new MigrationParseException(\sprintf('PHP syntax error in "%s": %s', $filePath, $error->getMessage()), 0, $error);
        }

        if (null === $ast) {
            return null;
        }

        $nameTraverser = new NodeTraverser();
        $nameTraverser->addVisitor(new NameResolver());
        $resolvedAst = $nameTraverser->traverse($ast);

        $migrationClass = $this->findMigrationClass($resolvedAst, $filePath);
        if (!$migrationClass instanceof Class_) {
            return null;
        }

        $className = $migrationClass->namespacedName?->toString()
            ?? $migrationClass->name?->toString()
            ?? 'AnonymousMigration';

        $hasUnexaminedParent = !$this->hasDoctrineMigrationParent($migrationClass);
        $transactionalState = $this->resolveTransactionalState($migrationClass);
        $traitUses = $migrationClass->getTraitUses();
        if (($hasUnexaminedParent || [] !== $traitUses) && TransactionalState::DefaultTrue === $transactionalState) {
            $transactionalState = TransactionalState::Unknown;
        }

        /** @var array<string, ClassMethod> $methodsByLowerName */
        $methodsByLowerName = [];
        foreach ($migrationClass->getMethods() as $method) {
            $methodsByLowerName[strtolower($method->name->toString())] = $method;
        }

        if (isset($methodsByLowerName['up'])) {
            $upMethodLine = $methodsByLowerName['up']->getStartLine();
        } elseif (isset($methodsByLowerName['preup'])) {
            $upMethodLine = $methodsByLowerName['preup']->getStartLine();
        } else {
            $upMethodLine = $migrationClass->getStartLine();
        }

        $sqlCalls = [];
        if ($hasUnexaminedParent) {
            $sqlCalls[] = ExtractedSqlCall::unanalyzed(
                method: 'class',
                startLine: $migrationClass->getStartLine(),
                endLine: $migrationClass->getStartLine(),
                expression: 'extends '.($migrationClass->extends?->toString() ?? '<unknown>'),
                reason: 'Migration extends a custom or unresolved base class; inherited execution, overrides, and transaction behavior cannot be fully analyzed from this class alone.',
            );
        }
        foreach ($traitUses as $traitUse) {
            $sqlCalls[] = ExtractedSqlCall::unanalyzed(
                method: 'class',
                startLine: $traitUse->getStartLine(),
                endLine: $traitUse->getEndLine(),
                expression: trim($this->prettyPrinter->prettyPrint([$traitUse])),
                reason: 'Migration class uses a trait; trait methods or overrides (preUp, up, postUp, isTransactional) cannot be statically analyzed from this file alone.',
            );
        }
        $properties = new MigrationPropertyReferences();
        foreach (self::INSPECTED_METHODS as $lowerName) {
            if (!isset($methodsByLowerName[$lowerName])) {
                continue;
            }

            $method = $methodsByLowerName[$lowerName];
            $canonicalName = match ($lowerName) {
                'preup' => 'preUp',
                'up' => 'up',
                'postup' => 'postUp',
            };

            $extracted = $this->extractAddSqlCalls($method, $canonicalName, $properties);
            $properties = $extracted['properties'];
            foreach ($extracted['calls'] as $call) {
                $sqlCalls[] = $call;
            }
        }

        $parsedSuppressions = $this->suppressionParser->parse($source, $knownRuleIds);

        return new ExtractedMigration(
            className: $className,
            classLine: $migrationClass->getStartLine(),
            upMethodLine: $upMethodLine,
            transactionalState: $transactionalState,
            sqlCalls: $sqlCalls,
            suppressions: $parsedSuppressions['suppressions'],
            invalidSuppressions: $parsedSuppressions['invalid'],
        );
    }

    /**
     * @param array<Node> $nodes
     */
    private function findMigrationClass(array $nodes, string $filePath): ?Class_
    {
        $classes = (new NodeFinder())->findInstanceOf($nodes, Class_::class);
        /** @var array<string, Class_> $classesByName */
        $classesByName = [];
        foreach ($classes as $class) {
            if (null !== $class->name) {
                $classesByName[strtolower($class->namespacedName?->toString() ?? $class->name->toString())] = $class;
            }
        }

        $fileClassName = pathinfo($filePath, \PATHINFO_FILENAME);
        $candidates = [];
        $versionCandidates = [];
        foreach ($classes as $class) {
            if ($class->isAbstract() || null === $class->name || !$class->extends instanceof Name) {
                continue;
            }
            $isKnownMigration = $this->hasKnownMigrationAncestor($class, $classesByName);
            $isCandidate = str_starts_with($class->name->toString(), 'Version')
                || str_starts_with($fileClassName, 'Version')
                || str_ends_with(strtolower($class->extends->toString()), '\\abstractmigration');
            if (!$isKnownMigration && !$isCandidate) {
                continue;
            }
            if ($class->name->toString() === $fileClassName) {
                return $class;
            }
            if (str_starts_with($class->name->toString(), 'Version')) {
                $versionCandidates[] = $class;
            } else {
                $candidates[] = $class;
            }
        }

        return $versionCandidates[0] ?? $candidates[0] ?? null;
    }

    private function hasDoctrineMigrationParent(Class_ $class): bool
    {
        return $class->extends instanceof Name
            && 'doctrine\\migrations\\abstractmigration' === strtolower($class->extends->toString());
    }

    /**
     * @param array<string, Class_> $classesByName
     */
    private function hasKnownMigrationAncestor(Class_ $class, array $classesByName): bool
    {
        $seen = [];
        while ($class->extends instanceof Name) {
            if ($this->hasDoctrineMigrationParent($class)) {
                return true;
            }
            $parentName = strtolower($class->extends->toString());
            if (isset($seen[$parentName]) || !isset($classesByName[$parentName])) {
                return false;
            }
            $seen[$parentName] = true;
            $class = $classesByName[$parentName];
        }

        return false;
    }

    private function resolveTransactionalState(Class_ $class): TransactionalState
    {
        $method = null;
        foreach ($class->getMethods() as $candidate) {
            if ('istransactional' === strtolower($candidate->name->toString())) {
                $method = $candidate;
                break;
            }
        }

        if (!$method instanceof ClassMethod) {
            return TransactionalState::DefaultTrue;
        }

        if (null === $method->stmts || [] === $method->stmts) {
            return TransactionalState::Unknown;
        }

        if (1 === \count($method->stmts) && $method->stmts[0] instanceof Return_) {
            $expr = $method->stmts[0]->expr;
            if ($expr instanceof ConstFetch) {
                $val = strtolower($expr->name->toString());
                if ('false' === $val) {
                    return TransactionalState::False;
                }
                if ('true' === $val) {
                    return TransactionalState::True;
                }
            }

            return TransactionalState::Unknown;
        }

        return TransactionalState::Unknown;
    }

    /**
     * @return array{calls: list<ExtractedSqlCall>, properties: MigrationPropertyReferences}
     */
    private function extractAddSqlCalls(ClassMethod $method, string $methodName, MigrationPropertyReferences $properties): array
    {
        if (null === $method->stmts) {
            return ['calls' => [], 'properties' => $properties];
        }

        $schemaParameter = $method->params[0]->var ?? null;
        $schemaVariable = $schemaParameter instanceof Variable && \is_string($schemaParameter->name)
            ? $schemaParameter->name
            : null;

        $visitor = new class($methodName, $this->stringEvaluator, $this->prettyPrinter, $schemaVariable, $properties) extends NodeVisitorAbstract {
            private const NON_SQL_MIGRATION_METHODS = [
                'abortif', 'skipif', 'warnif', 'write', 'getdescription', 'istransactional',
                'getsql', 'isfrozen', 'freeze', 'getconnection',
            ];

            private const DATABASE_EXECUTION_METHODS = [
                'executestatement', 'executeupdate', 'executequery', 'executecachequery', 'execute', 'exec', 'query', 'prepare',
                'insert', 'update', 'delete', 'transactional', 'begintransaction', 'commit',
                'rollback', 'setautocommit', 'createsavepoint', 'releasesavepoint', 'rollbacksavepoint',
                'setnesttransactionswithsavepoints', 'settransactionisolation',
            ];

            private const DATABASE_RESULT_METHODS = [
                'fetchone', 'fetchassociative', 'fetchnumeric', 'fetchallnumeric', 'fetchallassociative',
                'fetchallkeyvalue', 'fetchallassociativeindexed', 'fetchfirstcolumn',
                'iteratenumeric', 'iterateassociative', 'iteratekeyvalue', 'iterateassociativeindexed', 'iteratecolumn',
                'fetchcolumn', 'fetcharray', 'fetchassoc', 'fetchall',
            ];

            private const SCHEMA_COLLECTION_METHODS = [
                'gettables', 'getcolumns', 'getindexes', 'getforeignkeys', 'getsequences',
                'listtables', 'listtablecolumns', 'listtableindexes', 'listtableforeignkeys', 'listsequences',
            ];

            private const DYNAMIC_CALLBACK_FUNCTIONS = ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'];

            private const REFERENCE_INSPECTION_FUNCTIONS = [
                'get_class', 'get_debug_type', 'gettype', 'is_object', 'is_a', 'is_subclass_of',
                'spl_object_id', 'spl_object_hash', 'method_exists', 'property_exists', 'get_object_vars', 'is_callable',
            ];

            private const OBJECT_ACCESSOR_METHODS = [
                'getconnection', 'getnativeconnection', 'getwrappedconnection', 'getschemamanager',
                'createschemamanager', 'createquerybuilder', 'prepare', 'introspectschema', 'createschema',
                'gettable', 'gettables', 'createtable', 'introspecttable', 'listtabledetails',
                'getcolumn', 'getcolumns', 'getindex', 'getindexes', 'getforeignkey', 'getforeignkeys',
                'getsequence', 'getsequences', 'createsequence',
            ];

            /** @var list<ExtractedSqlCall> */
            public array $calls = [];

            private int $conditionalDepth = 0;
            private bool $mayHaveExited = false;

            /** @var array<string, true> */
            private array $connectionVariables = [];

            /** @var array<string, true> */
            private array $schemaVariables = [];

            /** @var array<string, true> */
            private array $migrationVariables = [];

            /** @var array<string, true> */
            private array $sqlCallableVariables = [];

            /** @var array<string, true> */
            private array $objectReferenceVariables = [];

            /** @var array<string, true> */
            private array $connectionProperties = [];

            /** @var array<string, true> */
            private array $schemaProperties = [];

            /** @var array<string, true> */
            private array $schemaCollectionProperties = [];

            /** @var array<string, true> */
            private array $migrationProperties = [];

            /** @var array<string, true> */
            private array $sqlCallableProperties = [];

            /** @var array<string, true> */
            private array $connectionContainerVariables = [];

            /** @var array<string, true> */
            private array $schemaContainerVariables = [];

            /** @var array<string, true> */
            private array $migrationContainerVariables = [];

            /** @var array<string, true> */
            private array $sqlCallableContainerVariables = [];

            public function __construct(
                private readonly string $methodName,
                private readonly StaticStringEvaluator $evaluator,
                private readonly Standard $printer,
                ?string $schemaVariable,
                MigrationPropertyReferences $properties,
            ) {
                $this->connectionProperties = $properties->connections;
                $this->schemaProperties = $properties->schemas;
                $this->schemaCollectionProperties = $properties->schemaCollections;
                $this->migrationProperties = $properties->migrations;
                $this->sqlCallableProperties = $properties->sqlCallables;
                if (null !== $schemaVariable) {
                    $this->schemaVariables[$schemaVariable] = true;
                    $this->objectReferenceVariables[$schemaVariable] = true;
                }
            }

            public function propertyReferences(): MigrationPropertyReferences
            {
                return new MigrationPropertyReferences(
                    connections: $this->connectionProperties,
                    schemas: $this->schemaProperties,
                    schemaCollections: $this->schemaCollectionProperties,
                    migrations: $this->migrationProperties,
                    sqlCallables: $this->sqlCallableProperties,
                );
            }

            public function enterNode(Node $node): ?int
            {
                // Defining a callable or class does not execute its body.
                if ($node instanceof Class_ || $node instanceof Function_ || $node instanceof Closure || $node instanceof ArrowFunction) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if ($this->isConditionalScope($node)) {
                    ++$this->conditionalDepth;
                }

                if ($node instanceof Goto_) {
                    $this->mayHaveExited = true;
                } elseif (
                    'preUp' === $this->methodName
                    && ($node instanceof Return_ || $node instanceof Throw_ || $node instanceof Exit_)
                ) {
                    // An early return/exit in preUp() may skip preUp() SQL without skipping up().
                    // Inside up() itself, return/throw/exit stops execution of subsequent up() SQL as well.
                    $this->mayHaveExited = true;
                }

                if ($node instanceof Assign || $node instanceof AssignRef) {
                    $this->recordAssignmentAlias($node->var, $node->expr);
                }

                if ($node instanceof Foreach_ && $this->isSchemaCollection($node->expr)) {
                    $this->recordSchemaElement($node->valueVar);
                }

                if ($node instanceof New_) {
                    if ($this->hasSqlCallback($node)) {
                        $this->recordUnanalyzed($node, 'A callback that may queue or execute SQL is passed to a constructor; its execution cannot be statically analyzed.');
                    } elseif ($this->hasObjectReferenceArgument($node)) {
                        $this->recordUnanalyzed($node, 'A migration, connection, or schema reference is passed to a constructor; SQL changes inside it cannot be statically analyzed.');
                    }

                    return null;
                }

                if ($node instanceof FuncCall) {
                    if ($this->isDynamicFunctionCall($node)) {
                        $this->recordUnanalyzed($node, 'Dynamic function or callback invocation cannot be statically analyzed.');
                    } elseif (!$this->isReferenceInspectionFunction($node)) {
                        if ($this->hasSqlCallback($node)) {
                            $this->recordUnanalyzed($node, 'A callback that may queue or execute SQL is passed to a function; its execution cannot be statically analyzed.');
                        } elseif ($this->hasObjectReferenceArgument($node)) {
                            $this->recordUnanalyzed($node, 'A migration, connection, or schema reference is passed to an external function; SQL changes inside it cannot be statically analyzed.');
                        }
                    }

                    return null;
                }

                if (!$node instanceof MethodCall && !$node instanceof NullsafeMethodCall && !$node instanceof StaticCall) {
                    return null;
                }

                if ($this->isDirectMigrationCall($node) && 'addsql' === $this->methodName($node->name)) {
                    $this->extractSqlCall($node);

                    return null;
                }

                $reason = $this->unmodeledCallReason($node);
                if (null !== $reason) {
                    $this->recordUnanalyzed($node, $reason);
                } elseif ($this->hasSqlCallback($node)) {
                    $this->recordUnanalyzed($node, 'A callback that may queue or execute SQL is passed to a method; its execution cannot be statically analyzed.');
                } elseif (!$this->isKnownReferenceRead($node) && $this->hasObjectReferenceArgument($node)) {
                    $this->recordUnanalyzed($node, 'A migration, connection, or schema reference is passed to an external method; SQL changes inside it cannot be statically analyzed.');
                }

                return null;
            }

            public function leaveNode(Node $node): ?int
            {
                if ($this->isConditionalScope($node)) {
                    --$this->conditionalDepth;
                }

                return null;
            }

            private function isConditionalScope(Node $node): bool
            {
                // This deliberately does not prove branch conditions or loop iteration counts.
                return $node instanceof If_
                    || $node instanceof For_
                    || $node instanceof Foreach_
                    || $node instanceof While_
                    || $node instanceof Do_
                    || $node instanceof Switch_
                    || $node instanceof TryCatch
                    || $node instanceof Ternary
                    || $node instanceof Match_
                    || $node instanceof BooleanAnd
                    || $node instanceof BooleanOr
                    || $node instanceof LogicalAnd
                    || $node instanceof LogicalOr
                    || $node instanceof Coalesce
                    || $node instanceof Expr\AssignOp\Coalesce
                    || $node instanceof NullsafeMethodCall
                    || $node instanceof NullsafePropertyFetch;
            }

            private function methodName(Identifier|Expr $name): ?string
            {
                $resolved = $name instanceof Identifier ? $name->toString() : $this->evaluator->evaluate($name);

                return null !== $resolved ? strtolower($resolved) : null;
            }

            private function isDirectMigrationCall(MethodCall|NullsafeMethodCall|StaticCall $node): bool
            {
                if ($node instanceof StaticCall) {
                    return ($node->class instanceof Name && \in_array(strtolower($node->class->toString()), ['self', 'static', 'parent'], true))
                        || ($node->class instanceof Variable && 'this' === $node->class->name);
                }

                return $node->var instanceof Variable && 'this' === $node->var->name;
            }

            private function recordAssignmentAlias(Expr $target, Expr $expression): void
            {
                if ($target instanceof Variable && \is_string($target->name)) {
                    $this->recordPossibleAlias($target->name, $expression);

                    return;
                }

                if ($target instanceof PropertyFetch && $this->isMigrationReference($target->var) && $target->name instanceof Identifier) {
                    $prop = $target->name->toString();
                    if ($this->isConnectionExpression($expression)) {
                        $this->connectionProperties[$prop] = true;
                    }
                    if ($this->isSchemaExpression($expression)) {
                        $this->schemaProperties[$prop] = true;
                    }
                    if ($this->isSchemaCollection($expression)) {
                        $this->schemaCollectionProperties[$prop] = true;
                    }
                    if ($this->isMigrationReference($expression)) {
                        $this->migrationProperties[$prop] = true;
                    }
                    if ($this->isSqlCapableCallable($expression)) {
                        $this->sqlCallableProperties[$prop] = true;
                    }

                    return;
                }

                // Array destructuring: `[$conn] = [$this->connection]` or `list($conn) = [$this->connection]`
                if ($target instanceof Array_ || $target instanceof List_) {
                    foreach ($target->items as $index => $item) {
                        if (null === $item) {
                            continue;
                        }
                        $sourceExpr = ($expression instanceof Array_ && isset($expression->items[$index]))
                            ? $expression->items[$index]->value
                            : $expression;
                        $this->recordAssignmentAlias($item->value, $sourceExpr);
                    }
                }
            }

            private function recordPossibleAlias(string $variable, Expr $expression): void
            {
                // Keep possible aliases across branches. They only generate diagnostics, never resolved SQL.
                if ($this->isConnectionExpression($expression)) {
                    $this->connectionVariables[$variable] = true;
                }
                if ($this->isSchemaExpression($expression)) {
                    $this->schemaVariables[$variable] = true;
                }
                if ($this->isSchemaCollection($expression)) {
                    $this->schemaContainerVariables[$variable] = true;
                }
                if ($this->isMigrationReference($expression)) {
                    $this->migrationVariables[$variable] = true;
                }
                if ($this->isSqlCapableCallable($expression)) {
                    $this->sqlCallableVariables[$variable] = true;
                }
                if ($this->isObjectReference($expression)) {
                    $this->objectReferenceVariables[$variable] = true;
                }
                if ($expression instanceof Array_) {
                    foreach ($expression->items as $item) {
                        if ($this->isConnectionExpression($item->value)) {
                            $this->connectionContainerVariables[$variable] = true;
                        }
                        if ($this->isSchemaExpression($item->value)) {
                            $this->schemaContainerVariables[$variable] = true;
                        }
                        if ($this->isMigrationReference($item->value)) {
                            $this->migrationContainerVariables[$variable] = true;
                        }
                        if ($this->isSqlCapableCallable($item->value)) {
                            $this->sqlCallableContainerVariables[$variable] = true;
                        }
                    }
                }
            }

            private function isDynamicFunctionCall(FuncCall $node): bool
            {
                return !$node->name instanceof Name
                    || \in_array(strtolower($node->name->toString()), self::DYNAMIC_CALLBACK_FUNCTIONS, true);
            }

            private function isReferenceInspectionFunction(FuncCall $node): bool
            {
                return $node->name instanceof Name && \in_array(strtolower($node->name->toString()), self::REFERENCE_INSPECTION_FUNCTIONS, true);
            }

            private function hasObjectReferenceArgument(CallLike $node): bool
            {
                if ($node->isFirstClassCallable()) {
                    return false;
                }

                foreach ($node->getArgs() as $arg) {
                    if ($this->isObjectReference($arg->value)) {
                        return true;
                    }
                }

                return false;
            }

            private function isObjectReference(Expr $expression): bool
            {
                if ($expression instanceof Variable && \is_string($expression->name)) {
                    return 'this' === $expression->name || isset($this->objectReferenceVariables[$expression->name]);
                }

                if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch) {
                    if ($this->isMigrationReference($expression->var) && $expression->name instanceof Identifier) {
                        $prop = $expression->name->toString();

                        return \in_array($prop, ['connection', 'sm'], true)
                            || isset($this->connectionProperties[$prop])
                            || isset($this->schemaProperties[$prop])
                            || isset($this->migrationProperties[$prop]);
                    }

                    return false;
                }

                if ($expression instanceof MethodCall || $expression instanceof NullsafeMethodCall) {
                    // Scalar reads such as hasTable(), getName(), or fetchOne() do not leak the object.
                    return !$expression->isFirstClassCallable()
                        && $this->isObjectReference($expression->var)
                        && \in_array($this->methodName($expression->name), self::OBJECT_ACCESSOR_METHODS, true);
                }

                if ($expression instanceof Array_) {
                    if ($this->isKnownSafeArrayCallable($expression)) {
                        return false;
                    }
                    foreach ($expression->items as $item) {
                        if ($this->isObjectReference($item->value)) {
                            return true;
                        }
                    }

                    return false;
                }

                if ($expression instanceof Ternary) {
                    return ($expression->if instanceof Expr && $this->isObjectReference($expression->if))
                        || $this->isObjectReference($expression->else);
                }

                if ($expression instanceof Coalesce) {
                    return $this->isObjectReference($expression->left) || $this->isObjectReference($expression->right);
                }

                return false;
            }

            private function isKnownSafeArrayCallable(Array_ $expression): bool
            {
                if (2 !== \count($expression->items) || null !== $expression->items[0]->key || null !== $expression->items[1]->key) {
                    return false;
                }

                $receiver = $expression->items[0]->value;
                $methodExpr = $expression->items[1]->value;
                $methodName = $this->evaluator->evaluate($methodExpr);
                if (null === $methodName) {
                    return false;
                }

                $syntheticCall = new MethodCall($receiver, new Identifier($methodName));

                return $this->isKnownReferenceRead($syntheticCall);
            }

            private function isKnownReferenceRead(MethodCall|NullsafeMethodCall|StaticCall $node): bool
            {
                $name = $this->methodName($node->name);
                if ($this->isDirectMigrationCall($node)) {
                    return \in_array($name, self::NON_SQL_MIGRATION_METHODS, true);
                }

                return !$node instanceof StaticCall
                    && null !== $name
                    && ($this->isSchemaExpression($node->var) || $this->isConnectionExpression($node->var))
                    && (1 === preg_match('/^(?:get|has|is|list|introspect)/', $name)
                        || \in_array($name, ['createcomparator', 'createschema', 'createschemamanager', 'tablesexist', 'tosql', 'tomigratesql'], true));
            }

            private function hasSqlCallback(CallLike $node): bool
            {
                if ($node->isFirstClassCallable()) {
                    return false;
                }

                foreach ($node->getArgs() as $arg) {
                    if ($this->isSqlCapableCallable($arg->value)) {
                        return true;
                    }
                }

                return false;
            }

            private function isSqlCapableCallable(Expr $expression): bool
            {
                if ($expression instanceof Variable && \is_string($expression->name)) {
                    return isset($this->sqlCallableVariables[$expression->name]);
                }

                if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch) {
                    return $this->isMigrationReference($expression->var)
                        && $expression->name instanceof Identifier
                        && isset($this->sqlCallableProperties[$expression->name->toString()]);
                }

                if ($expression instanceof ArrayDimFetch && $expression->var instanceof Variable && \is_string($expression->var->name)) {
                    return isset($this->sqlCallableContainerVariables[$expression->var->name]);
                }

                if ($expression instanceof Closure || $expression instanceof ArrowFunction) {
                    // This is an effect hint for a diagnostic, not execution or purity analysis.
                    return (new NodeFinder())->findFirst($expression, $this->isPotentialSqlOperation(...)) instanceof Node;
                }

                if ($expression instanceof MethodCall || $expression instanceof NullsafeMethodCall || $expression instanceof StaticCall) {
                    return $expression->isFirstClassCallable() && $this->isPotentialSqlOperation($expression);
                }

                if ($expression instanceof Array_) {
                    if (2 === \count($expression->items) && null === $expression->items[0]->key && null === $expression->items[1]->key) {
                        $receiver = $expression->items[0];
                        $method = $expression->items[1];
                        if ($this->isPotentialSqlOperation(new MethodCall($receiver->value, $method->value))) {
                            return true;
                        }
                    }

                    foreach ($expression->items as $item) {
                        if ($this->isSqlCapableCallable($item->value)) {
                            return true;
                        }
                    }

                    return false;
                }

                if ($expression instanceof Ternary) {
                    return ($expression->if instanceof Expr && $this->isSqlCapableCallable($expression->if))
                        || $this->isSqlCapableCallable($expression->else);
                }

                if ($expression instanceof Coalesce) {
                    return $this->isSqlCapableCallable($expression->left) || $this->isSqlCapableCallable($expression->right);
                }

                return false;
            }

            private function isPotentialSqlOperation(Node $node): bool
            {
                if ($node instanceof New_) {
                    return $this->hasSqlCallback($node) || $this->hasObjectReferenceArgument($node);
                }

                if ($node instanceof FuncCall) {
                    return $this->isDynamicFunctionCall($node)
                        || (!$this->isReferenceInspectionFunction($node) && $this->hasObjectReferenceArgument($node));
                }

                if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
                    return ($this->isDirectMigrationCall($node) && 'addsql' === $this->methodName($node->name))
                        || null !== $this->unmodeledCallReason($node)
                        || (!$this->isKnownReferenceRead($node) && $this->hasObjectReferenceArgument($node));
                }

                return false;
            }

            private function unmodeledCallReason(MethodCall|NullsafeMethodCall|StaticCall $node): ?string
            {
                $name = $this->methodName($node->name);
                if ($this->isDirectMigrationCall($node)) {
                    if (null === $name) {
                        return 'Dynamic migration method invocation cannot be statically analyzed.';
                    }
                    if ('addsql' !== $name && !\in_array($name, self::NON_SQL_MIGRATION_METHODS, true)) {
                        return \sprintf('Helper method %s() is not analyzed; SQL queued or executed inside it may be missed.', $name);
                    }

                    return null;
                }

                if (!$node instanceof StaticCall) {
                    if ($this->isMigrationReference($node->var)) {
                        return 'Method invocation through a migration alias cannot be statically analyzed.';
                    }
                    if (
                        $this->isSqlCapableCallable($node->var)
                        && (null === $name || \in_array($name, ['__invoke', 'call'], true))
                    ) {
                        return 'SQL-capable callable invocation cannot be statically analyzed.';
                    }
                    if (
                        $this->isSchemaExpression($node->var)
                        && (null === $name || (!\in_array($name, ['createcomparator', 'createschema'], true) && 1 === preg_match('/^(?:add|alter|change|create|drop|migrate|modify|remove|rename|set)/', $name)))
                    ) {
                        return 'Direct schema modification cannot be statically analyzed; use addSql() for analyzable SQL.';
                    }
                    if ($this->isConnectionExpression($node->var)) {
                        if (null === $name || \in_array($name, self::DATABASE_EXECUTION_METHODS, true)) {
                            return 'Direct database execution cannot be statically analyzed; use addSql() for analyzable SQL.';
                        }
                        if (\in_array($name, self::DATABASE_RESULT_METHODS, true) && !$this->isLiteralReadQuery($node)) {
                            return 'Database fetch/iterate methods execute their SQL; this query is not a proven literal-only read and must be reviewed.';
                        }
                    }
                }

                return null;
            }

            private function isLiteralReadQuery(MethodCall|NullsafeMethodCall $node): bool
            {
                if ($node->isFirstClassCallable()) {
                    return false;
                }
                $args = $node->getArgs();
                $query = null;
                foreach ($args as $index => $arg) {
                    if ($arg->unpack) {
                        return false;
                    }
                    if ((0 === $index && null === $arg->name) || ($arg->name instanceof Identifier && \in_array(strtolower($arg->name->toString()), ['query', 'sql'], true))) {
                        $query = $this->evaluator->evaluate($arg->value);
                    }
                }
                if (null === $query) {
                    return false;
                }

                // A SELECT prefix is insufficient: functions, writable CTEs and extra statements can write.
                // Deliberately allow only scalar literal probes, without dialect-dependent string escaping.
                $literal = "(?:[+-]?[0-9]+(?:\\.[0-9]+)?|NULL|TRUE|FALSE|'(?:[^'\\\\]|'')*')";
                $projection = $literal.'(?:\\s+AS\\s+[a-z_][a-z0-9_]*)?';

                return 1 === preg_match('/\\ASELECT\\s+'.$projection.'(?:\\s*,\\s*'.$projection.')*\\s*;?\\s*\\z/iD', trim($query));
            }

            private function isSchemaCollection(Expr $expression): bool
            {
                if ($expression instanceof Variable && \is_string($expression->name)) {
                    return isset($this->schemaContainerVariables[$expression->name]);
                }
                if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch) {
                    return $this->isMigrationReference($expression->var)
                        && $expression->name instanceof Identifier
                        && isset($this->schemaCollectionProperties[$expression->name->toString()]);
                }
                if ($expression instanceof MethodCall || $expression instanceof NullsafeMethodCall) {
                    return !$expression->isFirstClassCallable()
                        && $this->isSchemaExpression($expression->var)
                        && \in_array($this->methodName($expression->name), self::SCHEMA_COLLECTION_METHODS, true);
                }
                if ($expression instanceof Array_) {
                    foreach ($expression->items as $item) {
                        if ($this->isSchemaExpression($item->value)) {
                            return true;
                        }
                    }
                }

                return false;
            }

            private function recordSchemaElement(Expr $target): void
            {
                if ($target instanceof Variable && \is_string($target->name)) {
                    $this->schemaVariables[$target->name] = true;
                    $this->objectReferenceVariables[$target->name] = true;
                } elseif ($target instanceof PropertyFetch && $this->isMigrationReference($target->var) && $target->name instanceof Identifier) {
                    $this->schemaProperties[$target->name->toString()] = true;
                }
            }

            private function isMigrationReference(Expr $expression): bool
            {
                if ($expression instanceof Variable && \is_string($expression->name)) {
                    return 'this' === $expression->name || isset($this->migrationVariables[$expression->name]);
                }

                if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch) {
                    return $this->isMigrationReference($expression->var)
                        && $expression->name instanceof Identifier
                        && isset($this->migrationProperties[$expression->name->toString()]);
                }

                if ($expression instanceof ArrayDimFetch && $expression->var instanceof Variable && \is_string($expression->var->name)) {
                    return isset($this->migrationContainerVariables[$expression->var->name]);
                }

                return false;
            }

            private function isConnectionExpression(Expr $expression): bool
            {
                if ($expression instanceof Variable && \is_string($expression->name)) {
                    return isset($this->connectionVariables[$expression->name]);
                }

                if ($expression instanceof ArrayDimFetch && $expression->var instanceof Variable && \is_string($expression->var->name)) {
                    return isset($this->connectionContainerVariables[$expression->var->name]);
                }

                if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch) {
                    return $this->isMigrationReference($expression->var)
                        && $expression->name instanceof Identifier
                        && ('connection' === $expression->name->toString() || isset($this->connectionProperties[$expression->name->toString()]));
                }

                if ($expression instanceof MethodCall || $expression instanceof NullsafeMethodCall) {
                    return ($this->isMigrationReference($expression->var) && 'getconnection' === $this->methodName($expression->name))
                        || $this->isConnectionExpression($expression->var);
                }

                return false;
            }

            private function isSchemaExpression(Expr $expression): bool
            {
                if ($expression instanceof Variable && \is_string($expression->name)) {
                    return isset($this->schemaVariables[$expression->name]);
                }

                if ($expression instanceof ArrayDimFetch && $expression->var instanceof Variable && \is_string($expression->var->name)) {
                    return isset($this->schemaContainerVariables[$expression->var->name]);
                }

                if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch) {
                    return $this->isMigrationReference($expression->var)
                        && $expression->name instanceof Identifier
                        && ('sm' === $expression->name->toString() || isset($this->schemaProperties[$expression->name->toString()]));
                }

                if ($expression instanceof MethodCall || $expression instanceof NullsafeMethodCall) {
                    return $this->isSchemaExpression($expression->var)
                        || ($this->isConnectionExpression($expression->var) && \in_array($this->methodName($expression->name), ['createschemamanager', 'getschemamanager'], true));
                }

                return false;
            }

            private function recordUnanalyzed(Expr $node, string $reason): void
            {
                $this->calls[] = ExtractedSqlCall::unanalyzed(
                    method: $this->methodName,
                    startLine: $node->getStartLine(),
                    endLine: $node->getEndLine(),
                    expression: $this->printer->prettyPrintExpr($node),
                    reason: $reason,
                );
            }

            private function extractSqlCall(MethodCall|NullsafeMethodCall|StaticCall $node): void
            {
                $startLine = $node->getStartLine();
                $endLine = $node->getEndLine();

                if ($node->isFirstClassCallable()) {
                    $this->calls[] = ExtractedSqlCall::unanalyzed(
                        method: $this->methodName,
                        startLine: $startLine,
                        endLine: $endLine,
                        expression: $this->printer->prettyPrintExpr($node),
                        reason: 'First-class callable reference to addSql() cannot be statically analyzed.',
                    );

                    return;
                }

                $args = array_values($node->getArgs());
                foreach ($args as $arg) {
                    if ($arg->unpack) {
                        $this->calls[] = ExtractedSqlCall::unanalyzed(
                            method: $this->methodName,
                            startLine: $startLine,
                            endLine: $endLine,
                            expression: $this->printer->prettyPrintExpr($arg->value),
                            reason: 'Unpacked arguments passed to addSql() cannot be statically analyzed.',
                        );

                        return;
                    }
                }

                $sqlArg = $this->findSqlArg($args);
                if (!$sqlArg instanceof Arg) {
                    $this->calls[] = ExtractedSqlCall::unanalyzed(
                        method: $this->methodName,
                        startLine: $startLine,
                        endLine: $endLine,
                        expression: $this->printer->prettyPrintExpr($node),
                        reason: 'addSql() call has no statically identifiable SQL argument.',
                    );

                    return;
                }

                $resolved = $this->evaluator->evaluate($sqlArg->value);
                if (null !== $resolved) {
                    $this->calls[] = ExtractedSqlCall::resolved(
                        method: $this->methodName,
                        startLine: $startLine,
                        endLine: $endLine,
                        sql: $resolved,
                        isConditional: $this->conditionalDepth > 0 || $this->mayHaveExited,
                    );
                } else {
                    $this->calls[] = ExtractedSqlCall::unanalyzed(
                        method: $this->methodName,
                        startLine: $startLine,
                        endLine: $endLine,
                        expression: $this->printer->prettyPrintExpr($sqlArg->value),
                        reason: $this->evaluator->describeFailure($sqlArg->value),
                    );
                }
            }

            /**
             * @param list<Arg> $args
             */
            private function findSqlArg(array $args): ?Arg
            {
                foreach ($args as $arg) {
                    if ($arg->name instanceof Identifier && 'sql' === strtolower($arg->name->toString())) {
                        return $arg;
                    }
                }

                if (isset($args[0]) && !$args[0]->name instanceof Identifier) {
                    return $args[0];
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($method->stmts);

        return ['calls' => $visitor->calls, 'properties' => $visitor->propertyReferences()];
    }
}
