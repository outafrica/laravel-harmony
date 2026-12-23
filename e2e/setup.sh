#!/bin/bash
# Prepares the app. Run once, then ./serve.sh and, in another terminal, ./test.py
# Set MAIN to rust or go, in all three, to use the Laravel Rust or Laravel Go app instead of the PHP one.
set -e
cd "$(dirname "$0")/app"
main=${MAIN:-php}
# A view that leaves out banned users. Only the runs with number IDs have it.
[ "${HARMONY_USER_IDS:-number}" = number ] && export HARMONY_ALLOWED_USERS=${HARMONY_ALLOWED_USERS:-harmony_allowed_users}
composer install --no-interaction -q
[ -f .env ] || cp .env.example .env
# databases.sh sets an APP_KEY of its own, which would stop this from writing one.
grep -q '^APP_KEY=base64:' .env || env -u APP_KEY php artisan key:generate -q
# A fresh database, without the -wal file that Laravel Rust and Laravel Go may leave. migrate:fresh empties the
# SQLite file but not that, and SQLite then finds the database malformed.
rm -f database/database.sqlite database/database.sqlite-wal database/database.sqlite-shm
touch database/database.sqlite
rm -f database/sessions.sqlite database/sessions.sqlite-wal database/sessions.sqlite-shm && touch database/sessions.sqlite
[ -f storage/oauth-private.key ] || php artisan passport:keys -q
# The PHP companion runs Shop for the Rust and Go apps.
[ "$main" = php ] || composer install --no-interaction -q --working-dir Modules/.runtime/php
../serve.sh exec migrate:fresh --seed --force
# Each companion runs its modules' migrations in one batch, which rollback.php needs.
for language in php rust go; do
    [ "$language" = "$main" ] || ../serve.sh exec module:exec $language -- migrate --force
done
echo "Ready. Run ./serve.sh"
