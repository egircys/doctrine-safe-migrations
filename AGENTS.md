# AGENTS.md

## Architecture & Hard Boundaries

`egircys/doctrine-safe-migrations` is a zero-DB-connection static analyzer for Doctrine Migration PHP files with strict one-way internal layering enforced automatically by **PHPat** (`tests/Architecture/ArchitectureTest.php`) during `composer qa:phpstan`.

```text
Enum / Exception / Result            (innermost core - PHP built-ins + each other only)
        ▲
        ├── Sql / Environment / Config / Baseline / File / AutoDetection / Ast / Formatter
        ├── Rule                     (depends ONLY on Enum, Result, Sql, Config, Exception)
        ├── Analyzer                 (orchestrates Ast, Sql, Rule, Baseline, Config, Result, Exception)
        ├── Cli                      (Symfony Console commands + internal interfaces)
        └── Factory                  (single composition root wiring all concrete implementations)
```

- **Minimal runtime footprint**: Keep `require` in `composer.json` strictly limited to `php`, `nikic/php-parser`, and `symfony/console` (`^5.4.14 || ^6.4 || ^7.0 || ^8.0`). Keep `type: "library"`. Never boot Symfony, connect to a database, or add YAML/FrameworkBundle/Doctrine runtime dependencies.
- **SemVer API boundaries**: Only `Config\Config`, `Enum\Dialect`, `Enum\Severity`, `Enum\SqlActionType`, `Exception\SafeMigrationsExceptionInterface`, `Exception\InvalidConfigurationException`, `Exception\InvalidInputException`, `Rule\RuleInterface`, and `Result\*` (`MigrationContext`, `SqlStatement`, `SqlAction`, `Violation`, `RuleMetadata`, `ParseError`, `AnalysisReport`) are public `@api` types. Mark every other class/interface in `src/` with class-level `@internal`.
- **Single composition root**: Wire concrete services, built-in rules, and formatters only in `Factory\ApplicationFactory`. Inject all collaborators through `__construct()` typed against interfaces - never instantiate collaborators inside services or read `getenv()`/`$_ENV` outside `Environment\SystemEnvironment`.
- **Fail-closed & credential-safe static analysis**: Unresolvable `$this->addSql(...)` expressions emit `analysis.unanalyzed-sql`; bare `safe-migrations:ignore` comments without `-- <reason>` emit `analysis.invalid-suppression` and leave violations active. `ProjectDetector` reads `.env.local`/`.env` strictly as plain text and never exposes credentials.
- **Same-migration table tracking**: Rules may exempt operations on brand-new tables created earlier in the same migration via `MigrationContext::wasTableCreatedBefore()`, except `pg.add-foreign-key-without-not-valid` (which locks the referenced parent table regardless).

## Coding Standards

- Start every PHP file in `bin/`, `src/`, and `tests/` (except intentionally malformed fixtures) with `declare(strict_types=1);`.
- **`final readonly` by default**: Declare every concrete class `final` (enforced by CS-Fixer `final_class` and PHPat) and every DTO, Value Object, Config, Rule, Formatter, and stateless service `final readonly` (classes extending non-readonly framework/SPL bases such as Symfony `Command`/`Application` and exceptions remain `final` with `private readonly` properties).
- **Minimal visibility & domain exceptions**: Default properties and helpers to `private`; implement `Exception\SafeMigrationsExceptionInterface` on every domain exception.
- Target PHP 8.2 syntax compatibility (`php >= 8.2`) and Symfony Console `^5.4.14 || ^6.4 || ^7.0 || ^8.0`: define commands with `#[AsCommand(...)]` and register them through `CommandRegistrar::register()`.
- Follow `@Symfony` + `@Symfony:risky` code style (`.php-cs-fixer.dist.php`), PHPStan `level: max` with strict, deprecation, PHPUnit, dead-code, and PHPat rules (`phpstan.dist.neon`), with zero PHPStan baseline entries.
- Keep raw migration fixture files under `tests/Fixture/Safe/` and `tests/Fixture/Migrations/` excluded from PHPStan, CS-Fixer, Rector, and dependency analysis.

## Testing Contract

- **Every new or modified rule** requires:
  1. Positive (violating SQL) and negative (safe SQL) cases in `tests/Unit/RuleDataProviderTest.php` using `#[DataProvider]`.
  2. Realistic `Version*.php` positive and false-positive protection fixtures under `tests/Fixture/Migrations/` and `tests/Fixture/Safe/` verified by the `Fixture` test suite.
  3. An actionable 3-5 line safe Doctrine migration recipe on every `Violation`.
- Keep tests deterministic under `executionOrder="random"`, with zero global state leaks and zero unexpected stdout.
- Target >= 90% line coverage on `src/Ast/`, `src/Sql/`, and `src/Rule/` (CI enforces >= 85% overall).

## Mandatory Pre-Completion Gate

Before reporting any task complete, run the full QA pipeline and confirm **exit code `0` with zero warnings**:

```bash
composer qa
```

(`composer qa` runs `qa:composer`, `qa:deps`, `qa:cs`, `qa:phpstan` [including PHPat architecture tests], `qa:rector`, and `test` in sequence.)
