#!/usr/bin/env bash
# Deploy ONE audited commit on the server (BRIEF §17, hardened in Sprint 5, the release candidate and block 5).
# Never prints or modifies .env (it only reads DB_DATABASE to locate the SQLite file). The database is only
# snapshotted, migrated and verified.
#
# Usage:     bash ~/radcentria.navesrdi.com/scripts/deploy.sh <full-40-char-sha>
# Bootstrap (the script OF THE AUTHORIZED COMMIT, copied outside the project):
#   cd ~/radcentria.navesrdi.com && git fetch origin && git show <sha>:scripts/deploy.sh > /tmp/rc-deploy.sh \
#     && RC_APP_DIR=~/radcentria.navesrdi.com bash /tmp/rc-deploy.sh <sha>
# Optional: BRANCH=release (branch that is fetched and must contain the SHA; default main) · ALLOW_UNMERGED=1
#   (deploy a SHA that is not in origin/<branch>) · RC_SCRIPT_MISMATCH_OK=1 (run although this file differs from
#   <sha>:scripts/deploy.sh) · PHP_BIN=ea-php83 · COMPOSER_BIN=/path/composer.phar
#
# It never deploys "whatever origin/<branch> points at now". BEFORE maintenance mode, backup or migration it checks
# the target: full 40-hex SHA, the commit exists on origin, it is contained in origin/<branch>, and this script is the
# one committed in it. HEAD is re-checked against the SHA after checkout, after composer, after the migrations and
# before release.json is written; release.json must name exactly that SHA.
#
# Steps: validate the target → record the current SHA and migration status → maintenance mode (pauses writes) →
# consistent snapshot (VACUUM INTO, WAL included) with integrity + foreign-key checks → check out exactly <sha> (code,
# vendor, committed assets move together) → migrate → verify integrity, the deployed SHA and the build assets → write
# storage/app/release.json → leave maintenance mode. On failure it prints the exact rollback command.
#
# The SQLite checks are standalone (PHP + PDO only): they never depend on an artisan command of the release that
# is being installed or replaced.

# Everything runs inside main(): bash parses the whole function before git replaces this file.
main() {
    set -euo pipefail

    local self app_dir php composer branch stamp sha prev_sha backup db stage
    # Absolute path of this file, taken before any cd (used to compare it with the committed version).
    self="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd)/$(basename "${BASH_SOURCE[0]}")"
    app_dir="${RC_APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
    app_dir="$(cd "$app_dir" 2>/dev/null && pwd || echo "$app_dir")"
    php="${PHP_BIN:-php}"
    composer="${COMPOSER_BIN:-$HOME/bin/composer.phar}"
    branch="${BRANCH:-main}"
    sha="$(printf '%s' "${1:-}" | tr 'A-F' 'a-f')"
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"

    # R02: an exact, audited commit — never a branch name, a short SHA or "latest".
    if ! [[ "$sha" =~ ^[0-9a-f]{40}$ ]]; then
        echo "ERROR: deploy.sh needs the full 40-character SHA of the audited commit: bash deploy.sh <full-sha>" >&2
        echo "       Got '${1:-}'. A branch name, a short SHA or no argument is refused. Nothing was changed." >&2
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

    if [ ! -f "$composer" ]; then
        echo "ERROR: $composer not found; run scripts/server-setup.sh first (or set COMPOSER_BIN)" >&2
        exit 1
    fi
    db="$(rc_db_path "$app_dir")"
    [ -f "$db" ] || { echo "ERROR: SQLite database not found at the configured path." >&2; exit 1; }

    # R03: validate the target commit before touching the site (fetch only updates remote-tracking refs).
    echo "==> Target release: ${sha} (must be contained in origin/${branch})"
    git fetch -q origin "+refs/heads/${branch}:refs/remotes/origin/${branch}" \
        || { echo "ERROR: could not fetch origin/${branch}. Nothing was changed." >&2; exit 1; }
    git cat-file -e "${sha}^{commit}" 2>/dev/null || git fetch -q origin "$sha" 2>/dev/null || true
    if ! git cat-file -e "${sha}^{commit}" 2>/dev/null; then
        echo "ERROR: commit ${sha} is unknown (not on origin). Nothing was changed." >&2
        exit 1
    fi
    if ! git merge-base --is-ancestor "$sha" "origin/${branch}"; then
        if [ "${ALLOW_UNMERGED:-0}" = 1 ]; then
            echo "WARNING: ${sha:0:12} is NOT contained in origin/${branch}; deploying anyway (ALLOW_UNMERGED=1)." >&2
        else
            echo "ERROR: ${sha:0:12} is not contained in origin/${branch} (tip $(git rev-parse --short "origin/${branch}"))." >&2
            echo "       Merge it first, pass BRANCH=<its branch>, or set ALLOW_UNMERGED=1 deliberately. Nothing was changed." >&2
            exit 1
        fi
    fi
    # R04: the script that runs must be the one committed in the authorized SHA.
    if [ ! -f "$self" ] || ! git show "${sha}:scripts/deploy.sh" 2>/dev/null | tr -d '\r' | cmp -s - <(tr -d '\r' < "$self"); then
        if [ "${RC_SCRIPT_MISMATCH_OK:-0}" = 1 ]; then
            echo "WARNING: this script differs from ${sha:0:12}:scripts/deploy.sh; continuing (RC_SCRIPT_MISMATCH_OK=1)." >&2
        else
            echo "ERROR: this script ($self) differs from ${sha:0:12}:scripts/deploy.sh. Use the script of the authorized commit:" >&2
            echo "       git show ${sha}:scripts/deploy.sh > /tmp/rc-deploy.sh && RC_APP_DIR=${app_dir} bash /tmp/rc-deploy.sh ${sha}" >&2
            echo "       (or set RC_SCRIPT_MISMATCH_OK=1 deliberately). Nothing was changed." >&2
            exit 1
        fi
    fi

    mkdir -p storage/app/backups storage/app/deploys
    stage="pre"
    prev_sha="$(git rev-parse HEAD)"
    backup="storage/app/backups/${stamp}-${prev_sha:0:12}.sqlite"
    echo "==> Current release: ${prev_sha}"
    echo "${stamp} target=${sha} branch=${branch} previous=${prev_sha}" > "storage/app/deploys/${stamp}-target.txt"
    "$php" artisan migrate:status > "storage/app/deploys/${stamp}-migrations-before.txt" 2>&1 || true
    "$php" artisan legacy:audit 2>/dev/null | tee "storage/app/deploys/${stamp}-legacy-audit.txt" || echo "(legacy:audit not available in the current release)"

    on_error() {
        echo "" >&2
        echo "!! Deploy of ${sha:0:12} failed during stage: ${stage}" >&2
        if [ "$stage" = "pre" ] || [ "$stage" = "snapshot" ]; then
            "$php" artisan up || true
            echo "   Nothing was changed. The site is back up on ${prev_sha}." >&2
        else
            echo "   The site is left in maintenance mode on purpose (database/code may be mid-upgrade)." >&2
            echo "   Roll back (code + data) with the rollback script of the release that was being installed:" >&2
            echo "     git show ${sha}:scripts/rollback.sh > /tmp/rc-rollback.sh && RC_APP_DIR=${app_dir} bash /tmp/rc-rollback.sh ${backup} ${prev_sha}" >&2
            echo "   Or, if the new release is fine after a manual check:  ${php} artisan up" >&2
        fi
    }
    trap on_error ERR

    # HEAD must be exactly the authorized SHA at every step (no silent version advance).
    rc_assert_head() {
        local h
        h="$(git rev-parse HEAD)"
        [ "$h" = "$sha" ] || { echo "ERROR: HEAD is ${h}, expected ${sha} ($1)" >&2; return 1; }
    }

    echo "==> Maintenance mode (pauses writes)"
    "$php" artisan down --retry=15
    stage="snapshot"
    echo "==> Consistent database snapshot → ${backup}"
    rc_sqlite_snapshot "$db" "$backup"

    stage="code"
    echo "==> Checking out exactly ${sha} (origin/${branch} is $(git rev-parse --short "origin/${branch}"))"
    git reset -q --hard "$sha"
    rc_assert_head "after checkout"
    echo "==> Now at $(git log -1 --format='%h %s')"
    "$php" "$composer" install --no-dev --optimize-autoloader --no-interaction --no-progress
    rc_assert_head "after composer install"

    stage="migrate"
    "$php" artisan migrate --force
    "$php" artisan migrate:status > "storage/app/deploys/${stamp}-migrations-after.txt" 2>&1
    rc_assert_head "after migrations"
    rc_sqlite_verify "$db"

    stage="finalize"
    rc_assets_check "$app_dir"
    "$php" artisan optimize:clear
    "$php" artisan optimize
    rc_assert_head "before release.json"
    printf '{"commit":"%s","previous":"%s","branch":"%s","deployedAt":"%s","backup":"%s"}\n' "$sha" "$prev_sha" "$branch" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$(basename "$backup")" > storage/app/release.json
    "$php" -r '$r = json_decode((string) file_get_contents($argv[1]), true); exit(($r["commit"] ?? null) === $argv[2] ? 0 : 1);' storage/app/release.json "$sha" \
        || { echo "ERROR: storage/app/release.json does not name ${sha}" >&2; false; }
    echo "${stamp} ${prev_sha} -> ${sha} backup=$(basename "$backup")" >> storage/app/deploys/history.log

    # Keep the 5 most recent deploy snapshots (emergency copies made by rollback.sh are never pruned here).
    ls -1t storage/app/backups/*.sqlite 2>/dev/null | tail -n +6 | xargs -r rm -f

    "$php" artisan up
    trap - ERR
    echo "==> Deploy complete: ${prev_sha:0:12} -> ${sha:0:12}"
    echo "    From the PC: bash scripts/smoke.sh https://radcentria.navesrdi.com ${sha}"
}

# ---------- standalone helpers (PHP + PDO only; independent of the installed release) ----------

# Path of the SQLite file: DB_DATABASE from .env (read, never printed), else Laravel's default.
rc_db_path() {
    local p
    p="$(sed -n 's/^DB_DATABASE=//p' "$1/.env" 2>/dev/null | tail -1 | tr -d "\"'\r")"
    [ -n "$p" ] || p="database/database.sqlite"
    case "$p" in /* | [A-Za-z]:*) ;; *) p="$1/$p" ;; esac
    printf '%s' "$p"
}

# Consistent copy (VACUUM INTO reads through SQLite, so committed WAL content is included) + integrity/FK check.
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

# Every file referenced by the committed Vite manifest must exist (code and build belong to the same release).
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
