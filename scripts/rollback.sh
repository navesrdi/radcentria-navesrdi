#!/usr/bin/env bash
# Return to a previous release. Restores the code AND a database snapshot taken by deploy.sh together, so code,
# migrations, vendor and committed assets match again. Never prints or modifies .env.
# Usage: bash scripts/rollback.sh storage/app/backups/<stamp>-<sha12>.sqlite <previous-full-40-char-sha>
# Script outside the project (e.g. /tmp): RC_APP_DIR=~/radcentria.navesrdi.com bash /tmp/rc-rollback.sh <backup> <sha>
#
# Guards (all checked BEFORE the site is touched):
#   - the target must be a full 40-hex SHA that exists in the repository;
#   - the snapshot must belong to that release: deploy.sh names it <stamp>-<first 12 chars of the release that was
#     live when it was taken>.sqlite, so those 12 chars must be a prefix of the target SHA
#     (FORCE_SNAPSHOT_MISMATCH=1 overrides this deliberately);
#   - the snapshot must pass integrity + foreign-key checks.
# Then writes are stopped FIRST: if `php artisan down` fails, the rollback stops (exit 1) and nothing is restored.
#
# Every check here is standalone (PHP + PDO only), so it works whatever release is being restored — including
# releases older than the db:verify / db:path artisan commands.
#
# Writes made after the deploy snapshot are NOT in it: before restoring, the CURRENT database is saved with a
# consistent snapshot (VACUUM INTO, so data still in the WAL is included) next to it as
# <db>.before-rollback-<stamp>, for manual recovery. A schema rollback alone (migrate:rollback) cannot restore data
# and is not used here.
main() {
    set -euo pipefail
    local app_dir php composer backup sha stamp db emergency stage head name snap_sha
    app_dir="${RC_APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
    app_dir="$(cd "$app_dir" 2>/dev/null && pwd || echo "$app_dir")"
    php="${PHP_BIN:-php}"
    composer="${COMPOSER_BIN:-$HOME/bin/composer.phar}"
    backup="${1:?usage: rollback.sh <backup.sqlite> <previous-full-sha>}"
    sha="$(printf '%s' "${2:?usage: rollback.sh <backup.sqlite> <previous-full-sha>}" | tr 'A-F' 'a-f')"
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"

    if ! [[ "$sha" =~ ^[0-9a-f]{40}$ ]]; then
        echo "ERROR: rollback.sh needs the full 40-character SHA of the release to return to (got '$2'). Nothing was changed." >&2
        exit 2
    fi

    # R01: refuse to run anywhere but this project's root (never another site on the hosting account).
    if [ ! -f "$app_dir/artisan" ] || [ ! -f "$app_dir/composer.json" ] || ! grep -q '"laravel/framework"' "$app_dir/composer.json" \
        || [ ! -d "$app_dir/.git" ] || ! git -C "$app_dir" remote get-url origin 2>/dev/null | grep -q 'radcentria'; then
        echo "ERROR: $app_dir is not the RadCentria project root; refusing to run (set RC_APP_DIR when the script is outside the project)." >&2
        exit 1
    fi
    if [ -n "${RC_EXPECTED_ROOT:-}" ] && [ "$app_dir" != "$RC_EXPECTED_ROOT" ]; then
        echo "ERROR: project root is $app_dir, expected $RC_EXPECTED_ROOT; refusing to run." >&2
        exit 1
    fi
    cd "$app_dir"
    [ -f "$composer" ] || { echo "ERROR: $composer not found (set COMPOSER_BIN)" >&2; exit 1; }
    db="$(rc_db_path "$app_dir")"
    emergency="${db}.before-rollback-${stamp}"
    stage="checks"

    [ -f "$backup" ] || { echo "Backup not found: $backup" >&2; exit 1; }
    # The snapshot must have been taken while the target release was live (deploy.sh names it after that SHA).
    name="$(basename "$backup")"
    snap_sha=""
    [[ "$name" =~ ^[0-9]{8}T[0-9]{6}Z-([0-9a-f]{12})\.sqlite$ ]] && snap_sha="${BASH_REMATCH[1]}"
    if [ -z "$snap_sha" ] || [[ "$sha" != "$snap_sha"* ]]; then
        if [ "${FORCE_SNAPSHOT_MISMATCH:-0}" = 1 ]; then
            echo "WARNING: snapshot ${name} is not named after ${sha:0:12}; restoring it anyway (FORCE_SNAPSHOT_MISMATCH=1)." >&2
        else
            echo "ERROR: snapshot ${name} does not belong to ${sha:0:12} (expected <stamp>-${sha:0:12}.sqlite, taken while that" >&2
            echo "       release was live). Restoring it would pair code and data of different releases. Nothing was changed." >&2
            echo "       Pick the matching snapshot in storage/app/backups/, or set FORCE_SNAPSHOT_MISMATCH=1 deliberately." >&2
            exit 1
        fi
    fi
    git fetch origin >/dev/null 2>&1 || true
    git cat-file -e "${sha}^{commit}" 2>/dev/null || { echo "Commit not found: $sha" >&2; exit 1; }
    echo "==> Verifying the snapshot before using it"
    rc_sqlite_verify "$backup"

    # Writes must be stopped before anything is copied or restored. No `|| true`: if maintenance mode cannot be
    # enabled, stop here with nothing restored.
    echo "==> Maintenance mode (stops writes before the restore)"
    if ! "$php" artisan down --retry=15; then
        echo "ERROR: could not enable maintenance mode ('php artisan down' failed); writes may still be arriving." >&2
        echo "       Nothing was restored and the code was not changed. Fix the cause and run the rollback again." >&2
        exit 1
    fi
    if [ ! -f storage/framework/down ] && ! grep -qE '^APP_MAINTENANCE_DRIVER=.*cache' .env 2>/dev/null; then
        echo "ERROR: 'php artisan down' reported success but storage/framework/down is missing. Nothing was restored." >&2
        exit 1
    fi

    on_error() {
        echo "" >&2
        echo "!! Rollback failed during stage: ${stage}. The site stays in maintenance mode." >&2
        echo "   The database as it was before the rollback is saved at: ${emergency}" >&2
        echo "   Fix the cause and run the rollback again; nothing else is deleted." >&2
    }
    trap on_error ERR

    stage="emergency-snapshot"
    echo "==> Consistent snapshot of the CURRENT database (WAL included) → $(basename "$emergency")"
    if ! rc_sqlite_snapshot "$db" "$emergency"; then
        # A damaged database cannot be vacuumed: keep a raw copy of every file instead (db + WAL + SHM).
        echo "   VACUUM INTO failed: keeping raw copies of the database files instead" >&2
        cp -p "$db" "$emergency"
        for ext in -wal -shm; do [ -f "${db}${ext}" ] && cp -p "${db}${ext}" "${emergency}${ext}"; done
    fi

    stage="code"
    echo "==> Code back to ${sha}"
    git reset -q --hard "$sha"
    head="$(git rev-parse HEAD)"
    [ "$head" = "$sha" ] || { echo "ERROR: HEAD is ${head}, expected ${sha}" >&2; false; }
    "$php" "$composer" install --no-dev --optimize-autoloader --no-interaction --no-progress

    stage="database"
    echo "==> Database back to the snapshot"
    cp -p "$backup" "${db}.restore-${stamp}"
    for attempt in 1 2 3 4 5; do
        # A file still held open (e.g. a request that started before maintenance mode) cannot be replaced on every
        # platform: retry briefly, then stop with the pre-rollback copy kept.
        if rm -f "${db}-wal" "${db}-shm" 2>/dev/null && mv -f "${db}.restore-${stamp}" "$db" 2>/dev/null; then break; fi
        [ "$attempt" -lt 5 ] || { echo "ERROR: the database file is in use; could not replace it" >&2; false; }
        sleep 2
    done
    rc_sqlite_verify "$db"

    stage="finalize"
    rc_assets_check "$app_dir"
    "$php" artisan optimize:clear
    "$php" artisan optimize
    [ "$(git rev-parse HEAD)" = "$sha" ] || { echo "ERROR: HEAD moved during the rollback (expected ${sha})" >&2; false; }
    printf '{"commit":"%s","deployedAt":"%s","rollback":true,"backup":"%s"}\n' "$sha" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$name" > storage/app/release.json
    mkdir -p storage/app/deploys
    echo "${stamp} rollback -> ${sha} from ${name} (pre-rollback copy: $(basename "$emergency"))" >> storage/app/deploys/history.log
    "$php" artisan up
    trap - ERR
    echo "==> Rolled back to ${sha:0:12}. From the PC: bash scripts/smoke.sh https://radcentria.navesrdi.com ${sha}"
}


# ---------- standalone helpers (same as deploy.sh; PHP + PDO only) ----------

rc_db_path() {
    local p
    p="$(sed -n 's/^DB_DATABASE=//p' "$1/.env" 2>/dev/null | tail -1 | tr -d "\"'\r")"
    [ -n "$p" ] || p="database/database.sqlite"
    case "$p" in /* | [A-Za-z]:*) ;; *) p="$1/$p" ;; esac
    printf '%s' "$p"
}

rc_sqlite_snapshot() {
    "$php" -- "$1" "$2" <<'PHP'
<?php
[, $src, $dst] = $argv;
if (file_exists($dst)) { fwrite(STDERR, "snapshot target exists; refusing to overwrite\n"); exit(1); }
@mkdir(dirname($dst), 0775, true);
try {
    $pdo = new PDO('sqlite:'.$src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout = 15000');
    $pdo->prepare('VACUUM INTO ?')->execute([$dst]);
    $chk = new PDO('sqlite:'.$dst, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $ok = $chk->query('PRAGMA integrity_check')->fetchColumn() === 'ok' && $chk->query('PRAGMA foreign_key_check')->fetch() === false;
} catch (Throwable $e) {
    fwrite(STDERR, 'snapshot FAILED: '.$e->getMessage().PHP_EOL);
    @unlink($dst);
    exit(1);
}
echo ($ok ? 'snapshot ok' : 'snapshot FAILED integrity/foreign-key check').' ('.basename($dst).', '.filesize($dst).' bytes)'.PHP_EOL;
exit($ok ? 0 : 1);
PHP
}

rc_sqlite_verify() {
    "$php" -- "$1" <<'PHP'
<?php
[, $f] = $argv;
if (! is_file($f) || filesize($f) === 0) { fwrite(STDERR, "verify FAILED: missing or empty database file\n"); exit(1); }
try {
    $pdo = new PDO('sqlite:'.$f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
    $fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
    $migrations = (int) $pdo->query('select count(*) from migrations')->fetchColumn();
} catch (Throwable $e) {
    fwrite(STDERR, 'verify FAILED: '.$e->getMessage().PHP_EOL);
    exit(1);
}
echo "integrity: {$integrity} · foreign-key violations: ".count($fk)." · migrations recorded: {$migrations}".PHP_EOL;
exit($integrity === 'ok' && $fk === [] ? 0 : 1);
PHP
}

rc_assets_check() {
    "$php" -- "$1" <<'PHP'
<?php
[, $dir] = $argv;
$m = json_decode((string) @file_get_contents($dir.'/public/build/manifest.json'), true);
if (! is_array($m) || $m === []) { fwrite(STDERR, "assets FAILED: public/build/manifest.json missing or invalid\n"); exit(1); }
$missing = [];
foreach ($m as $entry) {
    foreach (array_merge([$entry['file'] ?? null], $entry['css'] ?? []) as $f) {
        if ($f && ! is_file($dir.'/public/build/'.$f)) { $missing[] = $f; }
    }
}
echo $missing ? 'assets FAILED: '.count($missing).' missing ('.implode(', ', array_slice($missing, 0, 3)).')'.PHP_EOL : 'assets ok ('.count($m).' manifest entries)'.PHP_EOL;
exit($missing ? 1 : 0);
PHP
}

main "$@"; exit
