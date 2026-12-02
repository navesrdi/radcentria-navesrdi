# Next sprint — candidates (ordered)

1. **Deploy this sprint** (team action): 3 additive migrations, see [DEPLOY.md](DEPLOY.md) §0. Then production smoke and
   one judge walkthrough per scenario on the live site.
2. **Clinical review** of [REVIEW.md](REVIEW.md) §I and §J by Guilherme and Victor (urgent policy defaults, order
   interpretation rules, renal question split, mortise rule, facility wording).
3. **Live AI smoke** (needs explicit authorization for paid calls): one short Marie run per role and one AfterSign
   extraction, recorded with token counts.
4. **Optional LLM order extraction** (§6.2): structured output, verbatim-excerpt validation, disagreement with the
   deterministic interpreter → "conflicting", deterministic fallback labeled.
5. **Admin form for facility guidance** and educational material per institution.
6. **Impact Lab** from recorded events only (orders reviewed, conflicts detected, alerts handled, follow-ups closed) —
   no invented outcome metrics.
7. Patient-facing consent with document versioning; operational status with real timestamps.
