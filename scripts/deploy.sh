#!/usr/bin/env bash
# Deploy the latest pushed commit on the server (BRIEF §17).
# Never touches .env or the SQLite database (both gitignored).
# Usage: bash ~/radcentria.navesrdi.com/scripts/deploy.sh
# Optional: BRANCH=release PHP_BIN=ea-php83 bash scripts/deploy.sh

# Everything runs inside main(): bash parses the whole function before git replaces this file.
main() {
    set -euo pipefail

    local app_dir php composer branch
    app_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    php="${PHP_BIN:-php}"
    composer="$HOME/bin/composer.phar"
    branch="${BRANCH:-main}"
    cd "$app_dir"

    echo "==> Fetching origin/$branch"
    git fetch origin "$branch"
    git reset --hard "origin/$branch"
    echo "==> Now at $(git log -1 --format='%h %s')"

    if [ -f "$composer" ]; then
        $php "$composer" install --no-dev --optimize-autoloader --no-interaction --no-progress
    else
        echo "WARNING: $composer not found; run scripts/server-setup.sh first" >&2
        exit 1
    fi

    $php artisan migrate --force
    $php artisan optimize:clear
    $php artisan optimize

    echo "==> Deploy complete"
}

main "$@"
exit
