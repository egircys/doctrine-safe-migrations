# Changelog

## 0.2.2

CLI ergonomics, non-TTY runner reliability, scoped baseline generation, and read-only catalog probe improvements.

### CLI and workflow improvements

- Only read STDIN when `-` is explicitly passed as a path argument so zero-argument invocations never hang under non-TTY runners such as `docker compose exec -T`, CI jobs, or `make` targets.
- Add `--compact` (`--format=compact`) for single-line findings without multi-line SQL/recipes and `--summary` (`--format=summary`) for rule- and file-grouped triage summaries.
- Add `--baseline-base=<git-ref>` and `--baseline-until=<version>` to both `init` and `check --generate-baseline` so teams adopting the linter on an active branch can baseline only pre-existing migrations while keeping new, modified, or untracked PR migrations actively checked.
- Align baseline generation summaries in `init` and `check --generate-baseline` with the `baselined=` count reported by `check` by displaying total baselined findings (and unique entry count when duplicates are grouped).
- Add `--fail-on-unanalyzed` to `init` to emit `->withFailOnUnanalyzed(true)` in generated `doctrine-safe-migrations.php` files.

### Analysis and suppressions

- Recognize provably read-only static literal and system-catalog `SELECT` probes (such as `pg_attribute`, `pg_class`, `pg_catalog.*`, `information_schema.*`, `performance_schema.*`, and `sqlite_master` lookups using only literals, identifiers, casts, placeholders, and pure built-in functions) passed to DBAL `fetch*()` / `iterate*()` methods, while continuing to flag queries against application tables/views, writable CTEs, locking clauses (`FOR UPDATE`/`FOR SHARE`/`LOCK IN SHARE MODE`), `SELECT INTO`, stacked statements, and unknown or schema-qualified function calls.
- Support file-wide audited suppressions via `// safe-migrations:ignore-file <rule-id> -- <reason>` with the same mandatory reason and known-rule-ID enforcement as line-scoped suppressions.

### Release and compatibility

- Report version 0.2.2 in the CLI, JSON, and SARIF.
- Baseline format remains 2 and all public `@api` types and existing rule IDs/severities are unchanged.

## 0.2.1

Correctness fixes for the execution coverage and unsafe exemptions identified in the 0.2.0 review.

### PHP and Doctrine execution

- Diagnose unexamined SQL passed to DBAL fetch/iterate convenience methods, including destructive queries that return rows. Preserve a narrow exemption for literal-only SELECT probes.
- Report unresolved/custom migration ancestry while retaining findings for locally visible SQL. Prefer concrete migration candidates over abstract base classes declared in the same file.
- Preserve conservative connection/schema property aliases across migration lifecycle methods while keeping local variable state separate.
- Track schema-object references obtained from known collections through `foreach` so subsequent mutations are diagnosed.

### Rules and SQL analysis

- Remove unconditional PostgreSQL `CREATE INDEX ... ON ONLY` and `PRIMARY KEY USING INDEX` exemptions for existing targets. Findings explain the partitioned-parent or key-nullability prerequisites that require review.
- Require a new empty parent and child, with no earlier attachment, before exempting `ATTACH PARTITION`. A new child no longer hides a possible DEFAULT-partition scan.
- Check MySQL/MariaDB algorithm compatibility independently of new-table locking exemptions.
- Recognize supported single-table DML LIMIT bounds independently of WHERE and diagnose unsupported LIMIT forms.
- Compare exact numeric literals without floating-point rounding; do not infer string comparison results from unknown database collations.

### Action and release behavior

- Report version 0.2.1 in the CLI, JSON, and SARIF.
- Run the analyzer source from the selected Action Git ref by default using isolated runtime dependencies. Explicit Composer version overrides are honored on every invocation.
- Preserve project failure thresholds when the Action input is omitted. Keep output format auto-detection unless explicitly overridden.
- Include Action metadata and its entrypoint in source archives, and smoke-test the archived Action in CI.
- Update the documented Action ref and state the PHP/Composer requirements.

### Compatibility

The baseline format remains 2. Existing rule IDs and severities are unchanged. More complete analysis and tighter exemptions can surface new findings that need review. The optional `SqlAction::hasRowLimit` constructor argument is appended with a default, preserving existing positional calls.

The Action now uses its selected source or explicit `version` instead of implicitly selecting a project-installed binary. To use the project's locked analyzer and dependency versions, invoke its `vendor/bin/doctrine-safe-migrations` directly.

The isolated Action does not load project Composer autoloaders. Configurations can declare custom rules inline or require their definition files explicitly; project-autoloaded custom rules should use the project-installed CLI.

This remains a static analyzer. Unresolved ancestry, unexamined query execution, and external schema prerequisites require explicit review; passing checks do not prove zero-downtime behavior.
