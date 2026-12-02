# Deploy — what to run on the server

Kept current by the coding agent. Paste each command as **one line** in the SSH session (right-click to paste).

## Judging and `demo:reset`

**`php artisan demo:reset` is NOT part of judging preparation.** The production database holds visitors' private
sandboxes and must be preserved; each judge already gets an isolated sandbox with its own synthetic care team, so no
reset is needed for a clean demo. `demo:reset` runs `migrate:fresh --seed`, which drops all data: run it only for a deliberate,
team-approved full restore, never before or during judging as a routine step. Mentions of it in the historical
sections below are a record of earlier rounds, not instructions.

## 0. Deploy procedure — one exact, audited commit (current)

Production SHA: check `https://radcentria.navesrdi.com/version` (or `storage/app/release.json` on the server).
`deploy.sh` deploys **one exact commit**: it takes the full 40-character SHA as its argument and never deploys
"whatever `origin/main` points at now". Replace `<SHA>` below with the full SHA the team approved
(`git rev-parse <short-sha>` on the PC gives it). Paste each command as one line.

1. On the server, fetch and copy the scripts **of that commit** outside the project:
   `cd ~/radcentria.navesrdi.com && git fetch origin && git show <SHA>:scripts/deploy.sh > /tmp/rc-deploy.sh && git show <SHA>:scripts/rollback.sh > /tmp/rc-rollback.sh`
2. Deploy: `RC_APP_DIR=~/radcentria.navesrdi.com bash /tmp/rc-deploy.sh <SHA>`
   - Before maintenance mode, backup or migration it refuses (exit ≠ 0, nothing changed) when the SHA is missing,
     short or a branch name, unknown on origin, not contained in `origin/main` (`BRANCH=<name>` changes the branch
     that is fetched and checked; `ALLOW_UNMERGED=1` overrides deliberately), or when the script that runs differs
     from `<SHA>:scripts/deploy.sh` (`RC_SCRIPT_MISMATCH_OK=1` overrides deliberately).
   - Then: maintenance mode → consistent `VACUUM INTO` snapshot (WAL included) with integrity + foreign-key checks
     (`storage/app/backups/<stamp>-<first 12 chars of the previous SHA>.sqlite`) → `git reset --hard <SHA>` → composer
     → migrations → integrity and asset checks → `storage/app/release.json` (`commit`, `previous`, `backup`) → up.
     HEAD is re-checked against `<SHA>` after checkout, after composer, after the migrations and before
     `release.json`, which must name exactly `<SHA>`. On failure it prints the exact rollback command.
   - A script outside the project needs `RC_APP_DIR`; without it the root check refuses to run.
   - The database is only snapshotted, migrated and verified: visitors' sandboxes are preserved.
3. From the PC (Git Bash): `bash scripts/smoke.sh https://radcentria.navesrdi.com <SHA>` — expect **12/12 PASS**:
   `/` returns 200 · disclaimer banner · no debug output · `/.env` not served · HTTP→HTTPS 301 (path and query kept) ·
   `/.well-known/` not redirected (AutoSSL) · `/up` 200 · `/version` reports a commit · deployed commit matches
   `<SHA>` · main JS asset served · main CSS asset served · `/about` 200.
4. Rollback (code + data), if needed, with the snapshot this deploy took and the **full** SHA of the previous release,
   both in `storage/app/release.json` (`backup` = snapshot file name, `previous` = full SHA):
   `RC_APP_DIR=~/radcentria.navesrdi.com bash /tmp/rc-rollback.sh storage/app/backups/<backup> <previous-full-sha>`
   - It refuses before touching the site when the target SHA is not 40 characters, when the snapshot name does not
     start with that release (`FORCE_SNAPSHOT_MISMATCH=1` overrides deliberately), or when the snapshot fails its
     integrity check.
   - It stops writes first: if `php artisan down` fails, it exits 1 and restores nothing. Then it saves the CURRENT
     database with a consistent snapshot (`<db>.before-rollback-<stamp>`, WAL data included), restores code +
     snapshot, and verifies integrity, assets and SHA.

In place, `bash ~/radcentria.navesrdi.com/scripts/deploy.sh <SHA>` works only while the script in the project equals
`<SHA>:scripts/deploy.sh`; when a release changes `scripts/deploy.sh`, use the bootstrap in steps 1–2 (the script
refuses otherwise). Always using the bootstrap is the simplest rule.

### 0a. Release candidate notes (Dec 2)

One new **additive** migration (no edits to deployed ones), no new `.env` variables:
- `2026_12_06_000100_order_reconciliation` — `imaging_orders`: `reconciled_signature`, `reconciled_version`, `reconciled_at`,
  `reconciled_by`, `linked_at`, `material_changed_at`, `fhir_intent`. Existing links are backfilled as reconciled at link time
  (unless a review was pending).

Rehearsed locally on a disposable clone (`TMPDIR=<scratch> bash scripts/deploy-drill.sh`, 40/40 PASS): refusals
before any change (no SHA, short SHA, branch name, unknown SHA, SHA not in `origin/main`, script that differs from the
commit); a bootstrap deploy from Sprint 4 (`72243f6`) of commit X while `origin/main` was already at a later commit
and advanced again during the deploy (deployed HEAD and `release.json` = X); rollback refusals (`artisan down` failing
→ exit 1 with nothing restored, snapshot of another release, short SHA, snapshot without a SHA in its name); a failing
migration that leaves maintenance on, then recovery with rollback (data identical to the snapshot); and a rollback to
Sprint 4 (no `db:verify` in it) with data present only in the WAL after a crashed writer. Nothing was run on the
server.

Behavior changes to know: a linked order that is cancelled, suspended, not an operational FHIR order, or that
disagrees with the case plan (patient, modality, region, laterality, contrast) now blocks the safety check, the
decision acknowledgement and the acquisition; acknowledging an order change no longer releases an incompatible plan
(a protocol decision or an order amendment is required first). Proposal approvals revalidate the current catalog.
A second decision on the same version gets "This case was updated by another professional…" (409). Patients reach
the urgent alert through "Need help now?" → "I feel unwell right now" → explicit confirmation.

## 0e. Previous — Road to 20/20 sprint: **deployed by the team** (`93d5548`), production smoke 11/11

Three new **additive** migrations (no edits to deployed ones), no new `.env` variables:
- `2026_12_05_000100_urgent_alert_lifecycle` — `urgent_alerts.stage`, `urgent_alerts.resolver_role`, table `urgent_alert_events`;
- `2026_12_05_000200_order_case_review` — `imaging_orders.case_review_required`, `case_review_reason`;
- `2026_12_05_000300_create_patient_questions` — table `patient_questions`.
(Plus `2026_12_04_000100_create_imaging_orders` from the orchestration round if that round was not deployed yet.)

Steps (server, from the project root — the scripts refuse to run anywhere else):
1. `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` (maintenance mode, VACUUM INTO snapshot with integrity/FK checks, migrate, `db:verify`, `release.json`).
2. From the PC: `bash scripts/smoke.sh https://radcentria.navesrdi.com <final-sha>` — expect all PASS.
3. _(Historical; superseded: `demo:reset` is not part of judging preparation, see the top of this file.)_
4. Rollback (code + data): `bash scripts/rollback.sh storage/app/backups/<stamp>-<sha>.sqlite <previous-sha>`.

> Historical (before the 2026-12-02 unification into a single radiologist-led workflow; see [DECISIONS.md](DECISIONS.md) D83). The two workflow
> presets mentioned in this section are no longer presented in the product.

Behavior changes to know: existing active cases keep nurse resolution of urgent alerts (pinned policy); new physician-first
cases require a radiologist to resolve. Urgent symptoms can no longer be edited as a fact (only through the alert panel).

## 0d. Previous plan — orchestration round

One new **additive** migration: `2026_12_04_000100_create_imaging_orders` (orders table + one link-only reference row). No new `.env` variables. On the server, from the project root (the scripts now refuse to run anywhere else):

1. `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` (maintenance mode, VACUUM INTO snapshot with integrity/FK checks, migrate, `db:verify`, `release.json`).
2. From the PC: `bash scripts/smoke.sh https://radcentria.navesrdi.com <expected-sha>` — expect all PASS (now also checks the served JS asset).
3. _(Historical; superseded: `demo:reset` is not part of judging preparation, see the top of this file.)_
4. Rollback (code + data): `bash scripts/rollback.sh storage/app/backups/<stamp>-<sha>.sqlite <previous-sha>`.

## 0c. Previous plan — Sprint 5.0 (Dec 1, 2026): pushed to GitHub, **not deployed**

Three **additive** migrations: `2026_12_03_000100_sprint5_integrity` (policy snapshot per case, decision binding, run pinning, AI reservations, care tasks, **quarantine of legacy sandbox rows**), `2026_12_03_000200_create_mri_safety_tables`, `2026_12_03_000300_knowledge_hub_sources` (catalog metadata + MRI/GBCA sources). Optional new `.env`: `AI_SANDBOX_DAILY_CALL_CAP` (default 80). `SIIM_API_KEY` must be set on the server for live FHIR (never print it).

1. **Before deploying** (read-only, on the server): `cd ~/radcentria.navesrdi.com && git fetch origin && git show origin/main:scripts/deploy.sh > /tmp/rc-deploy.sh && git show origin/main:scripts/rollback.sh > /tmp/rc-rollback.sh` — this uses the new, safer deploy script for this first Sprint 5 deploy (the old one has no snapshot).
2. **Deploy**: `bash /tmp/rc-deploy.sh` (it is self-contained: maintenance mode → consistent `VACUUM INTO` snapshot in `storage/app/backups/` with integrity + foreign-key checks → code → migrations → `db:verify` → `storage/app/release.json` → up). From the next deploy on, `bash scripts/deploy.sh` is enough.
3. **Check legacy rows**: `php artisan legacy:audit` (read-only). Expect "legacy sandbox cases without owner" = "quarantined".
4. **Smoke from the PC**: `bash scripts/smoke.sh https://radcentria.navesrdi.com <expected-commit-sha>` (now also checks `/version`, the SHA and `/about`).
5. _(Historical; superseded: `demo:reset` is not part of judging preparation, see the top of this file.)_

**Rollback** (code + data together; `migrate:rollback` alone is not a recovery): `bash scripts/rollback.sh storage/app/backups/<stamp>-<sha>.sqlite <previous-sha>`. Writes after the snapshot are kept aside as `database/database.sqlite.before-rollback-<stamp>`. The procedure was drilled on an isolated database (`Sprint5SecurityTest`).

## 0b. Previous deploy — final sprint + Sprint 4.0 (Dec 1, 2026): **deployed by the team** (`6797585`), production smoke 7/7

The code on `origin/main` includes the final sprint (Blocks 1–5) and Sprint 4.0 (isolation fixes, Marie, three languages, accessibility, multimodality structure). Nothing was deployed by the agent. When the team decides to ship:

1. On the server: `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`. It runs **six new migrations, all additive**:
   - `2026_12_01_000100` sandbox keys · `2026_12_01_000200` clinical integrity (backfills `body_region`) · `2026_12_01_000300` institution names (data only) · `2026_12_01_000400` AfterSign tables
   - `2026_12_02_000100` `sandbox_settings` table, `audit_events.sandbox_key` (backfilled), `users.locale`
   - `2026_12_02_000200` synthetic DRAFT placeholder protocols for MR/US/XR (data only; never selectable)
2. _(Historical; superseded.)_ At the time, `php artisan demo:reset` was recommended to clear sandbox cases created before isolation. It is **not** part of judging preparation now (see the top of this file).
3. On the PC: `bash scripts/smoke.sh` (expect 7/7). Then open the site and switch the language to Português and Español once (the dictionaries are separate build chunks).

New `.env` variables are all optional: `AFTERSIGN_ENABLED` (default `true`), `DB_JOURNAL_MODE` (default `wal`), `DB_BUSY_TIMEOUT` (5000), `DB_SYNCHRONOUS` (normal). No new variable for languages or accessibility. The language cookie `rc_locale` is intentionally not encrypted (it only holds `en`, `pt-BR` or `es-419`).

If the host shows SQLite locking or WAL errors, set `DB_JOURNAL_MODE=delete` and run `deploy.sh` again. Rollback is manual: `git reset --hard <previous commit>` on the server, then `php artisan migrate:rollback --step=6` (drops the new tables, columns and placeholder rows).

## 1. First deploy (once)

```
cd ~/radcentria.navesrdi.com
```
```
git fetch origin
```
```
git checkout -B main origin/main
```
```
bash scripts/server-setup.sh
```

`server-setup.sh` installs `composer.phar` into `~/bin` (checksum-verified), creates `.env` with production values if it does not exist, installs PHP dependencies, generates `APP_KEY`, creates the SQLite database, migrates, seeds the synthetic demo data, and caches config.

If `git checkout` complains about "untracked working tree files" (e.g. a default file cPanel put in `public/`), send the output to the agent instead of deleting anything.

## 2. Every later deploy

Schema changes always come as **new** migration files, so `deploy.sh` applies them by itself. If a deploy ever needs an extra step, it is listed in the change log at the bottom.

```
bash ~/radcentria.navesrdi.com/scripts/deploy.sh <full-40-char-sha>
```

Deploys exactly that audited commit (it must be contained in `origin/main`), never the moving tip of the branch: snapshot,
`composer install --no-dev`, migrations, checks, caches. Never touches `.env`; the database is only snapshotted,
migrated and verified. If the release changes `scripts/deploy.sh`, the in-place script refuses to run: use the
bootstrap in §0 (`git show <sha>:scripts/deploy.sh > /tmp/rc-deploy.sh && RC_APP_DIR=… bash /tmp/rc-deploy.sh <sha>`).

**After editing `.env`, always run `deploy.sh <current-sha>` again** — config is cached, so changes are not picked up until then.

## 3. `.env` on the server

Edit `~/radcentria.navesrdi.com/.env` in cPanel → File Manager (Settings → Show Hidden Files). Never paste keys in chat, git or URLs.

| Variable | Value | Required | Notes |
|---|---|---|---|
| `APP_ENV` | `production` | set by setup | |
| `APP_DEBUG` | `false` | set by setup | |
| `APP_URL` | `https://radcentria.navesrdi.com` | set by setup | |
| `DEMO_MODE` | `true` | set by setup | one-click demo entry + private sandboxes |
| `SESSION_SECURE_COOKIE` | `true` | set by setup | demo login only works over **HTTPS** |
| `ANTHROPIC_API_KEY` | your key | **yes, for live AI** | without it the assistant runs in the labeled offline mode |
| `ANTHROPIC_MODEL` | `claude-sonnet-5-5` | default | staff assistant |
| `ANTHROPIC_MODEL_FAST` | `claude-haiku-5-5` | default | patient chat |
| `ANTHROPIC_TIMEOUT` | `20` | default | seconds per model call; keep below the PHP web limit |
| `ANTHROPIC_EFFORT` | `low` | default | `low` keeps each step fast; `medium` if answers feel thin and latency allows |
| `AI_DAILY_CALL_CAP` | `500` | default | model calls per day across all users, then offline mode |
| `AI_SESSION_CALL_CAP` | `60` | default | model calls per browser session |
| `SIIM_API_KEY` | your `siimrsna_…` key | for live FHIR (C4) | without it the FHIR import uses labeled offline fixtures |
| `SIIM_FHIR_BASE_URL` | `https://hackathon.siim.org/fhir/` | default | |

Variables marked "default" can be omitted; the app uses the value shown.

## 4. Useful commands

| Purpose | Command |
|---|---|
| Full restore of the synthetic demo seed — **drops all data, including visitors' sandboxes; only for a deliberate, team-approved full restore, never as judging preparation** | `cd ~/radcentria.navesrdi.com && php artisan demo:reset` (SSH only — the web reset was removed) |
| Check SIIM FHIR from the server (after pasting `SIIM_API_KEY` and running `deploy.sh`) | `cd ~/radcentria.navesrdi.com && php artisan siim:check` |

## 5. After each deploy (from the PC, Git Bash)

```
bash scripts/smoke.sh https://radcentria.navesrdi.com <SHA>
```

12 checks with the SHA (11 without it): HTTPS 200, banner present, no debug output, `/.env` not served, HTTP→HTTPS 301 (path and query kept), `/.well-known/` still reachable over HTTP for AutoSSL, `/up` health, `/version` reports a commit, deployed commit matches `<SHA>`, main JS and CSS assets served, `/about` 200.

## Change log for the server

> Historical (before the 2026-12-02 unification into a single radiologist-led workflow; see [DECISIONS.md](DECISIONS.md) D83). Rows that mention presets
> or the two demo institutions are a historical record. Rows that mention `demo:reset` are superseded: it is **not** part of
> judging preparation (see the top of this file).

| Date (BRT) | Change | Action needed |
|---|---|---|
| 2026-11-30 | Initial app (Phases 0–3) — **done by the team at `abdd474`** | — |
| 2026-11-30 (late) | Live-AI fixes, both-preset E2E, Judge guide, docs (no new migrations, no new `.env` variables) | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` — nothing else |
| 2026-11-30 (night) | SIIM client follows the official skill (shared Retry-After/5xx/403 cooldowns, daily-reset awareness); no migrations, no new variables | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`. After pasting `SIIM_API_KEY` (starts with `siimrsna_`) in `.env`: `deploy.sh` again, then `php artisan siim:check` |
| 2026-11-30 (night) | HTTP→HTTPS 301 in `public/.htaccess` (cPanel "Force HTTPS Redirect" is not supported on this host); `/.well-known/` excluded for AutoSSL | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`, then from the PC: `bash scripts/smoke.sh` (expect 7/7 PASS) |
| 2026-12-01 (sprint, not deployed yet) | Block 1: web demo reset removed; private sandbox identities. **New migration** `2026_12_01_000100_add_sandbox_key_to_users_and_cases` (adds nullable columns; existing data untouched) | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` (runs the migration). (A follow-up `demo:reset` was recommended at the time; superseded) |
| 2026-12-01 (sprint, not deployed yet) | Block 2: clinical guard, urgency, lab integrity, agent output integrity, FHIR integrity. **New migration** `2026_12_01_000200_clinical_integrity` (new table + nullable/defaulted columns, backfills `body_region` for existing cases). No new `.env` variables | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` (runs both new migrations) |
| 2026-12-01 (sprint, not deployed yet) | Block 3: institution names (**data migration** `2026_12_01_000300_rename_demo_institutions`, no reset needed), radiologist layout, worklist priority, contrast/responsive fixes, SQLite WAL now actually enabled. Optional new `.env` keys: `DB_JOURNAL_MODE` (default `wal`), `DB_BUSY_TIMEOUT` (5000), `DB_SYNCHRONOUS` (normal) | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`. WAL creates `database.sqlite-wal` / `-shm` next to the DB file; the `database/` folder must stay writable (it already is). If the host reports locking or WAL errors, add `DB_JOURNAL_MODE=delete` to `.env` and run `php artisan config:cache` |
| 2026-12-01 (sprint, not deployed yet) | Block 4: AfterSign Lite. **New migration** `2026_12_01_000400_create_aftersign_tables` (two new tables). Optional `.env`: `AFTERSIGN_ENABLED` (default `true`; `false` hides it). The seeded AfterSign example cases appear only after a re-seed | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`. (A `demo:reset` was listed here for the seeded AfterSign examples; superseded: not part of judging preparation) |
| 2026-12-01 (Sprint 4.0, deployed by the team at `6797585`; smoke 7/7) | Sandbox-private admin toggles, read-only shared admin, scoped audit, passport GET without side effects; Marie; en / pt-BR / es-419; Accessibility & Appearance; care timeline; multimodality placeholders. **New migrations** `2026_12_02_000100_sandbox_settings_audit_scope_locale` (new table + nullable columns, backfill) and `2026_12_02_000200_add_multimodality_placeholder_protocols` (data only). No new `.env` variables | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`; then `bash scripts/smoke.sh` from the PC |
