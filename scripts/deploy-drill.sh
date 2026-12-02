#!/usr/bin/env bash
# Local, disposable deploy/rollback drill (release candidate, block 5). NEVER touches a server or this repository:
# it builds a private bare "origin" and clones in a temporary folder, with its own SQLite file, AI keys empty.
#
# Usage (from the project root, Git Bash): TMPDIR=<scratch folder> bash scripts/deploy-drill.sh [start-sha]
#   start-sha: release the drill starts from (default 72243f6 = Sprint 4, which has no db:verify / db:path commands)
#
# The drill's target X is this checkout's HEAD; if scripts/deploy.sh or scripts/rollback.sh have uncommitted edits,
# they are committed on top of HEAD inside the disposable origin, so the working-tree scripts are what is rehearsed.
# The scripts are obtained exactly as DEPLOY.md documents: git show <sha>:scripts/deploy.sh > rc-deploy.sh.
# PHP_BIN points to a wrapper that can (a) push a new commit to origin while composer runs and (b) make
# `artisan down` fail, to simulate the server cases below.
#
# Scenarios:
#   0. refusals BEFORE maintenance/backup: no SHA, short SHA, branch name, unknown SHA, SHA not in origin/main,
#      script that differs from <sha>:scripts/deploy.sh → nothing changes (HEAD, maintenance, backups)
#   1. bootstrap deploy of X from start-sha while origin/main is already at a later commit Y AND advances again
#      during the deploy → deployed HEAD == X, release.json == X (migrations, integrity, assets, data)
#   2. rollback refusals: maintenance mode cannot be enabled (`artisan down` exits 1) → exit 1, nothing restored;
#      snapshot of another release, short target SHA, snapshot without a SHA in its name → refused before maintenance
#   3. partial failure: a branch whose migration fails → deploy stops in maintenance mode → rollback.sh restores
#      code + data (row counts, integrity, SHA)
#   4. rollback to the old release (no db:verify in it) with data still in the WAL → the pre-rollback snapshot
#      keeps that data (consistent VACUUM INTO), the old release boots
set -euo pipefail
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
START="$(git -C "$SRC" rev-parse "${1:-72243f6}^{commit}")"
PHP="${PHP_BIN:-php}"
REAL_PHP="$(command -v "$PHP")"
D="$(mktemp -d "${TMPDIR:-/tmp}/radcentria-drill-XXXXXX")"
# Native Windows PHP cannot open MSYS paths such as /tmp/...: use the C:/... form when running under Git Bash.
D="$(cygpath -m "$D" 2>/dev/null || echo "$D")"
pass=0
fail=0
ok() { echo "PASS  $1"; pass=$((pass + 1)); }
ko() { echo "FAIL  $1"; fail=$((fail + 1)); }
check() { if eval "$2"; then ok "$1"; else ko "$1"; fi; }
q() { "$REAL_PHP" -r '$p=new PDO("sqlite:".$argv[1]); echo $p->query($argv[2])->fetchColumn();' "$1" "$2"; }
gw() { git -C "$W" -c user.email=drill@example.test -c user.name=drill "$@"; }
show() { grep -E "$1" | sed 's/^/    /' || true; }
SHOW_DEPLOY='^==> (Checking|Deploy)|^snapshot|^integrity|^assets|drill: pushed|ERROR:|^!!'
SHOW_ROLLBACK='^snapshot|^integrity|^assets|^==> Rolled back|ERROR:|^!!'

echo "==> Drill folder: $D (start ${START:0:12})"
git clone -q --bare "$SRC" "$D/origin-radcentria.git"
W="$D/work"
git clone -q "$D/origin-radcentria.git" "$W"
gw checkout -q --detach "$(git -C "$SRC" rev-parse HEAD)"
cp "$SRC/scripts/deploy.sh" "$SRC/scripts/rollback.sh" "$W/scripts/"
if ! git -C "$W" diff --quiet; then
    gw commit -qam "drill: working-tree deploy scripts"
    echo "    (uncommitted script edits committed inside the drill origin)"
fi
X="$(git -C "$W" rev-parse HEAD)"
gw push -q -f origin "$X:refs/heads/main"
# Later commits on main: origin/main tip is Y, not the audited X.
echo "after X" > "$W/drill-advance.txt"
gw add drill-advance.txt
gw commit -qm "drill: main advanced after the audit"
gw push -q origin HEAD:refs/heads/main
Y="$(git -C "$W" rev-parse HEAD)"
echo "    target X=${X:0:12}, origin/main tip Y=${Y:0:12}"
cat > "$D/advance.sh" <<SH
set -e
echo "during deploy" >> "$W/drill-advance.txt"
git -C "$W" -c user.email=drill@example.test -c user.name=drill commit -qam "drill: main advanced DURING the deploy"
git -C "$W" push -q origin HEAD:refs/heads/main
echo "drill: pushed \$(git -C "$W" rev-parse --short HEAD) to origin/main while composer ran"
SH
cat > "$D/php-wrap" <<SH
#!/usr/bin/env bash
if [ "\${DRILL_FAIL_DOWN:-0}" = 1 ] && [ "\${1:-}" = artisan ] && [ "\${2:-}" = down ]; then
    echo "drill: simulated 'artisan down' failure" >&2; exit 1
fi
if [ "\${DRILL_ADVANCE:-0}" = 1 ] && [ "\${2:-}" = install ]; then bash "$D/advance.sh" >&2; fi
exec "$REAL_PHP" "\$@"
SH
chmod +x "$D/php-wrap"

git clone -q "$D/origin-radcentria.git" "$D/app"
APP="$D/app"
git -C "$APP" checkout -q "$START"
cp -r "$SRC/vendor" "$APP/vendor"
printf '<?php fwrite(STDOUT, "composer (drill stub: vendor copied from the working tree)\\n");\n' > "$D/composer.phar"
cp "$APP/.env.example" "$APP/.env"
DB="$APP/database/database.sqlite"
{
    echo "DB_CONNECTION=sqlite"
    echo "DB_DATABASE=$DB"
    echo "DEMO_MODE=true"
    echo "ANTHROPIC_API_KEY="
    echo "SIIM_API_KEY="
    echo "CACHE_STORE=file"
    echo "SESSION_DRIVER=file"
} >> "$APP/.env"
touch "$DB"
(cd "$APP" && "$REAL_PHP" artisan key:generate --force -q && "$REAL_PHP" artisan migrate --seed --force -q)
cases0="$(q "$DB" 'select count(*) from imaging_cases')"
echo "    start release seeded: ${cases0} cases"
export RC_APP_DIR="$APP" COMPOSER_BIN="$D/composer.phar" PHP_BIN="$D/php-wrap"

# Bootstrap exactly as documented: the scripts of the authorized commit, copied outside the project.
git -C "$APP" fetch -q origin
git -C "$APP" show "$X:scripts/deploy.sh" > "$D/rc-deploy.sh"
git -C "$APP" show "$X:scripts/rollback.sh" > "$D/rc-rollback.sh"
nbackups() { ls "$APP"/storage/app/backups/*.sqlite 2>/dev/null | wc -l | tr -d ' '; }
untouched() { [ "$(git -C "$APP" rev-parse HEAD)" = "$1" ] && [ ! -f "$APP/storage/framework/down" ] && [ "$(nbackups)" = "$2" ]; }

echo "==> 0. Deploy refusals before maintenance / backup / migration"
out="$(bash "$D/rc-deploy.sh" 2>&1)" && rc=0 || rc=$?
check "no SHA argument refused" "[ $rc -ne 0 ] && grep -q '40-character' <<<\"\$out\" && untouched $START 0"
out="$(bash "$D/rc-deploy.sh" "${X:0:12}" 2>&1)" && rc=0 || rc=$?
check "short SHA refused" "[ $rc -ne 0 ] && grep -q '40-character' <<<\"\$out\" && untouched $START 0"
out="$(bash "$D/rc-deploy.sh" main 2>&1)" && rc=0 || rc=$?
check "branch name refused" "[ $rc -ne 0 ] && untouched $START 0"
out="$(bash "$D/rc-deploy.sh" 0123456789abcdef0123456789abcdef01234567 2>&1)" && rc=0 || rc=$?
check "unknown SHA refused" "[ $rc -ne 0 ] && grep -q 'unknown' <<<\"\$out\" && untouched $START 0"
gw checkout -q -b drill-unmerged "$X"
echo "unmerged" > "$W/drill-unmerged.txt"
gw add drill-unmerged.txt
gw commit -qm "drill: commit that is not on main"
gw push -q origin drill-unmerged
U="$(git -C "$W" rev-parse HEAD)"
git -C "$APP" fetch -q origin # the commit is known locally (as after the documented `git fetch origin`)
out="$(bash "$D/rc-deploy.sh" "$U" 2>&1)" && rc=0 || rc=$?
check "SHA not contained in origin/main refused" "[ $rc -ne 0 ] && grep -q 'not contained' <<<\"\$out\" && untouched $START 0"
{ cat "$D/rc-deploy.sh"; echo "# tampered"; } > "$D/rc-deploy-other.sh"
out="$(bash "$D/rc-deploy-other.sh" "$X" 2>&1)" && rc=0 || rc=$?
check "script that differs from <sha>:scripts/deploy.sh refused" "[ $rc -ne 0 ] && grep -q 'differs' <<<\"\$out\" && untouched $START 0"
gw checkout -q --detach "$Y"

echo "==> 1. Deploy X while origin/main is at Y and advances again during the deploy"
out1="$(DRILL_ADVANCE=1 bash "$D/rc-deploy.sh" "$X" 2>&1)" && rc1=0 || rc1=$?
echo "$out1" | show "$SHOW_DEPLOY"
Z="$(git -C "$W" rev-parse HEAD)"
check "deploy exits 0" "[ $rc1 -eq 0 ]"
check "origin/main really advanced during the deploy (Z != Y != X)" "[ \"$Z\" != \"$Y\" ] && [ \"$Y\" != \"$X\" ] && [ \"\$(git --git-dir=\"$D/origin-radcentria.git\" rev-parse main)\" = \"$Z\" ]"
check "deployed HEAD is exactly X (not the origin/main tip)" "[ \"\$(git -C \"$APP\" rev-parse HEAD)\" = \"$X\" ]"
check "release.json commit is exactly X" "[ \"\$(\"$REAL_PHP\" -r 'echo json_decode(file_get_contents(\$argv[1]), true)[\"commit\"];' \"$APP/storage/app/release.json\")\" = \"$X\" ]"
check "files of the later commits are absent" "[ ! -f \"$APP/drill-advance.txt\" ]"
check "new migrations applied (order reconciliation)" "[ \"\$(q \"$DB\" \"select count(*) from migrations where migration like '%order_reconciliation%'\")\" = 1 ]"
check "data kept (${cases0} cases)" "[ \"\$(q \"$DB\" 'select count(*) from imaging_cases')\" = \"$cases0\" ]"
check "site is up (no maintenance file)" "[ ! -f \"$APP/storage/framework/down\" ]"
backup1="$(ls -1t "$APP"/storage/app/backups/*.sqlite | head -1)"
check "deploy snapshot is named after the previous release ($(basename "$backup1"))" "[[ \"$(basename "$backup1")\" == *-${START:0:12}.sqlite ]]"
check "deploy snapshot passes integrity" "[ \"\$(q \"$backup1\" 'PRAGMA integrity_check')\" = ok ]"

echo "==> 2. Rollback refusals (maintenance failure, wrong snapshot, short SHA)"
q "$DB" "create table drill_live (v text)" >/dev/null
q "$DB" "insert into drill_live values ('written after the deploy')" >/dev/null
nemerg() { ls "$DB".before-rollback-* 2>/dev/null | wc -l | tr -d ' '; }
out="$(DRILL_FAIL_DOWN=1 bash "$D/rc-rollback.sh" "$backup1" "$START" 2>&1)" && rc=0 || rc=$?
echo "$out" | show 'drill: simulated|ERROR:'
check "rollback exits non-zero when 'artisan down' fails" "[ $rc -ne 0 ] && grep -q 'maintenance mode' <<<\"\$out\""
check "  ... nothing restored (live row kept, code still X, no emergency copy, no restore file)" "[ \"\$(q \"$DB\" 'select count(*) from drill_live')\" = 1 ] && [ \"\$(git -C \"$APP\" rev-parse HEAD)\" = \"$X\" ] && [ \"\$(nemerg)\" = 0 ] && ! ls \"$DB\".restore-* >/dev/null 2>&1"
out="$(bash "$D/rc-rollback.sh" "$backup1" "$X" 2>&1)" && rc=0 || rc=$?
check "snapshot of another release refused (${START:0:12} snapshot, target ${X:0:12})" "[ $rc -ne 0 ] && grep -q 'does not belong' <<<\"\$out\" && untouched $X 1 && [ \"\$(nemerg)\" = 0 ]"
out="$(bash "$D/rc-rollback.sh" "$backup1" "${START:0:7}" 2>&1)" && rc=0 || rc=$?
check "short target SHA refused" "[ $rc -ne 0 ] && grep -q '40-character' <<<\"\$out\" && untouched $X 1"
cp "$backup1" "$D/renamed.sqlite"
out="$(bash "$D/rc-rollback.sh" "$D/renamed.sqlite" "$START" 2>&1)" && rc=0 || rc=$?
check "snapshot without <stamp>-<sha12> name refused" "[ $rc -ne 0 ] && grep -q 'does not belong' <<<\"\$out\" && untouched $X 1"
check "live data intact after all refusals" "[ \"\$(q \"$DB\" 'select count(*) from drill_live')\" = 1 ]"
q "$DB" "drop table drill_live" >/dev/null

echo "==> 3. Partial failure (migration error) and recovery"
gw checkout -q -b drill-fail "$X"
cat > "$W/database/migrations/2099_01_01_000000_drill_failure.php" <<'MIG'
<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void
    {
        DB::table('imaging_cases')->update(['clinical_indication' => 'CHANGED BY A FAILING MIGRATION']);
        throw new RuntimeException('drill: simulated migration failure');
    }
};
MIG
gw add -A
gw commit -qm "drill: failing migration"
gw push -q origin drill-fail
F="$(git -C "$W" rev-parse HEAD)"
ind_before="$(q "$DB" 'select group_concat(clinical_indication) from imaging_cases')"
out2="$(BRANCH=drill-fail bash "$D/rc-deploy.sh" "$F" 2>&1)" && rc2=0 || rc2=$?
echo "$out2" | show 'Deploy of|maintenance mode on purpose'
check "failing deploy exits non-zero" "[ $rc2 -ne 0 ]"
check "failure leaves maintenance mode on" "[ -f \"$APP/storage/framework/down\" ]"
check "failure prints the rollback command (script of the target SHA)" "grep -q \"git show $F:scripts/rollback.sh\" <<<\"\$out2\""
backup2="$(ls -1t "$APP"/storage/app/backups/*.sqlite | head -1)"
check "failed-deploy snapshot is named after X" "[[ \"$(basename "$backup2")\" == *-${X:0:12}.sqlite ]]"
out3="$(bash "$D/rc-rollback.sh" "$backup2" "$X" 2>&1)" && rc3=0 || rc3=$?
echo "$out3" | show "$SHOW_ROLLBACK"
check "rollback exits 0" "[ $rc3 -eq 0 ]"
check "code back to X" "[ \"\$(git -C \"$APP\" rev-parse HEAD)\" = \"$X\" ]"
check "data back to the snapshot (no change from the failed migration)" "[ \"\$(q \"$DB\" 'select group_concat(clinical_indication) from imaging_cases')\" = \"\$ind_before\" ]"
check "database integrity ok after restore" "[ \"\$(q \"$DB\" 'PRAGMA integrity_check')\" = ok ]"
check "site is up again" "[ ! -f \"$APP/storage/framework/down\" ]"
check "pre-rollback copy kept" "[ \"\$(nemerg)\" -ge 1 ]"
check "release.json names X after the rollback" "grep -q \"\\\"commit\\\":\\\"$X\\\"\" \"$APP/storage/app/release.json\""

echo "==> 4. Rollback to the old release ${START:0:12} (no db:verify) with uncheckpointed WAL data"
"$REAL_PHP" -r '$p=new PDO("sqlite:".$argv[1]); $p->exec("PRAGMA journal_mode=WAL"); $p->exec("PRAGMA wal_autocheckpoint=0"); $p->exec("create table if not exists drill_marker (v text)"); $p->exec("insert into drill_marker values (\"written-after-snapshot\")"); sleep(60);' "$DB" &
holder=$!
sleep 3
# The writer dies without a checkpoint (crash): its data exists only in the WAL file.
kill -9 "$holder" 2>/dev/null || true
wait "$holder" 2>/dev/null || true
check "WAL file holds uncheckpointed data after a crashed writer" "[ -s \"$DB-wal\" ]"
out4="$(bash "$D/rc-rollback.sh" "$backup1" "$START" 2>&1)" && rc4=0 || rc4=$?
echo "$out4" | show "$SHOW_ROLLBACK"
check "rollback to ${START:0:12} exits 0" "[ $rc4 -eq 0 ]"
check "code is exactly ${START:0:12}" "[ \"\$(git -C \"$APP\" rev-parse HEAD)\" = \"$START\" ]"
check "old release has no db:verify (proves independence)" "! (cd \"$APP\" && \"$REAL_PHP\" artisan list --raw 2>/dev/null | grep -q '^db:verify')"
emerg="$(ls -1t "$DB".before-rollback-* | grep -v -- '-wal$\|-shm$' | head -1)"
check "pre-rollback snapshot contains the WAL-only row" "[ \"\$(q \"$emerg\" 'select count(*) from drill_marker')\" = 1 ]"
check "restored database has no drill row (snapshot from before)" "[ \"\$(q \"$DB\" \"select count(*) from sqlite_master where name='drill_marker'\")\" = 0 ]"
check "old release boots (artisan about)" "(cd \"$APP\" && \"$REAL_PHP\" artisan about --only=environment >/dev/null 2>&1)"

echo ""
echo "Drill result: ${pass} passed, ${fail} failed. Folder kept for inspection: $D"
[ "$fail" -eq 0 ]
