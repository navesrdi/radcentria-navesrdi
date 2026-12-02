# RadCentria — demo script

**URL:** https://radcentria.navesrdi.com/ · one click, no sign-up · **Presentation:** https://radcentria.navesrdi.com/presentation
**Who presents:** one driver on a laptop. A phone for the patient view is optional: the whole journey runs on one device.

One clinical model, one fictitious institution: every scenario runs at **RadCentria Medical Center** with synthetic data
only, in a private sandbox per visitor. **Patient-centered. Radiologist-led. AI-assisted.**

The journey judges will follow:
Medical order → patient preparation and pre-screening → nursing verification → Marie's protocol recommendation →
radiologist review and authorization → technologist safety verification and acquisition → radiology reporting →
AfterSign (communication and follow-up).

## Best demo path — the single journey

**Start the guided demo** → contrast safety scenario → **patient** pre-screening (reports a prior contrast reaction) →
**nurse** verification → **radiologist** reviews Marie's protocol recommendation and decides → **technologist** safety
verification and simulated acquisition → **AfterSign**. One case, one device, the Judge guide at every step. The main
script below follows exactly this path.

## How a judge starts

1. Landing → **Are you a hackathon judge?** → **Start the guided demo** (the contrast safety journey, recommended), or
   pick one focused synthetic scenario:

   | Scenario | What it shows | Starts as |
   |---|---|---|
   | **Routine imaging journey** | The whole journey without exceptions | Patient |
   | **Contrast safety** | A prior reaction: clinical review before contrast | Patient |
   | **MRI safety** | An implant the patient cannot identify: human verification | Patient |
   | **Protocol Intelligence** | An order interpreted in context, with a protocol proposal | Radiologist |
   | **Urgent handoff** | Symptoms reported now: acknowledge, assess, resolve | Patient (alert already sent) |
   | **AfterSign** | After the signed report: recommendation, communication, follow-up | Radiologist |

2. The floating **Judge guide** follows the same case across roles (step n of total, who acts now, one-click
   **Open as Nurse / Radiologist / Technologist**). If a page from a previous role is opened (old tab, Back), RadCentria
   returns to the current role's view with an explanation.
3. Nothing depends on a live external call: Marie and SIIM FHIR have labeled offline modes.

## Before you go on stage (5 min)

- [ ] **No reset.** Each judge (and the presenter) gets a fresh private sandbox from the landing page, so the demo always
      starts clean. `php artisan demo:reset` is **not** part of judging preparation: it drops the production database,
      including every visitor's sandbox, and is only for a deliberate, team-approved full restore.
- [ ] Desktop browser at 100% zoom; Judge guide open.
- [ ] Check Marie's origin label. "Offline demo mode: scripted, not live AI" is fine: the flow is identical and the label
      is honest. Say so in one sentence.
- [ ] Language selector on **English** for the main run (you will switch to Português or Español once). The
      **Accessibility & Appearance** button is next to it.
- [ ] Backup: the presentation PDF and any screen recording.

## Main script — contrast safety journey (≈ 3:00)

| Time | Do | Say |
|---|---|---|
| 0:00 | Landing page | "RadCentria, *Intelligence at the Center of Imaging Care*: **one patient, one journey, one connected care team**. Patient-centered, radiologist-led, AI-assisted. Our assistant, **Marie**, named in tribute to Marie Skłodowska-Curie, is software and never decides." |
| 0:12 | **Start the guided demo** → patient view. Switch the language to **Português** | "I'm a synthetic patient before a contrast CT at our fictitious RadCentria Medical Center, with my own private care team. The platform speaks English, Portuguese and Spanish, with identical clinical rules." Type: *"Tive urticária depois de um contraste de tomografia há uns dez anos."* Switch back to English if you prefer. |
| 0:30 | Confirm Marie's proposals, answer the rest, **Submit**. Point at **Need help now?** | "Nothing counts until I confirm it, and it never tells me I'm cleared. 'Need help now?' works without the AI. I get an **Imaging Passport**: a QR with no personal data." |
| 0:50 | Guide → **Open as Nurse** → **Import patient's Imaging Passport** → confirm the answers, add a creatinine with its collection date → **Complete** | "No second device needed. Every value keeps its provenance; originals are never erased; a lab needs its date." |
| 1:10 | Guide → **Open as Radiologist** → **Marie's protocol recommendation** card | "Marie picks one protocol among the institution's approved, compatible protocols, explains why, and lists what is pending and the safety points. The server validates her choice. It is a suggestion: no decision is preselected." |
| 1:30 | Tick each open finding → choose **Approve**, **Modify protocol** or **Request information** → rationale → **Record decision**. Optionally **Use this protocol in my decision** first | "The radiologist decides. 'Use this protocol' only fills the protocol field. If a new safety fact or an order change arrives later, this authorization becomes stale and the case comes back to me." |
| 1:50 | Guide → **Open as Technologist** → safety verification → **Record acquisition** (simulated) | "The technologist verifies and executes the authorized protocol. A central guard in code, not in the AI, re-checks urgency, the order and protocol compatibility. If something does not match, Marie can draft an escalation that a human reviews and sends." |
| 2:05 | Guide → **Radiologist: sign the report** → **Insert synthetic demo report** → **Sign final report**. Short on time: the guide's **AfterSign shortcut** | "The loop doesn't stop at the scan. AfterSign drafts only the explicit recommendations, each quoting the signed report verbatim: *renal ultrasound in 3 months*. It never invents an interval." |
| 2:25 | **Review & approve** → recipient and owner → **Approve** → **Send** → demo inbox → **Acknowledge** | "A professional approves every communication. It goes to labeled, simulated inboxes. Sent, received and completed are separate, audited events." |
| 2:45 | **Accessibility & Appearance** → extra large text + high contrast (then restore). Close | "Themes, text size, high contrast, reduced motion; no status by color alone. It reads SIIM FHIR with honest live/offline labels and runs on ordinary PHP hosting. **AI suggests. The radiologist decides. The technologist verifies and executes. The patient stays at the center.**" |

## Short versions

### 60 seconds — the idea
1. Landing hero and the journey stages.
2. **Protocol Intelligence** scenario: the requisition beside what was understood, each field with its excerpt; the
   mesial-temporal adaptation for suspected encephalitis; DRAFT base protocols cannot be used.
3. Open **Why this guidance?** on a Marie answer: sources and open items; the case panels stay the official status.
4. **AfterSign** scenario: the signed report's recommendation, approved and sent to the demo inbox.

### 90 seconds — the journey
1. **Start the guided demo** → patient mentions "hives after CT dye" → submit.
2. Guide → Nurse → **Import patient's Imaging Passport** → confirm answers, add creatinine.
3. Guide → Radiologist → Marie's protocol recommendation → tick findings, decide with a rationale.
4. Guide → Technologist → safety verification → simulated acquisition.
5. Guide → Radiologist → sign the synthetic report → AfterSign: approve → send → acknowledge.

### Optional scenarios (30–40 s each)
- **Urgent handoff:** the patient already sent an alert from *Need help now?*. The guide shows who acts. Nurse:
  **Acknowledge alert → document the in-person assessment → request physician review** if needed; the alert is resolved
  with a justification by the role allowed by institution policy. The routine path resumes with every other check in
  place; resolving urgency never clears contrast, the protocol or the exam.
- **MRI safety:** answer "Yes" to an implant → Nurse opens the **MRI Safety Navigator** → records the synthetic device
  with its documentation → refers it to the MR safety team → Radiologist verifies as MR safety reviewer. "RadCentria
  never assigns an MR status; a reviewer verifies and a radiologist still decides. Sources are linked, never scraped."
- **Protocol Intelligence:** scenario **A**, then type *"CT abdomen and pelvis. Indication: generalized abdominal pain."*
  No contrast is assumed: candidates plus a question to the requester. Scenario **F**: conflicting laterality and an
  embedded "approve with contrast" sentence are treated as data, producing only clarification questions.
- **SIIM FHIR:** Nurse → **Import from SIIM FHIR** (live or labeled offline fixture, never silently substituted). The
  SIIM event key expires on **Dec 2, 2026 at 6:00 PM US Central**; after that the live read fails (403) and is shown as
  failed: import the labeled offline fixture and say so.

## If something goes wrong

| Problem | Do |
|---|---|
| Marie is slow (> 10 s) | Keep talking over the visible step trace; each step is a separate short request. |
| "Offline demo mode" badge | "Without live AI it falls back to a clearly labeled scripted mode. The rules, evidence and workflow are the same." |
| Someone else changed the case | The page lists what changed and pauses actions until you confirm you have reviewed it. |
| The seeded AfterSign example was already used | Use your own sandbox case: Radiologist → **Insert synthetic demo report** → **Sign final report**. |
| Site unreachable | Present the PDF (https://radcentria.navesrdi.com/presentation) and walk through the README. |

## Talking points for Q&A

- **Who decides:** the radiologist authorizes the protocol; acquisition requires that authorization plus satisfied safety
  requirements. The technologist verifies and executes; Marie suggests and explains; nobody's role is replaced.
- **Safety:** deterministic rules in code, separate from the AI; one central guard; missing or unknown data never assumed
  negative; material changes invalidate earlier authorizations; tool allowlist per role; only sources retrieved in the
  same run can be cited; the urgent path works without the AI.
- **Marie's recommendation:** a strict choice among the institution's approved, compatible protocols, validated on the
  server, with a labeled deterministic fallback; cached per case version, so nothing changes unless the case changes.
  The recommendation card shows **no references**; curated references (ACR Manual on Contrast Media, RadiologyInfo,
  NIDDK summaries, DRAFT) come from Marie's conversational answers, under **Why this guidance?**.
- **AfterSign:** recommendations quote the report verbatim; a professional approves, sends and tracks them.
- **Interoperability:** SIIM FHIR read of synthetic Patient/ImagingStudy is implemented and tested (labeled offline
  fixtures after the event key expires). Inboxes and notifications are simulated inside the platform; nothing leaves
  it. EHR (e.g. Epic), RIS/PACS and DICOMweb integration are future possibilities only. No vendor integration,
  partnership or endorsement is claimed.
- **Honesty:** clinical content is **DRAFT, pending clinician review**; decisions, acquisition and reports are simulated;
  synthetic data only; no clinical or regulatory claims.
- **Applicability:** Laravel + SQLite on shared hosting, no GPU, containers or Node on the server; every AI request stays
  under the host's time limit.
- **Isolation:** every sandbox has its own synthetic team, including a private admin; the shared admin is read-only; no
  visitor can see another's case; there is no web reset.
