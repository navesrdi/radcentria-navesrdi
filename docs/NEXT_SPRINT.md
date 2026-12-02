# Next sprint — candidates (ordered)

1. **Deploy the release candidate** (team action) with the NEW scripts: [DEPLOY.md](DEPLOY.md) §0 (`RC_APP_DIR=… bash /tmp/rc-deploy.sh`),
   then production smoke and one walkthrough per scenario on the live site.
2. **Clinical review** of [REVIEW.md](REVIEW.md) §I, §J and §K by Guilherme and Victor.
3. **Independent re-audit** using [REVIEW.md](REVIEW.md) §L.
4. Staff screens: the same design pass the patient page got (three levels: essential / expandable / audit).
5. Optional LLM order extraction behind the deterministic interpreter (structured output with verbatim excerpts;
   disagreement → "conflicting"); only with its own eval and no regression.
6. Admin form for facility guidance; patient-facing consent with document versioning; Impact Lab from recorded events.
