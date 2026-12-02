# Presentation notes — wording to watch in the public PDF

The team owns the PDF design (`public/RadCentria_RSNA_2026.pdf`, served at `/presentation`, 10 slides); it is not
modified here. These notes compare its statements with the product so presenters say them precisely. Slide numbers are
the PDF page numbers (the footer number on each page).

## Needs wording care

| Slide | PDF says | What the product does | Say instead |
|---|---|---|---|
| 5 (Marie) | "Protocol & evidence support: Supports protocol review with curated evidence references; flags uncertainty." | Marie's **protocol recommendation card** (radiologist workspace) chooses one protocol only among the institution's approved protocols compatible with the case (modality, region, contrast), validated server-side, with a labeled deterministic fallback. **It shows no references** (`ProtocolRecommender` is told never to invent references). Curated references are retrieved in **Marie's conversational flow** (`retrieve_evidence` tool, curated catalog only, shown under "Why this guidance?"). | "Marie recommends one of the institution's approved, compatible protocols for the radiologist to review. When you ask her in the chat, she answers with references retrieved from a small curated catalog." |
| 5 (Marie) footer | "ACR / RadiologyInfo references" | The catalog has team-written DRAFT summaries linking to public ACR Manual on Contrast Media, RadiologyInfo and NIDDK pages, for manual consultation. | "Summaries of public ACR and RadiologyInfo pages, DRAFT pending clinician review; no affiliation or endorsement." |
| 6 (workflow) | "Marie proposes: Combines the exam indication, screening findings and curated references." | The recommendation uses the indication, the order, verified safety facts and open findings. It does not use or show references. | "Marie proposes a protocol from the indication, the order and the verified safety findings." |
| 4 (walkthrough) | "Marie summarizes the verified facts and retrieves relevant protocol evidence." | True of Marie's chat (facts + curated evidence on request); the recommendation card itself has no evidence. | "Marie summarizes the verified facts; asked in the chat, she retrieves curated evidence." |
| 9 (engineering) | "330 automated tests passed · 10/10 scenario acceptance · 12/12 smoke · snapshot 39e3693" | These numbers belong to commit `39e3693` (release candidate docs, Dec 2). Later commits added tests (the current count is higher). The lead records the current numbers with their SHA in [PROGRESS.md](PROGRESS.md). | "At the release-candidate snapshot `39e3693`: 330 tests, 10/10 scenarios, 12/12 smoke; the suite has grown since." Do not quote a current number that is not in PROGRESS.md. |
| 10 (try the demo) | "Choose a demonstration scenario." | Fine; the best path is **Start the guided demo** (contrast safety journey, one case across roles). | "Click *Start the guided demo*." |

## Accurate as written (no change needed)

- Slide 3: one shared versioned case; patient → nursing → radiologist → technologist → AfterSign.
- Slide 6: radiologist authorizes; technologist executes; material changes return the case for review. ("Holds" maps
  to *Request information* / *Decline*.)
- Slide 7 (AfterSign): explicit recommendations only; simulated patient and clinician inboxes; sent ≠ received ≠
  completed.
- Slide 8: "FHIR read of synthetic Patient and ImagingStudy" is implemented and tested (`tests/Feature/Fhir/SiimFhirTest.php`);
  EHR (e.g. Epic), RIS/PACS and DICOMweb are listed as future pathways; "clinical rules and evidence content are
  under review" matches the DRAFT status.

## Also say once if asked

- The SIIM event key expires **Dec 2, 2026 at 6:00 PM US Central**; after that the import uses labeled offline fixtures.
- Acquisition and reporting are simulated steps; MR acquisition is never simulated.
- All communication stays inside the platform (demo inboxes); nothing is sent by email or SMS.
- Clinical content is DRAFT pending review by Guilherme Naves de Lima Alves and Victor Guerra Martins; nothing is
  clinically validated.
