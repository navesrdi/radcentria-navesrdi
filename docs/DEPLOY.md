# Deploy — what to run on the server

Kept current by the coding agent. Paste each command as **one line** in the SSH session (right-click to paste).

## 0. Deploy — final sprint + Sprint 4.0 (Dec 1, 2026): **deployed by the team** (`6797585`), production smoke 7/7

The code on `origin/main` includes the final sprint (Blocks 1–5) and Sprint 4.0 (isolation fixes, Marie, three languages, accessibility, multimodality structure). Nothing was deployed by the agent. When the team decides to ship:

1. On the server: `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`. It runs **six new migrations, all additive**:
   - `2026_12_01_000100` sandbox keys · `2026_12_01_000200` clinical integrity (backfills `body_region`) · `2026_12_01_000300` institution names (data only) · `2026_12_01_000400` AfterSign tables
   - `2026_12_02_000100` `sandbox_settings` table, `audit_events.sandbox_key` (backfilled), `users.locale`
   - `2026_12_02_000200` synthetic DRAFT placeholder protocols for MR/US/XR (data only; never selectable)
2. Recommended, **only before judging starts, never during** (it drops all data): `cd ~/radcentria.navesrdi.com && php artisan demo:reset`. It clears sandbox cases created before isolation and seeds the AfterSign example cases and the private sandbox admins.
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
bash ~/radcentria.navesrdi.com/scripts/deploy.sh
```

Pulls `origin/main`, runs `composer install --no-dev`, migrates, and rebuilds caches. Never touches `.env` or the database.

**After editing `.env`, always run `deploy.sh` again** — config is cached, so changes are not picked up until then.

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
| Restore the synthetic demo seed (drops all data) | `cd ~/radcentria.navesrdi.com && php artisan demo:reset` (SSH only — the web reset was removed) |
| Check SIIM FHIR from the server (after pasting `SIIM_API_KEY` and running `deploy.sh`) | `cd ~/radcentria.navesrdi.com && php artisan siim:check` |

## 5. After each deploy (from the PC, Git Bash)

```
bash scripts/smoke.sh
```

Checks HTTPS 200, banner present, no debug output, `/.env` not served, HTTP→HTTPS 301 (path and query kept), `/.well-known/` still reachable over HTTP for AutoSSL, `/up` health.

## Change log for the server

| Date (BRT) | Change | Action needed |
|---|---|---|
| 2026-11-30 | Initial app (Phases 0–3) — **done by the team at `abdd474`** | — |
| 2026-11-30 (late) | Live-AI fixes, both-preset E2E, Judge guide, docs (no new migrations, no new `.env` variables) | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` — nothing else. Optional: `php artisan demo:reset` over SSH for a clean demo state |
| 2026-11-30 (night) | SIIM client follows the official skill (shared Retry-After/5xx/403 cooldowns, daily-reset awareness); no migrations, no new variables | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`. After pasting `SIIM_API_KEY` (starts with `siimrsna_`) in `.env`: `deploy.sh` again, then `php artisan siim:check` |
| 2026-11-30 (night) | HTTP→HTTPS 301 in `public/.htaccess` (cPanel "Force HTTPS Redirect" is not supported on this host); `/.well-known/` excluded for AutoSSL | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`, then from the PC: `bash scripts/smoke.sh` (expect 7/7 PASS) |
| 2026-12-01 (sprint, not deployed yet) | Block 1: web demo reset removed; private sandbox identities. **New migration** `2026_12_01_000100_add_sandbox_key_to_users_and_cases` (adds nullable columns; existing data untouched) | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` (runs the migration). Recommended: `php artisan demo:reset` afterwards so old sandbox cases created before isolation are cleared |
| 2026-12-01 (sprint, not deployed yet) | Block 2: clinical guard, urgency, lab integrity, agent output integrity, FHIR integrity. **New migration** `2026_12_01_000200_clinical_integrity` (new table + nullable/defaulted columns, backfills `body_region` for existing cases). No new `.env` variables | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh` (runs both new migrations) |
| 2026-12-01 (sprint, not deployed yet) | Block 3: institution names (**data migration** `2026_12_01_000300_rename_demo_institutions`, no reset needed), radiologist layout, worklist priority, contrast/responsive fixes, SQLite WAL now actually enabled. Optional new `.env` keys: `DB_JOURNAL_MODE` (default `wal`), `DB_BUSY_TIMEOUT` (5000), `DB_SYNCHRONOUS` (normal) | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`. WAL creates `database.sqlite-wal` / `-shm` next to the DB file; the `database/` folder must stay writable (it already is). If the host reports locking or WAL errors, add `DB_JOURNAL_MODE=delete` to `.env` and run `php artisan config:cache` |
| 2026-12-01 (sprint, not deployed yet) | Block 4: AfterSign Lite. **New migration** `2026_12_01_000400_create_aftersign_tables` (two new tables). Optional `.env`: `AFTERSIGN_ENABLED` (default `true`; `false` hides it). The seeded AfterSign example cases appear only after a re-seed | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`; then, for the seeded AfterSign example cases, `php artisan demo:reset` (drops all data — do it before judging starts, not during) |
| 2026-12-01 (Sprint 4.0, deployed by the team at `6797585`; smoke 7/7) | Sandbox-private admin toggles, read-only shared admin, scoped audit, passport GET without side effects; Marie; en / pt-BR / es-419; Accessibility & Appearance; care timeline; multimodality placeholders. **New migrations** `2026_12_02_000100_sandbox_settings_audit_scope_locale` (new table + nullable columns, backfill) and `2026_12_02_000200_add_multimodality_placeholder_protocols` (data only). No new `.env` variables | `bash ~/radcentria.navesrdi.com/scripts/deploy.sh`; before judging (not during): `php artisan demo:reset`; then `bash scripts/smoke.sh` from the PC |
