# Known limitations (prioritized)

Updated 2026-12-01, "Road to 20/20" sprint. Nothing here is hidden from judges: the product labels what is simulated,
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
4. **Live AI was not exercised this sprint** (no new paid calls were authorized). Marie runs in the labeled offline mode;
   live paths are covered by mocked tests only.
5. **Facility guidance is synthetic** and configured through institution settings; there is no admin form for it yet.

## P2 — known gaps
6. No Impact Lab, institutional analytics dashboard, DICOMweb study viewer, wallet passes or push notifications.
7. Patient-facing consent flow not built (consent is staff-documented when the institution policy requires it).
8. Wait-time / operational status beyond the recorded care-timeline stages is not shown (nothing is estimated).
9. SIIM requests are not coordinated across PHP workers beyond the shared cache cooldown (4-in-flight respected by
   design, not enforced). The SIIM key expires Dec 2, 2026, 18:00 CT.
10. Order ↔ case link requires matching modality and region; a requisition for a different exam must be linked to its
    own case (no automatic case creation from an order).
11. Translations (pt-BR, es-419) were produced by the development agent and need native clinical review.
12. Accessibility verified by automated checks (axe, keyboard, 320 px, large text) — not by assistive-technology users.

## P3 — after the competition
13. Production authentication / identity proofing, real EHR/RIS connectors, OCR of scanned orders, institution-level
    protocol catalog editing, multi-site configuration.
