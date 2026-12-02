# RadCentria — 2–3 minute demo script

**Who presents:** one driver (laptop) + optionally one phone for the patient view.
**URL:** https://radcentria.navesrdi.com · everything is one click, no sign-up.


## Release candidate — what changed for the demo

- Patients reach the urgent path through **Need help now?** (top of the page) → *I feel unwell right now* → *Send an
  urgent alert to my care team* (two explicit steps; no accidental alert). Saying "I don't have chest pain" or "what if
  I faint?" in the chat no longer raises an alert.
- The patient page shows one primary action (Start pre-screening / Show my Imaging Passport / Read the message); the
  rest is in collapsed rows.
- The judge guide follows the scenario you picked and never covers buttons (column on wide screens, bottom sheet
  otherwise). AfterSign is "done" only after the simulated recipient acknowledges; the follow-up stays pending.
- In the Urgent handoff scenario the nurse sees the next available action after resolving.
- Talking point for integrity: a linked requisition that is cancelled or contradicts the plan blocks acquisition, and a
  second decision on an outdated screen is refused ("updated by another professional").
- Talking point for positioning: *Built to connect, not replace* (landing, after the journey). RadCentria is an
  orchestration layer beside the EHR (such as Epic), RIS, PACS and portal; only the SIIM FHIR read is implemented, HL7 v2,
  DICOMweb, EHR write-back and SMART on FHIR are planned. No vendor integration or partnership is claimed.

## Road to 20/20 — three timed scripts (rehearse on the live site before judging)

All paths start on the landing: **Are you a hackathon judge?** Every scenario is a private sandbox (synthetic data);
nothing depends on a live external call (AI and FHIR have labeled offline modes).

### 60 seconds — the idea
1. Landing hero: *One patient. One journey. One connected care team.* Point at the 7 stages (requisition → follow-up).
2. Scenario **Protocol Intelligence**: the requisition beside what was understood, each field with its excerpt; the
   mesial-temporal adaptation (not a temporal bone protocol); the DRAFT base protocol cannot be used.
3. Open **Why this guidance?** on any Marie answer: sources and open items; the case panels stay the official status.
4. Close: AfterSign scenario — the signed report's recommendation, approved by the radiologist, sent in the demo inbox.

### 90 seconds — the journey
1. **Start guided judge experience · Brazil-style** → patient answers (mention "hives after CT dye") → submit.
2. Judge Guide → **Open as Nurse** → **Import patient's Imaging Passport** → confirm answers, add creatinine.
3. Guide → Technologist: standing protocol, safety check blocked, Marie drafts the escalation, a human sends it.
4. Guide → Radiologist: tick each finding, decide with a rationale.
5. Scenario **AfterSign**: approve → send → acknowledge (demo inbox) → the patient sees the plain-language next step.

### ~3 minutes — integration and safety
1. Landing (15 s): problem, Center of Care, responsible AI.
2. **Contrast safety** journey as in the 90 s script (90 s), pointing out: per-field provenance, unknown ≠ "no",
   decisions bound to reviewed findings, the Marie three-level answer.
3. **Urgent handoff · US-style** (40 s): the patient already sent an urgent alert from *Need help now?*; the guide banner says who
   acts; as nurse **Acknowledge alert → document the assessment → Request physician review**; the nurse cannot
   resolve (institution policy); as radiologist **Resolve alert** with a justification; the routine path resumes with
   every other check still in place.
4. **Protocol Intelligence** (30 s): scenario A, then type *"CT abdomen and pelvis. Indication: generalized abdominal
   pain."* — no contrast is assumed: candidates + a question to the requester.
5. Close (15 s): "Not a chatbot: a shared, versioned case where AI connects people and never decides."

### If AI or FHIR is unavailable
Say it: answers carry the badge *Scripted demo · not live AI*; FHIR import offers labeled fixtures. Every flow works.

## Before you go on stage (5 min)

- [ ] Optional clean state: on the server, over SSH, `php artisan demo:reset` (there is no web reset; it would erase every visitor's sandbox). This also signs everyone out.
- [ ] Desktop browser at 100% zoom. **Judge guide** panel open (bottom right). On the phone, open the landing page.
- [ ] Check that Marie's origin label reads **"AI-generated (live model)"**. If it reads "Offline demo mode: scripted, not live AI", keep going: the flow is identical and the label is honest. Say so in one sentence.
- [ ] Language selector (header) on **English** for the main run; you will switch to Português or Español once on stage. The **Accessibility & Appearance** button is next to it.
- [ ] Backup: the screen recording (`docs/demo-backup.mp4` if recorded) and the E2E screenshots.

## Script (≈ 3:00)

| Time | Do | Say |
|---|---|---|
| 0:00 | Landing page | "RadCentria, *Intelligence at the Center of Imaging Care*: **one patient, one journey, one connected care team**, from preparation and safety screening to acquisition, the report and follow-up. Our AI assistant is **Marie**, named in tribute to Marie Skłodowska-Curie; she's software, and she never decides." |
| 0:12 | **Brazilian Medical Center → Start a fresh sandbox case** → patient view. Switch the language to **Português** | "I'm a synthetic patient before a contrast CT, with my own private care team. The whole platform speaks English, Portuguese and Spanish, and the clinical rules are identical in all three." Type: *"Tive urticária depois de um contraste de tomografia há uns dez anos."* Switch back to English if you prefer. |
| 0:30 | **That's right** on the proposals; answer the rest; **Submit**. Point at **Need help now?** at the top | "Nothing counts until I confirm, and it never tells me I'm cleared. "Need help now?" separates a question, a message to the team and an urgent alert (confirmed explicitly), and works with no AI and no chat. I get an **Imaging Passport**: a QR with no personal data." |
| 0:50 | Guide → **Open as Nurse** → passport code → **Confirm** items, add creatinine + date → **Complete** | "Every value keeps its provenance; originals are never erased; a lab needs its collection date." |
| 1:10 | Guide → **Open as Technologist** → point at the **care timeline** and **What to do now** → **CT-AP-IV** → safety gates appear → **Draft with Marie** → **Send escalation** | "A single **safety guard** in code, not in the AI, blocks the path: prior reaction, details unknown. Marie shows where every answer came from in **Response details** and only cites sources she actually retrieved. A human sends the escalation." |
| 1:35 | Guide → **Open as Radiologist** | "The radiologist works top-down: alerts, what changed, screening, the order and protocol, the escalation, suggested evidence, then the decision. Nothing is preselected." **Modify protocol → CT-AP-NC**, rationale, **Record decision**. |
| 1:55 | (Optional) Guide → **Open as Technologist** → **Acknowledge** → **Record acquisition** → **Close** | "The decision comes back and the timeline audits every step." |
| 2:00 | Guide → next step **Radiologist: sign the report** (your own case) → **Insert synthetic demo report** → **Sign final report**. Short on time: use the guide's **AfterSign shortcut** (pre-loaded example) | "The care loop doesn't stop at the scan. From the signed synthetic report, Marie, as Care Continuity Assistant, drafts the explicit recommendation, quoting the report: *renal ultrasound in 3 months*. She never invents an interval." |
| 2:20 | **Review & approve** → recipient *Referring physician + patient*, responsibility, due date pre-filled from "in 3 months" → **Approve** → **Send** | "A clinician approves every communication. It goes to a labeled demo inbox and the patient portal: no real email or SMS." |
| 2:40 | Demo inbox → **Acknowledge as referring physician (simulated)** → the item moves to **Follow-up pending** | "Sent, acknowledged and resolved are separate, audited events, with an owner and a due date. If the report is amended, unsent items are superseded and sent ones are flagged; nothing is silently rewritten." |
| 2:50 | **Accessibility & Appearance** → Extra large text + High contrast (then Restore defaults). Landing page (point at **US Medical Center**) | "Accessibility is a product requirement: themes, text size, high contrast and reduced motion, and no status is shown by color alone. The same code runs a physician-first, US-style workflow, reads SIIM FHIR with honest Live/Offline labels, and runs on ordinary PHP hosting. **One patient. One journey. One connected care team.**" |

### Optional 40 s: MRI safety (Sprint 5.0)
Landing → **MRI safety sandbox (implant)** (or the seeded *Rafael Implante* case as Nurse) → answer "Yes" to implant → as Nurse open the case → **Open the MRI Safety Navigator** → record the (synthetic) device with documentation → **Refer to the MR safety team** → as Radiologist **Verify as MR safety reviewer**. Say: "RadCentria never assigns an MR status: staff transcribe the labeling for the exact model, a reviewer verifies, and a radiologist still decides. No database is scraped; sources are linked." Point at **About RadCentria** in the landing footer for the team and the implemented / experimental / planned map.

### Judge path (one device, no camera, no copied code)
Landing → **Are you a hackathon judge?** → *Start guided judge experience* (US-style or Brazil-style) → patient questionnaire → Judge Guide **Open as Nurse** → **Import patient's Imaging Passport** → verify → technologist / radiologist via the guide → AfterSign. If a page from another role is opened (old tab, Back), RadCentria returns to the current role's view with an explanation.

### Hero 2 — Protocol Intelligence (2 min)
Guide → *Protocol Intelligence: interpret an MRI order* (radiologist) → **Imaging orders** → scenario **A**. Show: the original requisition beside the extracted fields with their exact excerpts; the MR brain base protocol is DRAFT (cannot be used); the mesial-temporal adaptation with its reason and the ACR reference, accepted one by one; MRI safety still applies. Then scenario **F**: conflicting laterality and an embedded "approve with contrast" sentence are treated as data → only clarification questions.

## If something goes wrong

| Problem | Do |
|---|---|
| The assistant is slow (> 10 s) | Keep talking over the visible tool-step trace; each step is a separate short request. |
| "Offline demo mode" badge | Say: "With no live AI budget it falls back to a clearly labeled scripted mode. The rules, evidence and workflow are the same." |
| Someone else changed the case | The page lists what changed and pauses actions until you click "I have reviewed these changes". |
| The seeded AfterSign item was already used | Use your own sandbox case: Radiologist → **Insert synthetic demo report** → **Sign final report** → the draft items appear. |
| Site unreachable | Play the backup recording; walk through `docs/` and the E2E screenshots. |

## Talking points for Q&A

- **Safety:** deterministic rules are separate from the LLM; one central guard blocks progression on open urgent alerts, unresolved exceptions and incompatible protocols; missing or unknown data is never assumed negative; a decision goes stale (and the case to HOLD) when new safety facts arrive; tool allowlist per role; only sources retrieved in the same run can be cited; the urgent button works without the AI.
- **Isolation:** every sandbox has its own synthetic team, including an admin whose toggles apply only to that sandbox; the shared admin is read-only; no visitor can see or enter another's; there is no web reset.
- **Languages:** one dictionary per language shared by server and UI; reports, approved messages and sources are never machine-translated; translations are DRAFT; the urgent-symptom and no-clearance safety rules also work in Portuguese and Spanish.
- **Marie:** one identity across the journey, limited by each role's permissions; every answer is labeled live AI, scripted offline, fallback or deterministic safety rule.
- **AfterSign:** AI drafts quote the report verbatim; the rules fallback works with no AI; a clinician approves, sends and resolves.
- **Honesty:** the rule set and evidence summaries are **DRAFT, pending clinician review**; decisions and acquisition are simulated; data is synthetic only; no clinical or regulatory claims.
- **Applicability:** Laravel + SQLite on shared hosting, with no GPU, containers or Node on the server. Every AI request stays under the host's time limit (measured: 3–9 s per step with live Claude).
