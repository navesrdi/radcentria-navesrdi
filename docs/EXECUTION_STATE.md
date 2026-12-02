# Execution state — Final release candidate (2026-12-02)

> Historical checkpoint (before the 2026-12-02 unification into a single radiologist-led workflow; see
> [DECISIONS.md](DECISIONS.md) D83). References to "both presets" describe the earlier two workflow examples.

Checkpoint file for resuming work without re-planning. Previous sprint ("Road to 20/20") is in git history and in
[SPRINT.md](SPRINT.md).

Rules in force: no production deploy, no production reset, no destructive data operations, no force push, synthetic
data only, never approve clinical content (DRAFT stays DRAFT), additive migrations only. Live AI authorized for testing
up to US$ 10–25 (spent ≈ US$ 0.80).

## Baseline
- Production: `93d5548` (Road to 20/20, deployed by the team, smoke 11/11). Independent audit of `93d5548`: 16/20, NO GO.
- Candidate commits: `61a5012` (block 1) · `a0e6ed7` (block 2) · `aec34c2`, `e9f6e42` (block 5) · `14722ba` (block 3 + UX) ·
  `0f9c306` (live-AI calibration) · `3dc4463` (guide space, readiness wording) · final docs commit.

## Audit findings → status
| # | Finding | Status | Evidence |
|---|---|---|---|
| A1 | Incompatible / cancelled order still allowed acquisition | ✅ fixed | `OrderCaseIntegrityTest` (6), race test |
| A2 | Stale catalog approval, two decisions on the same version, SQLITE_BUSY | ✅ fixed | `OrderCaseIntegrityTest`, `ReleaseCandidateConcurrencyTest` (real processes) |
| A3 | Contrast misread, ES conflict missed, head CT with contrast → NC protocol, FHIR proposal as order | ✅ fixed | `OrderInterpretationRcTest` (24 unseen phrasings EN/PT/ES) |
| A4 | Urgent alert orphaned after cancellation | ✅ fixed | `UrgentAfterCancellationTest` (both presets + race) |
| A5 | Orders / care tasks wider than case assignment | ✅ fixed | `AssignmentAccessTest` |
| B2 (Marie) | MRI with gadolinium given "no contrast / ct-iodinated" | ✅ fixed | `MarieContextTest`, live T3/R5 |
| B1 | Guide covered AfterSign Send at 390 px | ✅ fixed | `scenario-acceptance.mjs` (real clicks, guide open) |
| B2 | Guide not contextual (protocol / routine) | ✅ fixed | `GuideContextTest` |
| B3 | AfterSign "complete" before receipt | ✅ fixed | `GuideContextTest`, acceptance |
| B4 | Prior exams / past urgency / old injury prevailing; keyword urgency | ✅ fixed (deterministic) | `OrderInterpretationRcTest`, `GuideContextTest` (chat rule) |
| B5 | WAL-less emergency copy, /tmp bootstrap root, rollback calling `db:verify` | ✅ fixed | `scripts/deploy-drill.sh` 23/23 |
| B6 | Adversarial regression tests | ✅ | 330 Pest tests incl. 4 real-process races |

UX round: patient page (one primary action, progressive disclosure), "Need help now?" (question / talk to the team /
urgent with explicit confirmation), nurse next action after resolution, guide reserves its own space, readiness card
in words, Marie answers proportional and free of internal codes (live calibration 12/23 → 23/23).

## Not done (by decision)
- LLM order extraction (optional; P0 first). Impact Lab, Wallet, DICOMweb (out of scope by brief).
- Full design-system pass on every professional screen (patient page and guide redesigned; staff screens got targeted
  fixes only).

## Next exact step
Team: deploy with the NEW scripts ([DEPLOY.md](DEPLOY.md) §0), production smoke (now 12 checks), walk the six scenarios on
the live site, clinical review of [REVIEW.md](REVIEW.md) §K.
