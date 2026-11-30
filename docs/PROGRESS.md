# Progress

_Last updated: 2026-11-30 ~21:45 BRT_

> Plan change (team, Mon ~17:30): build Phases 1–3 locally without waiting for deploys or checkpoints. Deploy steps live in [DEPLOY.md](DEPLOY.md); clinical review is batched in [REVIEW.md](REVIEW.md).

## Done
- **Phase 0**: scaffold, roles/institutions, demo entry, landing, banner, deploy scripts (server install simulated on a clean clone: OK).
- **Phase 1**: domain model (cases, append-only facts with provenance, screening results, escalations, immutable decisions, passports, audit); server-side state machine for both presets plus admin toggles, with optimistic versioning; patient intake (mobile), nurse validation (confirm/correct/supplement, originals preserved), Imaging Passport QR + manual code + camera scan, technologist protocol selection/safety check/escalation, radiologist decision with rationale and sources, stale decision → HOLD, audit timeline, worklists with polling, admin settings/audit/reset, sandbox cases.
- **Phase 2**: deterministic DRAFT rule set + CKD-EPI 2021 eGFR; curated evidence catalog (8 DRAFT cards, URLs checked); agent step runner (official Anthropic PHP SDK, one model call per request, tool allowlist per role, `respond` schema validation, unverified references removed, budget guard, deterministic urgent handoff) with labeled offline mode; conversational patient intake (drafts confirmed by the patient), technical chat, escalation drafting.
- **Phase 3**: SIIM FHIR read/import with Live/Offline badge and labeled fixtures; camera QR; admin toggles; journey tracker; sandbox cases; offline AI mode; error/flash states; README for judges.
- Tests: **72 passed** (Pest) — acceptance A, B, C, D, E, F/L, G, H, I, J, K + eGFR unit tests.
- Browser E2E (`npm run e2e`, headless Chrome): **full hero journey PASS** (sandbox patient → chat + checklist → passport → nurse redeem/validate → technologist escalation drafted by the assistant → radiologist decision → technologist acknowledge/acquire/close).
- UI check (`npm run ui-check`): 12/12 pages render with no console errors.

## In progress
- Nothing blocking. Remaining polish is optional (P1).

## Blockers
- None blocking. Live AI not exercised end to end: there is no `ANTHROPIC_API_KEY` in the local `.env`, so live calls are covered by `Http::fake` tests and the app runs in offline mode.
- No `SIIM_API_KEY` yet (C4) → FHIR will run on labeled offline fixtures.

## Next
- Phase 3 items; then the team deploys (DEPLOY.md) and reviews REVIEW.md.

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
