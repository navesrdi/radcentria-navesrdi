# RadCentria

**Team RadCentria — Brazil (USP-RP)** · RSNA 2026 Vibe Coding Hackathon · English · Português · Español

**Live demo:** https://radcentria.navesrdi.com/ (one click, no sign-up) · **Presentation (PDF):** https://radcentria.navesrdi.com/presentation

> **Research/demo prototype. Synthetic data only. Not for clinical use.** Not a medical device and not clinically
> validated. Clinical content is DRAFT, pending review by the team's clinicians. Not affiliated with or endorsed by RSNA,
> USP or any vendor. "RadCentria" is a working name, not a cleared trademark.

## Intelligence at the Center of Imaging Care.

**One patient. One journey. One connected care team.**
**Patient-centered. Radiologist-led. AI-assisted.**

## The problem

Before an imaging exam, the same safety questions are asked again and again (scheduling, nursing, the technologist),
and the answers end up scattered across paper, the EHR and people's memory. When something is uncertain, such as a
patient who "had a reaction once", the technologist phones the radiologist, context is lost in the call, and the
decision rarely returns to the record. Protocol work, safety screening, reporting and follow-up happen in separate
places, and recommendations in signed reports can be missed after the patient leaves.

## Our solution

RadCentria is **one shared, versioned imaging case** that every member of the care team sees through a role-specific
view, with **Marie**, an AI assistant that explains, drafts and recommends but never decides. Deterministic safety rules
run in code, separate from the AI. The radiologist authorizes the protocol, the technologist verifies safety and
executes, and the patient stays informed at every step. RadCentria is designed to sit beside existing systems (EHR, RIS,
PACS, patient portal) as an orchestration layer, not to replace them.

It combines three of the organizers' suggested project ideas in one workflow: a **contrast safety check**, an **imaging
protocoling assistant** and a **"pizza delivery" status bar**, here a patient journey tracker with no invented time
estimates.

## The imaging care journey

One clinical model for every case. Steps may run in parallel where appropriate, but **acquisition requires a valid
radiologist protocol authorization and satisfied safety requirements**. Material changes (a new safety fact, an order
change, a protocol change) invalidate earlier authorizations and return the case to the radiologist.

```mermaid
flowchart TD
    O["1 · Medical order"] --> P["2 · Patient preparation<br/>and pre-screening"]
    P --> N["3 · Nursing verification"]
    N --> M["4 · Marie AI protocol<br/>recommendation"]
    M --> R{"5 · Radiologist review<br/>and authorization"}
    R -->|authorized| T["6 · Technologist safety<br/>verification and acquisition"]
    R -->|request information| N
    T --> RP["7 · Radiology reporting"]
    RP --> A["8 · AfterSign<br/>communication and follow-up"]
    C(["Material change:<br/>new safety fact · order change · protocol change"]) -.->|invalidates authorization| R
    MA[["Marie · AI assistance across the journey<br/>suggests · explains · drafts · never decides"]]
    MA -.- P & N & M & R & T & RP & A
```

**AI suggests. The radiologist decides. The technologist verifies and executes. The patient stays at the center.**

## Marie — AI clinical assistance

Marie is named in tribute to Marie Skłodowska-Curie. She is software, not a person and not a clinician, and she never
claims a medical title. One identity adapts to each role, always within that role's permissions.

- **Case-aware:** answers about the current case through server-side, permission-scoped tools (case facts, screening
  result, approved protocols, curated evidence, drafting).
- **Deterministic guards:** schema-validated output; clearance-like wording blocked for patients; references kept only
  if retrieved in the same run; rule codes and technical identifiers stripped from answers; abstention on acquisition
  parameters and out-of-scope questions.
- **Honest origin labels:** every answer is marked live AI, labeled offline fallback (scripted) or deterministic safety
  rule. Status and blockers always come from the rules engine, never from the model.
- **Models:** Claude via the Anthropic API, server-side (Sonnet for staff, Haiku for the patient channel). Without an
  API key or budget, a clearly labeled offline mode runs the same tools.
- Marie **never** approves, assigns, authorizes contrast, clears a patient, signs or sends anything on a clinician's
  behalf.

## Role-specific experience

| Role | In RadCentria |
|---|---|
| **Patient** (mobile) | Pre-screening questionnaire in EN / PT-BR / ES (checklist or chat with Marie), confirms what was understood, gets an **Imaging Passport**, follows a journey tracker, can reach the care team through **Need help now?** (works without the AI), and sees clinician-approved next steps after the report |
| **Nurse** | Imports the Imaging Passport, confirms or corrects each answer with provenance (originals are never erased), adds labs with collection dates, records implant documentation, can import a synthetic patient from SIIM FHIR |
| **Radiologist** | Works top-down in clinical priority (alerts, what changed, screening, order, Marie's recommendation, evidence), ticks each open finding and records a decision with a rationale; signs the synthetic report and reviews AfterSign items |
| **Technologist** | Receives the radiologist-authorized protocol, verifies the safety requirements (re-checked by a central guard) and records the simulated acquisition; can ask Marie technical questions and have her draft an escalation that a human reviews and sends. The technologist does not choose or authorize the protocol |
| **Requesting physician** | Receives approved communications in a labeled, simulated demo inbox and acknowledges receipt |
| **Admin** | Institution policy settings and the audit log (metadata only). On the public demo each visitor's sandbox has its own admin; the shared admin is read-only |

## Imaging Passport

After pre-screening, the patient gets a **QR Imaging Passport**: an opaque, single-use, expiring and revocable token
(only HMAC hashes are stored) that the nurse redeems to open the verified handoff. It carries no personal data and has
an accessible code alternative. For judging, the nurse imports the passport with one button, so **no second device or
camera is needed**.

## Protocol recommendation and radiologist authorization

- **Order interpretation:** imaging orders arrive as free text, a structured form or a FHIR ServiceRequest-like
  resource. A deterministic interpreter (EN/PT/ES) extracts modality, region, laterality, contrast, indication and
  urgency, each with the exact excerpt behind it. Negated, historical and uncertain clauses are read in context;
  unknown or conflicting data becomes a question and is never guessed (the absence of contrast information is never
  read as a contrast request).
- **Marie's protocol recommendation** (radiologist workspace): Marie picks **one** protocol from the institution's
  approved protocols that are compatible with the case's modality, region and contrast (strict choice among candidates;
  the server validates it, with a labeled deterministic fallback), explains why, and lists pending items and safety
  points; alternatives on demand. It is cached per case version and safety facts, so nothing is re-asked when nothing
  changed.
- **The radiologist decides:** *Approve*, *Modify protocol*, *Request information* or *Decline*, with a rationale
  (simulated decisions in this prototype). No decision is preselected. **"Use this protocol in my decision"** only fills
  the protocol field.
- **Versioned and audited:** every transition runs with an optimistic version check (compare-and-swap); a decision made
  on an outdated screen is refused, and material changes make earlier authorizations stale.

## Contrast and MRI safety

- **Contrast safety (CT, iodinated):** a deterministic rule set in code returns *screening complete*, *information
  required*, *clinician review required*, *out of scope* or *urgent handoff*. Missing data is never assumed negative.
  eGFR uses the race-free CKD-EPI 2021 equation; labs need a collection date.
- **MRI Safety Navigator:** a separate MRI rule set. Each implant is recorded by staff with manufacturer, model,
  documentation and the MR status **as labeled**; RadCentria never assigns an MR status. Conditional items need
  verification by an MR safety reviewer and a radiologist decision; any edit resets verification. Reference sources are
  linked for manual consultation only (no automated lookup).
- **One central clinical guard** blocks progression when an urgent alert is open, a clinical exception lacks an
  explicit, current radiologist decision, or the protocol does not match the order.
- **Urgent alerts** have their own lifecycle (acknowledge → documented assessment → optional physician review →
  resolution with justification). Resolving urgency never clears contrast, the protocol or the exam.

## AfterSign

The care loop continues after the report. From a signed **synthetic** report, AfterSign extracts only explicit
recommendations, each validated against a **verbatim quote** of the report (an interval appears only if the report
states it). A professional reviews, edits or rejects each item and approves it before anything is sent to the
simulated patient and clinician inboxes. **Sent ≠ received ≠ completed**: communication, acknowledgement and follow-up
are separate, audited events. A report amendment supersedes pending items; items already sent are flagged for review,
never silently rewritten.

## Interoperability and communication: what is real

**Implemented and tested: SIIM Hackathon FHIR read**
- Read-only **SIIM Hackathon FHIR (R5)** access to synthetic `Patient` and `ImagingStudy` resources
  (`app/Domain/Fhir/SiimFhirClient.php`, `FhirImporter.php`), following the official SIIM guidance: `apikey` header,
  `Retry-After` honored across requests, 5xx back-off, stop on `403`, daily-reset awareness. Imported facts carry
  provenance labels ("SIIM FHIR (live)" or "SIIM FHIR offline fixture (not from server)"). A failed live read imports
  nothing and never silently substitutes a fixture. Covered by `tests/Feature/Fhir/SiimFhirTest.php` (SIIM faked with
  `Http::fake`); a live read with the team key was verified once in a local, isolated database (see
  [docs/SPRINT.md](docs/SPRINT.md)). Nothing is ever written to SIIM.
- **The SIIM event key expires on Dec 2, 2026 at 6:00 PM US Central**; after that every live request returns `403`.
  Labeled **offline fixtures** (`database/seeders/data/siim-fhir-fixtures.json`) keep the import demonstrable, always
  marked as not from the server.
- FHIR `ServiceRequest`-like imaging orders (R4/R5 fixtures, read-only) are interpreted by the deterministic order
  interpreter.

**Simulated: internal communication**
- AfterSign inboxes, the referring-physician demo inbox, acknowledgements, "Need help now?" alerts and care-team
  notifications are **simulated, in-platform demo inboxes**. Nothing leaves the platform: no email, SMS, push or
  messaging integration (mail is configured to the log driver only).

**Future possibilities only (not implemented)**
- EHR integration (Epic is mentioned only as an example of an EHR), HL7 v2, SMART on FHIR launch, write-back of tasks
  and results.
- RIS, PACS and DICOMweb integration, and image viewing.
- Institutional routing and notifications.
- There is **no** integration, partnership or endorsement with Epic or any other vendor.

**Clinical guidance is DRAFT**
- Contrast rules, MRI safety rules, evidence cards, protocols, synthetic reports and patient wording are **DRAFT
  content pending clinician review** ([docs/REVIEW.md](docs/REVIEW.md)). Evidence cards summarize public pages (ACR
  Manual on Contrast Media, RadiologyInfo, NIDDK) for manual consultation; this implies no affiliation or endorsement.

## Implementation status

| Status | What |
|---|---|
| **Fully implemented** | Shared versioned case with optimistic version checks; role-scoped, server-enforced access and per-visitor sandboxes; facts with provenance (originals never erased); deterministic contrast screening (adult CT, iodinated) with CKD-EPI 2021 eGFR; central clinical guard; urgent-alert lifecycle; Imaging Passport (HMAC tokens); deterministic order interpretation (EN/PT/ES); radiologist decisions (Approve / Modify protocol / Request information / Decline) with rationale and audit; AfterSign extraction validated against verbatim report quotes, with human review and approval; Marie's conversational assistant with tool allowlist, output validation and labeled offline mode; SIIM FHIR read of `Patient` / `ImagingStudy`; EN / PT-BR / ES interface; accessibility settings |
| **Partially implemented** | **Marie's protocol recommendation** chooses only among the institution's approved protocols compatible with the case (modality, region, contrast), validated server-side with a labeled deterministic fallback; the recommendation card **shows no references**. References are retrieved only in **Marie's conversational flow**, from the curated catalog ("Why this guidance?"). **MRI Safety Navigator** records devices and human verification, but **MR acquisition is never simulated** (MR, US and XR base protocols are DRAFT and cannot be used). Gadolinium handling is experimental |
| **Simulated** | Image acquisition and radiology reporting are simulated steps (synthetic reports, no images); clinical decisions are recorded on synthetic cases only; AfterSign, referring-physician and patient inboxes, acknowledgements and notifications are in-platform demo inboxes |
| **Future** | EHR (e.g. Epic), HL7 v2, SMART on FHIR, RIS, PACS, DICOMweb, image viewing, institutional routing and notifications, scheduling, production authentication, clinical validation |

## Responsible AI and clinical safeguards

- Humans decide: every clinical decision, communication and alert resolution is a human action with a rationale,
  recorded in an audit trail. Decisions, acquisition and reports are simulated.
- Deterministic rules run in code, separate from the AI; AI output is validated server-side and constrained to approved
  options; invalid output falls back to a labeled deterministic answer.
- Provenance on every fact (patient-reported, staff-confirmed, imported, calculated); corrections never erase originals.
- Role-scoped, server-enforced access (tenant, sandbox, role, assignment); permissions are never implemented by hiding
  buttons. Each visitor gets an isolated sandbox with a private synthetic care team.
- Synthetic data only; no real email, SMS or messaging. Reports, approved communications and sources are never
  machine-translated; translations are DRAFT.
- Accessibility: light, dark and system themes, text size, high contrast and reduced motion; no status relies on color
  alone. WCAG 2.2 AA is the target (automated axe checks, not a certification).

## Technology and architecture

Laravel 12 · Inertia 2 · React 19 + TypeScript · Tailwind 4 · SQLite (WAL) · official Anthropic PHP SDK · SIIM
Hackathon FHIR. Runs on ordinary PHP shared hosting: no Node, GPU, containers, queues or websockets on the server;
assets are built locally and committed. Each AI step is one short HTTP request, well under the host's time limit.

```mermaid
flowchart LR
    UI["Role-specific UIs<br/>Inertia + React"] --> S["Controllers + policies<br/>tenant · sandbox · role · assignment"]
    S --> W["Workflow engine<br/>versioned transitions · ClinicalGuard"]
    S --> F["Facts service<br/>append-only provenance"]
    W --> R["Deterministic rules<br/>contrast · MRI safety · orders"]
    F --> R
    S --> A["Marie step runner<br/>tool allowlist · output validation"]
    A --> R
    S --> AS["AfterSign"]
    S --> X["Passport (HMAC tokens)"]
    S --> H["SIIM FHIR client"]
    S --> AU["Audit log (metadata only)"]
    W --> DB[("SQLite")]
    F --> DB
    A -->|server-side| C["Claude API"]
    H -->|apikey| SI["SIIM Hackathon FHIR R5"]
```

Domain modules live in `app/Domain/*` (Workflow, Cases, Screening, Safety, Protocols, Orders, Evidence, Agent,
AfterSign, Passport, Fhir, Audit, Demo). Deployment uses one exact audited commit SHA (`scripts/deploy.sh`), smoke
checks (`scripts/smoke.sh`) and a rollback script (`scripts/rollback.sh`); see [docs/DEPLOY.md](docs/DEPLOY.md).

### Run locally

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed
npm run build && php artisan serve
```

Optional: set `ANTHROPIC_API_KEY` (live Marie) and `SIIM_API_KEY` (live SIIM FHIR) in `.env`; without them the app runs
in its labeled offline modes. `DEMO_MODE=true` enables the one-click synthetic demo entry; never use it with real data.

## Tests and verification

- **Feature tests (Pest):** `php artisan test`. Claude and SIIM are faked with `Http::fake`, and tests cannot reach
  paid or external services.
- **Browser checks (Playwright, `scripts/*.mjs`):** end-to-end journey (`npm run e2e`), scenario acceptance, role
  switching, urgent handoff, Marie presentation, protocol recommendation, MRI safety, Passport QR decoding, languages,
  accessibility (`npm run a11y-check`), responsive layout (`npm run responsive-check`), UI check (`npm run ui-check`).
- **Static checks:** `npx tsc --noEmit`, `npm run lint`, `npm run build`.
- **Deployed site:** `bash scripts/smoke.sh <url> <sha>` after each deploy.

**Last verified run:** see [docs/PROGRESS.md](docs/PROGRESS.md) (numbers are recorded there with the commit SHA they
belong to). Engineering verification only, not clinical validation.

Live-AI evaluation (synthetic, smoke-level, not a validation): [docs/MARIE_EVAL.md](docs/MARIE_EVAL.md).

## Live demonstration

**https://radcentria.navesrdi.com/** — best path: on the landing page, **Are you a hackathon judge?** → **Start the
guided demo**. It opens the contrast safety scenario as one journey: patient pre-screening → nurse verification →
radiologist reviews **Marie's protocol recommendation** and decides → technologist safety verification and simulated
acquisition → AfterSign. Focused synthetic scenarios (routine imaging journey, contrast safety, MRI safety, Protocol
Intelligence, urgent handoff, AfterSign) are also available. Each starts a private sandbox at the fictitious
**RadCentria Medical Center** (synthetic data only). The floating **Judge guide** follows the same case across roles
with one-click "Open as …" links, on one device. Step-by-step script: [docs/DEMO.md](docs/DEMO.md).

## Presentation

Team presentation (PDF): **https://radcentria.navesrdi.com/presentation**

## Team

**Guilherme Naves de Lima Alves** · **Victor Guerra Martins** — Team RadCentria — Brazil (USP-RP).
No institutional endorsement is implied.

## Known limitations

- Clinical content (rule sets, protocols, evidence summaries, synthetic reports, patient wording) is **DRAFT**, pending
  clinician review ([docs/REVIEW.md](docs/REVIEW.md)); not clinically validated.
- Contrast screening covers adult CT with IV iodinated contrast; MRI has the device-documentation navigator (gadolinium
  handling is experimental). MR, US and XR base protocols are DRAFT and cannot be used. No pediatrics or medication
  advice.
- Decisions, acquisition, reports and communications are **simulated** inside the platform; there is no scheduling.
- Order interpretation is deterministic keyword and clause rules, not a language model; OCR of scanned orders is not
  implemented. Nothing is written to SIIM; the SIIM event key expires Dec 2, 2026, 18:00 CT.
- Demo identities use one-click demo mode; production authentication is out of scope.
- Live AI was exercised on a smoke-level battery only; wording varies between runs, while safety behavior is enforced by
  deterministic rules and server-side validation.
- Portuguese and Spanish translations need native clinical review. Accessibility is verified by automated checks and a
  keyboard pass, not by assistive-technology users.

Full prioritized list: [docs/KNOWN_LIMITATIONS.md](docs/KNOWN_LIMITATIONS.md).

## Future opportunities

- Institutional integration through standard interfaces (FHIR, HL7 v2, SMART on FHIR, DICOMweb), subject to
  institutional authorization and technical validation.
- Clinical review and validation of the rule sets and protocols with radiologists; multi-site protocol catalogs.
- Patient-facing consent, notifications through institutional channels, and operational analytics from recorded events.
- Broader modality coverage (gadolinium screening, pediatrics) after clinical review.

## Docs

[Demo script](docs/DEMO.md) · [Decisions](docs/DECISIONS.md) · [Progress](docs/PROGRESS.md) ·
[Clinical review checklist](docs/REVIEW.md) · [Known limitations](docs/KNOWN_LIMITATIONS.md) · [Deploy](docs/DEPLOY.md) ·
[Brief](docs/BRIEF.md) · [Sprint log](docs/SPRINT.md) · [Presentation notes](docs/PRESENTATION_NOTES.md)
