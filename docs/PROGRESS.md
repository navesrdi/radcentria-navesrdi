# Progress

_Last updated: 2026-11-30 ~17:25 BRT_

## Done
- §20.1 prep: `CLAUDE.md` (+ SIIM AGENTS.md appendix, verbatim), `docs/ENVIRONMENT.md`, `docs/DECISIONS.md`, `.gitignore`, `.env.example`, `.gitattributes` (LF)
- Scaffold: Laravel 12.74 React starter kit + Pest; built assets committed
- Institutions (2 presets) + roles on users; synthetic demo seed (10 users); `demo:reset` command
- One-click demo entry (real session; DEMO_MODE + is_demo only); public registration removed; `role:` middleware
- Landing page (product statement, role cards by institution/preset), persistent disclaimer banner on every layout, brand palette + original logo, role-aware home placeholder
- `scripts/server-setup.sh`, `scripts/deploy.sh`, `scripts/smoke.sh`
- Tests: **31 passed** (Pest, local, 2026-11-30)
- Simulated server install on a clean clone with a sandboxed HOME: composer.phar installed with checksum check, production `.env`, migrate + seed, optimize — OK. `deploy.sh` OK. `smoke.sh` against it: 5/5 PASS (HTTP only; HTTPS checks need the live server)

## In progress
- **C2: waiting for the team** to run the first deploy on the server and paste the Anthropic key

## Blockers
- Live HTTPS smoke test needs C2 (and the AutoSSL certificate)

## Next (Phase 1, starts now in parallel)
- Domain model: imaging_cases, case_facts (append-only, provenance), state machine per preset with version checks, audit events
- Patient intake form, nurse checklist, QR manual code, technologist/radiologist screens, escalation → decision loop without AI, authorization tests

## Timeline (BRIEF §16, replanned after a ~4 h late start)

| BRT | CT | Phase | Exit criterion | Status |
|---|---|---|---|---|
| Mon 16:15–19:00 | 13:15–16:00 | **0** Prep files, scaffold, SQLite, demo users + landing, deploy smoke test on HTTPS | Live URL serves landing + login (C2) | code done; awaiting C2 deploy |
| Mon 19:00–Tue 01:00 | 16:00–22:00 | **1** Domain model, state machine (both presets), facts/provenance, patient intake, nurse checklist, QR manual code, tech/radiologist screens, escalation→decision loop without AI, audit timeline, authz tests | Hero journey clickable end-to-end without AI, deployed | — |
| Tue 08:00–17:00 | 05:00–14:00 | **2** Agent step runner + tools, conversational intake, technical chat, escalation drafting, rules + eGFR, evidence catalog; C3 ~12:00 | Hero case with live AI, deployed | — |
| Tue 17:00–23:00 | 14:00–20:00 | **3** SIIM FHIR (timeboxed), camera QR, admin toggles, journey tracker, sandbox case, offline mode, error states, mobile polish | All P0 green on live URL | — |
| Wed 08:00–12:00 | 05:00–09:00 | **4** Freeze 08:00: fixes, full tests, README, demo script, backup recording, rehearsal | C5 | — |
| Wed 14:00 | 11:00 | **Submit** (deadline 15:00 BRT / 12:00 CT) | | — |

**Drop order if behind:** P1 → FHIR write → live FHIR (keep honest offline) → admin toggles → camera scan. **Never drop:** authorization, provenance, evidence verification, clinical gate, complete handoff, banner.
