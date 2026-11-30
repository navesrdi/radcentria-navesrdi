# Decision log

Format: **decision** · reason · how to undo.

| # | Date (BRT) | Decision | Reason | How to undo |
|---|---|---|---|---|
| D1 | 2026-11-30 16:30 | The SIIM `AGENTS.md` is appended verbatim to the end of root `CLAUDE.md` (not a separate file) | BRIEF §20.1 | Move the appendix into `docs/SIIM_AGENTS.md` and link it |
| D2 | 2026-11-30 16:35 | `.gitattributes` forces LF for all text files (CRLF only for `.ps1`) | Local git has `core.autocrlf=true`; CRLF in `scripts/*.sh` would break bash on the server | Delete `.gitattributes` |
| D3 | 2026-11-30 16:50 | Laravel **12.74** via `laravel/react-starter-kit` (Inertia 2, React 19, TS, Tailwind 4, shadcn/ui) | The official starter kit pins `laravel/framework ^12`; runs on PHP 8.3 (server 8.3.37, local 8.3.33); same family as the team's working project | Re-scaffold on a newer kit and port `app/Domain` |
| D4 | 2026-11-30 16:50 | Added Pest 3 + pest-plugin-laravel; kept the kit's PHPUnit-style tests (Pest runs both) | BRIEF §14 asks for Pest feature tests | `composer remove --dev pestphp/pest pestphp/pest-plugin-laravel` |
| D5 | 2026-11-30 16:50 | Removed the kit's `.github/workflows` | Avoid spending Actions minutes on a private repo (no-spend rule); tests run locally before each push | Restore from the starter kit |
| D6 | 2026-11-30 17:20 | Public registration removed; demo users have random unknown passwords and enter only via `POST /demo/enter/{user}` (DEMO_MODE + `is_demo` required) | Demo users must belong to an institution and role; self-signup would create unscoped users | Restore `RegisteredUserController` + route from the starter kit |
| D7 | 2026-11-30 17:20 | `role`, `institution_id`, `is_demo` are not mass-assignable; role gate via `role:` middleware alias (`EnsureRole`) | Prevent privilege escalation through profile updates; server-side enforcement | Add to `$fillable` (not recommended) |
| D8 | 2026-11-30 17:20 | SQLite pragmas: WAL, `busy_timeout=5000`, `synchronous=normal` (env-overridable) | Concurrent judges on shared hosting; avoid "database is locked" | Set `DB_JOURNAL_MODE=delete` in `.env` |
| D9 | 2026-11-30 17:20 | `server-setup.sh` seeds only when it creates a new SQLite file; `deploy.sh` wraps its body in `main()` | Re-running setup must not duplicate data; `git reset` rewrites the running script | Edit the scripts |
| D10 | 2026-11-30 17:20 | Production `.env` gets `SESSION_SECURE_COOKIE=true` from the setup script | BRIEF §17. Consequence: demo login only works over HTTPS (needs AutoSSL issued) | Set it to `false` in the server `.env` and run `deploy.sh` |
