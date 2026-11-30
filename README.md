# RadCentria

**Intelligence at the center of imaging care.** One patient. One journey. One connected care team.

Team Brazilian Wave · RSNA 2026 Vibe Coding Hackathon · Live demo: https://radcentria.navesrdi.com

> **Research/demo prototype. Synthetic data only. Not for clinical use.** Not a medical device, not clinically validated, not affiliated with or endorsed by RSNA. The product name is a working name.

## What it is

Radiology workflows are fragmented across patients, nursing, technologists and radiologists. RadCentria provides one shared, versioned imaging case, a role-aware AI agent with evidence-grounded answers, and an institution-configurable workflow engine. The radiologist keeps clinical judgment.

It combines three of the organizers' suggested ideas in one workflow: a **contrast safety check**, an **imaging protocoling assistant**, and a **"pizza tracker" status bar** for the patient/case journey.

## Try it

Open the live URL and click any synthetic team member: one click, no sign-up. Two demo institutions show the two workflow presets:

- **Demo Hospital São Paulo**: standing protocol (Brazil-style)
- **Demo Medical Center**: physician-first (US-style)

## Status

Work in progress during the hackathon. See [docs/PROGRESS.md](docs/PROGRESS.md).

## Stack

Laravel 12 · Inertia 2 · React 19 + TypeScript · Tailwind 4 / shadcn/ui · SQLite · Claude Messages API (server-side) · SIIM Hackathon FHIR. Runs on standard PHP shared hosting (no Node, GPU or containers on the server).

## Run locally

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed
npm run build && php artisan serve
./vendor/bin/pest   # tests
```

## Deploy (HostGator shared hosting)

Assets are built locally and committed (`public/build`). On the server: `bash scripts/server-setup.sh` once, then `bash scripts/deploy.sh` per release. Secrets live only in the server `.env`. Post-deploy check from a PC: `bash scripts/smoke.sh`.

## Docs

[Brief](docs/BRIEF.md) · [Environment](docs/ENVIRONMENT.md) · [Decisions](docs/DECISIONS.md) · [Progress](docs/PROGRESS.md)
