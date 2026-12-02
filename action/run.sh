#!/usr/bin/env bash
set -euo pipefail

WORKDIR="$(cd "${INPUT_WORKING_DIRECTORY:-.}" && pwd)"
ACTION_DIR="$(cd "${GITHUB_ACTION_PATH:?GITHUB_ACTION_PATH must be set}" && pwd)"
TOOL_DIR="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/doctrine-safe-migrations.XXXXXXXX")"
trap 'rm -rf -- "$TOOL_DIR"' EXIT

# Each invocation owns its installation. An earlier Action or a project binary
# must not silently replace the selected analyzer version.
export SAFE_MIGRATIONS_ACTION_DIR="$ACTION_DIR"
export SAFE_MIGRATIONS_TOOL_DIR="$TOOL_DIR"
php <<'PHP'
<?php
declare(strict_types=1);

$package = 'egircys/doctrine-safe-migrations';
$version = trim((string) getenv('INPUT_VERSION'));
$manifest = [
    'name' => 'egircys/safe-migrations-action-runtime',
    'require' => [$package => '' === $version ? 'dev-action' : $version],
    'config' => ['allow-plugins' => false],
];

if ('' === $version) {
    // Install the exact checked-out Action source, including unreleased commits.
    // Only its runtime dependencies are resolved from Composer repositories.
    $manifest['repositories'] = [[
        'type' => 'path',
        'url' => getenv('SAFE_MIGRATIONS_ACTION_DIR'),
        'options' => [
            'symlink' => false,
            'versions' => [$package => 'dev-action'],
        ],
    ]];
}

$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if (false === file_put_contents(getenv('SAFE_MIGRATIONS_TOOL_DIR').'/composer.json', $json."\n")) {
    fwrite(STDERR, "Unable to write the isolated Action dependency configuration.\n");
    exit(2);
}
PHP

if ! COMPOSER="$TOOL_DIR/composer.json" \
     COMPOSER_VENDOR_DIR="$TOOL_DIR/vendor" \
     COMPOSER_BIN_DIR="$TOOL_DIR/vendor/bin" \
     composer --working-dir="$TOOL_DIR" update --no-dev --no-interaction \
       --no-progress --prefer-dist --no-plugins --no-scripts --quiet; then
    printf '%s\n' 'Unable to install the selected doctrine-safe-migrations analyzer.' >&2
    exit 2
fi

ARGS=("check")
if [ -n "${INPUT_DIALECT:-}" ]; then
    ARGS+=("--dialect=${INPUT_DIALECT}")
fi
if [ -n "${INPUT_CONFIG:-}" ]; then
    ARGS+=("--config=${INPUT_CONFIG}")
fi
if [ -n "${INPUT_BASELINE:-}" ]; then
    ARGS+=("--baseline=${INPUT_BASELINE}")
fi
if [ -n "${INPUT_FAIL_LEVEL:-}" ]; then
    ARGS+=("--fail-level=${INPUT_FAIL_LEVEL}")
fi
if [ -n "${INPUT_FORMAT:-}" ]; then
    ARGS+=("--format=${INPUT_FORMAT}")
fi
if [ -n "${INPUT_DIFF_BASE:-}" ]; then
    ARGS+=("--diff-base=${INPUT_DIFF_BASE}")
fi

if [ -n "${INPUT_PATHS:-}" ]; then
    while IFS= read -r token; do
        if [ -n "$token" ]; then
            ARGS+=("$token")
        fi
    done < <(printf '%s\n' "${INPUT_PATHS}" | tr ' ' '\n')
fi

cd "$WORKDIR"
php "$TOOL_DIR/vendor/bin/doctrine-safe-migrations" "${ARGS[@]}"
