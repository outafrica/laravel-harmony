#!/bin/bash
# Prepares the PHP app. Run once, then ./serve.sh and, in another terminal, ./test.py
set -e
cd "$(dirname "$0")/app"
composer install --no-interaction -q
[ -f .env ] || { cp .env.example .env; php artisan key:generate -q; }
touch database/database.sqlite
rm -f database/sessions.sqlite && touch database/sessions.sqlite
php artisan migrate:fresh --seed --force -q
echo "Ready. Run ./serve.sh"
