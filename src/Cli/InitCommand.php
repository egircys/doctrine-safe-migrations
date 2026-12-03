<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Cli;

use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzerInterface;
use Egircys\DoctrineSafeMigrations\AutoDetection\ProjectDetectorInterface;
use Egircys\DoctrineSafeMigrations\Baseline\Baseline;
use Egircys\DoctrineSafeMigrations\Baseline\BaselineRepositoryInterface;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Exception\InvalidConfigurationException;
use Egircys\DoctrineSafeMigrations\Exception\SafeMigrationsExceptionInterface;
use Egircys\DoctrineSafeMigrations\File\MigrationFileDiscovererInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(
    name: 'init',
    description: 'Initialize doctrine-safe-migrations.php configuration and an optional baseline.',
)]
final class InitCommand extends Command
{
    public const EXIT_OK = 0;
    public const EXIT_ERROR = 2;

    public function __construct(
        private readonly ProjectDetectorInterface $projectDetector,
        private readonly MigrationFileDiscovererInterface $discoverer,
        private readonly MigrationAnalyzerInterface $analyzer,
        private readonly BaselineRepositoryInterface $baselineRepository,
        private readonly ?string $workingDirectory = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'path',
                'p',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Migrations directory path(s) to include in the generated config.',
                [],
            )
            ->addOption(
                'dialect',
                'd',
                InputOption::VALUE_REQUIRED,
                'Target SQL dialect: postgresql, mysql, or mariadb.',
            )
            ->addOption(
                'with-baseline',
                null,
                InputOption::VALUE_NONE,
                'Scan existing migrations and generate .doctrine-safe-migrations-baseline.json.',
            )
            ->addOption(
                'baseline-base',
                null,
                InputOption::VALUE_REQUIRED,
                'Only baseline migrations unchanged at this git ref (e.g. origin/main); implies --with-baseline.',
            )
            ->addOption(
                'baseline-until',
                null,
                InputOption::VALUE_REQUIRED,
                'Only baseline migrations whose filename/version is <= this cutoff; implies --with-baseline.',
            )
            ->addOption(
                'fail-on-unanalyzed',
                null,
                InputOption::VALUE_NONE,
                'Enable ->withFailOnUnanalyzed(true) in the generated doctrine-safe-migrations.php.',
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Overwrite an existing doctrine-safe-migrations.php file.',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $currentDir = getcwd();
        $cwd = $this->workingDirectory ?? (false !== $currentDir ? $currentDir : '.');
        $configPath = rtrim($cwd, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.ProjectDetectorInterface::DEFAULT_CONFIG_FILENAME;

        try {
            $force = (bool) $input->getOption('force');
            if (is_file($configPath) && !$force) {
                $errOutput->writeln(\sprintf(
                    '<error>Error:</error> Configuration file "%s" already exists. Pass --force to overwrite.',
                    ProjectDetectorInterface::DEFAULT_CONFIG_FILENAME,
                ));

                return self::EXIT_ERROR;
            }

            $detected = $this->projectDetector->detect($cwd);
            $io = new SymfonyStyle($input, $output);

            $paths = $this->resolvePaths($input, $io, $detected->migrationsPaths);
            $dialect = $this->resolveDialect($input, $io, $detected->dialect);
            if (!$dialect instanceof Dialect) {
                $errOutput->writeln('<error>Error:</error> Unable to detect SQL dialect automatically in non-interactive mode.');
                $errOutput->writeln('Pass --dialect=postgresql|mysql|mariadb to "doctrine-safe-migrations init".');

                return self::EXIT_ERROR;
            }

            $baselineBaseRaw = $input->getOption('baseline-base');
            $baselineBase = \is_string($baselineBaseRaw) && '' !== trim($baselineBaseRaw) ? trim($baselineBaseRaw) : null;

            $baselineUntilRaw = $input->getOption('baseline-until');
            $baselineUntil = \is_string($baselineUntilRaw) && '' !== trim($baselineUntilRaw) ? trim($baselineUntilRaw) : null;

            $failOnUnanalyzed = (bool) $input->getOption('fail-on-unanalyzed');

            $withBaseline = (bool) $input->getOption('with-baseline') || null !== $baselineBase || null !== $baselineUntil;
            if (!$withBaseline && $input->isInteractive()) {
                $withBaseline = $io->confirm(
                    'Generate baseline (.doctrine-safe-migrations-baseline.json) for existing migrations?',
                    false,
                );
            }

            $createdFiles = [ProjectDetectorInterface::DEFAULT_CONFIG_FILENAME];
            $baselineSummary = '';

            if ($withBaseline) {
                $baselineFile = rtrim($cwd, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.BaselineRepositoryInterface::DEFAULT_FILENAME;
                $existingPaths = array_values(array_filter(
                    $paths,
                    fn (string $p): bool => file_exists($this->resolvePath($p, $cwd)),
                ));

                $files = [] !== $existingPaths
                    ? $this->discoverer->discover($existingPaths, $cwd)
                    : [];
                $files = $this->discoverer->filterForBaseline($files, $cwd, $baselineBase, $baselineUntil);

                $checkConfig = new CheckConfig(dialect: $dialect, workingDirectory: $cwd);
                $report = $this->analyzer->analyzeFiles($files, $checkConfig);
                if ($report->hasParseErrors()) {
                    $errOutput->writeln('<error>Error:</error> Cannot generate baseline while migration files have PHP syntax errors.');

                    return self::EXIT_ERROR;
                }

                $baseline = Baseline::fromFindings($report->violations);
                $this->baselineRepository->save($baselineFile, $baseline, $dialect);
                $createdFiles[] = BaselineRepositoryInterface::DEFAULT_FILENAME;

                $totalFindings = $baseline->totalFindings();
                $uniqueEntries = \count($baseline->entries);
                $baselineSummary = $totalFindings === $uniqueEntries
                    ? \sprintf(' (%d baselined findings across %d migrations)', $totalFindings, $report->analyzedMigrations)
                    : \sprintf(' (%d baselined findings in %d unique entries across %d migrations)', $totalFindings, $uniqueEntries, $report->analyzedMigrations);
            }

            $rendered = $this->renderConfigPhp($paths, $dialect, $withBaseline, $failOnUnanalyzed);
            if (false === @file_put_contents($configPath, $rendered)) {
                throw new InvalidConfigurationException(\sprintf('Unable to write configuration file "%s".', $configPath));
            }

            $output->writeln(\sprintf('Created: %s%s', implode(', ', $createdFiles), $baselineSummary));
            $output->writeln(\sprintf(
                'Config: dialect=%s, paths=[%s]%s',
                $dialect->value,
                implode(', ', $paths),
                $failOnUnanalyzed ? ', failOnUnanalyzed=true' : '',
            ));
            $output->writeln('Next: run "vendor/bin/doctrine-safe-migrations"');

            return self::EXIT_OK;
        } catch (SafeMigrationsExceptionInterface $e) {
            $errOutput->writeln(\sprintf('<error>Error:</error> %s', $e->getMessage()));

            return self::EXIT_ERROR;
        }
    }

    /**
     * @param list<string> $detectedPaths
     *
     * @return non-empty-list<string>
     */
    private function resolvePaths(InputInterface $input, SymfonyStyle $io, array $detectedPaths): array
    {
        $rawPaths = $input->getOption('path');
        $cliPaths = [];
        if (\is_array($rawPaths)) {
            foreach ($rawPaths as $item) {
                if (\is_string($item) && '' !== trim($item)) {
                    $cliPaths[] = trim($item);
                }
            }
        }

        if ([] !== $cliPaths) {
            return $cliPaths;
        }

        $defaultPaths = [] !== $detectedPaths ? $detectedPaths : ['migrations'];

        if (!$input->isInteractive()) {
            return $defaultPaths;
        }

        $answer = $io->ask('Migrations directory path', $defaultPaths[0]);
        if (\is_string($answer) && '' !== trim($answer)) {
            return [trim($answer)];
        }

        return $defaultPaths;
    }

    private function resolveDialect(InputInterface $input, SymfonyStyle $io, ?Dialect $detectedDialect): ?Dialect
    {
        $cliDialect = $input->getOption('dialect');
        if (\is_string($cliDialect) && '' !== trim($cliDialect)) {
            return Dialect::fromInput($cliDialect);
        }

        if (!$input->isInteractive()) {
            return $detectedDialect;
        }

        $choice = $io->choice(
            'Target SQL dialect',
            [Dialect::PostgreSQL->value, Dialect::MySQL->value, Dialect::MariaDB->value],
            $detectedDialect instanceof Dialect ? $detectedDialect->value : Dialect::PostgreSQL->value,
        );

        return Dialect::fromInput(\is_string($choice) ? $choice : Dialect::PostgreSQL->value);
    }

    /**
     * @param non-empty-list<string> $paths
     */
    private function renderConfigPhp(array $paths, Dialect $dialect, bool $withBaseline, bool $failOnUnanalyzed): string
    {
        $exportedPaths = array_map(
            static fn (string $path): string => "'".addslashes($path)."'",
            $paths,
        );

        $dialectCase = match ($dialect) {
            Dialect::PostgreSQL => 'Dialect::PostgreSQL',
            Dialect::MySQL => 'Dialect::MySQL',
            Dialect::MariaDB => 'Dialect::MariaDB',
        };

        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'use Egircys\\DoctrineSafeMigrations\\Config\\Config;',
            'use Egircys\\DoctrineSafeMigrations\\Enum\\Dialect;',
            'use Egircys\\DoctrineSafeMigrations\\Enum\\Severity;',
            '',
            'return Config::create()',
            \sprintf('    ->withPaths([%s])', implode(', ', $exportedPaths)),
            \sprintf('    ->withDialect(%s)', $dialectCase),
            '    ->withFailLevel(Severity::High)',
        ];

        if ($failOnUnanalyzed) {
            $lines[] = '    ->withFailOnUnanalyzed(true)';
        }

        if ($withBaseline) {
            $lines[] = \sprintf("    ->withBaseline('%s')", BaselineRepositoryInterface::DEFAULT_FILENAME);
        }

        $lastIndex = \count($lines) - 1;
        $lines[$lastIndex] .= ';';

        return implode("\n", $lines)."\n";
    }

    private function resolvePath(string $path, string $cwd): string
    {
        if (str_starts_with($path, \DIRECTORY_SEPARATOR) || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            return $path;
        }

        return rtrim($cwd, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.$path;
    }
}
