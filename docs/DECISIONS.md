# Decision log

Format: **decision** · reason · how to undo.

| # | Date (BRT) | Decision | Reason | How to undo |
|---|---|---|---|---|
| D1 | 2026-11-30 16:30 | The SIIM `AGENTS.md` is appended verbatim to the end of root `CLAUDE.md` (not a separate file) | BRIEF §20.1 | Move the appendix into `docs/SIIM_AGENTS.md` and link it |
| D2 | 2026-11-30 16:35 | `.gitattributes` forces LF for all text files (CRLF only for `.ps1`) | Local git has `core.autocrlf=true`; CRLF in `scripts/*.sh` would break bash on the server | Delete `.gitattributes` |
