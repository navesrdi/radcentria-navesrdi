# Execution state — "Road to 20/20" sprint

Checkpoint file for resuming work without re-planning. Read this first, then continue from **Next exact step**.

Rules in force: no production deploy, no `demo:reset` on production, no destructive data operations, no force push, no paid AI calls without explicit authorization (tests force empty keys), synthetic data only, never approve clinical content, additive migrations only.

## Baseline
- Start SHA: `68ca952` (production still at `d1bf403`; nothing deployed this sprint).

## Priority plan (brief §36)
| # | Block | Priority | Status |
|---|---|---|---|
| 1 | §3 Urgent alert lifecycle (P0) | P0 | ✅ done |
| 2 | §4 Order interpretation robustness (negation, history, separate sentences, contrast absence) | P0 | ✅ done |
| 3 | §5/§7 Protocol integrity + order ↔ case link (relevant change → stale decision + radiologist review) | P0 | ✅ done |
| 4 | §10 Marie three-level presentation (conversation / grounding / audit) | P1 | ✅ done |
| 5 | §22 Judge experience: scenarios, guide states incl. urgent, role transitions | P1 | ✅ done |
| 6 | §11 CareLoop patient view, §13 My Questions, §16 .ics, §15 facility navigation | P1/P2 | ✅ done (facility editing UI pending) |
| 7 | §26 i18n residuals (Marie steps), §25 a11y re-run, §20 urgent policy in Control Center | P2 | ✅ done |
| 8 | §34 competitiveness report, §35 demo scripts, final report | — | ✅ done |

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

### Block 2 — Order interpretation (P0)
- Verified: the interpreter already left contrast "unknown" when absent, BUT the proposal then chose the contrast base
  (CT-AP-IV) — absence of information effectively became contrast. Fixed: CT with unstated contrast → no base chosen,
  candidates listed, question to the requester. The encephalitis module fired on the raw text (also on "no clinical
  suspicion of" / "previous encephalitis"): now only current/uncertain clauses trigger adaptations. Clause analysis
  (negated / historical / uncertain / current, EN/PT/ES); laterality from current clauses only (historical side noted);
  "Contrast: yes/no" form field; "abdomen" alone ≠ abdomen + pelvis; unlabeled indication → state **inferred**
  (needs confirmation); renal questions split (mass, stone, hematuria, known lesion); mortise view only for a
  documented acute injury. Tests: `OrderIntelligenceTest` (18).
### Block 3 — Protocol integrity and order ↔ case (P0, §5/§7)
- Audit: `protocolGuard` (inside the transaction) already refuses DRAFT/inactive/other-institution/incompatible/
  non-standing protocols; `protocolBlocker` re-checks at progression (a protocol retired after selection blocks).
  Gap found: orders were never linked to cases (`imaging_case_id` unused) → an order change could not affect the case.
- Fix: link order → case (same institution/sandbox; modality/region must match, else refused); a relevant change
  (modality, region, laterality, contrast) of a linked order marks the case decision stale (HOLD where applicable) and
  adds a progression blocker until a radiologist documents the review. Migration `2026_12_05_000200_order_case_review`.
  Also fixed: the case panel labeled any contrast as "IV iodinated" (gadolinium MR orders).

### Block 4 — Marie presentation (§10)
- Level 1 (default): answer, "human review required" chip, next step, contextual buttons that jump to the existing
  case panels (record the assessment, review pending items, go to the decision, see the protocol, see references);
  compact honest origin chip ("Scripted demo · not live AI" / "AI · live"). Level 2 "Why this guidance?": open items
  without internal rule ids, facts, unknowns, sources, limitations. Level 3 "Technical audit" (professionals only):
  origin, model, time, validation, run id, case version, rule ids, tool steps; patients see "About this answer"
  without run ids. While working: one translated status line instead of the tool log. Step labels translated
  ("Evaluated rule set" no longer concatenates the rule id). Patient subtitle "Your AI Imaging Assistant".
- Tests: `scripts/marie-check.mjs` (EN + pt-BR, asserts no model id / run id / rule codes / tool labels by default).

### Block 5 — Judge experience (§22)
- Six focused scenarios on the landing (routine, contrast safety, MRI safety, Protocol Intelligence, urgent handoff,
  AfterSign) for either workflow example; all private sandboxes. Every sandbox journey now starts at "Exam requested":
  a synthetic requisition interpreted and linked to the case. Urgent scenario: submitted case + open patient alert.
  Protocol: sandbox radiologist on a linked MRI order (scenario A). AfterSign: closed case, signed synthetic report,
  drafted items awaiting review. Judge Guide shows an urgent-alert banner that says who acts under the institution's
  policy. Technologist step text updated for the Marie redesign.
- Tests: `JudgeScenariosTest` (5); urgent-check, role-switch-check, E2E, marie-check PASS.

### Block 6 — Patient journey (§11, §13, §15, §16)
- CareLoop: "Exam requested" is the first stage when a requisition is linked (recorded fact).
- My Questions: patient → nursing / technologist / radiologist; duplicates ignored; staff answer with their name
  (separate from Marie); patient marks "clarified"; not a channel for urgent symptoms. Migration
  `2026_12_05_000300_create_patient_questions`.
- Calendar: `.ics` (UTC, 1-day reminder, no clinical details). Facility: institution-configured `settings.facility`,
  synthetic defaults clearly labeled, map link only for a configured non-synthetic address. Admin editing UI: pending.
- Tests: `PatientJourneyExtrasTest` (3); a11y (fixed a 320 px overflow found by the check), ui, responsive, E2E PASS.

## Final validation (isolated server, AI offline)
Pest 261 passed (5,933 assertions); tsc, eslint, build clean; app code prettier-clean; E2E both presets, urgent-check,
role-switch-check, marie-check, lang-check, a11y-check, ui-check, responsive-check, mri-check, qr-check: all PASS.

## Next exact step
Team: deploy (docs/DEPLOY.md §0), production smoke, clinical review (docs/REVIEW.md §I and §J). Then docs/NEXT_SPRINT.md.

## External dependencies / blockers
- Live AI smoke: needs explicit authorization for paid calls (not given in this sprint brief) → mocks only.
- SIIM key expires Dec 2, 2026 18:00 CT.
