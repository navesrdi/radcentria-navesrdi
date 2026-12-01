#!/usr/bin/env bash
# Return to the previous release (Sprint 5). Restores the code AND the database snapshot taken by deploy.sh
# together, so code, migrations, vendor and committed assets match again. Never prints or touches .env.
# Usage: bash scripts/rollback.sh storage/app/backups/<stamp>-<sha>.sqlite <previous-sha>
#
# Writes made after the snapshot are NOT in it: the current database is kept next to it as
# database/database.sqlite.before-rollback-<stamp> for manual recovery. A schema rollback alone
# (migrate:rollback) is not a full recovery: it cannot restore data and is not used here.
main() {
    set -euo pipefail
    local app_dir php composer backup sha stamp db
    app_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    php="${PHP_BIN:-php}"
    composer="$HOME/bin/composer.phar"
    backup="${1:?usage: rollback.sh <backup.sqlite> <previous-sha>}"
    sha="${2:?usage: rollback.sh <backup.sqlite> <previous-sha>}"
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
    db="$($php artisan db:path)"

    [ -f "$backup" ] || { echo "Backup not found: $backup" >&2; exit 1; }
    echo "==> Verifying the snapshot before using it"
    $php artisan db:verify "$backup"

    $php artisan down --retry=15 || true
    echo "==> Code back to ${sha}"
    git fetch origin
    git reset --hard "$sha"
    $php "$composer" install --no-dev --optimize-autoloader --no-interaction --no-progress

    echo "==> Database back to the snapshot (current file kept aside)"
    cp -p "$db" "${db}.before-rollback-${stamp}"
    rm -f "${db}-wal" "${db}-shm"
    cp -p "$backup" "$db"
    $php artisan db:verify

    $php artisan optimize:clear
    $php artisan optimize
    printf '{"commit":"%s","deployedAt":"%s","rollback":true}\n' "$sha" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > storage/app/release.json
    echo "${stamp} rollback -> ${sha} from $(basename "$backup")" >> storage/app/deploys/history.log
    $php artisan up
    echo "==> Rolled back to ${sha:0:12}. From the PC: bash scripts/smoke.sh https://radcentria.navesrdi.com ${sha}"
}
main "$@"
exit
