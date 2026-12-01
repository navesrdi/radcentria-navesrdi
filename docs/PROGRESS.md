# Progress

_Last updated: 2026-11-30 ~22:45 BRT_

> Plan change (team, Mon ~17:30): build Phases 1–3 locally without waiting for deploys or checkpoints. Deploy steps live in [DEPLOY.md](DEPLOY.md); clinical review is batched in [REVIEW.md](REVIEW.md).

## Done
- Phases 0–3 (see git history and README): full app, both presets, agent, passport, FHIR (offline-verified), sandbox, tests.
- **Deployed by the team** at `abdd474` (Mon night), with `ANTHROPIC_API_KEY` set; database recreated with `migrate:fresh --seed`.
- **Phase 4 (in progress, Mon night):**
  - Live AI tested locally (patient / technologist / radiologist): **6/6 PASS**; fixed 2 bugs found (escalation tools blocked; leaked markup in patient answers).
  - Production smoke: 6/7 before the latest deploy; HTTP→HTTPS now handled in `public/.htaccess` (cPanel option unsupported) — verified on local Apache; confirm with `smoke.sh` after `deploy.sh`.
  - E2E now covers both presets: **PASS / PASS** with live Claude.
  - Judge guide panel (P1), `docs/DEMO.md` 2–3 min script, README with architecture, safety design, limitations and real results.
  - Tests: **78 passed** (470 assertions).

## In progress
- Waiting on the team: deploy the latest `main` (`deploy.sh` only — no new migrations), optional `SIIM_API_KEY`, clinical review (REVIEW.md), backup recording.

## Blockers
- None.

## Next
- Wed 08:00 feature freeze → bug fixes only, rehearsal with DEMO.md, C5 review, submit by 14:00 BRT.

## Timeline (BRIEF §16, replanned after a ~4 h late start)

| BRT | CT | Phase | Exit criterion | Status |
|---|---|---|---|---|
| Mon 16:15–19:00 | 13:15–16:00 | **0** Prep files, scaffold, SQLite, demo users + landing, deploy smoke test on HTTPS | Live URL serves landing + login (C2) | done locally (deploy pending, team) |
| Mon 19:00–Tue 01:00 | 16:00–22:00 | **1** Domain model, state machine (both presets), facts/provenance, patient intake, nurse checklist, QR manual code, tech/radiologist screens, escalation→decision loop without AI, audit timeline, authz tests | Hero journey clickable end-to-end without AI, deployed | done locally |
| Tue 08:00–17:00 | 05:00–14:00 | **2** Agent step runner + tools, conversational intake, technical chat, escalation drafting, rules + eGFR, evidence catalog; C3 ~12:00 | Hero case with live AI, deployed | done locally (offline mode + Http::fake; no key) |
| Tue 17:00–23:00 | 14:00–20:00 | **3** SIIM FHIR (timeboxed), camera QR, admin toggles, journey tracker, sandbox case, offline mode, error states, mobile polish | All P0 green on live URL | done locally (deploy pending, team) |
| Wed 08:00–12:00 | 05:00–09:00 | **4** Freeze 08:00: fixes, full tests, README, demo script, backup recording, rehearsal | C5 | — |
| Wed 14:00 | 11:00 | **Submit** (deadline 15:00 BRT / 12:00 CT) | | — |

**Drop order if behind:** P1 → FHIR write → live FHIR (keep honest offline) → admin toggles → camera scan. **Never drop:** authorization, provenance, evidence verification, clinical gate, complete handoff, banner.
