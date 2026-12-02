# Execution state — "Road to 20/20" sprint

Checkpoint file for resuming work without re-planning. Read this first, then continue from **Next exact step**.

Rules in force: no production deploy, no `demo:reset` on production, no destructive data operations, no force push, no paid AI calls without explicit authorization (tests force empty keys), synthetic data only, never approve clinical content, additive migrations only.

## Baseline
- Start SHA: `68ca952` (production still at `d1bf403`; nothing deployed this sprint).

## Priority plan (brief §36)
| # | Block | Priority | Status |
|---|---|---|---|
| 1 | §3 Urgent alert lifecycle (P0) | P0 | ✅ done |
| 2 | §4 Order interpretation robustness (negation, history, separate sentences, contrast absence) | P0 | ⏳ next |
| 3 | §5 Protocol confirmation integrity (central guard re-check, order changes, versions) | P0 | pending |
| 4 | §10 Marie three-level presentation (conversation / grounding / audit) | P1 | pending |
| 5 | §22 Judge experience: scenarios, guide states incl. urgent, role transitions | P1 | pending |
| 6 | §11 CareLoop patient view, §13 My Questions, §16 .ics, §15 facility navigation | P1/P2 | pending |
| 7 | §26 i18n residuals (Marie steps, risk factors), §25 a11y re-run | P2 | pending |
| 8 | §34 competitiveness report, §35 demo scripts, final report | — | pending |

## Done
### Block 1 — Urgent alert lifecycle (P0)
- **Root cause (verified, not assumed):** the backend allowed resolution (Pest repro passed in both presets), but the
  nurse UI offered a single red, disabled-looking "Resolve urgent alert" textarea buried in the actions panel, plus a
  misleading "Confirm" button on the patient-reported "Urgent symptoms: Yes" fact; there was no acknowledge /
  assessment / physician-referral step, and the physician-first example had no way to require physician resolution.
- **Fix:** additive migration `2026_12_05_000100_urgent_alert_lifecycle` (`stage`, `resolver_role`,
  `urgent_alert_events`). `status` keeps OPEN/RESOLVED so every existing guard is unchanged. Steps acknowledge →
  assessment (in-person assessment + action taken) → physician review request → resolution (needs an assessment; role
  from institution policy `urgent_resolution`: standing example nurse or radiologist, physician-first example
  radiologist only; legacy pinned cases keep nurse resolution). Each step is versioned, audited, an append-only event.
  Urgent panel at the top of the staff case; worklist task "Handle the urgent alert" / "Physician review requested";
  the urgent fact can no longer be edited directly (server-enforced); patient sees "a member of your care team has seen
  your alert". Also fixed: patient flash showed the alert time in UTC.
- Tests: `tests/Feature/Workflow/UrgentLifecycleTest.php` (6), `scripts/urgent-check.mjs` (browser, both presets: PASS).

## Next exact step
Block 2: audit `app/Domain/Orders/OrderInterpreter.php` against brief §4 examples ("CT abdomen and pelvis. Indication:
generalized abdominal pain." must leave contrast unknown; "No history of contrast reaction" is not "without contrast";
"Previous encephalitis" / "No clinical suspicion of encephalitis" must not trigger the mesial-temporal module; "History
of left ankle fracture, current right ankle trauma" → right, with the history noted).

## External dependencies / blockers
- Live AI smoke: needs explicit authorization for paid calls (not given in this sprint brief) → mocks only.
- SIIM key expires Dec 2, 2026 18:00 CT.
