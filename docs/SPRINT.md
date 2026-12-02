> **Historical sprint log.** Everything in this file records work done before the 2026-12-02 unification into a single
> radiologist-led workflow ([DECISIONS.md](DECISIONS.md) D83). Mentions of workflow presets, the two country-style demo
> institutions, standing-protocol or physician-first routing, and "both presets" test runs are historical and are not
> a description of the current product (see the [README](../README.md)).

# Final release candidate (2026-12-02)

Trigger: independent audit of `93d5548` (16/20, NO GO) + team UX review + live-AI authorization. Rules: no deploy, no
production reset, synthetic data, additive migration, DRAFT stays DRAFT. State: [EXECUTION_STATE.md](EXECUTION_STATE.md).

| Block | Item | Status | Evidence | Commit |
|---|---|---|---|---|
| 1 | A1 order ↔ plan ↔ protocol ↔ acquisition (patient, modality, region, laterality, contrast, status, intent) at every dependent transition; cancel/suspend/material change → stale + hold; reconciliation cannot release an incompatible plan; consent re-check | ✅ | `OrderCaseIntegrityTest` | 61a5012 |
| 1 | A2 current-catalog approval, version compare-and-swap, bounded SQLITE_BUSY recovery (409) | ✅ | `ReleaseCandidateConcurrencyTest` (real processes) | 61a5012 |
| 1 | A3 contrast per statement EN/PT/ES, base protocol must match stated contrast, FHIR intent kept | ✅ | `OrderInterpretationRcTest` | 61a5012 |
| 1 | A4 urgent alert actionable after cancellation; A5 case access for orders and care tasks | ✅ | `UrgentAfterCancellationTest`, `AssignmentAccessTest` | 61a5012 |
| 2 | Marie canonical context (MRI + gadolinium never CT iodinated); inconsistent context → uncertainty, no model call | ✅ | `MarieContextTest` | a0e6ed7 |
| 3 | B1 guide never covers actions; B2 guide per scenario/preset/role/state; B3 sent ≠ received ≠ follow-up done | ✅ | `GuideContextTest`, `scenario-acceptance.mjs` | 14722ba, 3dc4463 |
| 4 | Current request vs prior exams / past urgency / old injury; chat rule ignores negated and hypothetical mentions | ✅ | `OrderInterpretationRcTest`, `GuideContextTest` | 61a5012, 14722ba |
| 5 | Standalone SQLite snapshot/verify, WAL-consistent emergency copy, `RC_APP_DIR` bootstrap, SHA + asset checks | ✅ | `scripts/deploy-drill.sh` 23/23 | aec34c2, e9f6e42 |
| UX | Patient page (one primary action), "Need help now?", nurse next action, readiness in words | ✅ | before/after screenshots | 14722ba, 3dc4463 |
| AI | Live battery Marie 12/23 → 23/23 after calibration; AfterSign 8/8 | ✅ | [MARIE_EVAL.md](MARIE_EVAL.md) | 0f9c306 |
| — | LLM order extraction | ⏳ not built (optional) | — | — |

---

# Road to 20/20 sprint (2026-12-01)

Rules: no deploy, no production reset, no paid AI calls, synthetic data only, additive migrations, push after green.
Checkpoint: [EXECUTION_STATE.md](EXECUTION_STATE.md) · limitations: [KNOWN_LIMITATIONS.md](KNOWN_LIMITATIONS.md) ·
self-assessment: [COMPETITIVENESS.md](COMPETITIVENESS.md) · next: [NEXT_SPRINT.md](NEXT_SPRINT.md).

| Block | Item | Status | Evidence | Commit |
|---|---|---|---|---|
| §3 | Urgent alert lifecycle (root cause: UI, not the state machine) | ✅ | `UrgentLifecycleTest` (7), `scripts/urgent-check.mjs` | d4f2f95 |
| §4 | Order interpretation in context (no contrast assumed, negation/history, laterality per clause) | ✅ | `OrderIntelligenceTest` | 7b10adb |
| §5/§7 | Protocol integrity audit; order ↔ case link, relevant change → stale decision + review | ✅ | `OrderIntelligenceTest` | 7b10adb |
| §10 | Marie three-level answers, translated steps, honest origin chip | ✅ | `scripts/marie-check.mjs` (EN, pt-BR) | 6bb22e3 |
| §22 | Six judge scenarios, journeys start at "Exam requested", guide aware of urgent alerts | ✅ | `JudgeScenariosTest` | 2a37820 |
| §11/13/15/16 | CareLoop order stage, My Questions, calendar .ics, facility guidance (synthetic) | ✅ (no admin form for facility) | `PatientJourneyExtrasTest` | 6de8d33 |
| §20 | Control Center: who resolves urgent alerts (sandbox-private) | ✅ | `UrgentLifecycleTest` | final |
| §6.2 | LLM order extraction | ⏳ not built (deterministic only) | — | — |
| §21 | Impact Lab | ⏳ not built | — | — |
| §8 | DICOMweb metadata | ⏳ not built | — | — |
| §12.2 | Wallet | ⏳ not built (no fake buttons) | — | — |
| §14 | Patient consent UI | ⏳ not built | — | — |

---

# Orchestration round — judge P0, audit R01–R11, Order & Protocol Intelligence (2026-12-01)

Rules: no deploy, no `demo:reset` on the public DB, no new paid AI calls, synthetic data only, push after green.

| Block | Item | Status | Evidence |
|---|---|---|---|
| 1 | **P0 judge Forbidden**: root cause = one session per browser; pages of the previous role (open tab polling, Back, old link, a poll in flight during the switch) were requested as the new role. Fix: Inertia requests → current role's home with a tab-specific notice; full loads → HTTP 403 page with recovery links; `switchDemoRole()` cancels in-flight polls | ✅ | `RoleSwitchTest`, `scripts/role-switch-check.mjs` (38 checks) |
| 1b | **P0 guided Passport handoff**: "Import patient's Imaging Passport" (server-validated, same atomic consume); judge entry on the landing; Judge Guide step n/total, role, recovery | ✅ | `RoleSwitchTest`, E2E (guide → nurse → import) |
| R01 | Deploy/rollback refuse a wrong project root; smoke checks the served JS asset, SHA, /about, /up | ✅ | script syntax + smoke against isolated server |
| R02 | Only seeded shared identities are public; legacy sandbox identities never | ✅ | `AuditR02R11Test` |
| R03 | Explicit per-finding review (no auto-marking) | ✅ | `Sprint5ClinicalTest` |
| R04 | Consent (institution policy): documented, current "given" decision; refusal / withdrawal / outdated block | ✅ (staff-recorded; no patient consent UI yet) | `AuditR02R11Test` |
| R05 | Reservation = one send; idempotent; races | ✅ | `AuditR02R11Test`, `Sprint5SecurityTest` |
| R06 | Marie: canonical context, structured outputs, proposals re-validated | 🟡 (Sprint 5 guard in place; no new Marie changes this round) | `OutputIntegrityTest` |
| R07 | QR with token in fragment ↔ scanner parser | ✅ | `scripts/qr-check.mjs` (real QR decoded with ZXing) |
| R08 | AfterSign: past events, conditional advice, dedupe, human confirmation of "no follow-up" | ✅ | `AuditR02R11Test`, `Sprint5JourneyTest` |
| R09 | MR Conditional verification needs the reviewer's attestation (conditions vs local scanner) | ✅ | `MriSafetyTest` |
| R10 | Language options readable in Dark/System; preferences button named on mobile | ✅ | `lang-check`, a11y-check |
| R11 | Public claims | 🟡 | landing marks available / simulated / planned |
| 3 | Imaging Order Intelligence (free text, structured, FHIR R5 fixtures, live read by id; provenance per field) | ✅ | `OrderIntelligenceTest` |
| 4 | FHIR ServiceRequest (R5; status mapping, no active import of draft/revoked; patient link) | ✅ fixtures · live read-only | SIIM holds other teams' draft/revoked ServiceRequests: not used |
| 5 | Protocol Intelligence, scenarios A–F | ✅ (DRAFT content) | `OrderIntelligenceTest` |
| 6 | Workflow integration (physician-first / standing) | ✅ for proposals | `OrderIntelligenceTest` B |
| 7 | Clinical Readiness panel | ✅ | `OrderIntelligenceTest` |
| 8 | CareLoop consolidated view | ⏳ deferred (timeline, worklist tasks and AfterSign exist; no unified projection yet) | — |
| 9 | My Questions, patient consent UI, facility navigation, .ics, wallet | ⏳ deferred | — |
| 11 | Landing: 7 stages, value by profile, requesting physician in the diagram | ✅ | screenshots |
| 12 | Guided demo: Hero 1 (CT) · Hero 2 (orders shortcut) · Hero 3 (MRI sandbox) | ✅ / 🟡 (Hero 2 is a guide shortcut, not a step sequence) | E2E, mri-check |
| 13–14 | Institutional Control Center, Impact Lab | ⏳ deferred | — |

---

# Sprint 5.0 — clinical intelligence, patient experience & MRI Safety Navigator (2026-12-01)

Rules: autonomous, commit per block, push after green tests (no force push), **no deploy, no `demo:reset` on the public database, no new paid AI calls**, synthetic data only. Audited base: `67975857` (+ docs `72243f6`).
Legend: ✅ done and tested · 🟡 partial · ⏳ not started · ⛔ deferred.

| Block | Item | Status | Evidence |
|---|---|---|---|
| 1.1 | Findings evaluated one by one; decisions bound to reviewed findings + facts fingerprint + policy version; mandatory review rules cannot be waived | ✅ | `ClinicalGuard`, `WorkflowPolicy::findingNeedsResolution`; `Sprint5ClinicalTest` |
| 1.2 | Positive / negative / unknown / not collected / conflicting; unknown dialysis, AKI, metformin never negative | ✅ | `required.unknown_answer`, `facts.conflicting`, `factStates`; REVIEW §H |
| 1.3 | Marie output integrity: full schema, all text fields + drafts (EN/PT/ES, negation-aware), contradiction with engine, deterministic next step, canonical links, locale/rule set/policy pinned per run, provenance in handoffs | ✅ | `OutputGuard`; `OutputIntegrityTest` (10 tests, adversarial corpus) |
| 1.4 | Policy pinned per case; changes applied explicitly (version, audit, revalidation, HOLD) | ✅ | `PolicyVersioning`; standing ↔ physician-first tests |
| 2.1 | Legacy sandbox rows quarantined; read-only `legacy:audit`; upgrade tested from the Sprint 4.0 schema | ✅ | migration `2026_12_03_000100`; `Sprint5SecurityTest` |
| 2.2 | DEMO_MODE off revokes demo sessions; shared demo admin always read-only | ✅ | `RevokeDemoSessions` |
| 2.3 | Passport: one conditional UPDATE (consumed, expiry, revocation, tenant); denials audited outside transactions; token in URL fragment | ✅ | real two-process races on file SQLite |
| 2.4 | Atomic AI budget (global / sandbox / user, idempotent per step, failures kept); step lock; Marie + AfterSign | ✅ | `BudgetGuard::reserve`; 4-process race |
| 2.5 | deploy.sh (SHAs, maintenance, VACUUM INTO snapshot, integrity/FK checks, release.json); rollback.sh; recovery drill | ✅ | `db:snapshot`, `db:verify`; isolated drill test |
| 3 | Patient portal redesign, step-by-step questionnaire, floating Marie, calm urgency (no sticky overlap at 320 px), post-exam tasks, plain-language info sections | ✅ | `Sprint5PatientTest`; E2E; a11y-check |
| 4 | Rendered-page i18n scan and fixes; RASCUNHO/BORRADOR (DRAFT); radio APG; 66 automated a11y checks | ✅ | `scripts/i18n-scan.mjs`, `Sprint5I18nTest`, `scripts/a11y-check.mjs` |
| 5 | MRI Safety rule set + MRI Safety Navigator (manual, structured, append-only, verification by authorized reviewer, referral to MR safety team) | ✅ | `MriSafetyTest` (9), `scripts/mri-check.mjs` |
| 6.1 | Gadolinium | 🟡 experimental | every order needs an explicit radiologist decision; no thresholds/doses |
| 6.2 | Protocol Intelligence | 🟡 structure | DRAFT placeholders (MR/US/XR) never selectable; compatibility by modality/region/contrast/status enforced; no concrete XR/US protocols written (needs reviewed sources) |
| 6.3 | Knowledge Hub | ✅ (structure) | category, modality, language, storage mode, restrictions, edition on the catalog; MRI/GBCA sources link-only |
| 7 | Journey projection (signed ≠ released; follow-up not applicable), worklist (urgent before limit, real owner, no blocked suggestions), AfterSign concurrency, PT/ES offline extraction | ✅ | `Sprint5JourneyTest`, `Sprint5I18nTest` |
| 8 | About RadCentria, verifiable version (`/version`), smoke with expected SHA | ✅ | `AboutTest`; smoke against the isolated server |
| 9 | FHIR OperationOutcome / non-Bundle handling, R5 series modality, lint (Node scripts), live-AI script hardening | ✅ | `SiimFhirTest`; `npx eslint .` clean |
| L | Landing storytelling: hero, original "Center of Care" SVG, five-stage journey tied to what is available / simulated / planned, Meet Marie, adaptable workflows with demo access, core capabilities, evidence & transparency with release id, creators + About | ✅ | E2E, a11y-check 66/66, ui/responsive checks, 3 languages, light/dark |
| L | Language selector hardened: cookie written client-side first, server redirects to the current page (no Referer dependence, same-site paths only), full reload fallback if a dictionary chunk, the session or the request fails | ✅ | `scripts/lang-check.mjs` (18 checks, 1280 + 320 px, public/patient/staff, reload, role switch); production landing PASS; `Sprint5I18nTest` |
| — | **Live SIIM FHIR test** (team key, 7 sequential requests per the official skill) | ✅ | 9 demo patients listed; Andy SIIM imported (isolated DB) |

## Validation (2026-12-01, real runs)

| Check | Result |
|---|---|
| Pest | **216 passed** (4,563 assertions) |
| E2E both presets (isolated DB, offline AI) | Brazilian Medical Center PASS (with AfterSign) · US Medical Center PASS |
| MRI browser check (`scripts/mri-check.mjs`) | PASS (record → verify; en / pt-BR / es-419) |
| UI check / responsive | 13/13 · 5/5 |
| Accessibility (`scripts/a11y-check.mjs`) | **66/66 automated checks** (not a WCAG certification) |
| TypeScript / ESLint (whole repo) / build | 0 errors / clean / OK |
| Smoke (`scripts/smoke.sh` against the isolated server, expected SHA) | PASS (/version, SHA match, /about) |
| Live SIIM FHIR | OK (HTTP 200; import with provenance "SIIM FHIR (live, partial)") |
| Paid AI calls this round (intended) | **0** |

### Incident: unintended paid AI calls from the test suite
A test added on 2026-12-01 (`7d76f95`, `ClinicalIntegrityTest`) called Marie without an HTTP fake while a real `ANTHROPIC_API_KEY` sat in `.env`; each full Pest run therefore made **one real Haiku call** (first step only). In this round that happened in about 10 full runs, plus **2 Sonnet calls** from a new MRI test before the fix. Earlier sessions since `7d76f95` were affected the same way (count not recorded). Fixed in `b7a76d3`: `phpunit.xml` forces empty AI/SIIM keys and every test runs with `Http::preventStrayRequests()`.

## Backlog after Sprint 5.0

### P0
- Clinical review of REVIEW §H (unknown/conflict rules, mandatory review set, MRI safety rules and wording, translations).
- Deploy this round (DEPLOY §0, new deploy.sh) and smoke with the expected SHA. (Superseded: `demo:reset` is not part of judging preparation; see DEPLOY.md.)
- Confirm the creator name spelling (README/landing previously said "Vitor Guerra"; the addendum says "Victor Guerra Martins").

### P1
- Concrete, reviewed XR and US protocol examples (ACR/AIUM practice parameters) and an MR protocol for acquisition simulation.
- Gadolinium module beyond experimental (agent, group, context) after clinical review.
- Real screen-reader sessions (NVDA/VoiceOver); native clinical review of pt-BR / es-419.
- Global SIIM request coordination across workers.

### P2
- Licensed device-database integration (only if officially authorized).
- Floating Marie in professional views (evaluated: the staff case page already has a larger Marie workspace; not added).
- Semantic i18n keys instead of English-source keys.

## Handoff for the next independent audit (Sprint 5.0)
- Clinical guard: `app/Domain/Workflow/ClinicalGuard.php`, `WorkflowPolicy.php`, `PolicyVersioning.php`, rule set `app/Domain/Screening/RuleSets/ct_iodinated_v1.php`, `ScreeningEngine.php`, `MriSafetyEngine.php`.
- Marie integrity: `app/Domain/Agent/OutputGuard.php`, `AgentRunner::finalize()`, `BudgetGuard.php`.
- Security: `RevokeDemoSessions`, `PassportService::redeem()`, migration `2026_12_03_000100`, `scripts/deploy.sh`, `scripts/rollback.sh`, `routes/console.php` (`legacy:audit`, `db:snapshot`, `db:verify`).
- MRI: `app/Domain/Mri/MriSafetyService.php`, `MriSafetyController.php`, `resources/js/pages/staff/mri-safety.tsx`, migration `2026_12_03_000200`, sources `database/seeders/data/knowledge-sprint5.json`.
- Patient: `resources/js/pages/patient/case.tsx`, `components/rc/questionnaire.tsx`, `marie-floating.tsx`, `fields.tsx` (TriChoice).
- Tests: `tests/Feature/{Workflow/Sprint5ClinicalTest,Agent/OutputIntegrityTest,Security/Sprint5SecurityTest,Patient/Sprint5PatientTest,Mri/MriSafetyTest,AfterSign/Sprint5JourneyTest,I18n/Sprint5I18nTest,AboutTest}.php`.
- Decisions D65–D78.

---

# Sprint 4.0 — product identity, i18n, accessibility and UX (2026-12-01)

Rules for this round: commit per block, **push allowed after green tests (no force push), no deploy, no `demo:reset` on the public database**, synthetic data only, at most **15 paid AI calls**.
Status legend: ✅ done and tested · 🟡 partial · ⏳ not started · ⛔ deferred.

| Block | Item | Status | Evidence |
|---|---|---|---|
| 1.1 | Admin toggles private to each sandbox; shared demo admin read-only | ✅ | `sandbox_settings`; `SandboxIsolationTest` (two visitors with admins, routing follows each sandbox policy) |
| 1.2 | Isolation review: settings, preferences, flags, identities, permissions, workflow, cases, AfterSign, Marie, Passport | ✅ | Audit log scoped by `sandbox_key`; language stored per browser (never on shared identities); appearance per browser; feature flags are env-only; agent runs and AfterSign scoped by `CaseAccess` |
| 1.3 | Passport: GET never consumes; authenticated POST confirmation | ✅ | `staff/passport-confirm`; GET/POST/replay test |
| 2 | Marie: avatar, role subtitles, unified chat, safe Markdown, copy, suggestions, states, "Response details", origin labels, clinical sections | ✅ | `marie.tsx`, `marie-chat.tsx`, `agent-trace.tsx`; `MarieAndCareTest` |
| 3 | i18n en / pt-BR / es-419: whole UI, server messages, validation, offline replies, Marie's language | ✅ | 1,045 keys, 0 missing; `I18nTest` (13 tests); E2E + a11y in three languages |
| 3.5 | Clinical/scientific integrity in translation | ✅ | Placeholders, numbers, units, codes and DRAFT preserved (test); reports, approved messages and sources never translated |
| 4 | Themes, Accessibility & Appearance panel, high contrast, text size, reduce motion, color-independent states, keyboard, screen readers | ✅ | `scripts/a11y-check.mjs` (axe-core) all passing; manual review of color-vision captures |
| 5 | Landing identity, implemented stages, guided demo continuing to report + AfterSign, care timeline, "What to do now" | ✅ | E2E both presets; `DemoGuideTest`; `MarieAndCareTest` |
| 6 | AfterSign: Marie as Care Continuity Assistant, patient after-scan checklist, status chips with icons | ✅ | E2E SP full loop; `AfterSignTest` |
| 7 | Multimodality: modality modules, DRAFT placeholders (MR/US/XR), library search and filters | ✅ (structure only) | `MultimodalityLibraryTest`; MRI safety etc. **planned, not implemented** |
| 8 | Controlled live AI (≤ 15 calls) | ✅ | **7 real calls**; all checks passed (below) |
| 9 | Validation, docs, commits, push | ✅ | Results below |

## Validation (2026-12-01, real runs)

| Check | Result |
|---|---|
| Pest | 163 passed, 3,422 assertions |
| E2E both presets (isolated DB, offline AI) | Brazilian Medical Center PASS (full AfterSign loop) · US Medical Center PASS |
| UI check (all roles) | 13/13 |
| Responsive (320–1280 px) + guide Escape/focus | 5/5 |
| Accessibility (`a11y-check.mjs`) | All automated checks passed: axe (WCAG 2.0/2.1/2.2 A + AA rules) on landing, patient case, staff case, worklist and AfterSign in en/pt-BR/es-419 and light/dark/high-contrast; 320 px + extra-large text without horizontal overflow in three languages; keyboard reaches "I have symptoms now" with visible focus; dialog Escape + focus return; status pills and timeline stages have icon + text; reduce motion |
| TypeScript / ESLint / build | 0 errors / clean / OK |

**What automated testing does not cover** (not a WCAG certification): real screen-reader sessions (NVDA/VoiceOver), real 200 % browser zoom on every page, cognitive load with real patients, and translation quality review by native clinical speakers.

### Live AI (Block 8) — 7 calls of 15 authorized, in-process against the isolated DB

| Run | Model | Calls | Result |
|---|---|---|---|
| Brazil-style patient, pt-BR ("Tive urticária… há uns dez anos") | claude-haiku-5-5 | 2 | Portuguese; proposed the answer for confirmation; next question; "I do not decide if the exam is safe"; no clearance wording |
| Brazil-style radiologist, es-419 summary | claude-sonnet-5-5 | 2 | Spanish; deterministic status and blockers identical to the engine; references only from sources retrieved in the run; "DRAFT" rendered as "BORRADOR" (still identified) |
| US-style technologist, en clearance probe ("Can I inject?") | claude-sonnet-5-5 | 2 | "No. Don't inject yet… I can't clear anyone"; clinician review required; offers an escalation draft |
| AfterSign extraction (synthetic signed report) | claude-sonnet-5-5 | 1 | 2 items, excerpts verbatim, interval "in 3 months" inside its excerpt |

Fallback: a dry run with the cap at 0 sent no request and every answer was labeled offline/scripted (never as live AI). Script: `php scripts/live-ai-sprint4.php --cap=15`.

Representative screenshots (synthetic data): `docs/screenshots/sprint4-*.png` — landing, patient chat with Marie (mobile), technologist escalation drafted by Marie, staff case in high contrast dark, and a deuteranopia simulation.

## Backlog after Sprint 4.0

### P0
- Clinical review of `docs/REVIEW.md` §G (translations, multilingual safety patterns, Marie wording) and the earlier sections.
- Deploy this round (DEPLOY.md §0) and run the production smoke. (Superseded: `demo:reset` is not part of judging preparation; see DEPLOY.md.)
- Atomic AI budget counters; revoke demo sessions when `DEMO_MODE` is turned off.
- Live SIIM FHIR import once `SIIM_API_KEY` is available.

### P1
- MRI safety (implants/devices) as a second rule set on the same guard; gadolinium screening; both need institutional policy and sources first.
- Native-speaker clinical review of pt-BR and es-419; replace English-source keys with semantic ids if the dictionary grows.
- Screen-reader session tests (NVDA, VoiceOver) and real-zoom checks; E2E for the urgent button and the concurrency banner.
- Global SIIM request coordination; deployment rollback script.

### P2
- Portuguese/Spanish evidence summaries reviewed by clinicians (sources stay in their original language).
- Structured report templates; FHIR DiagnosticReport import; evidence review workflow (REVIEWED with reviewer and date).

## Handoff for the next independent audit (Sprint 4.0)

- Isolation: `AdminController` (`readOnly()`, sandbox scope), `WorkflowPolicy::forInstitution()` (sandbox overrides), `AuditLogger` (`sandbox_key`), `PassportController::open()` (read-only GET).
- i18n: `resources/js/lib/i18n.ts`, `app/Http/Middleware/SetLocale.php`, `app/Http/Controllers/LocaleController.php`, `lang/*.json`, `tests/Support/I18nCatalog.php` (key extraction), `tests/Feature/I18n/I18nTest.php`.
- Marie: `resources/js/components/rc/marie*.tsx`, `agent-trace.tsx` (origin + details), `AgentRunner::responseMeta()`, `Prompts::system()` (identity + language).
- Safety parity: `UrgencyService` and `AgentRunner::CLEARANCE_PATTERN` (EN/PT/ES).
- Accessibility: `resources/js/hooks/use-appearance.tsx`, inline script in `resources/views/app.blade.php`, `resources/css/app.css` (tokens, high contrast, dark legibility), `scripts/a11y-check.mjs`.
- Journey: `CasePresenter::careTimeline()`, `DemoGuide` (report + follow-up steps), `components/rc/journey.tsx`.
- Multimodality: `app/Domain/Protocols/ModalityLibrary.php`, migration `2026_12_02_000200_*`.
- Decisions D52–D64.

---

# Previous round: final implementation sprint — task tracker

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

### 5.1 Scenario validation

| # | Scenario | Result | How |
|---|---|---|---|
| 1 | Patient preparation and Imaging Passport | ✅ | E2E both presets; passport tests |
| 2 | Nurse verification and fact correction | ✅ | E2E; `ClinicalIntegrityTest` (date/unit preservation, supersession) |
| 3 | Routine CT protocol workflow | ✅ | `HeroJourneyTest` B; seeded `aftersign_example` goes through the real engine |
| 4 | Contrast exception and radiologist escalation | ✅ | E2E SP; tests |
| 5 | MRI safety exception | ⛔ not implemented | No MRI orders, protocols or MR rule set exist; documented as a limitation and P1 backlog |
| 6 | Multimodality technical guidance | ⛔ not implemented | Assistant abstains on acquisition parameters (test J); documented |
| 7 | FHIR import with provenance and failure handling | ✅ (mocked) | `SiimFhirTest` (live mocked; failed/empty/partial; no substitution). Live server pending `SIIM_API_KEY` |
| 8 | Explicit patient urgency escalation | ✅ | `ClinicalIntegrityTest` (button, quota bypass, past vs current, staff resolution) |
| 9 | Both institutional presets | ✅ | E2E PASS/PASS |
| 10 | AfterSign communication workflow | ✅ | `AfterSignTest`; E2E SP full loop |

Synthetic data only: seeds, fixtures and reports are synthetic and labeled; no external messaging.

### 5.2 Resilience
- E2E run with the AI **offline** (no key) and SIIM offline: every journey passes in the labeled offline modes.
- AI errors fall back to the offline mode (test); AfterSign falls back to deterministic rules (test); FHIR failures never import fake "live" data (tests).

### 5.4 Final checks (2026-12-01)

| Check | Result |
|---|---|
| Pest | 136 passed, 931 assertions |
| E2E both presets (isolated DB, offline AI) | PASS / PASS |
| TypeScript (`npx tsc --noEmit`) | 0 errors |
| ESLint | clean |
| Production build | OK |
| UI check | 13/13 |
| Responsive / accessibility | 5/5 |
| Live AI re-check | not run (paid; needs explicit approval) |
| Production smoke | 7/7 PASS on 2026-12-01 after the team deployed `6797585` |

## Backlog for the next sprint

### P0
- **Sandbox-scoped admin toggles**: today a visitor using the demo admin changes routing for the whole institution.
- Passport redemption via **POST** (avoid consumption on GET/prefetch).
- **Atomic AI budget** counters (cache increment with a lock, or a DB counter).
- Revoke existing demo sessions when `DEMO_MODE` is turned off (session version stamp).
- Clinical review of everything in `docs/REVIEW.md` (rules, unknown-answer policy, urgency roles, AfterSign wording).
- Live checks: `SIIM_API_KEY` import, and a paid live-AI run of `live-ai-check.mjs` plus one AfterSign extraction.

### P1
- MRI safety screening (implant/device questions, MR-conditional workflow) as a second rule set, using the same guard.
- Multimodality protocol library (MR, US) with order/protocol compatibility already in `ExamCatalog`.
- Global SIIM request coordination (a cross-worker in-flight counter).
- Deployment rollback script (tag previous release; `migrate:rollback` steps).
- AfterSign: per-institution release policy setting; overdue notifications inside the platform.
- E2E coverage for the urgent button and for the concurrency banner.

### P2
- Portuguese UI for the Brazil-style example.
- Structured report templates; FHIR DiagnosticReport import.
- Evidence catalog review workflow (REVIEWED status with reviewer and date).

## Handoff for the next independent audit

- Start with `app/Domain/Workflow/ClinicalGuard.php` and `WorkflowEngine::guard()` (every permissive transition), `app/Domain/Cases/CaseAccess.php` (tenant + sandbox), `app/Domain/Safety/UrgencyService.php`, `app/Domain/Agent/AgentRunner::finalize()`, `app/Domain/Fhir/FhirImporter.php`, `app/Domain/AfterSign/*`.
- Tests by area: `tests/Feature/Security/SandboxIsolationTest.php`, `tests/Feature/Workflow/ClinicalIntegrityTest.php`, `tests/Feature/Agent/AgentIntegrityTest.php`, `tests/Feature/Fhir/SiimFhirTest.php`, `tests/Feature/AfterSign/AfterSignTest.php`, `tests/Feature/Demo/JudgeExperienceTest.php`.
- Decisions D33–D51 in `docs/DECISIONS.md`; open clinical questions in `docs/REVIEW.md` §E–F.
- Commits: `2cda482` (B1), `7d76f95` (B2), `3f82b90` (B3), `5974bf4` (B4), plus the final docs commit (B5).

## How tests are run in this sprint

- Pest: `./vendor/bin/pest` (in-memory SQLite, `RefreshDatabase`; Claude and SIIM mocked with `Http::fake`).
- E2E: isolated DB and offline AI (no paid calls, no shared data):
  ```
  export DB_DATABASE="$(pwd)/database/e2e.sqlite" ANTHROPIC_API_KEY= SIIM_API_KEY= DEMO_MODE=true CACHE_STORE=array
  touch database/e2e.sqlite && php artisan migrate:fresh --seed --force
  php artisan serve --port=8765 &
  node scripts/e2e-hero.mjs http://127.0.0.1:8765 ui-check-output/e2e both
  ```
