# RadCentria — 2–3 minute demo script

**Who presents:** one driver (laptop) + optionally one phone for the patient view.
**URL:** https://radcentria.navesrdi.com · everything is one click, no sign-up.

## Before you go on stage (5 min)

- [ ] Optional clean state: on the server, over SSH, `php artisan demo:reset` (there is no web reset; it would erase every visitor's sandbox). This also signs everyone out.
- [ ] Desktop browser at 100% zoom. **Judge guide** panel open (bottom right). On the phone, open the landing page.
- [ ] Check that the AI badge on an assistant answer reads **"Live AI (Claude)"**. If it reads "Offline demo mode — scripted", keep going: the flow is identical and the label is honest. Say so in one sentence.
- [ ] Backup: the screen recording (`docs/demo-backup.mp4` if recorded) and the E2E screenshots.

## Script (≈ 3:00)

| Time | Do | Say |
|---|---|---|
| 0:00 | Landing page | "This year's RSNA theme is *At the Center of Care*. RadCentria is **one patient, one journey, one connected care team**: from preparation and safety screening to acquisition, the report and follow-up." |
| 0:12 | **Brazilian Medical Center → Start a fresh sandbox case** → patient view | "I'm a synthetic patient before a contrast CT, with my own private care team. Instead of a paper form, I just talk." Type: *"I had hives after a CT dye about ten years ago, I'm not sure which one."* |
| 0:30 | **That's right** on the proposals; answer the rest; **Submit**. Point at the red **I have symptoms now** bar | "Nothing counts until I confirm, and it never tells me I'm cleared. This button alerts the team even with no AI and no chat. I get an **Imaging Passport**: a QR with no personal data." |
| 0:50 | Guide → **Open as Nurse** → passport code → **Confirm** items, add creatinine + date → **Complete** | "Every value keeps its provenance; originals are never erased; a lab needs its collection date." |
| 1:10 | Guide → **Open as Technologist** → **CT-AP-IV** → safety gates appear → **Draft with assistant** → **Send escalation** | "A single **safety guard** in code, not in the AI, blocks the path: prior reaction, details unknown. The agent shows its tool steps and only cites sources it actually retrieved. A human sends the escalation." |
| 1:35 | Guide → **Open as Radiologist** | "The radiologist works top-down: alerts, what changed, screening, the order and protocol, the escalation, suggested evidence, then the decision. Nothing is preselected." **Modify protocol → CT-AP-NC**, rationale, **Record decision**. |
| 1:55 | (Optional) Guide → **Open as Technologist** → **Acknowledge** → **Record acquisition** → **Close** | "The decision comes back and the timeline audits every step." |
| 2:00 | Guide → **AfterSign** (radiologist dashboard), open the seeded **Joana Seguimento** item | "The care loop doesn't stop at the scan. From the signed synthetic report, the AI drafts the explicit recommendation, quoting the report: *renal ultrasound in 3 months*. It never invents an interval." |
| 2:20 | **Review & approve** → recipient *Referring physician + patient*, responsibility, due date pre-filled from "in 3 months" → **Approve** → **Send** | "A clinician approves every communication. It goes to a labeled demo inbox and the patient portal: no real email or SMS." |
| 2:40 | Demo inbox → **Acknowledge as referring physician (simulated)** → the item moves to **Follow-up pending** | "Sent, acknowledged and resolved are separate, audited events, with an owner and a due date. If the report is amended, unsent items are superseded and sent ones are flagged; nothing is silently rewritten." |
| 2:50 | Landing page (point at **US Medical Center**) | "The same code runs a physician-first, US-style workflow, reads SIIM FHIR with honest Live/Offline labels, and runs on ordinary PHP hosting. **One patient. One journey. One connected care team.**" |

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
- **Isolation:** every sandbox has its own synthetic team; no visitor can see or enter another's; there is no web reset.
- **AfterSign:** AI drafts quote the report verbatim; the rules fallback works with no AI; a clinician approves, sends and resolves.
- **Honesty:** the rule set and evidence summaries are **DRAFT, pending clinician review**; decisions and acquisition are simulated; data is synthetic only; no clinical or regulatory claims.
- **Applicability:** Laravel + SQLite on shared hosting, with no GPU, containers or Node on the server. Every AI request stays under the host's time limit (measured: 3–9 s per step with live Claude).
