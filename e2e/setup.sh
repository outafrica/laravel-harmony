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
touch database/database.sqlite
rm -f database/sessions.sqlite && touch database/sessions.sqlite
[ -f storage/oauth-private.key ] || php artisan passport:keys -q
if [ "$main" = php ]; then
    php artisan migrate:fresh --seed --force -q
else
    composer install --no-interaction -q --working-dir Modules/.runtime/php
    ../serve.sh exec "$main" migrate:fresh --seed --force
fi
for language in php rust go; do
    [ "$language" = "$main" ] || ../serve.sh exec $language migrate --force
done
echo "Ready. Run ./serve.sh"
