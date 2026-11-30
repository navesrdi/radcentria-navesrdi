# Clinical review — everything that needs the radiologist

Everything below is **DRAFT**, written by the coding agent from the cited sources and **not clinically approved**. The app shows "pending clinical approval" wherever it is used. Mark each item ✅ approve / ✏️ change (write the change) / ❌ remove, then tell the agent; it will apply edits, set `status` to `APPROVED`/`REVIEWED` with your name and date, and re-run the tests.

Estimated time: ~30 min. Sections A and B matter most.

---

## A. Screening rule set `ct-iodinated v1`

File: `app/Domain/Screening/RuleSets/ct_iodinated_v1.php`. Rules are evaluated in code, never by the AI. Status priority: URGENT_HANDOFF > OUT_OF_SCOPE > CLINICIAN_REVIEW_REQUIRED > INFORMATION_REQUIRED > SCREENING_COMPLETE. "SCREENING_COMPLETE" means no flags among the evaluated rules, not permission to inject.

**Thresholds** (to confirm against the current ACR Manual edition):
- [ ] eGFR review threshold: **< 30 mL/min/1.73 m²**
- [ ] Age that counts as a renal risk factor: **> 60**
- [ ] Adult minimum age for this rule set: **18**

| # | Rule id | Fires when | Outcome | Source (catalog id) | Review |
|---|---|---|---|---|---|
| 1 | `scope.exam` | exam is not CT with IV iodinated contrast | OUT_OF_SCOPE | — | [ ] |
| 2 | `scope.adult` | age < 18 | OUT_OF_SCOPE | niddk-egfr-adults | [ ] |
| 3 | `safety.urgent` | urgent symptoms reported = yes | URGENT_HANDOFF | — | [ ] |
| 4 | `required.unanswered` | any required checklist item not answered (prior reaction, kidney disease, dialysis, diabetes, metformin, treated hypertension; pregnancy if female) | INFORMATION_REQUIRED | — | [ ] |
| 5 | `allergy.prior_reaction` | prior contrast reaction = yes | CLINICIAN_REVIEW_REQUIRED | acr-contrast-allergic-like, acr-contrast-premedication | [ ] |
| 6 | `allergy.prior_reaction_unknown` | prior contrast reaction = unknown | INFORMATION_REQUIRED | acr-contrast-allergic-like | [ ] |
| 7 | `allergy.details_incomplete` | prior reaction = yes and (severity missing/unknown or details missing) | INFORMATION_REQUIRED | acr-contrast-allergic-like | [ ] |
| 8 | `renal.dialysis` | dialysis = yes | CLINICIAN_REVIEW_REQUIRED | acr-contrast-pc-aki | [ ] |
| 9 | `renal.aki` | AKI suspected/recent = yes (staff item) | CLINICIAN_REVIEW_REQUIRED | acr-contrast-pc-aki | [ ] |
| 10 | `renal.risk_without_recent_egfr` | any renal risk factor (age > 60, kidney disease, diabetes, metformin, treated hypertension) and eGFR not "ok" (missing, stale, unreliable) | INFORMATION_REQUIRED | acr-contrast-pc-aki, niddk-egfr-adults | [ ] |
| 11 | `renal.unknown_history` | kidney disease or dialysis = unknown and no recent eGFR | INFORMATION_REQUIRED | acr-contrast-pc-aki | [ ] |
| 12 | `renal.egfr_below_threshold` | recent eGFR < 30 | CLINICIAN_REVIEW_REQUIRED | acr-contrast-pc-aki, niddk-egfr-adults | [ ] |
| 13 | `medication.metformin_renal` | metformin = yes and (AKI = yes or eGFR < 30) | CLINICIAN_REVIEW_REQUIRED (no medication advice is ever given) | acr-contrast-metformin | [ ] |
| 14 | `pregnancy.possible` | female and pregnancy = yes | CLINICIAN_REVIEW_REQUIRED | acr-contrast-pregnancy | [ ] |
| 15 | `pregnancy.unknown` | female and pregnancy = unknown | INFORMATION_REQUIRED | acr-contrast-pregnancy | [ ] |

**eGFR:** race-free CKD-EPI 2021 (NIDDK), adults only, unit-tested. Status is `unreliable` (eGFR shown but not used) with AKI or dialysis. eGFR is never an authorization by itself.

**Questions for you:**
- [ ] Does asthma or another allergy (e.g. a prior reaction to gadolinium) need its own rule, or is it fine to leave it out of v1? (Left out on purpose: lower risk and the ACR guidance on premedication is nuanced.)
- [ ] Is the renal risk-factor list complete enough for a demo?
- [ ] Is it right that, under the "any flag" trigger, *any* CLINICIAN_REVIEW finding blocks the technologist's routine safety check until there's a non-stale radiologist decision?

## B. Evidence cards (8)

File: `database/seeders/data/evidence.json`. Each card has a short paraphrased summary plus limitations. Every URL returned HTTP 200 on 2026-11-30. For the ACR cards, please confirm the **current edition year** (the ACR page doesn't name one; the cards say "current online edition").

| id | Title | Check summary is accurate | Review |
|---|---|---|---|
| acr-contrast-allergic-like | Allergic-like and physiologic reactions to iodinated contrast | prior allergic-like reaction = strongest risk factor; other allergies/asthma = smaller increase | [ ] |
| acr-contrast-premedication | Patient selection and preparation — premedication | options: alternative exam, different agent, steroid + antihistamine premedication; breakthrough reactions occur; physician decides | [ ] |
| acr-contrast-pc-aki | Post-contrast AKI / CIN in adults | eGFR < 30 (not on dialysis) or AKI = higher risk; risk-factor list for renal screening; eGFR unreliable in AKI | [ ] |
| acr-contrast-metformin | Metformin | AKI or eGFR < 30 → temporarily withhold and reassess (clinical team decides); eGFR ≥ 30 without AKI → generally no need to stop | [ ] |
| acr-contrast-pregnancy | Contrast in pregnant or potentially pregnant patients | crosses placenta; use when needed and not otherwise obtainable, after documented risk–benefit discussion | [ ] |
| niddk-egfr-adults | Estimating GFR in adults — CKD-EPI 2021 | race-free equation; stable creatinine assumed; inaccurate in AKI or unusual muscle mass | [ ] |
| radiologyinfo-contrast | Contrast materials (patient) | plain-language info; warm feeling/metallic taste can be normal; what to tell staff | [ ] |
| radiologyinfo-ct-abdomen | CT abdomen and pelvis (patient) | preparation: clothing, metal, eating/drinking per site; what to tell staff | [ ] |

## C. Site-specific placeholders (the institution should set these)

- [ ] Lab recency window for creatinine: **30 days** (demo placeholder, not an ACR value). Shown in Admin.
- [ ] Imaging Passport validity: **72 hours**.
- [ ] The three synthetic protocols (`CT-AP-IV`, `CT-AP-NC`, `CT-HEAD-NC`) are labeled "Demo protocol — synthetic", with acquisition parameters "site-defined — not provided".

## D. Patient-facing wording

File: `app/Domain/Cases/FactCatalog.php` (questions), `app/Domain/Agent/Prompts.php` (assistant instructions).
- [ ] The 8 pre-screening questions (shown on the patient page) are clear and in plain language.
- [ ] Urgent-symptom phrases that trigger the immediate "Tell the staff now / seek emergency care" banner (deterministic, before any AI): can't breathe / trouble or difficulty breathing / short of breath / chest pain / throat swelling or closing / swollen lips, tongue or face / fainting or passing out / anaphylaxis (plus "falta de ar", "dor no peito"). Anything to add?
- [ ] The urgent banner text (patient page).

## E. Workflow choices made by the agent (reversible)

- [ ] **Decline** by the radiologist → the case moves to CANCELED.
- [ ] **Request information** → INFORMATION_REQUIRED; the nurse supplies it and the case returns to the same escalation.
- [ ] Physician-first preset: the radiologist's protocol assignment (with a required rationale) counts as the physician review, so the technologist's safety check can pass afterwards. It becomes stale if new safety information arrives.
- [ ] Any safety-relevant fact added after a decision (or once the case is ready for acquisition) → the decision is marked stale and the case goes to HOLD.
- [ ] The nurse must confirm or correct every patient-reported safety item before routing onward. "Unknown" can stay unknown; uncertainty is preserved.

---

_Reviewer:_ ______________________  _Date:_ ____________
