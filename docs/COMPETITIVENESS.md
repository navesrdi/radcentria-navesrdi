# Self-assessment against the RSNA judging criteria (evidence-based, not a score claim)

Written 2026-12-01 at the end of the "Road to 20/20" sprint, from the perspective of a skeptical judge. Estimates are
ours; they exist to find weaknesses before judges do.

## 1. Relevance to Medical Imaging — estimate 4.5 / 5
**Evidence:** the whole product is the imaging journey: requisition interpreted in context (modality, region, side,
contrast, clinical question), protocol proposal from the institution catalog with adaptations (mesial temporal lobes
for suspected encephalitis, renal questions told apart, mortise view only for acute injury), contrast and MRI safety
screening, radiologist decisions with per-finding review, simulated acquisition, signed report, AfterSign follow-up.
The radiologist is the decision-maker at every clinical gate.
**What stops a 5:** protocol content is DRAFT (not reviewed); no image data (DICOMweb) is shown; interpretation is
rule-based, so a radiologist judge may test phrasing it does not cover.

## 2. Applicability — estimate 4 / 5
**Evidence:** two institutional workflow examples (physician-first, standing protocol) from one engine; admin policies
(nursing verification, protocol actor, review triggers, consent, who resolves urgent alerts) with per-case policy
versions; runs on commodity PHP hosting; FHIR R5 Patient / ImagingStudy / ServiceRequest (live read-only + labeled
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

## 4. Execution & Integration — estimate 4 / 5
**Evidence:** Pest 261 tests (5,933 assertions), browser E2E for both presets, role-switch (38 checks), urgent handoff,
Marie presentation, QR, MRI, accessibility (66 automated checks), responsive and UI checks — all run locally against an
isolated database with AI offline; static checks clean. Production smoke 10/10 at the previous deploy.
**What stops a 5:** this sprint is **not deployed** yet; live AI not exercised this sprint; some flows (facility
editing, consent for patients, Impact Lab) are absent; the deterministic interpreter is not an LLM.

## Highest-risk moments in a live judging session
1. A judge types an unusual requisition → mitigated: unknown/conflicting become questions, never filled in.
2. Live AI unavailable → the labeled offline mode keeps every flow working.
3. A judge opens an old tab or presses Back after switching role → the app returns to the current role's view.
4. A judge presses "I have symptoms now" → the urgent panel guides the nurse; physician-first requires the radiologist.
