<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Factory;

use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzer;
use Egircys\DoctrineSafeMigrations\Analyzer\MigrationAnalyzerInterface;
use Egircys\DoctrineSafeMigrations\Ast\MigrationAstExtractor;
use Egircys\DoctrineSafeMigrations\Ast\MigrationParserInterface;
use Egircys\DoctrineSafeMigrations\Ast\ReadOnlySelectChecker;
use Egircys\DoctrineSafeMigrations\Ast\StaticStringEvaluator;
use Egircys\DoctrineSafeMigrations\Ast\SuppressionParser;
use Egircys\DoctrineSafeMigrations\AutoDetection\ProjectDetector;
use Egircys\DoctrineSafeMigrations\AutoDetection\ProjectDetectorInterface;
use Egircys\DoctrineSafeMigrations\Baseline\BaselineRepositoryInterface;
use Egircys\DoctrineSafeMigrations\Baseline\BaselineStorage;
use Egircys\DoctrineSafeMigrations\Cli\Application;
use Egircys\DoctrineSafeMigrations\Cli\CheckCommand;
use Egircys\DoctrineSafeMigrations\Cli\InitCommand;
use Egircys\DoctrineSafeMigrations\Config\ConfigLoader;
use Egircys\DoctrineSafeMigrations\Environment\EnvironmentInterface;
use Egircys\DoctrineSafeMigrations\Environment\SystemEnvironment;
use Egircys\DoctrineSafeMigrations\File\GitDiffResolver;
use Egircys\DoctrineSafeMigrations\File\MigrationFileDiscoverer;
use Egircys\DoctrineSafeMigrations\File\MigrationFileDiscovererInterface;
use Egircys\DoctrineSafeMigrations\Formatter\CompactTextFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\GithubFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\JsonFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\ReportFormatterInterface;
use Egircys\DoctrineSafeMigrations\Formatter\SarifFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\SummaryTextFormatter;
use Egircys\DoctrineSafeMigrations\Formatter\TextFormatter;
use Egircys\DoctrineSafeMigrations\Rule\Generic\DropColumnRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\DropTableRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\RenameTableOrColumnRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\TruncateTableRule;
use Egircys\DoctrineSafeMigrations\Rule\Generic\UnboundedDmlRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\AddNotNullWithoutDefaultRule as MysqlAddNotNullWithoutDefaultRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\AddUniqueIndexRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\AlterMissingAlgorithmLockRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\BlockingAlterRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\DestructivePartitionRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\ModifyOrChangeColumnRule;
use Egircys\DoctrineSafeMigrations\Rule\Mysql\TableRebuildOptionRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddColumnTableRewriteRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddForeignKeyWithoutNotValidRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AddNotNullWithoutDefaultRule as PostgresAddNotNullWithoutDefaultRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\AlterColumnTypeRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\BlockingConstraintRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\BlockingTableMaintenanceRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\ConcurrentInTransactionRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\CreateIndexNotConcurrentRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\DestructiveCascadeRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\MissingLockTimeoutRule;
use Egircys\DoctrineSafeMigrations\Rule\Postgres\ValidateConstraintInTransactionRule;
use Egircys\DoctrineSafeMigrations\Rule\RuleInterface;
use Egircys\DoctrineSafeMigrations\Rule\RuleRegistry;
use Egircys\DoctrineSafeMigrations\Rule\RuleRegistryInterface;
use Egircys\DoctrineSafeMigrations\Sql\AlterTableParser;
use Egircys\DoctrineSafeMigrations\Sql\SqlLexer;
use Egircys\DoctrineSafeMigrations\Sql\SqlParser;
use Egircys\DoctrineSafeMigrations\Sql\SqlSplitterInterface;
use Egircys\DoctrineSafeMigrations\Sql\StatementSplitter;
use Egircys\DoctrineSafeMigrations\Sql\WhereClauseAnalyzer;
use PhpParser\Lexer;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * Single composition root wiring all concrete implementations, built-in rules, and formatters.
 *
 * @internal
 */
final readonly class ApplicationFactory
{
    public static function createApplication(
        ?string $workingDirectory = null,
        ?EnvironmentInterface $environment = null,
    ): Application {
        $env = $environment ?? new SystemEnvironment();
        $projectDetector = self::createProjectDetector($env);
        $discoverer = self::createFileDiscoverer();
        $baselineRepository = self::createBaselineRepository();
        $analyzer = self::createAnalyzer(baselineRepository: $baselineRepository);
        $configLoader = new ConfigLoader();
        $formatters = self::createFormatters();

        return new Application([
            new CheckCommand(
                analyzer: $analyzer,
                discoverer: $discoverer,
                baselineRepository: $baselineRepository,
                configLoader: $configLoader,
                projectDetector: $projectDetector,
                formatters: $formatters,
                workingDirectory: $workingDirectory,
            ),
            new InitCommand(
                projectDetector: $projectDetector,
                discoverer: $discoverer,
                analyzer: $analyzer,
                baselineRepository: $baselineRepository,
                workingDirectory: $workingDirectory,
            ),
        ]);
    }

    public static function createAnalyzer(
        ?MigrationParserInterface $migrationParser = null,
        ?SqlSplitterInterface $sqlSplitter = null,
        ?RuleRegistryInterface $ruleRegistry = null,
        ?BaselineRepositoryInterface $baselineRepository = null,
    ): MigrationAnalyzerInterface {
        return new MigrationAnalyzer(
            migrationParser: $migrationParser ?? self::createMigrationParser(),
            sqlSplitter: $sqlSplitter ?? self::createSqlSplitter(),
            ruleRegistry: $ruleRegistry ?? self::createRuleRegistry(),
            baselineRepository: $baselineRepository ?? self::createBaselineRepository(),
        );
    }

    public static function createMigrationParser(): MigrationParserInterface
    {
        return new MigrationAstExtractor(
            parser: (new ParserFactory())->createForNewestSupportedVersion(),
            stringEvaluator: new StaticStringEvaluator(),
            suppressionParser: self::createSuppressionParser(),
            prettyPrinter: new Standard(),
            readOnlySelectChecker: new ReadOnlySelectChecker(),
        );
    }

    public static function createSuppressionParser(): SuppressionParser
    {
        return new SuppressionParser(new Lexer());
    }

    public static function createSqlSplitter(): SqlSplitterInterface
    {
        return new SqlParser(
            splitter: new StatementSplitter(new SqlLexer()),
            alterTableParser: new AlterTableParser(),
            whereClauseAnalyzer: new WhereClauseAnalyzer(),
        );
    }

    public static function createRuleRegistry(): RuleRegistryInterface
    {
        return new RuleRegistry(self::defaultRules());
    }

    /**
     * @return list<RuleInterface>
     */
    public static function defaultRules(): array
    {
        return [
            new DropTableRule(),
            new DropColumnRule(),
            new RenameTableOrColumnRule(),
            new TruncateTableRule(),
            new UnboundedDmlRule(),
            new CreateIndexNotConcurrentRule(),
            new ConcurrentInTransactionRule(),
            new AddForeignKeyWithoutNotValidRule(),
            new PostgresAddNotNullWithoutDefaultRule(),
            new AddColumnTableRewriteRule(),
            new BlockingConstraintRule(),
            new BlockingTableMaintenanceRule(),
            new DestructiveCascadeRule(),
            new AlterColumnTypeRule(),
            new MissingLockTimeoutRule(),
            new ValidateConstraintInTransactionRule(),
            new MysqlAddNotNullWithoutDefaultRule(),
            new AlterMissingAlgorithmLockRule(),
            new BlockingAlterRule(),
            new TableRebuildOptionRule(),
            new DestructivePartitionRule(),
            new AddUniqueIndexRule(),
            new ModifyOrChangeColumnRule(),
        ];
    }

    public static function createBaselineRepository(): BaselineRepositoryInterface
    {
        return new BaselineStorage();
    }

    public static function createFileDiscoverer(): MigrationFileDiscovererInterface
    {
        return new MigrationFileDiscoverer(new GitDiffResolver());
    }

    public static function createProjectDetector(?EnvironmentInterface $environment = null): ProjectDetectorInterface
    {
        return new ProjectDetector($environment ?? new SystemEnvironment());
    }

    /**
     * @return list<ReportFormatterInterface>
     */
    public static function createFormatters(): array
    {
        return [
            new TextFormatter(),
            new CompactTextFormatter(),
            new SummaryTextFormatter(),
            new JsonFormatter(),
            new GithubFormatter(),
            new SarifFormatter(),
        ];
    }
}
