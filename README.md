# RadCentria

**Intelligence at the Center of Imaging Care.** One patient. One journey. One connected care team.

Created by **Guilherme Naves de Lima Alves and Victor Guerra Martins** · Team **RadCentria — Brazil (USP RP)** · RSNA 2026 Vibe Coding Hackathon · Live demo: **https://radcentria.navesrdi.com** (one-click entry, no sign-up) · English, Português, Español

> **Research/demo prototype. Synthetic data only. Not for clinical use.** Not a medical device, not clinically validated, not affiliated with or endorsed by RSNA. No HIPAA or regulatory claims. "RadCentria" is a working name, not a cleared trademark.

## Built to connect, not replace

**RadCentria connects existing clinical workflows rather than requiring healthcare organizations to replace their systems.** It is designed as an orchestration layer that sits beside the EHR (such as Epic), RIS, PACS and patient portal, not as a replacement for any of them.

- **Implemented in this demo:** FHIR R5 read (Patient, ImagingStudy, ServiceRequest) from the SIIM hackathon server, read-only, with labeled offline fixtures; FHIR ServiceRequest status/intent mapping for imaging orders.
- **Planned (not built):** HL7 v2 messaging (ADT/ORM/ORU), DICOM / DICOMweb study access, writing tasks and notifications back to the EHR, SMART on FHIR launch.

In this demo, communications between patients, nurses, technologists, radiologists and requesting physicians happen inside the platform (the referring physician uses a labeled demo inbox) to demonstrate the integrated workflow. In a future institutional deployment they could be integrated with existing systems through appropriate interfaces, institutional authorization and technical validation. Epic is named only as an example of an EHR: there is no active integration with, and no commercial partnership with, Epic or any other vendor.

## The problem

Before a contrast CT, the same safety questions get asked again and again: by the scheduler, by nursing, by the technologist. Answers end up on paper, in the EHR and in people's heads. When something is uncertain (say, a patient who "had a reaction once"), the technologist calls the radiologist, the context gets lost in the call, and the decision rarely makes it back to the record. Protocol assignment also varies by country and site: some technologists use standing protocols, while elsewhere a radiologist protocols every case.

## What RadCentria does

**One shared, versioned imaging case**, seen through role-specific views, driven by an **institution-configurable workflow**, with **Marie**, a role-aware AI assistant that shows where every answer came from and can abstain. The radiologist keeps clinical judgment; Marie never approves, clears, signs or decides. A **care timeline** (Preparation → Screening → Protocol → Acquisition → Report → Follow-up) shows every role the real state of the case and who acts next.

| Role | What they do in RadCentria |
|---|---|
| **Patient** (mobile) | Completes CT contrast pre-screening by chat with Marie or by checklist, confirms what Marie understood, gets an **Imaging Passport** QR, follows a journey tracker, has an always-visible **"I have symptoms now"** button (works without the AI), and after the scan sees report status and clinician-approved next steps |
| **Nurse** | Redeems the passport (camera or manual code), confirms or corrects each patient answer with provenance (originals are never erased), adds labs, imports a synthetic patient from **SIIM FHIR** |
| **Technologist** | Sees the protocol card and screening; asks technical questions with sources; when the safety check is blocked, Marie **drafts an escalation** that a human reviews and sends |
| **Radiologist** | Works top-down in clinical priority: urgent alerts and safety gates → what changed → screening → order and protocol → escalation → suggested evidence → decision (nothing preselected). Records a simulated decision with a rationale; after acquisition signs a synthetic report and runs **AfterSign** (approve, send and track follow-up recommendations) |
| **Admin** | Switches the workflow toggles (including how "unknown" answers are routed — never to clearance) and reads the audit log (metadata only). On the public demo, each sandbox has its own admin whose toggles apply only to that sandbox; the shared demo admin is read-only |

It combines three of the organizers' suggested project ideas in one workflow: a **contrast safety check**, an **imaging protocoling assistant**, and the ED **"pizza delivery" status bar**, here a patient journey tracker (with no invented time estimates).

### Two workflow presets, one architecture
- **Standing protocol (Brazil-style)**, Brazilian Medical Center: intake → nursing → technologist selects a pre-approved protocol → exceptions go to the radiologist → decision returns → acquisition.
- **Physician-first (US-style)**, US Medical Center: intake → nursing → radiologist assigns the protocol (routine cases) or records an **explicit decision** when screening flags exist → technologist safety check / acknowledgment → acquisition.

These are illustrative workflow examples, not claims that every institution in either country works this way.

### Marie, one assistant across the journey

Marie is named in tribute to **Marie Skłodowska-Curie** and her legacy of bringing science and radiology closer to patient care. She is software, not Marie Curie, not a clinician and not a person, and she never claims a medical title. The same identity adapts to each role, always within that role's permissions: *Your Imaging Care Assistant* (patient), *Clinical Screening Assistant* (nurse), *Imaging Protocol Assistant* (technologist), *Clinical Evidence Assistant* (radiologist) and *Care Continuity Assistant* (AfterSign). Every reply is labeled by origin: **AI-generated (live model)**, **offline demo mode (scripted)**, **fallback** or **deterministic safety rule**. Technical details (model for staff, time, validation, audit run id, tool steps) sit in a collapsible **Response details** panel. Answers render through a small safe Markdown renderer (no raw HTML). Clinical status and blockers always come from the rules engine and authorized clinicians.

### Three languages, one set of rules

The whole platform runs in **English (default), Português (Brasil) and Español (Latinoamérica)**: landing, guide, sign-in, every role's screens, Marie, AfterSign, messages, validation and errors. The language is a per-visitor preference, independent of institution and preset, kept across role switches, and never stored on shared demo identities. Marie answers in the visitor's language with the same safety rules, and the deterministic urgent-symptom and no-clearance filters work in all three languages. Reports, clinician-approved communications and evidence sources are never machine-translated. Translations are **DRAFT** like the content they translate.

### Accessibility & Appearance

A panel on every page (also before sign-in) sets **theme** (light, dark, system), **text size** (standard, large, extra large), **high contrast** and **reduce motion**, stored per browser and applied before the first paint. No clinical status relies on color alone (icon + text everywhere), focus is always visible, controls work by keyboard, the Imaging Passport has an accessible code alternative to the QR, and only Marie's newest reply is announced to screen readers. WCAG 2.2 AA is the target; automated checks (axe-core) pass, which is not a certification.

### MRI Safety Navigator (Sprint 5.0)

MR orders use their own deterministic **MRI safety rule set** (DRAFT), never the CT one. Each reported implant or device must be recorded by staff with the exact manufacturer and model, documentation (with source and date), the MR status **as labeled** (MR Safe / MR Conditional / MR Unsafe, or not verified), conditions and the local scanner. RadCentria never assigns a status: generic descriptions are never enough, MR Unsafe blocks in-app, conditional items need verification by the MR safety reviewer and an explicit radiologist decision, and any edit resets verification (append-only revisions). There is **no automated lookup**: MRIsafety.com (The List, Safety Topics, Terminology), the ACR Manual on MR Safety (2026) and the FDA MR labeling guidance (Oct 2023) are linked for manual consultation only.

### AfterSign Lite: the loop after the report

After the (simulated) acquisition, the radiologist signs a **synthetic** report on the same case. An extraction step drafts the explicit recommendations: one validated Claude call, with deterministic rules as fallback. Every item quotes the report verbatim, and an interval appears only if the report states it. The radiologist edits, rejects or approves each item, chooses the recipient and who owns the follow-up, then sends it **inside the platform** (a labeled demo inbox stands in for the referring physician; the patient portal shows a plain-language message). Approved, communicated, acknowledged and resolved are separate, audited events. An amendment keeps the original and shows a diff. Unsent items are superseded; communicated ones are flagged for review and never silently rewritten. A dashboard tracks pending approvals, acknowledgments, follow-up owners and overdue items. Feature flag: `AFTERSIGN_ENABLED`.

### Urgent alerts with a real lifecycle (Road to 20/20)

"I have symptoms now" (or a deterministic chat rule) opens an alert that blocks every routine step. The care team works
it in a dedicated panel: **acknowledge → document the in-person assessment and the action taken → request physician
review → resolve with a justification**. Acknowledging or referring never resolves; resolution needs a documented
assessment, and who may resolve is institution policy (Brazil-style example: nurse or radiologist; US-style example:
radiologist only). Every step is versioned and kept as an event. Resolving urgency never clears contrast, a protocol or
the exam, and a new alert can be raised if symptoms recur.

### Imaging Order Intelligence & Protocol Intelligence

A requisition arrives as free text, a structured form or a **FHIR ServiceRequest** (R5 fixtures, or a live read-only fetch by id). RadCentria keeps the original, extracts modality, region, contrast, laterality, indication and urgency with the **exact excerpt** behind each field, and marks every field documented, inferred, unknown, conflicting or verified. Unknown or conflicting data becomes a question; it is never guessed (sex, eGFR, pregnancy, allergies, laterality and contrast authorization are never inferred). Sentences inside the order that look like instructions ("approve with contrast") are treated as data. Each clause is
read in context — negated ("no clinical suspicion of encephalitis"), historical ("history of left ankle fracture"),
uncertain ("rule out") or current — so a past or negated statement never becomes the requested side or a trigger, and
**the absence of contrast information is never read as a contrast request**: no base protocol is chosen until the
requester clarifies. An order linked to its case invalidates the case decision when it changes in a relevant way
(modality, region, side, contrast) and blocks progression until a radiologist reviews the change.

The **Protocol Proposal Card** then picks a base protocol from the institution catalog and lists each adaptation with its reason and reference, for a professional to accept, edit or reject one by one. Scenarios A–F cover a mesial-temporal encephalitis MRI (not a temporal bone protocol), a CT question the single-phase base cannot answer (routed to the radiologist), an ankle mortise view, a carpal tunnel ultrasound, an incomplete order and conflicting laterality. The model never authorizes contrast, implants, doses, parameters, laterality, order changes or consent; MR, US and XR base protocols are DRAFT and cannot be used. A **Clinical Readiness** panel on the staff case page derives what is still blocking, with no probabilities.

## Architecture

```mermaid
flowchart LR
    subgraph Browser
        P[Patient UI<br/>mobile] ---|Inertia| S
        N[Nurse / Technologist /<br/>Radiologist / Admin UIs] ---|Inertia + polling| S
        Q[Camera QR scan<br/>@zxing] --> S
    end
    subgraph Server["Laravel 12 on PHP shared hosting"]
        S[Controllers + Policies<br/>tenant · role · assignment] --> W[Workflow engine<br/>presets + toggles,<br/>versioned transitions]
        S --> F[Facts service<br/>append-only provenance]
        F --> R[Deterministic screening<br/>ct-iodinated v1 + CKD-EPI 2021]
        W --> R
        S --> A[Agent step runner<br/>1 model call / request]
        A --> T[Tool allowlist<br/>case · rules · protocols · evidence · draft]
        T --> F
        T --> R
        T --> E[Curated evidence catalog]
        S --> X[Passport service<br/>HMAC tokens]
        S --> H[SIIM FHIR client<br/>cache + Retry-After]
        S --> AU[Audit log<br/>metadata only]
        DB[(SQLite WAL)]
        W --> DB
        F --> DB
    end
    A -->|official PHP SDK| C[Claude API<br/>Sonnet 5.5 / Haiku 5.5]
    H -->|apikey header| SI[SIIM Hackathon FHIR R5]
```

- **Domain modules** (`app/Domain/*`): Workflow (engine + central `ClinicalGuard`), Cases (facts, access, presenters), Screening, Safety (urgency), Protocols (order/protocol compatibility), Evidence, Agent, AfterSign, Passport, Fhir, Orders (interpreter, Protocol Intelligence), Audit, Demo (sandboxes, guide).
- **Server-enforced authorization:** `ImagingCasePolicy` + `CaseAccess` (tenant + **sandbox** + role + assignment scoping; admins get no clinical access) + a `role:` middleware. Permissions are never implemented by hiding buttons.
- **Visitor sandboxes:** each "fresh sandbox case" creates a private synthetic team (patient, nurse, technologist, radiologist) tagged with an unguessable key held in the visitor's session; other visitors cannot see the case, enter those identities or reach them by URL. There is no web route that resets the database.
- **No long requests:** each assistant step is one HTTP request (measured 3–9 s with live Claude); the browser drives the loop and renders each tool step.
- **Orchestration layer, planned integration points.** RadCentria coordinates one shared, versioned case across roles; it is not a system of record. In this prototype the only external read is the SIIM FHIR client (read-only). The integration points it is designed for, none of which is built, are: inbound orders and patient demographics (HL7 v2 ORM/ADT or FHIR ServiceRequest/Patient from the EHR or RIS), prior studies (DICOMweb from the PACS), outbound results and follow-up tasks (HL7 v2 ORU or FHIR Task/Communication written back to the EHR in-basket), patient messages (the institution's patient portal) and in-context launch (SMART on FHIR). Each would require institutional authorization and technical validation before use.

## Safety design

- **Deterministic rules, separate from the LLM.** The CT iodinated-contrast screening rule set (`app/Domain/Screening/RuleSets/ct_iodinated_v1.php`) runs in code and outputs `SCREENING_COMPLETE` / `INFORMATION_REQUIRED` / `CLINICIAN_REVIEW_REQUIRED` / `OUT_OF_SCOPE` / `URGENT_HANDOFF`. Missing data is never assumed negative. eGFR uses the race-free **CKD-EPI 2021** equation (unit-tested). The rule set and the evidence cards are **DRAFT, pending review by the team radiologist** ([docs/REVIEW.md](docs/REVIEW.md)), and the UI says so.
- **Server-enforced gates.** A state machine runs per preset; clients send action names, never states. Every transition is a transaction with an optimistic version check. A technologist can't bypass the radiologist. A new safety fact after a decision marks the decision **stale** and puts the case on **HOLD**.
- **One central clinical guard.** Protocol selection, decision acknowledgment, safety check, acquisition and closing all ask `ClinicalGuard`. It blocks progression when an urgent alert is open, when a clinical exception (review flags, missing or unknown information, out of scope) lacks an explicit non-stale radiologist decision, or when the protocol does not match the order's modality, anatomical region or contrast. A routine protocol assignment never resolves an exception.
- **Explicit urgency.** The patient's "I have symptoms now" button raises an alert without the chat, the AI or any message quota. The chat safety rule tells past from current symptoms (ambiguous phrasing counts as current). Only a nurse or radiologist can resolve an alert, and they must document the assessment. The absence of an alert is never treated as proof of safety.
- **Labs and uncertainty.** eGFR thresholds compare the unrounded value. New lab values need an explicit collection date; corrections keep the original date and entry unit. Closed cases are read-only. A correction can supersede only the current value of the same item.
- **No silent overwrites.** The staff case page keeps the version the clinician is working from. If someone else changes the case, it lists what changed and pauses actions until the clinician confirms they have reviewed it, and the server rejects stale versions.
- **Provenance everywhere.** Facts are append-only (Patient-reported / Staff-confirmed / Imported / Calculated). A correction supersedes the earlier value, which stays on record.
- **Grounded AI.** The assistant uses a fixed tool allowlist per role (read case, evaluate screening, find approved protocol, retrieve evidence, draft escalation). Its final answer must pass schema validation. Free text outside the schema, or invalid output, becomes a neutral fallback. The screening status, the blockers and "requires review" shown with an answer come from the **rules engine**, labeled as such, never from the model. A reference survives only if its source was **retrieved during that same run**, and its section text comes from the catalog. Clearance-like wording in patient replies is blocked. Hardware or acquisition-parameter questions outside the library get an **abstention**.
- **Imaging Passport.** The QR carries only an opaque token URL. Only HMAC hashes are stored. Passports are single-use, expiring and revocable, and work only for authorized staff at the same institution.

## AI implementation

- Claude Messages API, server-side, through the official **Anthropic PHP SDK**: `claude-sonnet-5-5` for staff, `claude-haiku-5-5` for patient chat.
- **Step runner**: each HTTP request makes at most one model call and executes the requested tools. The browser shows each step as it happens ("Read case facts → Evaluated rule set ct-iodinated v1 → Retrieved evidence → Drafted escalation"). This keeps every request well under shared hosting's PHP time limit.
- Prompt caching on the system prompt and tools; server-side refusal fallback; per-user rate limit, session and daily call caps, and token counts logged per run.
- **Offline demo mode** (no key, budget cap reached, or API error) runs the same real tools and composes template answers in the visitor's language, always labeled **"Offline demo mode: scripted, not live AI"**.
- The system prompt states Marie's identity and limits and asks for replies in the visitor's language (one static prompt per language, so caching still works).

## SIIM FHIR integration

Read-only, following the official SIIM skill (`apikey` header, `application/fhir+json`, `_count` paging, `Retry-After`, 5xx back-off, caching). A nurse lists `Patient?name=SIIM` and imports one synthetic Patient plus their `ImagingStudy` resources as a new case. Live and fixture imports are **separate, explicit choices**: a failed live read imports nothing and never substitutes a fixture. The importer checks `resourceType`, `id` and `ImagingStudy.subject`, and classifies studies as retrieved, partial, empty or failed. Partial birth dates (year only) keep their precision, so the age becomes a range. FHIR administrative gender is stored separately and never used as clinical sex. Provenance reads **"Imported · SIIM FHIR (live)"**, "(live, partial)", or "offline fixture (not from server)".

## Try it

**Hackathon judges:** on the landing page, **Are you a hackathon judge?** → *Start guided judge experience*, or one
focused scenario (routine journey, contrast safety, MRI safety, Protocol Intelligence, urgent handoff, AfterSign) for
either workflow example. The whole journey runs in one browser on one device: the nurse imports the patient's Imaging Passport with one button (no camera, no copied code). If a page from a previous role is opened (old tab, Back), RadCentria returns to the current role's view with an explanation instead of an error.

A floating **Judge guide** (bottom right, demo mode only) follows your own sandbox case step by step (step n of total, current role, recovery links), with one-click "Open as Nurse / Technologist / Radiologist" links. The manual path:

1. Open the live URL. Under **Brazilian Medical Center**, click **Start a fresh sandbox case**. You become a synthetic patient with your own case and a private care team.
2. Chat ("I had hives after a CT dye years ago") or answer the checklist, confirm what the assistant noted, then submit. A passport QR and code appear.
3. Back on the home page, use **Your private sandbox** → **Nurse** (it opens your case). Use **Scan Imaging Passport** with the code, confirm the answers, add a creatinine with its collection date, and complete the review.
4. Your sandbox **Technologist**: select the standing protocol. The safety check is blocked, so click **Draft with Marie**, review the draft and send it.
5. Your sandbox **Radiologist**: review the changes and sources, then choose a decision and write a rationale.
6. **Technologist** again: acknowledge the returned decision, record the simulated acquisition, and close the case.
7. **Radiologist** again: **Insert synthetic demo report** → **Sign** → approve the drafted recommendation → **Send**. Then **AfterSign follow-up** → acknowledge in the demo inbox; the patient sees the next step and confirms reading it.
8. Try **US Medical Center** (physician-first), the patient's **I have symptoms now** button, the nurse's **Import from SIIM FHIR**, the radiologist's **Imaging orders** (scenarios A–F), the language selector, the **Accessibility & Appearance** panel, your sandbox **Admin** (private toggles) and the **Protocol library** (multimodality structure: CT approved demo protocols, DRAFT placeholders for MR, US and XR, and planned modules).

## Stack

Laravel 12 · Inertia 2 · React 19 + TypeScript · Tailwind 4 / shadcn/ui · SQLite (WAL) · official Anthropic PHP SDK · SIIM Hackathon FHIR. It runs on standard PHP shared hosting (no Node, GPU, containers, queues or websockets on the server). Assets are built locally and committed.

## Run locally

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed
npm run build && php artisan serve
```

Optional: set `ANTHROPIC_API_KEY` and `SIIM_API_KEY` in `.env` for live AI and live FHIR; without them the app runs in the labeled offline modes.

## Human oversight and data policy

- The AI drafts and explains; every clinical decision, communication and resolution is a human action with a rationale, recorded in the audit trail. Decisions, acquisition and reports are **simulated**.
- **Synthetic data only.** All patients, reports and protocols are synthetic. SIIM FHIR data is the hackathon's synthetic data. No real patient data is used or transmitted; no real email, SMS or messaging is sent.
- Clinical content (rule set, evidence cards, synthetic reports, patient wording) is **DRAFT** until reviewed by the team radiologist ([docs/REVIEW.md](docs/REVIEW.md)).

## Configuration

| Variable | Default | Purpose |
|---|---|---|
| `DEMO_MODE` | `false` | One-click synthetic demo entry and private sandboxes. Never with real data. |
| `ANTHROPIC_API_KEY` | — | Live AI. Without it, the labeled offline mode runs the same tools. |
| `SIIM_API_KEY` | — | Live SIIM FHIR (`siimrsna_…`). Without it, only labeled fixtures. |
| `AFTERSIGN_ENABLED` | `true` | Feature flag for AfterSign Lite. |
| `DB_JOURNAL_MODE` / `DB_BUSY_TIMEOUT` / `DB_SYNCHRONOUS` | `wal` / `5000` / `normal` | SQLite concurrency. Use `DB_JOURNAL_MODE=delete` if the filesystem does not support WAL. |
| `AI_DAILY_CALL_CAP` / `AI_SESSION_CALL_CAP` | `500` / `60` | AI budget caps. |

Deployment steps and the server change log are in [docs/DEPLOY.md](docs/DEPLOY.md).

## Test results (real runs, 2026-12-01, Road to 20/20 sprint)

| Suite | Command | Result |
|---|---|---|
| Feature + unit tests (Pest) | `./vendor/bin/pest` | **261 passed** (5,933 assertions). The Road to 20/20 sprint adds the urgent alert lifecycle, order interpretation in context, order ↔ case links, judge scenarios and My Questions / calendar / facility guidance; the orchestration round added role-switch recovery, the guided Passport handoff, audit fixes R01–R10 and Imaging Order / Protocol Intelligence (scenarios A–F, FHIR ServiceRequest). Sprint 5.0 added: per-finding clinical guard and decision binding, unknown/conflict states, Marie adversarial output tests (EN/PT/ES), policy versioning, legacy quarantine and upgrade from the Sprint 4.0 schema, demo session revocation, real multi-process races on file SQLite (passport, AI budget), recovery drill, patient portal and post-exam tasks, MRI safety scenario, AfterSign concurrency. No test can reach a paid or external service. |
| Browser E2E, both presets | `npm run e2e` | **PASS / PASS** (isolated SQLite file, AI offline). |
| Urgent handoff | `node scripts/urgent-check.mjs` | **PASS** both presets (acknowledge → assess → refer → resolve; physician-only policy in the US-style example). |
| Marie presentation | `node scripts/marie-check.mjs [url] [en\|pt-BR]` | **PASS** (no model id, run id, rule codes or tool labels in the default view; fully translated). |
| Demo role switching | `node scripts/role-switch-check.mjs` | **PASS** (38 checks: every role transition, stale tabs, Back, refresh, two visitors, both presets). |
| Passport QR | `node scripts/qr-check.mjs` | **PASS** (a real rendered QR decoded with ZXing and redeemed). |
| Language selector | `node scripts/lang-check.mjs` | **PASS** (readable options in every theme, accessible name on mobile). |
| MRI Safety Navigator | `node scripts/mri-check.mjs` | **PASS** (record → verify; en / pt-BR / es-419). |
| UI check / responsive | `npm run ui-check`, `npm run responsive-check` | 13/13 · 5/5 |
| Accessibility | `node scripts/a11y-check.mjs` | **66/66 automated checks** (axe in three languages and four themes, 320 px + extra-large text, urgent button clickable after scrolling, floating Marie focus, radio arrows). Not a WCAG certification. |
| Rendered-page language scan | `node scripts/i18n-scan.mjs` | Remaining English is original-language content (bibliographic titles, institutional protocols, synthetic free text), marked `lang="en"` where shown. |
| Static checks | `npx tsc --noEmit`, `npx eslint .`, `npm run build` | Clean, clean, OK. |
| Live SIIM FHIR | `php artisan siim:check` + live import | **OK**: 9 demo patients; Andy SIIM imported with provenance "SIIM FHIR (live, partial)" (7 requests). |
| Smoke | `bash scripts/smoke.sh <url> <sha>` | Production 10/10 at `d1bf403` (previous deploy); this round is pushed, not deployed. |

## Known limitations

- The rule set, evidence summaries, synthetic reports and patient wording are **drafts** pending clinician review. Thresholds must be confirmed against the current ACR Manual edition.
- Contrast screening covers adult **CT with IV iodinated contrast** only; MRI has the device-documentation navigator (no gadolinium screening). MR, US and XR base protocols are DRAFT placeholders. Marie abstains on acquisition parameters. No pediatrics or medication advice.
- Protocols are synthetic; acquisition parameters are intentionally not provided. Decisions, acquisition and reports are **simulated**; there is no scheduling. Order interpretation uses deterministic keyword rules (EN/PT/ES); OCR of scanned orders is not implemented. Nothing is written to SIIM.
- Not yet built: patient-facing consent, an admin form for facility guidance, an impact lab, a DICOMweb viewer and wallet passes. Full prioritized list: [docs/KNOWN_LIMITATIONS.md](docs/KNOWN_LIMITATIONS.md).
- Demo identities enter by one-click demo mode; production authentication and identity proofing are out of scope.
- There is no global coordination of SIIM requests across PHP workers beyond the shared cache cooldown (the 4-in-flight limit is respected by design, not enforced). Rollback (`scripts/rollback.sh`) is manual.
- Live SIIM FHIR reads were verified with the team key (Patient/ImagingStudy import; the ServiceRequest endpoint queried read-only); the key expires Dec 2, 2026, 18:00 CT. Other teams' ServiceRequests on the shared server (draft/revoked) are not used; the order scenarios use labeled local fixtures.
- AfterSign's live AI extraction was verified with one real call (Sprint 4.0) plus mocked tests; the deterministic path is verified end to end.
- Portuguese and Spanish translations were produced by the development agent and still need native clinical review ([docs/REVIEW.md](docs/REVIEW.md) §G). With live AI, wording varies between runs (e.g. Spanish may say "BORRADOR" for DRAFT); safety behavior is enforced by the deterministic rules and server-side validation.
- Accessibility is verified by automated checks and a keyboard pass, not by assistive-technology users; real screen-reader sessions are a next step.

## Docs

[Demo script](docs/DEMO.md) · [Sprint tracker and handoff](docs/SPRINT.md) · [Brief](docs/BRIEF.md) · [Decisions](docs/DECISIONS.md) · [Progress](docs/PROGRESS.md) · [Clinical review checklist](docs/REVIEW.md) · [Deploy](docs/DEPLOY.md) · [Environment](docs/ENVIRONMENT.md)
