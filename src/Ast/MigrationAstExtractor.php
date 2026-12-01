<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast;

use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedMigration;
use Egircys\DoctrineSafeMigrations\Ast\Model\ExtractedSqlCall;
use Egircys\DoctrineSafeMigrations\Exception\MigrationParseException;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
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

        $migrationClass = $this->findMigrationClass($resolvedAst);
        if (!$migrationClass instanceof Class_) {
            return null;
        }

        $className = $migrationClass->namespacedName?->toString()
            ?? $migrationClass->name?->toString()
            ?? 'AnonymousMigration';

        $transactionalState = $this->resolveTransactionalState($migrationClass);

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

            foreach ($this->extractAddSqlCalls($method, $canonicalName) as $call) {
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
    private function findMigrationClass(array $nodes): ?Class_
    {
        $visitor = new class extends NodeVisitorAbstract {
            public ?Class_ $found = null;

            public function enterNode(Node $node): ?int
            {
                if (!$node instanceof Class_ || !$node->extends instanceof Name) {
                    return null;
                }

                $parentName = strtolower($node->extends->toString());
                if (
                    'doctrine\\migrations\\abstractmigration' === $parentName
                    || 'abstractmigration' === $parentName
                    || str_ends_with($parentName, '\\abstractmigration')
                ) {
                    $this->found = $node;

                    return NodeVisitor::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($nodes);

        return $visitor->found;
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
     * @return list<ExtractedSqlCall>
     */
    private function extractAddSqlCalls(ClassMethod $method, string $methodName): array
    {
        if (null === $method->stmts) {
            return [];
        }

        $visitor = new class($methodName, $this->stringEvaluator, $this->prettyPrinter) extends NodeVisitorAbstract {
            /** @var list<ExtractedSqlCall> */
            public array $calls = [];

            public function __construct(
                private readonly string $methodName,
                private readonly StaticStringEvaluator $evaluator,
                private readonly Standard $printer,
            ) {
            }

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Class_) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if (!$node instanceof MethodCall) {
                    return null;
                }

                if (
                    !$node->var instanceof Variable
                    || 'this' !== $node->var->name
                    || !$node->name instanceof Identifier
                    || 'addsql' !== strtolower($node->name->toString())
                ) {
                    return null;
                }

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

                    return null;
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

                        return null;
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

                    return null;
                }

                $resolved = $this->evaluator->evaluate($sqlArg->value);
                if (null !== $resolved) {
                    $this->calls[] = ExtractedSqlCall::resolved(
                        method: $this->methodName,
                        startLine: $startLine,
                        endLine: $endLine,
                        sql: $resolved,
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

                return null;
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

        return $visitor->calls;
    }
}
