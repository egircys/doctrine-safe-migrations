<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Sql;

/**
 * @internal
 */
enum TokenType: string
{
    case Word = 'word';
    case Identifier = 'identifier';
    case StringLiteral = 'string';
    case Number = 'number';
    case LParen = 'lparen';
    case RParen = 'rparen';
    case Comma = 'comma';
    case Semicolon = 'semicolon';
    case Dot = 'dot';
    case Equals = 'equals';
    case Operator = 'operator';
    case Unanalyzed = 'unanalyzed';
}
