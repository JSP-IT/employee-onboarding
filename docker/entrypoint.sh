#!/bin/sh
# Prepares the application before starting the web server (or the scheduler):
# an application key that survives restarts, the SQLite database, migrations and optional demo data.
set -eu

if [ -z "${APP_KEY:-}" ]; then
    key_file=/data/app_key
    if [ ! -s "$key_file" ]; then
        umask 077
        php artisan key:generate --show --no-ansi > "$key_file"
        echo "Generated a new application key in $key_file."
    fi
    APP_KEY="$(cat "$key_file")"
    export APP_KEY
fi

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    database="${DB_DATABASE:-/data/database.sqlite}"
    [ -f "$database" ] || touch "$database"
fi

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan migrate --force --no-interaction
fi

if [ "${SEED_DEMO_DATA:-false}" = "true" ]; then
    php artisan db:seed --force --no-interaction
fi

php artisan optimize --no-ansi > /dev/null

exec "$@"
