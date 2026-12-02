# Progress

_Last updated: 2026-12-02 BRT (single clinical workflow)_

> Plan change (team, Mon ~17:30): build Phases 1–3 locally without waiting for deploys or checkpoints. Deploy steps live in [DEPLOY.md](DEPLOY.md); clinical review is batched in [REVIEW.md](REVIEW.md).

## Done

> Items below are a historical record. Mentions of "both presets" refer to the two workflow examples that existed
> before the 2026-12-02 unification into a single radiologist-led workflow ([DECISIONS.md](DECISIONS.md) D83).

- Phases 0–3 (see git history and README): full app, both presets, agent, passport, FHIR (offline-verified), sandbox, tests.
- **Deployed by the team** at `abdd474` (Mon night), with `ANTHROPIC_API_KEY` set; database recreated with `migrate:fresh --seed`.
- **Phase 4 (in progress, Mon night):**
  - Live AI tested locally (patient / technologist / radiologist): **6/6 PASS**; fixed 2 bugs found (escalation tools blocked; leaked markup in patient answers).
  - Production smoke: **7/7 PASS** after deploying `e3f41e6` (HTTP→HTTPS 301 via `public/.htaccess`; Let's Encrypt certificate valid until 2027-02-27). Infrastructure closed.
  - E2E now covers both presets: **PASS / PASS** with live Claude.
  - Judge guide panel (P1), `docs/DEMO.md` 2–3 min script, README with architecture, safety design, limitations and real results.
  - Tests: **78 passed** (470 assertions).

- **Final implementation sprint (Dec 1)**, tracked in [SPRINT.md](SPRINT.md): Block 1 (no web reset, sandbox isolation), Block 2 (central clinical guard, urgency, labs, concurrency, agent output, FHIR integrity, draft labeling), Block 3 (judge experience, accessibility, worklist priority, WAL), Block 4 (AfterSign Lite), Block 5 (validation, docs). Pest **136/136**; E2E PASS/PASS (offline AI, isolated DB). Deployed with Sprint 4.0.

- **Sprint 4.0 (Dec 1)**, tracked at the top of [SPRINT.md](SPRINT.md): sandbox-private admin toggles and read-only shared admin, scoped audit, passport GET without side effects; Marie (identity, unified chat, response origins and details); English / Português / Español across the platform; Accessibility & Appearance (themes, text size, high contrast, reduce motion) with axe-core checks; care timeline and "What to do now"; guide continues to report + AfterSign; multimodality library structure; controlled live-AI check (7 calls). **Deployed by the team at `6797585`; production smoke 7/7 PASS** (served bundle matches the committed build; pt-BR / es-419 chunks served).

- **Sprint 5.0 (Dec 1)**, tracked at the top of [SPRINT.md](SPRINT.md): per-finding clinical guard, unknown/conflict states, Marie output integrity, pinned policy versions; legacy quarantine, demo session revocation, atomic passport and AI budget, safer deploy/rollback; patient portal redesign with floating Marie and calm urgency; MRI Safety rule set + Navigator; Knowledge Hub sources; i18n/a11y pass (66 checks); AfterSign coherence and PT/ES extraction; About page and verifiable version; **live SIIM FHIR verified**. Pest **216/216**; E2E PASS/PASS. **Pushed; not deployed.**

- **Orchestration round (Dec 1)**: P0 judge Forbidden (root cause found and fixed) and guided Passport handoff; audit R01–R05, R07–R10 fixed (R06/R11 partial); Imaging Order Intelligence + Protocol Intelligence (scenarios A–F) + FHIR ServiceRequest (fixtures, read-only live) + Clinical Readiness; landing 7 stages. Pushed; not deployed. Deferred: CareLoop unified view, My Questions, patient consent UI, facility navigation, .ics, Control Center, Impact Lab.

- **Road to 20/20 (Dec 1)**: urgent alert lifecycle (P0), order interpretation in context + order ↔ case link (P0), Marie three-level answers, six judge scenarios, My Questions / calendar / facility guidance, urgent-resolution policy in the Control Center. Pushed; not deployed.

- **Release candidate (Dec 2)**: audit findings A1–A5, Marie context, guide B1–B3, interpretation in context, deploy/rollback hardening (drill 23/23), patient UX + "Need help now?", live-AI calibration (Marie 23/23, AfterSign 8/8, ≈ US$ 0.80). Pushed; not deployed.

- **Single clinical workflow (Dec 2)**: team decision to drop country-based workflow variants (D83). One clinical model,
  patient-centered, radiologist-led, AI-assisted, at one fictitious institution (RadCentria Medical Center). README and
  demo script rewritten; other docs updated or marked historical (branch `docs-unify`). Marie's protocol recommendation
  on the radiologist workspace (`53ef7d6`).

## In progress
- Code changes for the single workflow (landing, seed, guide, routing) on a parallel branch; test numbers in the README
  are filled in only after a verified run.
- Waiting on the team: clinical review (REVIEW.md, now with §G for translations and Marie), `SIIM_API_KEY` for the live FHIR test, backup recording.

- Judging preparation: **no `demo:reset`**. The production database (visitors' private sandboxes) is preserved;
  each judge gets an isolated sandbox. `demo:reset` is only for a deliberate, team-approved full restore
  ([DEPLOY.md](DEPLOY.md)).

## Last verified run

Code verified at **b982401** (2026-12-02, final competition sprint; engineering verification on synthetic data,
not clinical validation):
- Pest **423 passed** (7,741 assertions) — full suite at 3bec9ba; b982401 changes only CSS/layout (phone header and Marie sheet).
- Browser (isolated server, offline AI): end-to-end journey PASS · scenario acceptance 7/7 · urgent handoff PASS ·
  role switch 19/19 · accessibility 66/66 (automated, not a WCAG certification) · wide screens 67/67 ·
  phone overlays 320/390 px with XL text, dark theme and Escape order 43/43 · responsive 5/5 · protocol recommendation card ALL PASS.
- Live AI (isolated DB): Marie 6/6 targeted cases (median 8.6 s, upper-bound US$ 0.13); protocol recommendation coherent in pt-BR.
- Production smoke 12/12 at b982401.

## Blockers
- None.

## Next
- Wed 08:00 feature freeze → bug fixes only, rehearsal with DEMO.md, C5 review, submit by 14:00 BRT.

## Timeline (BRIEF §16, replanned after a ~4 h late start)

> Historical plan (before the 2026-12-02 unification into a single radiologist-led workflow; D83).

| BRT | CT | Phase | Exit criterion | Status |
|---|---|---|---|---|
| Mon 16:15–19:00 | 13:15–16:00 | **0** Prep files, scaffold, SQLite, demo users + landing, deploy smoke test on HTTPS | Live URL serves landing + login (C2) | done locally (deploy pending, team) |
| Mon 19:00–Tue 01:00 | 16:00–22:00 | **1** Domain model, state machine (both presets), facts/provenance, patient intake, nurse checklist, QR manual code, tech/radiologist screens, escalation→decision loop without AI, audit timeline, authz tests | Hero journey clickable end-to-end without AI, deployed | done locally |
| Tue 08:00–17:00 | 05:00–14:00 | **2** Agent step runner + tools, conversational intake, technical chat, escalation drafting, rules + eGFR, evidence catalog; C3 ~12:00 | Hero case with live AI, deployed | done locally (offline mode + Http::fake; no key) |
| Tue 17:00–23:00 | 14:00–20:00 | **3** SIIM FHIR (timeboxed), camera QR, admin toggles, journey tracker, sandbox case, offline mode, error states, mobile polish | All P0 green on live URL | done locally (deploy pending, team) |
| Wed 08:00–12:00 | 05:00–09:00 | **4** Freeze 08:00: fixes, full tests, README, demo script, backup recording, rehearsal | C5 | — |
| Wed 14:00 | 11:00 | **Submit** (deadline 15:00 BRT / 12:00 CT) | | — |

**Drop order if behind:** P1 → FHIR write → live FHIR (keep honest offline) → admin toggles → camera scan. **Never drop:** authorization, provenance, evidence verification, clinical gate, complete handoff, banner.
