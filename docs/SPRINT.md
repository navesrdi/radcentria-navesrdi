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
| 2.1 | Central clinical transition guard | ⏳ | |
| 2.2 | eGFR precision, lab date/unit, unknowns policy | ⏳ | |
| 2.3 | Fact integrity (closed cases, supersession) | ⏳ | |
| 2.4 | Optimistic concurrency (client + server) | ⏳ | |
| 2.5 | Agent output integrity | ⏳ | |
| 2.6 | "I have symptoms now" button | ⏳ | |
| 2.7 | FHIR import integrity | ⏳ | |
| 2.8 | Patient evidence labeling | ⏳ | |

## Block 3 — Judges' experience

| # | Item | Status | Evidence |
|---|---|---|---|
| 3.1 | US Medical Center (left) / Brazilian Medical Center (right) | ⏳ | |
| 3.2 | Radiologist workspace order | ⏳ | |
| 3.3 | Landing overflow / contrast / Escape | ⏳ | |
| 3.4 | Worklist priority ordering | ⏳ | |
| 3.5 | TS errors, SQLite WAL | ⏳ | |

## Block 4 — AfterSign Lite

⏳ Starts only after Blocks 1–3 are stable.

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
