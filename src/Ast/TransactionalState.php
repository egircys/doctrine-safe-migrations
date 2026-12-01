<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Ast;

/**
 * @internal
 */
enum TransactionalState: string
{
    case DefaultTrue = 'default_true';
    case True = 'true';
    case False = 'false';
    case Unknown = 'unknown';
}
