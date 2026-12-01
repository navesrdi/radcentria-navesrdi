# RadCentria — 2–3 minute demo script

**Who presents:** one driver (laptop) + optionally one phone for the patient view.
**URL:** https://radcentria.navesrdi.com · everything is one click, no sign-up.

## Before you go on stage (5 min)

- [ ] Optional clean state: on the server, over SSH, `php artisan demo:reset` (there is no web reset; it would erase every visitor's sandbox). This also signs everyone out.
- [ ] Desktop browser at 100% zoom. **Judge guide** panel open (bottom right). On the phone, open the landing page.
- [ ] Check that the AI badge on an assistant answer reads **"Live AI (Claude)"**. If it reads "Offline demo mode — scripted", keep going: the flow is identical and the label is honest. Say so in one sentence.
- [ ] Backup: the screen recording (`docs/demo-backup.mp4` if recorded) and the E2E screenshots.

## Script (≈ 2:40)

| Time | Do | Say |
|---|---|---|
| 0:00 | Landing page | "This year's RSNA theme is *At the Center of Care*. What if the whole imaging care team shared one intelligent, evidence-grounded workflow? RadCentria is **one patient, one journey, one connected care team**." |
| 0:15 | **Start a fresh sandbox case** (São Paulo) → patient view | "I'm a synthetic patient before a contrast CT. Instead of a paper form, I just talk." Type: *"I had hives after a CT dye about ten years ago, I'm not sure which one."* |
| 0:35 | The assistant replies; the proposals box appears → **That's right**; answer the rest of the checklist; **Submit** | "It turned my words into checklist answers, but nothing counts until I confirm. It never tells me I'm cleared. I get an **Imaging Passport**: a QR with no personal data, single-use and expiring." |
| 0:55 | Judge guide → **Open as Nurse** → enter the passport code | "The nurse redeems it on an authenticated workstation. A token alone never opens anything." Click **Confirm** on a couple of items, add a creatinine. "Every value keeps its provenance: patient-reported, staff-confirmed, imported, calculated. Originals are never erased." **Complete**. |
| 1:20 | Guide → **Open as Technologist** → select **CT-AP-IV** | "Standing-protocol preset, Brazil-style: the technologist protocols. The **deterministic rules**, which run in code and not in the AI, block the safety check: prior reaction, details unknown." |
| 1:35 | **Draft with assistant** → show the tool-step trace, then **Send escalation** | "The agent reads the case, runs the rule set and retrieves the ACR source, then drafts the escalation. A human sends it." Optional: ask *"What kVp should I use?"* → it abstains: site-defined, not in the library. |
| 1:55 | Guide → **Open as Radiologist** | "The radiologist sees what changed since intake, the unknowns and the exact sources." Choose **Modify protocol → CT-AP-NC**, type a one-line rationale, **Record decision**. "The AI doesn't decide. This is a simulated, documented decision." |
| 2:15 | Guide → **Open as Technologist** → **Acknowledge** → **Record acquisition** → **Close** | "The decision comes back, the loop closes, and the timeline audits every step without storing medical payload." |
| 2:25 | Guide → **New sandbox at Demo Medical Center** (just show the guide steps) | "Same scenario, **physician-first** US preset: the radiologist assigns the protocol first. Same architecture, configurable per institution." |
| 2:35 | Guide → **SIIM FHIR import** (nurse) | "It reads synthetic patients and imaging studies from the SIIM FHIR server, with a Live/Offline badge, so we never fake an integration." |
| 2:45 | Back to the landing page | "It runs on ordinary PHP hosting any hospital IT team already has, and it combines three of the organizers' ideas: a contrast safety check, a protocoling assistant and a patient journey tracker. **One patient. One journey. One connected care team.**" |

## If something goes wrong

| Problem | Do |
|---|---|
| The assistant is slow (> 10 s) | Keep talking over the visible tool-step trace; each step is a separate short request. |
| "Offline demo mode" badge | Say: "With no live AI budget it falls back to a clearly labeled scripted mode. The rules, evidence and workflow are the same." |
| Someone else changed the case | The page shows "This case was updated to vN". Start a fresh sandbox case from the guide. |
| Site unreachable | Play the backup recording; walk through `docs/` and the E2E screenshots. |

## Talking points for Q&A

- **Safety:** deterministic rules are separate from the LLM; missing data is never assumed negative; a decision goes stale (and the case to HOLD) when new safety facts arrive; there is a tool allowlist per role; references not in the catalog are removed; there is an urgent-symptom handoff before any AI call.
- **Honesty:** the rule set and evidence summaries are **DRAFT, pending clinician review**; decisions and acquisition are simulated; data is synthetic only; no clinical or regulatory claims.
- **Applicability:** Laravel + SQLite on shared hosting, with no GPU, containers or Node on the server. Every AI request stays under the host's time limit (measured: 3–9 s per step with live Claude).
