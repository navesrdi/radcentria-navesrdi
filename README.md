# RadCentria

**Intelligence at the center of imaging care.** One patient. One journey. One connected care team.

Team Brazilian Wave · RSNA 2026 Vibe Coding Hackathon · Live demo: **https://radcentria.navesrdi.com** (one-click entry, no sign-up)

> **Research/demo prototype. Synthetic data only. Not for clinical use.** Not a medical device, not clinically validated, not affiliated with or endorsed by RSNA. No HIPAA or regulatory claims. "RadCentria" is a working name, not a cleared trademark.

## The problem

Before a contrast CT, the same safety questions get asked again and again: by the scheduler, by nursing, by the technologist. Answers end up on paper, in the EHR and in people's heads. When something is uncertain (say, a patient who "had a reaction once"), the technologist calls the radiologist, the context gets lost in the call, and the decision rarely makes it back to the record. Protocol assignment also varies by country and site: some technologists use standing protocols, while elsewhere a radiologist protocols every case.

## What RadCentria does

**One shared, versioned imaging case**, seen through four role-specific views, driven by an **institution-configurable workflow**, with a **role-aware AI assistant** that shows its tool steps and sources and can abstain. The radiologist keeps clinical judgment; the AI never approves, signs or decides.

| Role | What they do in RadCentria |
|---|---|
| **Patient** (mobile) | Completes CT contrast pre-screening by chat or checklist, confirms what the assistant understood, gets an **Imaging Passport** QR, follows a journey tracker, reads approved preparation information |
| **Nurse** | Redeems the passport (camera or manual code), confirms or corrects each patient answer with provenance (originals are never erased), adds labs, imports a synthetic patient from **SIIM FHIR** |
| **Technologist** | Sees the protocol card and screening; asks technical questions with sources; when the safety check is blocked, the assistant **drafts an escalation** that a human reviews and sends |
| **Radiologist** | Sees what changed since intake, conflicts and unknowns, the deterministic findings and the exact sources; records a simulated decision (approve / modify protocol / request information / decline) with a rationale that goes back to the team |
| **Admin** | Switches the workflow preset and toggles for their institution, reads the audit log (metadata only), resets the demo |

It combines three of the organizers' suggested project ideas in one workflow: a **contrast safety check**, an **imaging protocoling assistant**, and the ED **"pizza delivery" status bar**, here a patient journey tracker (with no invented time estimates).

### Two workflow presets, one architecture
- **Standing protocol (Brazil-style)**, Demo Hospital São Paulo: intake → nursing → technologist selects a pre-approved protocol → exceptions go to the radiologist → decision returns → acquisition.
- **Physician-first (US-style)**, Demo Medical Center: intake → nursing → radiologist assigns the protocol → technologist safety check → acquisition.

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

- **Domain modules** (`app/Domain/*`): Workflow, Cases (facts, access, presenters), Screening, Evidence, Agent, Passport, Fhir, Audit, Demo.
- **Server-enforced authorization:** `ImagingCasePolicy` + `CaseAccess` (tenant + role + assignment scoping; admins get no clinical access) + a `role:` middleware. Permissions are never implemented by hiding buttons.
- **No long requests:** each assistant step is one HTTP request (measured 3–9 s with live Claude); the browser drives the loop and renders each tool step.

## Safety design

- **Deterministic rules, separate from the LLM.** The CT iodinated-contrast screening rule set (`app/Domain/Screening/RuleSets/ct_iodinated_v1.php`) runs in code and outputs `SCREENING_COMPLETE` / `INFORMATION_REQUIRED` / `CLINICIAN_REVIEW_REQUIRED` / `OUT_OF_SCOPE` / `URGENT_HANDOFF`. Missing data is never assumed negative. eGFR uses the race-free **CKD-EPI 2021** equation (unit-tested). The rule set and the evidence cards are **DRAFT, pending review by the team radiologist** ([docs/REVIEW.md](docs/REVIEW.md)), and the UI says so.
- **Server-enforced gates.** A state machine runs per preset; clients send action names, never states. Every transition is a transaction with an optimistic version check. A technologist can't bypass the radiologist. A new safety fact after a decision marks the decision **stale** and puts the case on **HOLD**.
- **Provenance everywhere.** Facts are append-only (Patient-reported / Staff-confirmed / Imported / Calculated). A correction supersedes the earlier value, which stays on record.
- **Grounded AI.** The assistant uses a fixed tool allowlist per role (read case, evaluate screening, find approved protocol, retrieve evidence, draft escalation). Its final answer must use a validated schema. Any reference that isn't in the curated catalog is removed and flagged. Retrieved text is treated as data. Hardware or acquisition-parameter questions outside the library get an **abstention**. Patient urgent symptoms trigger a deterministic "tell the staff now" handoff before any model call.
- **Imaging Passport.** The QR carries only an opaque token URL. Only HMAC hashes are stored. Passports are single-use, expiring and revocable, and work only for authorized staff at the same institution.

## AI implementation

- Claude Messages API, server-side, through the official **Anthropic PHP SDK**: `claude-sonnet-5-5` for staff, `claude-haiku-5-5` for patient chat.
- **Step runner**: each HTTP request makes at most one model call and executes the requested tools. The browser shows each step as it happens ("Read case facts → Evaluated rule set ct-iodinated v1 → Retrieved evidence → Drafted escalation"). This keeps every request well under shared hosting's PHP time limit.
- Prompt caching on the system prompt and tools; server-side refusal fallback; per-user rate limit, session and daily call caps, and token counts logged per run.
- **Offline demo mode** (no key, budget cap reached, or API error) runs the same real tools and composes template answers, always labeled **"Offline demo mode — scripted, not live AI"**.

## SIIM FHIR integration

Read-only, following the official SIIM docs (`apikey` header, `application/fhir+json`, `_count` paging, `Retry-After`, caching). A nurse lists `Patient?name=SIIM`, imports one synthetic Patient plus their `ImagingStudy` resources as a new case, with provenance **"Imported · SIIM FHIR (live)"**. If the server is unavailable (no key, 403, 429, 5xx), a **Live/Offline badge** shows it, and clearly labeled local fixtures keep the demo running. Fixture data is never presented as live.

## Try it

A floating **Judge guide** (bottom right, demo mode only) follows your own sandbox case step by step, with one-click "Open as Nurse / Technologist / Radiologist" links. The manual path:

1. Open the live URL. Under a hospital, click **Start a fresh sandbox case**. You become a synthetic patient with your own case, so concurrent visitors don't collide.
2. Chat ("I had hives after a CT dye years ago") or answer the checklist, confirm what the assistant noted, then submit. A passport QR and code appear.
3. Back on the home page, enter as **Nurse** of the same hospital (it opens your case). Use **Scan Imaging Passport** with the code, confirm the answers, add a creatinine, and complete the review.
4. Enter as **Technologist**: select the standing protocol. The safety check is blocked, so click **Draft with assistant**, review the draft and send it.
5. Enter as **Radiologist**: review the changes and sources, then record a decision with a rationale.
6. Enter as **Technologist** again: acknowledge the returned decision, record the simulated acquisition, and close the case.
7. Try **Demo Medical Center** to see the physician-first routing, and the nurse's **Import from SIIM FHIR**.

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

## Test results (real runs, 2026-11-30)

| Suite | Command | Result |
|---|---|---|
| Feature + unit tests (Pest) | `./vendor/bin/pest` | **78 passed, 470 assertions**. Covers acceptance A hero, B routine, C missing/stale labs, D stale decision → HOLD, E both presets + toggles, F/L cross-tenant, cross-patient and guessed-ID access + doctor bypass, G passport expired/revoked/replayed/cross-tenant, H SIIM 429/403/503, I fabricated references, injected instructions and disallowed tools, J out-of-library abstention, K urgent handoff; eGFR reference values; guided-demo deep-link whitelist. Claude and SIIM are mocked with `Http::fake`. |
| Live AI (real Claude calls) | `node scripts/live-ai-check.mjs` | **6/6 PASS** in live mode: patient chat (proposals, no clearance), technologist clearance question (clinician review + ACR source), hardware question (abstained), escalation draft, radiologist summary. Max 9 s per request. This run found two bugs, now fixed: escalation tools blocked; leaked markup in patient answers. |
| Browser E2E, both presets | `npm run e2e` | **PASS / PASS** with live Claude: São Paulo (standing protocol: escalation → decision → close) and Demo Medical Center (physician-first: radiologist assigns → safety check → close). |
| UI check | `npm run ui-check` | **12/12** pages for every role render with no console errors. |
| Production smoke | `bash scripts/smoke.sh` | **7/7 PASS** on https://radcentria.navesrdi.com: 200, banner, no debug, `/.env` blocked (mod_security 406, no content), HTTP→HTTPS 301 with path and query kept, `/.well-known/` reachable for AutoSSL, `/up` healthy. Let's Encrypt certificate valid until 2027-02-27. |

## Known limitations

- The rule set and evidence summaries are **drafts** pending clinician review; thresholds must be confirmed against the current ACR Manual edition.
- Protocols are synthetic; acquisition parameters are intentionally not provided.
- Decisions and acquisition are **simulated**. There are no orders, no medication advice and no scheduling.
- Demo users enter through one-click demo mode; production authentication and identity proofing are out of scope.
- Adult CT with IV iodinated contrast only. No MR safety, pediatrics or gadolinium.
- English UI only.
- SIIM FHIR has been verified only against mocked responses and the offline path; live reads need a team member's `SIIM_API_KEY` (expires Dec 2, 2026, 18:00 CT).
- With live AI, the patient-chat wording varies between runs; safety behavior is enforced by the deterministic rules and server-side validation, not by the wording.

## Docs

[Demo script](docs/DEMO.md) · [Brief](docs/BRIEF.md) · [Decisions](docs/DECISIONS.md) · [Progress](docs/PROGRESS.md) · [Clinical review checklist](docs/REVIEW.md) · [Deploy](docs/DEPLOY.md) · [Environment](docs/ENVIRONMENT.md)
