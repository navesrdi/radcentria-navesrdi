# Decision log

Format: **decision** · reason · how to undo.

| # | Date (BRT) | Decision | Reason | How to undo |
|---|---|---|---|---|
| D1 | 2026-11-30 16:30 | The SIIM `AGENTS.md` is appended verbatim to the end of root `CLAUDE.md` (not a separate file) | BRIEF §20.1 | Move the appendix into `docs/SIIM_AGENTS.md` and link it |
| D2 | 2026-11-30 16:35 | `.gitattributes` forces LF for all text files (CRLF only for `.ps1`) | Local git has `core.autocrlf=true`; CRLF in `scripts/*.sh` would break bash on the server | Delete `.gitattributes` |
| D3 | 2026-11-30 16:50 | Laravel **12.74** via `laravel/react-starter-kit` (Inertia 2, React 19, TS, Tailwind 4, shadcn/ui) | The official starter kit pins `laravel/framework ^12`; runs on PHP 8.3 (server 8.3.37, local 8.3.33); same family as the team's working project | Re-scaffold on a newer kit and port `app/Domain` |
| D4 | 2026-11-30 16:50 | Added Pest 3 + pest-plugin-laravel; kept the kit's PHPUnit-style tests (Pest runs both) | BRIEF §14 asks for Pest feature tests | `composer remove --dev pestphp/pest pestphp/pest-plugin-laravel` |
| D5 | 2026-11-30 16:50 | Removed the kit's `.github/workflows` | Avoid spending Actions minutes on a private repo (no-spend rule); tests run locally before each push | Restore from the starter kit |
