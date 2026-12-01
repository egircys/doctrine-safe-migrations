<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Tests\Architecture;

use Egircys\DoctrineSafeMigrations\Exception\SafeMigrationsExceptionInterface;
use Egircys\DoctrineSafeMigrations\Formatter\ReportFormatterInterface;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;
use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final readonly class ArchitectureTest
{
    public function testCoreInnerLayersOnlyDependOnEachOther(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Enum'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Result'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Exception'),
            )
            ->canOnly()->dependOn()
            ->classes(
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Enum'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Result'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Exception'),
            );
    }

    public function testSqlLayerIsolation(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Egircys\DoctrineSafeMigrations\Sql'))
            ->shouldNot()->dependOn()
            ->classes(
                Selector::inNamespace('PhpParser'),
                Selector::inNamespace('Symfony\Component\Console'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Formatter'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Cli'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Ast'),
            );
    }

    public function testRuleLayerCanOnlyDependOnAllowedLayers(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule'))
            ->canOnly()->dependOn()
            ->classes(
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Enum'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Result'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Sql'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Config'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Exception'),
            );
    }

    public function testFormatterLayerIsolation(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Egircys\DoctrineSafeMigrations\Formatter'))
            ->shouldNot()->dependOn()
            ->classes(
                Selector::inNamespace('PhpParser'),
                Selector::inNamespace('Symfony\Component\Console'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Cli'),
            );
    }

    public function testOnlyCliAndFactoryMayDependOnSymfonyConsole(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Egircys\DoctrineSafeMigrations'))
            ->excluding(
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Cli'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Factory'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Tests'),
            )
            ->shouldNot()->dependOn()
            ->classes(Selector::inNamespace('Symfony\Component\Console'));
    }

    public function testAllConcreteClassesInSrcAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::AllOf(
                    Selector::inNamespace('Egircys\DoctrineSafeMigrations'),
                    Selector::isStandardClass(),
                    Selector::Not(Selector::isAbstract()),
                ),
            )
            ->excluding(Selector::inNamespace('Egircys\DoctrineSafeMigrations\Tests'))
            ->should()->beFinal();
    }

    public function testAllResultDtosAreReadonly(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::AllOf(
                    Selector::inNamespace('Egircys\DoctrineSafeMigrations\Result'),
                    Selector::isStandardClass(),
                ),
            )
            ->should()->beReadonly();
    }

    public function testBuiltInRulesImplementRuleInterface(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Generic'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Postgres'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Mysql'),
            )
            ->should()->implement()
            ->classes(Selector::classname(RuleInterface::class));
    }

    public function testBuiltInRulesAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Generic'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Postgres'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Mysql'),
            )
            ->should()->beFinal();
    }

    public function testBuiltInRulesAreReadonly(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Generic'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Postgres'),
                Selector::inNamespace('Egircys\DoctrineSafeMigrations\Rule\Mysql'),
            )
            ->should()->beReadonly();
    }

    public function testFormattersImplementReportFormatterInterface(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::AllOf(
                    Selector::inNamespace('Egircys\DoctrineSafeMigrations\Formatter'),
                    Selector::isStandardClass(),
                ),
            )
            ->should()->implement()
            ->classes(Selector::classname(ReportFormatterInterface::class));
    }

    public function testFormattersAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::AllOf(
                    Selector::inNamespace('Egircys\DoctrineSafeMigrations\Formatter'),
                    Selector::isStandardClass(),
                ),
            )
            ->should()->beFinal();
    }

    public function testFormattersAreReadonly(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::AllOf(
                    Selector::inNamespace('Egircys\DoctrineSafeMigrations\Formatter'),
                    Selector::isStandardClass(),
                ),
            )
            ->should()->beReadonly();
    }

    public function testAllExceptionsImplementMarkerInterface(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::AllOf(
                    Selector::inNamespace('Egircys\DoctrineSafeMigrations\Exception'),
                    Selector::isStandardClass(),
                ),
            )
            ->should()->implement()
            ->classes(Selector::classname(SafeMigrationsExceptionInterface::class));
    }
}
