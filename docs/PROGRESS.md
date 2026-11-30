# Progress

_Last updated: 2026-11-30 (BRT)_

## Done
- §20.1 prep: `CLAUDE.md` (+ SIIM AGENTS.md appendix), `docs/ENVIRONMENT.md`, `docs/DECISIONS.md`, `docs/PROGRESS.md`, `.gitignore`, `.env.example`

## In progress
- Phase 0: scaffold Laravel + React starter kit, SQLite, demo landing, deploy scripts

## Blockers
- None

## Next
- C2 (~Mon 19:00 BRT): team runs the first-deploy command and pastes API keys into the server `.env`

## Timeline (BRIEF §16, replanned after a ~4 h late start)

| BRT | CT | Phase | Exit criterion | Status |
|---|---|---|---|---|
| Mon 16:15–19:00 | 13:15–16:00 | **0** Prep files, scaffold, SQLite, demo users + landing, deploy smoke test on HTTPS | Live URL serves landing + login (C2) | in progress |
| Mon 19:00–Tue 01:00 | 16:00–22:00 | **1** Domain model, state machine (both presets), facts/provenance, patient intake, nurse checklist, QR manual code, tech/radiologist screens, escalation→decision loop without AI, audit timeline, authz tests | Hero journey clickable end-to-end without AI, deployed | — |
| Tue 08:00–17:00 | 05:00–14:00 | **2** Agent step runner + tools, conversational intake, technical chat, escalation drafting, rules + eGFR, evidence catalog; C3 ~12:00 | Hero case with live AI, deployed | — |
| Tue 17:00–23:00 | 14:00–20:00 | **3** SIIM FHIR (timeboxed), camera QR, admin toggles, journey tracker, sandbox case, offline mode, error states, mobile polish | All P0 green on live URL | — |
| Wed 08:00–12:00 | 05:00–09:00 | **4** Freeze 08:00: fixes, full tests, README, demo script, backup recording, rehearsal | C5 | — |
| Wed 14:00 | 11:00 | **Submit** (deadline 15:00 BRT / 12:00 CT) | | — |

**Drop order if behind:** P1 → FHIR write → live FHIR (keep honest offline) → admin toggles → camera scan. **Never drop:** authorization, provenance, evidence verification, clinical gate, complete handoff, banner.
