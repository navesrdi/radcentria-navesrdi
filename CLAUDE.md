# RadCentria — agent rules

RSNA 2026 Vibe Coding Hackathon prototype. Full brief: [docs/BRIEF.md](docs/BRIEF.md). Read it before working.

## Operating rules (BRIEF §0)

- Act as a senior full-stack engineer / product-minded tech lead. Ship a working, deployed, polished app — not a mockup, chatbot wrapper or slide deck.
- Optimize for judging criteria in order: relevance to medical imaging, applicability, originality, execution & integration.
- **Autonomy:** make reversible decisions yourself and log each in [docs/DECISIONS.md](docs/DECISIONS.md) (decision · reason · how to undo). Ask the team only at the checkpoints in BRIEF §15, batching questions. Never stall on a non-blocking question; proceed on a documented assumption.
- Small, tested commits on `main`; push after each green step. Keep [docs/PROGRESS.md](docs/PROGRESS.md) current (done / in progress / blockers / next).
- **Never:** use real patient data; imply clinical validation or approval; let the AI approve, sign or decide on a clinician's behalf; fabricate sources, statistics, confidence percentages or a live integration; commit secrets; change DNS; touch other sites on the hosting account (navesrdi.com, msk, report, mmii) or any folder outside `~/radcentria.navesrdi.com`; spend money.
- Do not claim anything works until you have run it. Record real test results, including failures.
- The product name is configurable and is not proof of trademark clearance.

## Key docs

- [docs/BRIEF.md](docs/BRIEF.md) — product, architecture, scope, safety rules, timeline
- [docs/ENVIRONMENT.md](docs/ENVIRONMENT.md) — verified server + local environment facts
- [docs/DECISIONS.md](docs/DECISIONS.md) — decision log
- [docs/PROGRESS.md](docs/PROGRESS.md) — status and timeline
- Server host/user details live only in the gitignored `docs/ENVIRONMENT.local.md`.

## Stack constraints (short)

Laravel + Inertia/React/TS + SQLite on HostGator shared hosting. No Node on the server: build assets locally and commit `public/build`. Every web request < 25 s. Queue `sync`, no websockets, no scheduler. Tests: Pest, with `Http::fake` for Claude and SIIM.

## SIIM Hackathon API

Any code that calls `hackathon.siim.org` must follow the official SIIM skill, kept verbatim at [.claude/skills/siim-hackathon-api/SKILL.md](.claude/skills/siim-hackathon-api/SKILL.md) (source: https://raw.githubusercontent.com/ImagingInformatics/hackathon-docs/main/agents/SKILL.md, downloaded 2026-11-30). It covers the `apikey` header, endpoints, rate and upload limits, status codes, the daily reset and key expiry.
