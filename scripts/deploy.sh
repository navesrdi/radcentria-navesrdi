#!/usr/bin/env bash
# Deploy the latest pushed commit on the server (BRIEF §17, hardened in Sprint 5).
# Never prints or touches .env. The SQLite database is only read (consistent snapshot) and migrated.
# Usage: bash ~/radcentria.navesrdi.com/scripts/deploy.sh
# Optional: BRANCH=release PHP_BIN=ea-php83 bash scripts/deploy.sh
#
# Steps: record the current SHA and migration status → maintenance mode (pauses writes) → consistent snapshot
# (VACUUM INTO) with integrity + foreign-key checks → fetch the new code (code, vendor, committed assets move
# together) → migrate → verify integrity again → write storage/app/release.json (version, commit, deploy date)
# → leave maintenance mode. On failure it prints the exact rollback command (scripts/rollback.sh).

# Everything runs inside main(): bash parses the whole function before git replaces this file.
main() {
    set -euo pipefail

    local app_dir php composer branch stamp prev_sha new_sha backup_dir backup stage
    app_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    php="${PHP_BIN:-php}"
    composer="$HOME/bin/composer.phar"
    branch="${BRANCH:-main}"
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"

    # R01: refuse to run anywhere but this project's root (never another site on the hosting account).
    if [ ! -f "$app_dir/artisan" ] || [ ! -f "$app_dir/composer.json" ] || ! grep -q '"laravel/framework"' "$app_dir/composer.json" \
        || [ ! -d "$app_dir/.git" ] || ! git -C "$app_dir" remote get-url origin 2>/dev/null | grep -q 'radcentria'; then
        echo "ERROR: $app_dir is not the RadCentria project root; refusing to run." >&2
        exit 1
    fi
    if [ -n "${RC_EXPECTED_ROOT:-}" ] && [ "$app_dir" != "$RC_EXPECTED_ROOT" ]; then
        echo "ERROR: project root is $app_dir, expected $RC_EXPECTED_ROOT; refusing to run." >&2
        exit 1
    fi
    cd "$app_dir"
    mkdir -p storage/app/backups storage/app/deploys
    stage="pre"

    if [ ! -f "$composer" ]; then
        echo "ERROR: $composer not found; run scripts/server-setup.sh first" >&2
        exit 1
    fi

    prev_sha="$(git rev-parse HEAD)"
    backup="storage/app/backups/${stamp}-${prev_sha:0:12}.sqlite"
    echo "==> Current release: ${prev_sha}"
    $php artisan migrate:status > "storage/app/deploys/${stamp}-migrations-before.txt" 2>&1 || true
    $php artisan legacy:audit 2>/dev/null | tee "storage/app/deploys/${stamp}-legacy-audit.txt" || echo "(legacy:audit not available in the current release)"

    on_error() {
        echo "" >&2
        echo "!! Deploy failed during stage: ${stage}" >&2
        if [ "$stage" = "pre" ] || [ "$stage" = "snapshot" ]; then
            $php artisan up || true
            echo "   Nothing was changed. The site is back up on ${prev_sha}." >&2
        else
            echo "   The site is left in maintenance mode on purpose (database/code may be mid-upgrade)." >&2
            echo "   Roll back:  bash scripts/rollback.sh ${backup} ${prev_sha}" >&2
            echo "   Or, if the new release is fine after a manual check:  ${php} artisan up" >&2
        fi
    }
    trap on_error ERR

    echo "==> Maintenance mode (pauses writes)"
    $php artisan down --retry=15
    stage="snapshot"
    echo "==> Consistent database snapshot → ${backup}"
    # Inline (works with the release being replaced, which may not have the db:snapshot command yet).
    $php -r '
        require "vendor/autoload.php"; $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        Illuminate\Support\Facades\DB::statement("VACUUM INTO ?", [$argv[1]]);
        $pdo = new PDO("sqlite:".$argv[1]);
        $ok = $pdo->query("PRAGMA integrity_check")->fetchColumn() === "ok" && $pdo->query("PRAGMA foreign_key_check")->fetch() === false;
        fwrite(STDOUT, ($ok ? "snapshot ok" : "snapshot FAILED integrity/foreign-key check").PHP_EOL); exit($ok ? 0 : 1);
    ' "$backup"

    stage="code"
    echo "==> Fetching origin/$branch"
    git fetch origin "$branch"
    git reset --hard "origin/$branch"
    new_sha="$(git rev-parse HEAD)"
    echo "==> Now at $(git log -1 --format='%h %s')"
    $php "$composer" install --no-dev --optimize-autoloader --no-interaction --no-progress

    stage="migrate"
    $php artisan migrate --force
    $php artisan migrate:status > "storage/app/deploys/${stamp}-migrations-after.txt" 2>&1
    $php artisan db:verify

    stage="finalize"
    $php artisan optimize:clear
    $php artisan optimize
    printf '{"commit":"%s","previous":"%s","deployedAt":"%s","backup":"%s"}\n' "$new_sha" "$prev_sha" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$(basename "$backup")" > storage/app/release.json
    echo "${stamp} ${prev_sha} -> ${new_sha} backup=$(basename "$backup")" >> storage/app/deploys/history.log

    # Keep the 5 most recent snapshots.
    ls -1t storage/app/backups/*.sqlite 2>/dev/null | tail -n +6 | xargs -r rm -f

    $php artisan up
    trap - ERR
    echo "==> Deploy complete: ${prev_sha:0:12} -> ${new_sha:0:12}"
    echo "    From the PC: bash scripts/smoke.sh https://radcentria.navesrdi.com ${new_sha}"
}

main "$@"
exit
