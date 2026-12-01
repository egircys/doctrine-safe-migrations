<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;

/**
 * @internal
 */
final readonly class StaticStringEvaluator
{
    public function evaluate(Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof Concat) {
            $left = $this->evaluate($expr->left);
            if (null === $left) {
                return null;
            }

            $right = $this->evaluate($expr->right);
            if (null === $right) {
                return null;
            }

            return $left.$right;
        }

        if ($expr instanceof ConstFetch) {
            $name = $expr->name->toString();
            if ('PHP_EOL' === $name) {
                return "\n";
            }

            return null;
        }

        return null;
    }

    public function describeFailure(Expr $expr): string
    {
        return match (true) {
            $expr instanceof Variable => 'Dynamic variable passed to addSql() cannot be statically analyzed.',
            $expr instanceof InterpolatedString => 'Interpolated string passed to addSql() cannot be statically analyzed.',
            $expr instanceof Concat => 'String concatenation contains a non-literal expression that cannot be statically analyzed.',
            $expr instanceof FuncCall,
            $expr instanceof MethodCall,
            $expr instanceof StaticCall => 'Function or method call return value passed to addSql() cannot be statically analyzed.',
            default => \sprintf('Dynamic expression (%s) passed to addSql() cannot be statically analyzed.', $expr->getType()),
        };
    }
}
