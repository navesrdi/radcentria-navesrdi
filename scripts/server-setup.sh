#!/usr/bin/env bash
# One-time server setup for HostGator shared hosting (BRIEF §17, strategy A).
# Safe to re-run: never overwrites an existing .env or SQLite database.
# Usage (from the app folder):  bash scripts/server-setup.sh
# Optional: PHP_BIN=ea-php83 bash scripts/server-setup.sh

main() {
    set -euo pipefail

    local app_dir php composer new_db
    app_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    php="${PHP_BIN:-php}"
    composer="$HOME/bin/composer.phar"
    new_db=0
    cd "$app_dir"

    echo "==> App folder: $app_dir"
    echo "==> PHP: $($php -r 'echo PHP_VERSION;')"

    # 1. Composer (official installer + checksum verification), installed into ~/bin.
    if [ ! -f "$composer" ]; then
        echo "==> Installing composer.phar into ~/bin"
        mkdir -p "$HOME/bin"
        local expected actual
        expected="$($php -r 'echo trim(file_get_contents("https://composer.github.io/installer.sig"));')"
        $php -r 'copy("https://getcomposer.org/installer", "composer-setup.php");'
        actual="$($php -r 'echo hash_file("sha384", "composer-setup.php");')"
        if [ "$expected" != "$actual" ]; then
            rm -f composer-setup.php
            echo "ERROR: Composer installer checksum mismatch. Aborting." >&2
            exit 1
        fi
        $php composer-setup.php --quiet --install-dir="$HOME/bin" --filename=composer.phar
        rm -f composer-setup.php
    fi
    echo "==> $($php "$composer" --version 2>/dev/null | head -1)"

    # 2. .env (production values). Secrets are pasted later via cPanel File Manager, never here.
    if [ ! -f .env ]; then
        echo "==> Creating .env from .env.example (production values)"
        cp .env.example .env
        set_env APP_ENV production
        set_env APP_DEBUG false
        set_env APP_URL https://radcentria.navesrdi.com
        set_env LOG_LEVEL warning
        set_env DEMO_MODE true
        set_env DB_CONNECTION sqlite
        set_env SESSION_SECURE_COOKIE true
        set_env QUEUE_CONNECTION sync
        chmod 600 .env
    else
        echo "==> .env exists; leaving it untouched"
    fi

    # 3. PHP dependencies.
    echo "==> composer install --no-dev"
    $php "$composer" install --no-dev --optimize-autoloader --no-interaction --no-progress

    # 4. App key.
    if ! grep -qE '^APP_KEY=base64:' .env; then
        echo "==> Generating APP_KEY"
        $php artisan key:generate --force
    fi

    # 5. SQLite database (outside the web root, gitignored).
    if [ ! -f database/database.sqlite ]; then
        echo "==> Creating database/database.sqlite"
        touch database/database.sqlite
        new_db=1
    fi
    chmod 664 database/database.sqlite

    # 6. Writable folders.
    chmod -R u+rwX storage bootstrap/cache

    # 7. Migrate (+ seed only on a brand-new database).
    $php artisan migrate --force
    if [ "$new_db" = "1" ]; then
        echo "==> Seeding synthetic demo data"
        $php artisan db:seed --force
    fi

    # 8. Caches.
    $php artisan optimize:clear
    $php artisan optimize

    echo "==> Setup complete. Next: paste API keys into .env via cPanel File Manager, then run: bash scripts/deploy.sh"
}

# Replace KEY=... in .env (or append it).
set_env() {
    local key="$1" value="$2"
    if grep -qE "^${key}=" .env; then
        sed -i "s|^${key}=.*|${key}=${value}|" .env
    else
        printf '%s=%s\n' "$key" "$value" >> .env
    fi
}

main "$@"
exit
