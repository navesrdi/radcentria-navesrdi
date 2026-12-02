#!/usr/bin/env bash
# Post-deploy smoke test (BRIEF §14/§17). Run from the PC (Git Bash): bash scripts/smoke.sh [base-url]
set -uo pipefail
BASE="${1:-https://radcentria.navesrdi.com}"
fail=0

check() { # name, expected-condition result
    if [ "$2" = "ok" ]; then echo "PASS  $1"; else echo "FAIL  $1 ($2)"; fail=1; fi
}

body="$(curl -sS -L --max-time 20 -w '\n%{http_code}' "$BASE/")"
code="${body##*$'\n'}"; html="${body%$'\n'*}"
check "GET / returns 200" "$([ "$code" = 200 ] && echo ok || echo "got $code")"
check "Disclaimer banner present" "$(grep -q 'Synthetic data only' <<<"$html" && echo ok || echo missing)"
check "No debug output" "$(grep -qiE 'Whoops|Stack trace|vendor/laravel/framework' <<<"$html" && echo found || echo ok)"

env_body="$(curl -s --max-time 20 -w '\n%{http_code}' "$BASE/.env")"
env_code="${env_body##*$'\n'}"
# 403/404, or 406 from the host's mod_security, all mean "not served"; also make sure no secret leaks in the body.
if [[ "$env_code" =~ ^(403|404|406)$ ]] && ! grep -qE 'APP_KEY|DB_CONNECTION|ANTHROPIC_API_KEY' <<<"${env_body%$'\n'*}"; then
    check "/.env is not served" ok
else
    check "/.env is not served" "got $env_code"
fi

if [[ "$BASE" == https://* ]]; then
    HTTP_BASE="${BASE/https:/http:}"
    # Permanent redirect to the same host over HTTPS, keeping path and query (public/.htaccess).
    read -r r_code r_loc <<<"$(curl -s -o /dev/null --max-time 20 -w '%{http_code} %{redirect_url}' "$HTTP_BASE/worklist?smoke=1")"
    check "HTTP redirects to HTTPS (301, path+query kept)" \
        "$([ "$r_code" = 301 ] && [ "$r_loc" = "$BASE/worklist?smoke=1" ] && echo ok || echo "got $r_code → ${r_loc:-no Location}")"
    # AutoSSL challenges must stay reachable over plain HTTP (no redirect to HTTPS).
    read -r w_code w_loc <<<"$(curl -s -o /dev/null --max-time 20 -w '%{http_code} %{redirect_url}' "$HTTP_BASE/.well-known/acme-challenge/smoke-test")"
    check "/.well-known/ not redirected (AutoSSL)" \
        "$([[ "$w_loc" != https://* ]] && echo ok || echo "got $w_code → $w_loc")"
fi

up_code="$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "$BASE/up")"
check "/up health returns 200" "$([ "$up_code" = 200 ] && echo ok || echo "got $up_code")"

# Sprint 5: verifiable version. Optional 2nd argument = expected commit SHA (full or prefix).
EXPECTED="${2:-}"
ver_json="$(curl -s --max-time 20 "$BASE/version")"
ver_commit="$(sed -n 's/.*"commit":"\([0-9a-f]*\)".*/\1/p' <<<"$ver_json")"
check "/version reports a commit" "$([ -n "$ver_commit" ] && echo ok || echo "got: ${ver_json:0:80}")"
if [ -n "$EXPECTED" ]; then
    check "deployed commit matches expected ${EXPECTED:0:12}" "$([[ "$ver_commit" == "$EXPECTED"* ]] && echo ok || echo "deployed ${ver_commit:0:12}")"
fi
# R01: the assets referenced by the served page must exist (code and committed build belong to the same release).
asset="$(grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.js' <<<"$html" | head -1)"
asset_code="$( [ -n "$asset" ] && curl -s -o /dev/null --max-time 20 -w '%{http_code}' "$BASE$asset" || echo none)"
check "main JS asset referenced by / is served" "$([ "$asset_code" = 200 ] && echo ok || echo "got $asset_code for ${asset:-no asset}")"
css="$(grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.css' <<<"$html" | head -1)"
css_code="$( [ -n "$css" ] && curl -s -o /dev/null --max-time 20 -w '%{http_code}' "$BASE$css" || echo none)"
check "main CSS asset referenced by / is served" "$([ "$css_code" = 200 ] && echo ok || echo "got $css_code for ${css:-no asset}")"
about_code="$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "$BASE/about")"
check "/about returns 200" "$([ "$about_code" = 200 ] && echo ok || echo "got $about_code")"

exit $fail
