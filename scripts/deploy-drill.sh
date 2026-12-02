#!/usr/bin/env bash
# Local, disposable deploy/rollback drill (release candidate, block 5). NEVER touches a server or this repository:
# it builds a private bare "origin" and a clone in a temporary folder, with its own SQLite file, AI keys empty.
#
# Usage (from the project root, Git Bash): bash scripts/deploy-drill.sh [start-sha]
#   start-sha: release the drill starts from (default 72243f6 = Sprint 4, which has no db:verify / db:path commands)
#
# Scenarios:
#   1. bootstrap: the NEW deploy.sh copied outside the project (RC_APP_DIR) upgrades start-sha → HEAD
#      (migrations, integrity, SHA, assets, release.json)
#   2. partial failure: a branch whose migration fails → deploy stops in maintenance mode → rollback.sh restores
#      code + data (row counts, integrity, SHA)
#   3. rollback to the old release (no db:verify in it) with data still in the WAL → the pre-rollback snapshot
#      keeps that data (consistent VACUUM INTO), the old release boots
set -euo pipefail
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
START="${1:-72243f6}"
PHP="${PHP_BIN:-php}"
D="$(mktemp -d "${TMPDIR:-/tmp}/radcentria-drill-XXXXXX")"
pass=0
fail=0
ok() { echo "PASS  $1"; pass=$((pass + 1)); }
ko() { echo "FAIL  $1"; fail=$((fail + 1)); }
check() { if eval "$2"; then ok "$1"; else ko "$1"; fi; }
q() { "$PHP" -r '$p=new PDO("sqlite:".$argv[1]); echo $p->query($argv[2])->fetchColumn();' "$1" "$2"; }

echo "==> Drill folder: $D (start ${START}, target $(git -C "$SRC" rev-parse --short HEAD))"
git clone -q --bare "$SRC" "$D/origin-radcentria.git"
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
(cd "$APP" && "$PHP" artisan key:generate --force -q && "$PHP" artisan migrate --seed --force -q)
cases0="$(q "$DB" 'select count(*) from imaging_cases')"
echo "    start release seeded: ${cases0} cases"
export RC_APP_DIR="$APP" COMPOSER_BIN="$D/composer.phar" PHP_BIN="$PHP"

echo "==> 1. Bootstrap deploy with the new script copied outside the project"
cp "$SRC/scripts/deploy.sh" "$D/rc-deploy.sh"
cp "$SRC/scripts/rollback.sh" "$D/rc-rollback.sh"
out1="$(bash "$D/rc-deploy.sh" 2>&1)" && rc1=0 || rc1=$?
echo "$out1" | grep -E "snapshot|integrity|assets|Deploy complete|ERROR|!!" | sed 's/^/    /'
check "deploy exits 0" "[ $rc1 -eq 0 ]"
check "HEAD is the target commit" "[ \"$(git -C "$APP" rev-parse HEAD)\" = \"$(git -C "$SRC" rev-parse HEAD)\" ]"
check "release.json names the target commit" "grep -q \"$(git -C "$SRC" rev-parse HEAD)\" \"$APP/storage/app/release.json\""
check "new migrations applied (order reconciliation)" "[ \"$(q "$DB" "select count(*) from migrations where migration like '%order_reconciliation%'")\" = 1 ]"
check "data kept (${cases0} cases)" "[ \"$(q "$DB" 'select count(*) from imaging_cases')\" = \"$cases0\" ]"
check "site is up (no maintenance file)" "[ ! -f \"$APP/storage/framework/down\" ]"
backup1="$(ls -1t "$APP"/storage/app/backups/*.sqlite | head -1)"
check "deploy snapshot exists and passes integrity" "\"$PHP\" -r '\$p=new PDO(\"sqlite:\".\$argv[1]); exit(\$p->query(\"PRAGMA integrity_check\")->fetchColumn()===\"ok\"?0:1);' \"$backup1\""

echo "==> 2. Partial failure (migration error) and recovery"
W="$D/work"
git clone -q "$D/origin-radcentria.git" "$W"
git -C "$W" checkout -q -b drill-fail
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
git -C "$W" -c user.email=drill@example.test -c user.name=drill add -A
git -C "$W" -c user.email=drill@example.test -c user.name=drill commit -q -m "drill: failing migration"
git -C "$W" push -q origin drill-fail
prev="$(git -C "$APP" rev-parse HEAD)"
ind_before="$(q "$DB" 'select group_concat(clinical_indication) from imaging_cases')"
out2="$(BRANCH=drill-fail bash "$D/rc-deploy.sh" 2>&1)" && rc2=0 || rc2=$?
check "failing deploy exits non-zero" "[ $rc2 -ne 0 ]"
check "failure leaves maintenance mode on" "[ -f \"$APP/storage/framework/down\" ]"
check "failure prints the rollback command" "grep -q 'rollback.sh' <<<\"\$out2\""
backup2="$(ls -1t "$APP"/storage/app/backups/*.sqlite | head -1)"
out3="$(bash "$D/rc-rollback.sh" "$backup2" "$prev" 2>&1)" && rc3=0 || rc3=$?
echo "$out3" | grep -E "snapshot|integrity|assets|Rolled back|ERROR|!!" | sed 's/^/    /'
check "rollback exits 0" "[ $rc3 -eq 0 ]"
check "code back to the previous commit" "[ \"$(git -C "$APP" rev-parse HEAD)\" = \"$prev\" ]"
check "data back to the snapshot (no change from the failed migration)" "[ \"$(q "$DB" 'select group_concat(clinical_indication) from imaging_cases')\" = \"\$ind_before\" ]"
check "database integrity ok after restore" "[ \"$(q "$DB" 'PRAGMA integrity_check')\" = ok ]"
check "site is up again" "[ ! -f \"$APP/storage/framework/down\" ]"
check "pre-rollback copy kept" "ls \"$DB\".before-rollback-* >/dev/null 2>&1"

echo "==> 3. Rollback to the old release ${START} (no db:verify) with uncheckpointed WAL data"
(cd "$APP" && "$PHP" artisan db:verify >/dev/null 2>&1) && echo "    (current release has db:verify)"
"$PHP" -r '$p=new PDO("sqlite:".$argv[1]); $p->exec("PRAGMA journal_mode=WAL"); $p->exec("PRAGMA wal_autocheckpoint=0"); $p->exec("create table if not exists drill_marker (v text)"); $p->exec("insert into drill_marker values (\"written-after-snapshot\")"); sleep(60);' "$DB" &
holder=$!
sleep 3
# The writer dies without a checkpoint (crash): its data exists only in the WAL file.
kill -9 "$holder" 2>/dev/null || true
wait "$holder" 2>/dev/null || true
check "WAL file holds uncheckpointed data after a crashed writer" "[ -s \"$DB-wal\" ]"
out4="$(bash "$D/rc-rollback.sh" "$backup1" "$START" 2>&1)" && rc4=0 || rc4=$?
echo "$out4" | grep -E "snapshot|integrity|assets|Rolled back|ERROR|!!" | sed 's/^/    /'
check "rollback to ${START} exits 0" "[ $rc4 -eq 0 ]"
check "code is ${START}" "[[ \"$(git -C "$APP" rev-parse HEAD)\" == ${START}* ]]"
check "old release has no db:verify (proves independence)" "! (cd \"$APP\" && \"$PHP\" artisan list --raw 2>/dev/null | grep -q '^db:verify')"
emerg="$(ls -1t "$DB".before-rollback-* | grep -v -- '-wal$\|-shm$' | head -1)"
check "pre-rollback snapshot contains the WAL-only row" "[ \"$(q "$emerg" 'select count(*) from drill_marker')\" = 1 ]"
check "restored database has no drill row (snapshot from before)" "! \"$PHP\" -r '\$p=new PDO(\"sqlite:\".\$argv[1]); exit(\$p->query(\"select count(*) from sqlite_master where name=\\\"drill_marker\\\"\")->fetchColumn()?0:1);' \"$DB\""
check "old release boots (artisan about)" "(cd \"$APP\" && \"$PHP\" artisan about --only=environment >/dev/null 2>&1)"

echo ""
echo "Drill result: ${pass} passed, ${fail} failed. Folder kept for inspection: $D"
[ "$fail" -eq 0 ]
