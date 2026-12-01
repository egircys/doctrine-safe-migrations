<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Cli;

use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzerInterface;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;

/**
 * @internal
 */
final class Application extends ConsoleApplication
{
    /**
     * @param iterable<Command> $commands
     */
    public function __construct(iterable $commands, string $defaultCommand = 'check')
    {
        parent::__construct('doctrine-safe-migrations', MigrationAnalyzerInterface::VERSION);

        foreach ($commands as $command) {
            CommandRegistrar::register($this, $command);
        }

        $this->setDefaultCommand($defaultCommand, false);
    }
}
