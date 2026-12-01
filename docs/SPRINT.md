# Final implementation sprint — task tracker

Sprint brief: final implementation sprint for RSNA 2026 (Blocks 1–5). Code freeze: **Wed 2026-12-02 08:00 BRT**.
Rules for this sprint: commit per block, **no push, no deploy**, no live production DB changes, synthetic data only.
Status legend: ✅ done and tested · 🟡 partial · ⏳ not started · ⛔ blocked/deferred.

## Block 1 — Protect the public demonstration

| # | Item | Status | Evidence |
|---|---|---|---|
| 1.1 | Remove web global reset (route, method, button); keep `demo:reset` artisan | ✅ | `routes/web.php`, `AdminController`; test `exposes no web route that resets the demo database` |
| 1.2 | Sandbox-specific identities (patient + nurse + technologist + radiologist) | ✅ | `SandboxController`, `Domain/Demo/Sandbox.php`, migration `2026_12_01_000100_*` |
| 1.2 | Landing shows only fixed identities (+ the visitor's own sandbox team) | ✅ | `LandingController`; test `shows only fixed demo identities…` |
| 1.2 | Server-side isolation: worklist, case view, actions, facts, agent start/step, passport, FHIR import, guide | ✅ | `CaseAccess` sandbox key check; `SandboxIsolationTest` (two visitors, same institution) |
| 1.2 | Identity entry restricted to the owning session (404 otherwise) | ✅ | `DemoEntryController` |
| extra | Demo identities read-only in Settings (no rename/delete) | ✅ | Settings controllers; test |
| gate | Pest + `npm run e2e` both presets | ✅ | Pest 92/92; E2E SP PASS, US PASS (offline AI, isolated DB) |

## Block 2 — Clinical integrity and safety contract

| # | Item | Status | Evidence |
|---|---|---|---|
| 2.1 | Central clinical transition guard (urgent, unresolved exception, protocol compatibility) | ✅ | `Domain/Workflow/ClinicalGuard.php`, `Domain/Protocols/ExamCatalog.php`; `ClinicalIntegrityTest` (3 audit scenarios + resolution) |
| 2.2 | eGFR full precision; lab date required / preserved; entered unit kept; unknowns configurable (never clearance) | ✅ | `Egfr::exact`, `FactService`, `WorkflowPolicy::unknownOutcomes`, Admin page; tests |
| 2.3 | Closed cases immutable; supersession = current fact, same case + key | ✅ | `FactService`, `ImagingCasePolicy`; tests |
| 2.4 | Optimistic concurrency: base version, change review, paused actions; server check | ✅ | `pages/staff/case.tsx`, `actions-panel.tsx`; server stale test (existing) |
| 2.5 | Agent: neutral fallback, deterministic status/blockers, run-retrieved references only, AI vs rules labeling | ✅ | `AgentRunner::finalize`, `agent-panel.tsx`; `AgentIntegrityTest` |
| 2.6 | "I have symptoms now" button; past/current chat detection; quota bypass; staff resolution | ✅ | `UrgencyService`, `patient/case.tsx`, `resolve_urgent_alert`; tests |
| 2.7 | FHIR: no silent substitution; validation; study status; partial birth dates; gender vs sex | ✅ | `FhirImporter`, `pages/staff/fhir.tsx`; `SiimFhirTest` |
| 2.8 | Patient prep content labeled draft | ✅ | `patient/case.tsx`; test |
| gate | Pest + E2E both presets | ✅ | Pest 120/120; E2E SP PASS, US PASS (US now: radiologist explicit decision → technologist acknowledges); ui-check 12/12 |

## Block 3 — Judges' experience

| # | Item | Status | Evidence |
|---|---|---|---|
| 3.1 | US Medical Center (left) / Brazilian Medical Center (right), "-style example" labels, disclaimer | ✅ | `DemoSeeder`, migration `2026_12_01_000300`, `LandingController`, `welcome.tsx`; `JudgeExperienceTest` |
| 3.2 | Radiologist workspace in clinical priority order; no preselected decision; suggested vs reviewed sources | ✅ | `pages/staff/case.tsx`, `actions-panel.tsx`; test (no decision → nothing recorded; evidence ids empty unless ticked) |
| 3.3 | No overflow at 320/390 px; teal contrast ≥ 4.5:1; guide closes on Escape, focus returns | ✅ | `scripts/responsive-check.mjs` 5/5 PASS |
| 3.4 | Worklist priority ordering (urgent > hold > clinician > routine), badges | ✅ | `WorklistController`, `worklist.tsx`; test |
| 3.5 | TS errors in login/reset-password fixed; SQLite WAL enabled (env-overridable) | ✅ | `npx tsc --noEmit` clean; `config/database.php`; test |
| gate | Pest, E2E both presets, tsc, build | ✅ | Pest 125/125; E2E PASS/PASS; tsc 0 errors; eslint clean; build OK; ui-check 12/12; responsive 5/5 |

## Block 4 — AfterSign Lite

| # | Item | Status | Evidence |
|---|---|---|---|
| 4.1 | Report lifecycle (pending / preliminary / final / amended), append-only versions, author + timestamps | ✅ | `ReportVersion`, `AfterSignService::saveReport/amend`; test |
| 4.2 | AI-assisted extraction with exact excerpt, kind, recipient, interval only if stated, AI + human status; manual pathway; rules fallback | ✅ | `RecommendationExtractor`; tests (validation, AI failure → rules, live mocked) |
| 4.3 | Review panel: edit/reject text, confirm recipient + responsibility, approve | ✅ | `aftersign-panel.tsx` |
| 4.4 | Closed loop: approved ≠ communicated ≠ acknowledged ≠ resolved; demo inbox only | ✅ | `AfterSignService`; test (full loop) |
| 4.5 | Patient portal: report status, released report, approved next steps, acknowledgment | ✅ | `AfterSignPresenter::forPatient`, `patient/case.tsx`; tests |
| 4.6 | Amendments: originals kept, diff, unsent items superseded, communicated items flagged, re-extraction | ✅ | test |
| 4.7 | Dashboard: reports to sign, awaiting approval, ready to send, awaiting ack, follow-up, overdue, amendment flags, demo inbox | ✅ | `pages/staff/aftersign.tsx`; ui-check |
| 4.8 | Demo: seeded `aftersign_example` per institution + sandbox flow in E2E (report → approve → send → physician + patient ack) | ✅ | `ScenarioFactory::seedAfterSignExample`; E2E SP |
| 4.9 | Feature flag `AFTERSIGN_ENABLED` | ✅ | test |
| gate | Pest + E2E both presets | ✅ | Pest 136/136; E2E PASS/PASS (SP now includes AfterSign); tsc/eslint clean; ui-check 13/13; responsive 5/5 |

Not verified: a live (paid) Claude call for report extraction — covered only with `Http::fake`. Offline rules path verified end to end.

## Block 5 — Final readiness

⏳

## How tests are run in this sprint

- Pest: `./vendor/bin/pest` (in-memory SQLite, `RefreshDatabase`; Claude and SIIM mocked with `Http::fake`).
- E2E: isolated DB and offline AI (no paid calls, no shared data):
  ```
  export DB_DATABASE="$(pwd)/database/e2e.sqlite" ANTHROPIC_API_KEY= SIIM_API_KEY= DEMO_MODE=true CACHE_STORE=array
  touch database/e2e.sqlite && php artisan migrate:fresh --seed --force
  php artisan serve --port=8765 &
  node scripts/e2e-hero.mjs http://127.0.0.1:8765 ui-check-output/e2e both
  ```
