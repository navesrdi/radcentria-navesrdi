# Self-assessment against the RSNA judging criteria (evidence-based, not a score claim)

Updated 2026-12-02 for the release candidate (after an independent audit scored the deployed `93d5548` 16/20, NO GO), from the perspective of a skeptical judge. Estimates are
ours; they exist to find weaknesses before judges do.

> Note (2026-12-02): RadCentria now presents one clinical workflow (patient-centered, radiologist-led, AI-assisted; D83)
> at one fictitious institution. The estimates and audit scores below were made before that unification and before
> Marie's protocol recommendation; they are kept as a record.

## 1. Relevance to Medical Imaging — estimate 4.5 / 5
**Evidence:** the whole product is the imaging journey: requisition interpreted in context (modality, region, side,
contrast, clinical question), protocol proposal from the institution catalog with adaptations (mesial temporal lobes
for suspected encephalitis, renal questions told apart, mortise view only for acute injury), contrast and MRI safety
screening, radiologist decisions with per-finding review, simulated acquisition, signed report, AfterSign follow-up.
The radiologist is the decision-maker at every clinical gate.
**What stops a 5:** protocol content is DRAFT (not reviewed); no image data (DICOMweb) is shown; interpretation is
rule-based, so a radiologist judge may test phrasing it does not cover.

## 2. Applicability — estimate 4 / 5
**Evidence:** one radiologist-led workflow (acquisition only after a valid radiologist authorization and satisfied
safety requirements; material changes return the case for review); institution policy settings (consent, who resolves
urgent alerts) with per-case policy versions; runs on commodity PHP hosting; FHIR R5 Patient / ImagingStudy / ServiceRequest (live read-only + labeled
fixtures); three languages; accessibility checks; isolated sandboxes for concurrent visitors.
**What stops a 5:** no real EHR/RIS connector, no production authentication, synthetic facility data, no patient-facing
consent, translations not natively reviewed.

## 3. Originality & Creativity — estimate 4.5 / 5
**Evidence:** one longitudinal case shared by patient, nurse, technologist, radiologist and requesting physician; the
Imaging Passport handoff; Marie as one role-aware assistant whose answers separate conversation, grounding and audit;
AfterSign closing the loop after the signature; an urgent-alert lifecycle that respects institutional policy; order
changes that invalidate decisions on the linked case.
**What stops a 5:** several elements exist individually in commercial products; the novelty is the integration, which
judges must experience end to end (hence the guided scenarios).

## 4. Execution & Integration — estimate 4 / 5 (audit: 3 / 5 on `93d5548`)
**Evidence (release candidate):** every reproduced P0 of the audit fixed at the root (order ↔ plan ↔ acquisition
checked on the current state at every dependent transition; current-catalog approvals with version compare-and-swap;
bounded SQLITE_BUSY recovery; urgent alerts actionable after cancellation; case-assignment access). Pest 330 tests
(6,700+ assertions) including 4 races with real PHP processes; browser E2E, urgent, AfterSign at 390 px with the guide
open, role switch, Marie EN/pt-BR, accessibility, responsive, MRI, QR, languages, and a 10-run scenario acceptance from
the landing — all on an isolated database. Live AI battery: Marie 23/23 after calibration, AfterSign 8/8 (≈ US$ 0.80).
Deploy/rollback rehearsed on a disposable clone (23/23).
**What stops a 5:** not deployed yet; the live-AI battery is smoke-level; staff screens got targeted fixes rather than a
full redesign; the order interpreter is deterministic.

## Highest-risk moments in a live judging session
1. A judge types an unusual requisition → mitigated: unknown/conflicting become questions, never filled in.
2. Live AI unavailable → the labeled offline mode keeps every flow working.
3. A judge opens an old tab or presses Back after switching role → the app returns to the current role's view.
4. A judge presses "Need help now?" → the urgent panel guides the nurse; the guide shows which role may resolve under
   institution policy.
