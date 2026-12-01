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
    http_code="$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "${BASE/https:/http:}/")"
    check "HTTP redirects to HTTPS" "$([[ "$http_code" =~ ^30[1278]$ ]] && echo ok || echo "got $http_code (enable Force HTTPS in cPanel)")"
fi

up_code="$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "$BASE/up")"
check "/up health returns 200" "$([ "$up_code" = 200 ] && echo ok || echo "got $up_code")"

exit $fail
