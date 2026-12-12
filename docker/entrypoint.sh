#!/bin/sh
# BulSU SSO container start-up.
#
#   web (default): check the settings, wait for the database, migrate, seed an empty database, create the
#                  signing key if there is none (sso:install never overwrites one), cache config and routes,
#                  then run nginx + PHP-FPM.
#   anything else: run that command as it is (compose's scheduler service runs `php artisan schedule:work`
#                  this way, after the sso service is healthy; `docker compose run --rm --no-deps sso php
#                  artisan key:generate --show` needs no database and no valid settings).
set -eu
cd /var/www/html

log() { echo "[entrypoint] $*"; }
fail() { echo "[entrypoint] $*" >&2; exit 1; }

# Refuse a copied example: empty values, CHANGE_ME placeholders, an APP_KEY that is not a 32-byte key.
# Only variable names are printed, never their values.
check_settings() {
    for name in APP_KEY DB_PASSWORD; do
        eval "value=\${$name:-}"
        if [ -z "$value" ]; then
            fail "$name is empty in .env.docker. Set it (see .env.docker.example) and start again."
        fi
        case "$value" in
            *CHANGE_ME*) fail "$name in .env.docker is still the CHANGE_ME placeholder. Replace every CHANGE_ME value and start again." ;;
        esac
    done
    key=${APP_KEY#base64:}
    if [ "$key" = "$APP_KEY" ] || [ "${#key}" -ne 44 ]; then
        fail "APP_KEY in .env.docker must be base64: followed by 44 characters. Create one with: docker compose --env-file .env.docker run --rm --no-deps sso php artisan key:generate --show"
    fi
}

# Prints nothing on success; on failure, the database's error message (it never contains the password).
db_error() {
    php -r '
        $dsn = sprintf("mysql:host=%s;port=%s;dbname=%s", getenv("DB_HOST") ?: "db", getenv("DB_PORT") ?: "3306", getenv("DB_DATABASE"));
        try { new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]); } catch (Throwable $e) { echo $e->getMessage(); exit(1); }
    ' 2>&1
}

wait_for_db() {
    tries=0
    until error=$(db_error); do
        tries=$((tries + 1))
        if [ "$tries" -ge 60 ]; then
            fail "the database at ${DB_HOST:-db}:${DB_PORT:-3306} did not answer within 2 minutes. Last error: $error"
        fi
        sleep 2
    done
    log "database is reachable"
}

users_count() {
    php -r '
        $dsn = sprintf("mysql:host=%s;port=%s;dbname=%s", getenv("DB_HOST") ?: "db", getenv("DB_PORT") ?: "3306", getenv("DB_DATABASE"));
        echo (new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD")))->query("SELECT COUNT(*) FROM users")->fetchColumn();
    '
}

# Exit status 0 when the table exists.
table_exists() {
    php -r '
        $dsn = sprintf("mysql:host=%s;port=%s;dbname=%s", getenv("DB_HOST") ?: "db", getenv("DB_PORT") ?: "3306", getenv("DB_DATABASE"));
        $q = (new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD")))->prepare("SHOW TABLES LIKE ?");
        $q->execute([$argv[1]]);
        exit($q->fetchColumn() === false ? 1 : 0);
    ' "$1"
}

if [ "${1:-web}" != "web" ]; then
    exec "$@"
fi

check_settings
wait_for_db

# --isolated takes a cache lock (the database cache store supports locks), so two containers started
# together do not migrate at the same time. The lock lives in the cache_locks table, which the first
# migration creates: on an empty database there is nothing to lock with yet, so the very first migration
# runs without it. This setup still runs only one sso container (see docs/docker.md).
if table_exists cache_locks; then
    php artisan migrate --force --isolated
else
    log "new database: first migration (without --isolated: the lock table does not exist yet)"
    php artisan migrate --force
fi

if [ "$(users_count)" = "0" ]; then
    log "empty users table: seeding (user types, roles, the admin account)"
    php artisan db:seed --force
fi

# Signing key: files storage/oauth-*.key in the storage volume, or PASSPORT_PRIVATE_KEY / PASSPORT_PUBLIC_KEY.
php artisan sso:install

php artisan optimize

log "starting nginx and PHP-FPM on port 8080"
nginx -e /dev/stderr
exec php-fpm -F
