# Clinical review — everything that needs the radiologist

Everything below is **DRAFT**, written by the coding agent from the cited sources and **not clinically approved**. The app shows "pending clinical approval" wherever it is used. Mark each item ✅ approve / ✏️ change (write the change) / ❌ remove, then tell the agent; it will apply edits, set `status` to `APPROVED`/`REVIEWED` with your name and date, and re-run the tests.

Estimated time: ~30 min. Sections A and B matter most.

> Update 2026-12-02: RadCentria now has one clinical workflow (patient-centered, radiologist-led, AI-assisted;
> [DECISIONS.md](DECISIONS.md) D83). Items written for the earlier two workflow examples (standing protocol /
> physician-first, country-style institutions) are marked historical below; audit records are kept as written.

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
- [ ] Partial birth dates from FHIR (year or year-month only): the age is a range; age > 60 uses the upper bound, adult check the lower bound, and eGFR is not computed without an exact age. FHIR administrative gender is not used as clinical sex: staff record "Sex for clinical calculations" before eGFR can be computed.
- [ ] Imaging Passport validity: **72 hours**.
- [ ] The three synthetic protocols (`CT-AP-IV`, `CT-AP-NC`, `CT-HEAD-NC`) are labeled "Demo protocol — synthetic", with acquisition parameters "site-defined — not provided".

## D. Patient-facing wording

File: `app/Domain/Cases/FactCatalog.php` (questions), `app/Domain/Agent/Prompts.php` (assistant instructions).
- [ ] The 8 pre-screening questions (shown on the patient page) are clear and in plain language.
- [ ] Urgent-symptom phrases that trigger the immediate "Tell the staff now / seek emergency care" banner (deterministic, before any AI): can't breathe / trouble or difficulty breathing / short of breath / chest pain / throat swelling or closing / swollen lips, tongue or face / fainting or passing out / anaphylaxis (plus "falta de ar", "dor no peito"). Anything to add?
- [ ] The urgent banner text (patient page).
- [ ] The always-visible **"I have symptoms now"** button and its text, including the example emergency numbers (911 US, 192 SAMU Brazil).
- [ ] Chat detector (sprint 2.6): a symptom phrase with a clear past marker ("ten years ago", "last year", "history of"…) does **not** raise an alert (it shows a reminder of the button); ambiguous phrasing counts as current. Review the marker lists in `app/Domain/Safety/UrgencyService.php`.
- [ ] Patient replies containing clearance-like wording ("you're cleared", "it's safe to have"…) are replaced by a neutral fallback (`AgentRunner::CLEARANCE_PATTERN`).
- [ ] Patient preparation cards are labeled "draft, not yet clinically reviewed" until each card is REVIEWED.

## F. AfterSign Lite (sprint Block 4)

- [ ] The two synthetic reports (`app/Domain/AfterSign/SyntheticReports.php`) are plausible and clearly synthetic (renal lesion → ultrasound in 3 months; amendment → simple cyst, no follow-up).
- [ ] Extraction rules: sentences with "recommend / follow-up / suggest / advise / correlation / consider / refer"; negations ("no follow-up is required") excluded; intervals copied only when stated.
- [ ] Follow-up responsibility options: referring physician, radiology nurse navigator, radiologist.
- [ ] Due date suggestion only for a single explicit interval ("in 3 months" → signed date + 3 months); ranges are left to the clinician.
- [ ] Default patient message wording ("Your radiology report recommends … Your care team will contact you about next steps").
- [ ] Release policy: the report text reaches the patient portal only after the radiologist presses "Release" (simulated institutional policy).

## E. Workflow choices made by the agent (reversible)

- [ ] **Decline** by the radiologist → the case moves to CANCELED.
- [ ] **Request information** → INFORMATION_REQUIRED; the nurse supplies it and the case returns to the same escalation.
- [ ] *(Historical — before the 2026-12-02 unification into a single radiologist-led workflow.)* ~~Physician-first: a routine protocol assignment counts as the physician review~~ — **changed in the sprint (audit 2.1)**: a routine assignment never resolves a clinical exception. When screening flags exist, the radiologist must record an explicit decision (approve / modify protocol, with rationale); the routine assignment is blocked.
- [ ] Protocol compatibility (sprint 2.1): a protocol must match the order's modality and anatomical region; its contrast must match the order, except through a radiologist's "modify protocol" decision (e.g. CT-AP-IV order → CT-AP-NC). Is that the right rule?
- [ ] Urgent alerts (sprint 2.6): an open alert blocks nursing completion, protocol selection, approve/modify decisions, safety check, acquisition and closing. Only a **nurse or radiologist** can resolve it, with a written assessment; resolving does not clear a HOLD (a fresh radiologist decision is still required). Are these the right roles?
- [ ] Unknown answers (sprint 2.2): default outcome **INFORMATION_REQUIRED** for `allergy.prior_reaction_unknown`, `allergy.details_incomplete`, `renal.unknown_history`, `pregnancy.unknown`; Admin can switch each to CLINICIAN_REVIEW_REQUIRED (never to clearance). Unknown-derived review findings always need the radiologist, even in "specific flags" mode.
- [ ] Any safety-relevant fact added after a decision (or once the case is ready for acquisition) → the decision is marked stale and the case goes to HOLD.
- [ ] The nurse must confirm or correct every patient-reported safety item before routing onward. "Unknown" can stay unknown; uncertainty is preserved.

---

_Reviewer:_ ______________________  _Date:_ ____________

## G. Sprint 4.0 — items that need clinical review

**Translations (pt-BR, es-419).** Every UI string, rule message, preparation notice, patient message template and offline-mode reply was translated by the development agent. These translations are **DRAFT**, like the content they translate. Translation is not clinical approval and does not change the DRAFT status of any rule or source.
- [ ] Review the Portuguese and Spanish wording of the 16 rule messages and the checklist questions (`lang/pt_BR.json`, `lang/es_419.json`, keys starting with the English text in `app/Domain/Screening/RuleSets/ct_iodinated_v1.php` and `app/Domain/Cases/FactCatalog.php`).
- [ ] Review the patient-facing urgent texts ("I have symptoms now", emergency banner) in both languages. Emergency numbers stay as examples (911 US, 192 Brazil).
- [ ] Decide whether "pré-triagem" / "evaluación previa" are the right terms for pre-screening at your sites.
- Reports, clinician-approved communications, chat history and evidence titles/excerpts are never machine-translated; they are shown in the language they were written in.

**Multilingual safety patterns (deterministic).**
- [ ] `UrgencyService::SYMPTOM_PATTERN`, `PAST_PATTERN` and `PRESENT_PATTERN` now include Portuguese and Spanish phrases. Ambiguous phrasing still counts as current. Review the phrase lists for gaps.
- [ ] `AgentRunner::CLEARANCE_PATTERN` blocks clearance-like wording in PT and ES ("você está liberado", "puede recibir el contraste con seguridad", …). Review for gaps.

**Marie.**
- [ ] Identity text: "Marie — named in tribute to Marie Skłodowska-Curie… Marie is software, not a person or a clinician." Confirm the wording is acceptable for patients.
- [ ] Role subtitles (Your Imaging Care Assistant, Clinical Screening Assistant, Imaging Protocol Assistant, Clinical Evidence Assistant, Care Continuity Assistant).
- Live check (7 real calls): the Spanish reply rendered "DRAFT" as "BORRADOR pendiente de aprobación clínica". The status remains identified; decide whether the literal "DRAFT" label must be kept in every language.

**Multimodality placeholders.**
- [ ] `MR-BRAIN-DRAFT`, `US-ABD-DRAFT`, `XR-CHEST-DRAFT` are synthetic structure examples with no clinical content. They stay DRAFT, unselectable and invisible to Marie until real institutional protocols are written and approved.
- [ ] MRI safety, gadolinium-based contrast, radiography positioning and ultrasound preparation are **planned only**. Each needs an institutional policy and verifiable sources before any rule is written.

**Care timeline.**
- [ ] Patients see "Your care team" as the next owner and simplified stage names. Confirm that showing "Report: being prepared" before release is acceptable under your result-release policy.

## H. Sprint 5.0 — items that need clinical review

1. **Unknown answers** (`required.unknown_answer`): which unknowns a recent eGFR may cover (currently kidney disease, diabetes, treated hypertension; metformin only with eGFR ≥ 30 and AKI = no; never dialysis or AKI).
2. **Mandatory review set**: every CLINICIAN_REVIEW rule (prior reaction, dialysis, AKI, eGFR < 30, metformin + renal, possible pregnancy) can no longer be waived by an institution toggle. Confirm.
3. **Conflicting answers** (`facts.conflicting`): a yes/no disagreement between sources blocks until staff confirm one value.
4. **MRI safety rule set (DRAFT)**: implant must be recorded; exact make and model; status transcribed from documentation; MR Unsafe blocks in-app; MR Conditional requires conditions + local scanner, verification by the MR safety reviewer (radiologist in the demo) and an explicit radiologist decision; metal fragments → review per local policy. Wording of patient MRI questions and "why we ask" texts.
5. **Gadolinium (experimental)**: one mandatory radiologist decision per order; prior GBCA reaction question.
6. **Patient education texts** in the portal ("About your exam", "What to expect", FAQ) are generic and DRAFT; preparation explicitly deferred to the imaging center.
7. **Urgent-symptom examples** shown in the FAQ and help text (trouble breathing, chest pain, swelling of face/throat, feeling faint).
8. **Translations** added this round (pt-BR / es-419), including MRI terminology (MR Safe / MR Conditional / MR Unsafe kept in English as labeling terms).
9. **AfterSign PT/ES extraction patterns** (recommendation verbs, negations, intervals).
10. **Creator name**: confirm "Victor Guerra Martins" (addendum) vs "Vitor Guerra" (earlier materials).

## I. Orchestration round — structured review checklist (Guilherme Naves de Lima Alves and Victor Guerra Martins)

| # | Item | Current text / rule | Source & edition | Limitations | Expected behavior | Test | Reviewer decision |
|---|---|---|---|---|---|---|---|
| I1 | Scenario A adaptation | "Targeted coverage of the mesial temporal lobes (for example coronal T2/FLAIR and DWI) … not a temporal bone protocol" | ACR MRI accreditation, head & neck module (link-only, accessed 2026-12-01) | Accreditation ≠ institutional protocol; no parameters | Shown as DRAFT suggestion; MR base protocol stays DRAFT and unusable | `OrderIntelligenceTest` A | ☐ approve ☐ edit ☐ reject |
| I2 | Scenario B divergence | "Base single-phase protocol may not answer this question … route to the radiologist" | none (workflow rule) | No phases/contrast chosen | Always routed to the radiologist | `OrderIntelligenceTest` B | ☐ |
| I3 | Scenario C mortise view | "May be discussed as a complement" | none | No reviewed XR protocol | Discussion only, no base protocol | `OrderIntelligenceTest` C/D | ☐ |
| I4 | Order interpretation | Modality/region/contrast from the exam line; hypotheses stay hypotheses; never infer sex, eGFR, pregnancy, allergies, laterality, contrast authorization | — | Deterministic keyword rules (EN/PT/ES) | Unknown/conflicting → questions, no proposal | `OrderIntelligenceTest` E/F | ☐ |
| I5 | Consent policy | Off by default; when on: staff-documented "given", newer than the latest radiologist decision | — | No patient-facing consent flow; no legal validity claimed | Acquisition blocked otherwise | `AuditR02R11Test` R04 | ☐ |
| I6 | AfterSign extraction | Past events skipped; "if symptoms…" → needs clarification; "no follow-up" needs explicit radiologist confirmation | — | Keyword rules | Never auto-closes follow-up | `AuditR02R11Test` R08 | ☐ |
| I7 | MRI Conditional verification | Reviewer attests conditions checked against the local scanner | ACR MR Safety 2026; FDA MR labeling (Oct 2023) | App cannot compute the match | Verification refused without attestation | `MriSafetyTest` | ☐ |
| I8 | Explicit decision ticks | Every open finding ticked by the radiologist | — | — | Missing/partial/unknown ticks refused | `Sprint5ClinicalTest` | ☐ |
| I9 | New translations | Orders, readiness, consent, landing | — | Agent-produced | DRAFT until native clinical review | `I18nTest` | ☐ |

## J. Road to 20/20 — review checklist (Guilherme Naves de Lima Alves and Victor Guerra Martins)

| # | Item | Current rule / text | Expected behavior | Test | Reviewer decision |
|---|---|---|---|---|---|
| J1 | Urgent alert lifecycle | Acknowledge → in-person assessment + action taken → (physician review) → resolution with justification | Acknowledging or referring never resolves; resolution needs an assessment; other blockers stay | `UrgentLifecycleTest` | ☐ approve ☐ edit ☐ reject |
| J2 | Default resolver policy | *(Historical — before the 2026-12-02 unification into a single radiologist-led workflow.)* Brazil-style example: nurse or radiologist; US-style example: radiologist only (both configurable). **Open question:** confirm the single default resolver policy for the unified workflow | Matches the examples you want to show; never presented as national rules | `UrgentLifecycleTest` | ☐ |
| J3 | Contrast not stated | CT with distinct contrast / non-contrast bases → no base chosen, question to the requester | Absence ≠ request, absence ≠ "no contrast" | `OrderIntelligenceTest` | ☐ |
| J4 | Clause context | Negated ("no clinical suspicion of…"), historical ("previous…", "history of…") clauses never trigger adaptations or set laterality | Correct for the brief's examples; tell us phrasings to add | `OrderIntelligenceTest` | ☐ |
| J5 | Renal questions | Mass characterization / suspected stone / hematuria / known-lesion follow-up shown as different questions; none chooses phases or contrast | Wording acceptable | `OrderIntelligenceTest` | ☐ |
| J6 | Mortise view | Suggested for discussion only when an acute injury is documented in a current clause | Rule acceptable | `OrderIntelligenceTest` | ☐ |
| J7 | Linked order change | Modality / region / laterality / contrast change after linking → decision stale + radiologist review | Fields list complete? | `OrderIntelligenceTest` | ☐ |
| J8 | Marie levels | Default: answer + next step + actions; "Why this guidance?": facts, unknowns, open items, sources; audit for staff | Nothing clinically important hidden by default | `scripts/marie-check.mjs` | ☐ |
| J9 | Patient texts | My Questions, "where to go", calendar wording (synthetic facility) | Plain language, no promises | `PatientJourneyExtrasTest` | ☐ |
| J10 | New translations | Urgent, orders, Marie, scenarios, patient extras | DRAFT until native review | `I18nTest` | ☐ |

## K. Release candidate — clinical review checklist (Guilherme Naves de Lima Alves and Victor Guerra Martins)

Nothing below was approved by the development agent; every item stays DRAFT until you decide.

| # | Item | Current rule / text | Expected behavior | Test | Reviewer decision |
|---|---|---|---|---|---|
| K1 | Order ↔ plan compatibility | Linked order must match patient (when named), modality, region, laterality (conflict = unclear) and contrast; otherwise safety check, decision acknowledgement and acquisition are blocked | Fields complete? Is laterality-unknown acceptable for non-lateral exams? | `OrderCaseIntegrityTest` | ☐ approve ☐ edit ☐ reject |
| K2 | Contrast divergence | Order "no contrast" vs plan with contrast is accepted only after a radiologist "modify protocol" decision made after the order change, then explicit reconciliation | Right gate? | `OrderCaseIntegrityTest` | ☐ |
| K3 | Cancel / suspend | A cancelled or suspended linked order puts a ready case on hold and stales the decision; a newer active order supersedes it | Correct for your workflow? | `OrderCaseIntegrityTest` | ☐ |
| K4 | Consent after order change | Consent documented before a material order change must be confirmed again (only when consent is required) | Acceptable? | `OrderCaseIntegrityTest` | ☐ |
| K5 | Contrast wording | "with and without" = requested; "with or without", "if needed", "at the radiologist's discretion" = conflicting (ask); allergy / creatinine / prior-exam statements ignored for the request | Phrasings to add? | `OrderInterpretationRcTest` | ☐ |
| K6 | Base protocol vs stated contrast | No base protocol when the catalog has none matching the stated contrast (e.g. head CT with contrast) | Correct? | `OrderInterpretationRcTest` | ☐ |
| K7 | Urgent alert after cancellation | Stays open and resolvable; resolving never reopens the exam | Correct? | `UrgentAfterCancellationTest` | ☐ |
| K8 | Chat safety rule | Red flags in the present → alert without AI; negated ("no chest pain") or hypothetical ("what if I faint?") → no alert, Marie answers; the patient can always send an alert from "Need help now?" | Acceptable risk trade-off? | `GuideContextTest` | ☐ |
| K9 | "Need help now?" texts | Three paths; urgent path says to call the local emergency number and needs an explicit confirmation | Wording (EN/PT/ES) | manual | ☐ |
| K10 | Marie answer style | Answer first, ~80/~120 words, no internal codes, facts with source, one limitation | Nothing clinically important lost? | [MARIE_EVAL.md](MARIE_EVAL.md) | ☐ |
| K11 | AfterSign interval display | "in 6 months" shown as "6 months" (quote unchanged) | Acceptable? | `AfterSignTest` | ☐ |

## L. Checklist for an independent re-audit (release candidate)

Each line can be verified without the development agent (isolated database, AI offline unless stated):

1. `php artisan test` → 330 passed (includes 4 real-process race tests; they need `.env` for the app key).
2. A1: link a "without contrast" order to a READY contrast CT → refused; cancel a linked order at READY → case on HOLD;
   force the state to READY → `record_acquisition` refused ("cancelled").
3. A2: retire a protocol after its proposal → approval refused; approve twice with the same version → second gets
   "This case was updated by another professional…" (409 for JSON); `ReleaseCandidateConcurrencyTest`.
4. A3: "CT head with IV contrast not requested" → no contrast; "con contraste… Contraste: no" → conflicting; head CT with
   contrast → no base protocol; FHIR `active` + `proposal` → `not_actionable`, cannot be linked or approved.
5. A4: cancel a case with an open alert → still in the queue, resolvable, exam stays cancelled (both presets).
6. A5: another nurse of the same institution/sandbox, not assigned → no order detail, no care task.
7. Marie on MRI + gadolinium: `get_case_context` shows MR / Head / IV gadolinium / mri-safety; corrupt the contrast to
   iodinated → deterministic "inconsistent" answer, no model call.
8. Guide: Protocol Intelligence never mentions pre-screening; Routine never asks for escalation; AfterSign not complete
   when only sent; 390 px Send clickable with the guide open (`node scripts/scenario-acceptance.mjs`).
9. Deploy/rollback: `bash scripts/deploy-drill.sh` → 23/23 on a disposable clone (no server).
10. Live AI (optional, costs a few cents): `php scripts/marie-eval.php` on `database/eval.sqlite` → compare with
    [MARIE_EVAL.md](MARIE_EVAL.md).

