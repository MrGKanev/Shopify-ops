#!/bin/sh
# Boots an isolated copy of the app for the Playwright suite: its own SQLite file, migrated
# fresh on every run, served by PHP's built-in server. Started by playwright.config.js.
set -eu

if [ -f bootstrap/cache/config.php ]; then
    echo "bootstrap/cache/config.php exists: run 'php artisan config:clear' so the E2E environment is not ignored." >&2
    exit 1
fi

if [ ! -f public/hot ] && [ ! -f public/build/manifest.json ]; then
    pnpm run build >&2
fi

rm -f "$DB_DATABASE" "$DB_DATABASE-wal" "$DB_DATABASE-shm"
touch "$DB_DATABASE"
php artisan migrate --force --no-interaction >&2
php artisan db:seed --class=E2eSeeder --force --no-interaction >&2

cd public
exec php -S "127.0.0.1:$E2E_PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
