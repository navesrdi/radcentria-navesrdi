# Known limitations (prioritized)

Updated 2026-12-02, final release candidate. Nothing here is hidden from judges: the product labels what is simulated,
DRAFT or planned.

## P1 — tell judges when relevant
1. **Clinical content is DRAFT.** Rule sets (CT iodinated contrast, MRI safety), protocol adaptations, evidence summaries,
   synthetic reports and patient wording await review by the team radiologists ([REVIEW.md](REVIEW.md)). No clinical
   validation is claimed.
2. **Order interpretation is deterministic** (keyword and clause rules in EN/PT/ES: negation, history, uncertainty,
   laterality per clause). It is not a language model; unusual phrasing can be missed. Unknown or conflicting data is
   always surfaced as a question, never filled in. The optional LLM extraction path described in the brief (§6.2) was
   **not** built this sprint.
3. **Simulated clinical actions.** Decisions, acquisition, reports and communications are simulated inside the platform
   (labeled demo inbox); nothing is sent outside. Urgent alerts notify nobody outside the platform.
4. **Live AI was exercised on a smoke-level battery only** (23 Marie cases + 8 AfterSign reports, synthetic, ≈ US$ 0.80;
   [MARIE_EVAL.md](MARIE_EVAL.md)). Deterministic checks, not a validation. Live latency varied up to 23 s; a slow API step
   falls back to the labeled offline mode.
4b. **Marie's protocol recommendation is decision support only.** It chooses among the institution's approved demo
    protocols compatible with the case (today CT; MR, US and XR bases are DRAFT and never recommended), is validated on the
    server and falls back to a labeled deterministic suggestion. The protocol catalog is synthetic and its clinical content
    is DRAFT; the radiologist always decides.
5. **Facility guidance is synthetic** and configured through institution settings; there is no admin form for it yet.

6b. **Staff screens** received targeted fixes (guide space, readiness wording, next action after an urgent alert), not
    the full design-system pass the patient page got. At 1280–1599 px the judge guide is a bottom sheet on staff screens.

## P2 — known gaps
6. No Impact Lab, institutional analytics dashboard, DICOMweb study viewer, wallet passes or push notifications.
7. Patient-facing consent flow not built (consent is staff-documented when the institution policy requires it).
8. Wait-time / operational status beyond the recorded care-timeline stages is not shown (nothing is estimated).
9. SIIM requests are not coordinated across PHP workers beyond the shared cache cooldown (4-in-flight respected by
   design, not enforced). The SIIM key expires Dec 2, 2026, 18:00 CT.
10. Order ↔ case link requires the order to match the case and its plan (patient when the order names one, modality,
    region, laterality, contrast). Free-text orders name no patient: identity is the linking professional's
    responsibility (recorded). No automatic case creation from an order. A cancelled linked order keeps blocking until a
    newer active order is linked.
11. Translations (pt-BR, es-419) were produced by the development agent and need native clinical review.
12. Accessibility verified by automated checks (axe, keyboard, 320 px, large text) — not by assistive-technology users.

## P3 — after the competition
13. Production authentication / identity proofing, real EHR/RIS connectors, OCR of scanned orders, institution-level
    protocol catalog editing, multi-site configuration.
