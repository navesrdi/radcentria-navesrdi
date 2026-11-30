# Environment — verified facts

Host and SSH user details are **not** recorded here; they live only in the gitignored `docs/ENVIRONMENT.local.md`.

## Server (HostGator shared hosting, cPanel) — C0 check, 2026-11-29

| Item | Value |
|---|---|
| Subdomain | `radcentria.navesrdi.com`, document root `~/radcentria.navesrdi.com/public` |
| TLS | AutoSSL requested; enable "Force HTTPS Redirect" once the cert is issued (team, pending) |
| Repo on server | `~/radcentria.navesrdi.com` = clone of `github.com/navesrdi/radcentria-navesrdi` (private), `origin git@github.com:…`, branch `main`; server SSH key registered on GitHub |
| Shell | Restricted jailshell, password login by a team member. No root, Docker, long-running processes, websockets, queue workers |
| PHP CLI | **8.3.37**; `ea-php80` … `ea-php85` available |
| PHP web (subdomain) | **8.3** via MultiPHP Manager (same as CLI → `PHP_BIN=php`, kept configurable) |
| Extensions | pdo_sqlite, sqlite3, curl, intl, mbstring, openssl, fileinfo, zip |
| Limits | memory_limit 512M; CLI max_execution_time 0; **web limit not measured — assume ~30 s** (target < 25 s per request) |
| Composer | **Not installed** (not in PATH; `/opt/cpanel/composer/bin` empty) → `scripts/server-setup.sh` installs `composer.phar` into `~/bin` (strategy A) |
| Node.js | Not available → assets built locally and committed |
| MySQL | Available (not used; SQLite is the default) |
| Outbound HTTPS | Works (`curl -sI https://api.anthropic.com` → `HTTP/2 404`, reachable). SIIM reachability still to confirm |
| Team SSH client quirk | Windows CMD SSH client breaks long pasted lines; paste with right-click. Give commands as short single lines |

## Local dev PC (Windows 11, Laragon) — checked 2026-11-30

| Tool | Version |
|---|---|
| PHP | 8.3.33 (ZTS, VS16 x64) — extensions curl, fileinfo, intl, mbstring, openssl, pdo_sqlite, sqlite3 present |
| Composer | 2.10.2 |
| Node | v24.20.0 |
| npm | 11.19.0 |
| git | 2.55.0.windows.5 (origin uses HTTPS) |

## SIIM Hackathon API (from official AGENTS.md, appended to CLAUDE.md)

- FHIR R5 base `https://hackathon.siim.org/fhir/` (R4 at `/fhir-r4/`), header `apikey: $SIIM_API_KEY`, `Accept: application/fhir+json`.
- 15 req/s per key (429 + Retry-After), ≤ 4 requests in flight, daily reset 03:00 US Eastern.
- Event keys expire **Dec 2, 2026 18:00 US Central**.
