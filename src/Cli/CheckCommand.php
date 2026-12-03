<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Cli;

use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzerInterface;
use Egircys\DoctrineSafeMigrations\AutoDetection\ProjectDetectorInterface;
use Egircys\DoctrineSafeMigrations\Baseline\Baseline;
use Egircys\DoctrineSafeMigrations\Baseline\BaselineRepositoryInterface;
use Egircys\DoctrineSafeMigrations\Config\CheckConfig;
use Egircys\DoctrineSafeMigrations\Config\Config;
use Egircys\DoctrineSafeMigrations\Config\ConfigLoaderInterface;
use Egircys\DoctrineSafeMigrations\Enum\Dialect;
use Egircys\DoctrineSafeMigrations\Enum\Severity;
use Egircys\DoctrineSafeMigrations\Exception\InvalidInputException;
use Egircys\DoctrineSafeMigrations\Exception\SafeMigrationsExceptionInterface;
use Egircys\DoctrineSafeMigrations\File\MigrationFileDiscovererInterface;
use Egircys\DoctrineSafeMigrations\Formatter\ReportFormatterInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[AsCommand(
    name: 'check',
    description: 'Statically analyze Doctrine Migration files for unsafe locks and zero-downtime hazards.',
)]
final class CheckCommand extends Command
{
    public const EXIT_OK = 0;
    public const EXIT_VIOLATIONS = 1;
    public const EXIT_ERROR = 2;

    /** @var list<ReportFormatterInterface> */
    private readonly array $formatters;

    /**
     * @param iterable<ReportFormatterInterface> $formatters
     */
    public function __construct(
        private readonly MigrationAnalyzerInterface $analyzer,
        private readonly MigrationFileDiscovererInterface $discoverer,
        private readonly BaselineRepositoryInterface $baselineRepository,
        private readonly ConfigLoaderInterface $configLoader,
        private readonly ProjectDetectorInterface $projectDetector,
        iterable $formatters,
        private readonly ?string $workingDirectory = null,
    ) {
        $list = [];
        foreach ($formatters as $formatter) {
            $list[] = $formatter;
        }
        $this->formatters = $list;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'paths',
                InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                'Migration files or directories to inspect (pass "-" to read file paths from stdin).',
                [],
            )
            ->addOption(
                'config',
                'c',
                InputOption::VALUE_REQUIRED,
                'Path to doctrine-safe-migrations.php configuration file.',
            )
            ->addOption(
                'no-config',
                null,
                InputOption::VALUE_NONE,
                'Ignore any doctrine-safe-migrations.php configuration file.',
            )
            ->addOption(
                'dialect',
                'd',
                InputOption::VALUE_REQUIRED,
                'Target SQL dialect: postgresql, mysql, or mariadb.',
            )
            ->addOption(
                'format',
                'f',
                InputOption::VALUE_REQUIRED,
                'Output format: text, compact, summary, json, github, or sarif.',
            )
            ->addOption(
                'compact',
                null,
                InputOption::VALUE_NONE,
                'Shorthand for --format=compact (one line per finding without SQL or recipes).',
            )
            ->addOption(
                'summary',
                null,
                InputOption::VALUE_NONE,
                'Shorthand for --format=summary (counts grouped by rule and file).',
            )
            ->addOption(
                'baseline',
                'b',
                InputOption::VALUE_REQUIRED,
                'Path to baseline JSON file (auto-loads .doctrine-safe-migrations-baseline.json if present).',
            )
            ->addOption(
                'no-baseline',
                null,
                InputOption::VALUE_NONE,
                'Ignore any existing baseline file.',
            )
            ->addOption(
                'generate-baseline',
                null,
                InputOption::VALUE_NONE,
                'Generate a baseline JSON file recording all current unsuppressed findings.',
            )
            ->addOption(
                'baseline-base',
                null,
                InputOption::VALUE_REQUIRED,
                'With --generate-baseline: only baseline migrations unchanged at this git ref (e.g. origin/main).',
            )
            ->addOption(
                'baseline-until',
                null,
                InputOption::VALUE_REQUIRED,
                'With --generate-baseline: only baseline migrations whose filename/version is <= this cutoff.',
            )
            ->addOption(
                'fail-level',
                null,
                InputOption::VALUE_REQUIRED,
                'Minimum severity that causes exit code 1: critical, high, or warning.',
            )
            ->addOption(
                'fail-on-unanalyzed',
                null,
                InputOption::VALUE_NONE,
                'Exit with code 2 for unsuppressed dynamic SQL, unsupported SQL, or unexamined migration execution paths.',
            )
            ->addOption(
                'diff-base',
                null,
                InputOption::VALUE_REQUIRED,
                'Only lint migration files changed relative to this git ref (e.g. origin/main).',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $currentDir = getcwd();
        $cwd = $this->workingDirectory ?? (false !== $currentDir ? $currentDir : '.');

        try {
            $loadedConfig = $this->loadPhpConfig($input, $cwd);

            $formatName = $this->resolveFormatName($input);
            $formatter = $this->resolveFormatter($formatName);

            $failLevelOption = $input->getOption('fail-level');
            $failLevel = \is_string($failLevelOption) && '' !== trim($failLevelOption)
                ? Severity::fromInput($failLevelOption)
                : ($loadedConfig?->failLevel() ?? Severity::High);

            $cliFailOnUnanalyzed = (bool) $input->getOption('fail-on-unanalyzed');
            $failOnUnanalyzed = $cliFailOnUnanalyzed
                ? true
                : ($loadedConfig?->failOnUnanalyzed() ?? false);

            $generateBaseline = (bool) $input->getOption('generate-baseline');
            $noBaseline = (bool) $input->getOption('no-baseline');

            $baselineBaseRaw = $input->getOption('baseline-base');
            $baselineBase = \is_string($baselineBaseRaw) && '' !== trim($baselineBaseRaw) ? trim($baselineBaseRaw) : null;

            $baselineUntilRaw = $input->getOption('baseline-until');
            $baselineUntil = \is_string($baselineUntilRaw) && '' !== trim($baselineUntilRaw) ? trim($baselineUntilRaw) : null;

            if (!$generateBaseline && (null !== $baselineBase || null !== $baselineUntil)) {
                throw new InvalidInputException('Options --baseline-base and --baseline-until require --generate-baseline.');
            }

            $diffBaseRaw = $input->getOption('diff-base');
            $diffBase = \is_string($diffBaseRaw) && '' !== trim($diffBaseRaw) ? trim($diffBaseRaw) : null;

            $baselineOptionRaw = $input->getOption('baseline');
            $cliBaselinePath = \is_string($baselineOptionRaw) && '' !== trim($baselineOptionRaw)
                ? trim($baselineOptionRaw)
                : null;

            $cliPaths = $this->extractCliPaths($input);
            $stdinContent = $this->readStdinIfApplicable($input, $cliPaths);

            $effectivePaths = $cliPaths;
            if ([] === $effectivePaths && (null === $stdinContent || '' === trim($stdinContent))) {
                $configPaths = $loadedConfig?->paths();
                if (null !== $configPaths) {
                    $effectivePaths = $configPaths;
                } elseif (null === $diffBase) {
                    $detectedPaths = $this->projectDetector->detectMigrationsPaths($cwd);
                    if ([] !== $detectedPaths) {
                        $effectivePaths = $detectedPaths;
                    }
                }
            }

            $files = $this->discoverer->discover($effectivePaths, $cwd, $diffBase, $stdinContent);

            $dialect = $this->resolveDialect($input, $loadedConfig, $cwd, $effectivePaths, $files);
            if (!$dialect instanceof Dialect) {
                $errOutput->writeln('<error>Unable to detect SQL dialect automatically from .env or migration files.</error>');
                $errOutput->writeln('Pass --dialect=postgresql|mysql|mariadb or run "doctrine-safe-migrations init".');

                return self::EXIT_ERROR;
            }

            $checkConfig = new CheckConfig(
                dialect: $dialect,
                failLevel: $failLevel,
                failOnUnanalyzed: $failOnUnanalyzed,
                workingDirectory: $cwd,
                disabledRules: $loadedConfig?->disabledRules() ?? [],
                customRules: $loadedConfig?->customRules() ?? [],
            );

            if ($generateBaseline) {
                $targetPath = $this->resolvePath(
                    $cliBaselinePath ?? $loadedConfig?->baselinePath() ?? BaselineRepositoryInterface::DEFAULT_FILENAME,
                    $cwd,
                );

                $baselineFiles = $this->discoverer->filterForBaseline($files, $cwd, $baselineBase, $baselineUntil);
                $report = $this->analyzer->analyzeFiles($baselineFiles, $checkConfig);
                if ($report->hasParseErrors()) {
                    $output->write($formatter->format($report));

                    return self::EXIT_ERROR;
                }

                $baseline = Baseline::fromFindings($report->violations);
                $this->baselineRepository->save($targetPath, $baseline, $dialect);

                $totalFindings = $baseline->totalFindings();
                $uniqueEntries = \count($baseline->entries);
                $countSummary = $totalFindings === $uniqueEntries
                    ? \sprintf('%d baselined findings', $totalFindings)
                    : \sprintf('%d baselined findings in %d unique entries', $totalFindings, $uniqueEntries);

                $output->writeln(\sprintf(
                    'Baseline written to %s (%s across %d migrations).',
                    $targetPath,
                    $countSummary,
                    $report->analyzedMigrations,
                ));

                return self::EXIT_OK;
            }

            $baseline = $this->loadBaselineIfConfigured($cliBaselinePath, $noBaseline, $loadedConfig, $cwd);
            $report = $this->analyzer->analyzeFiles($files, $checkConfig, $baseline);
            $output->write($formatter->format($report));

            return $report->exitCode();
        } catch (SafeMigrationsExceptionInterface $e) {
            $errOutput->writeln(\sprintf('<error>Error:</error> %s', $e->getMessage()));

            return self::EXIT_ERROR;
        }
    }

    private function loadPhpConfig(InputInterface $input, string $cwd): ?Config
    {
        if ((bool) $input->getOption('no-config')) {
            return null;
        }

        $cliConfigRaw = $input->getOption('config');
        if (\is_string($cliConfigRaw) && '' !== trim($cliConfigRaw)) {
            return $this->configLoader->load($this->resolvePath(trim($cliConfigRaw), $cwd));
        }

        $detectedConfig = $this->projectDetector->detectConfigFile($cwd);
        if (null !== $detectedConfig) {
            return $this->configLoader->load($detectedConfig);
        }

        return null;
    }

    /**
     * @param list<string> $effectivePaths
     * @param list<string> $discoveredFiles
     */
    private function resolveDialect(
        InputInterface $input,
        ?Config $loadedConfig,
        string $cwd,
        array $effectivePaths,
        array $discoveredFiles,
    ): ?Dialect {
        $dialectOption = $input->getOption('dialect');
        if (\is_string($dialectOption) && '' !== trim($dialectOption)) {
            return Dialect::fromInput($dialectOption);
        }

        $configDialect = $loadedConfig?->dialect();
        if ($configDialect instanceof Dialect) {
            return $configDialect;
        }

        $samplePaths = [] !== $effectivePaths ? $effectivePaths : $discoveredFiles;

        return $this->projectDetector->detectDialect($cwd, $samplePaths);
    }

    /**
     * @return list<string>
     */
    private function extractCliPaths(InputInterface $input): array
    {
        $rawPaths = $input->getArgument('paths');
        $paths = [];
        if (\is_array($rawPaths)) {
            foreach ($rawPaths as $p) {
                if (\is_string($p) && '' !== $p) {
                    $paths[] = $p;
                }
            }
        }

        return $paths;
    }

    private function resolveFormatName(InputInterface $input): string
    {
        $compact = (bool) $input->getOption('compact');
        $summary = (bool) $input->getOption('summary');
        if ($compact && $summary) {
            throw new InvalidInputException('Options --compact and --summary cannot be used together.');
        }

        $formatOption = $input->getOption('format');
        $explicitFormat = \is_string($formatOption) && '' !== trim($formatOption)
            ? strtolower(trim($formatOption))
            : null;

        if ($compact) {
            if (null !== $explicitFormat && 'text' !== $explicitFormat && 'compact' !== $explicitFormat) {
                throw new InvalidInputException(\sprintf('Option --compact cannot be combined with --format="%s".', $explicitFormat));
            }

            return 'compact';
        }

        if ($summary) {
            if (null !== $explicitFormat && 'text' !== $explicitFormat && 'summary' !== $explicitFormat) {
                throw new InvalidInputException(\sprintf('Option --summary cannot be combined with --format="%s".', $explicitFormat));
            }

            return 'summary';
        }

        return $explicitFormat ?? $this->projectDetector->detectDefaultFormat();
    }

    private function resolveFormatter(string $format): ReportFormatterInterface
    {
        foreach ($this->formatters as $formatter) {
            if ($formatter->supports($format)) {
                return $formatter;
            }
        }

        throw new InvalidInputException(\sprintf('Unsupported format "%s". Allowed values: text, compact, summary, json, github, sarif.', $format));
    }

    private function loadBaselineIfConfigured(
        ?string $cliBaselinePath,
        bool $noBaseline,
        ?Config $loadedConfig,
        string $cwd,
    ): ?Baseline {
        if ($noBaseline) {
            return null;
        }

        if (null !== $cliBaselinePath) {
            return $this->baselineRepository->load($this->resolvePath($cliBaselinePath, $cwd));
        }

        if ($loadedConfig instanceof Config && $loadedConfig->hasExplicitBaseline()) {
            $configBaseline = $loadedConfig->baselinePath();
            if (null === $configBaseline) {
                return null;
            }

            return $this->baselineRepository->load($this->resolvePath($configBaseline, $cwd));
        }

        $detectedBaseline = $this->projectDetector->detectBaselineFile($cwd);
        if (null !== $detectedBaseline) {
            return $this->baselineRepository->load($detectedBaseline);
        }

        return null;
    }

    private function resolvePath(string $path, string $cwd): string
    {
        if (str_starts_with($path, \DIRECTORY_SEPARATOR) || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            return $path;
        }

        return rtrim($cwd, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.$path;
    }

    /**
     * Only reads STDIN when the caller explicitly passes "-" as a path argument so
     * non-interactive runners with an open non-TTY STDIN (e.g. "docker compose exec -T")
     * never hang on zero-argument invocations.
     *
     * @param list<string> $paths
     */
    private function readStdinIfApplicable(InputInterface $input, array $paths): ?string
    {
        if (!\in_array('-', $paths, true)) {
            return null;
        }

        if ($input instanceof StreamableInputInterface) {
            $stream = $input->getStream();
            if (\is_resource($stream)) {
                $content = stream_get_contents($stream);

                return false === $content ? null : $content;
            }
        }

        if (!\defined('STDIN') || !\is_resource(\STDIN)) {
            return null;
        }

        $content = stream_get_contents(\STDIN);

        return false === $content ? null : $content;
    }
}
