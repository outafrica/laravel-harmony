#!/bin/bash
# Serves the app on http://127.0.0.1:8700 with its modules in the other two languages behind it.
# MAIN picks the language of the app itself: php (the default), rust or go.
set -e
cd "$(dirname "$0")/app"
# The Rust and Go apps start this to run a command in a companion, with the settings they were given.
[ -n "$E2E_SETTINGS" ] && eval "$E2E_SETTINGS" && unset E2E_SETTINGS
export PATH="/opt/homebrew/opt/rustup/bin:$PATH"
main=${MAIN:-php}
app=$PWD
e2e=$(dirname "$PWD")
rust_folder=$app/Modules/.runtime/rust rust_program=runtime
go_folder=$app/Modules/.runtime/go go_program=./bin/runtime
[ "$main" = rust ] && rust_folder=$e2e/rust-app rust_program=rust-app
[ "$main" = go ] && go_folder=$e2e/go-app go_program=./bin/go-app
# E2E_COVERAGE names a folder for coverage. Go and Rust then record which lines of this package run,
# in $E2E_COVERAGE/go and $E2E_COVERAGE/rust. Rust also needs RUSTFLAGS="-C instrument-coverage" for its build.
coverage=$E2E_COVERAGE
go_cover=()
if [ -n "$coverage" ]; then
    mkdir -p "$coverage/go" "$coverage/rust"
    go_cover=(-cover -coverpkg=.,github.com/outafrica/laravel-harmony/go) # Go writes nothing unless main is covered too
fi
(cd "$rust_folder" && cargo build -q)
(cd "$go_folder" && go build "${go_cover[@]}" -o "$go_program" .)
rust="${CARGO_TARGET_DIR:-$rust_folder/target}/debug/$rust_program"
key=${APP_KEY:-$(php -r 'echo parse_ini_file(".env", false, INI_SCANNER_RAW)["APP_KEY"];')}
# The database, as the URL that Rust and Go read.
case ${DB_CONNECTION:-sqlite} in
    sqlite) database="sqlite://$PWD/database/database.sqlite" ;;
    mysql) database="mysql://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE" ;;
    pgsql) database="postgres://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE?sslmode=disable" ;;
esac
# Passport's keys. Rust and Go only get the public one. Sanctum's tokens last 600 minutes here.
export SANCTUM_EXPIRATION=600
# A view that leaves out banned users. Only the runs with number IDs have it.
[ "${HARMONY_USER_IDS:-number}" = number ] && export HARMONY_ALLOWED_USERS=${HARMONY_ALLOWED_USERS:-harmony_allowed_users}
redis="redis://${REDIS_HOST:-127.0.0.1}:${REDIS_PORT:-6379}"
driver=${SESSION_DRIVER:-harmony}
# Each program runs in its own folder. In the PHP app's folder, Rust and Go would read its .env,
# and values such as LOG_CHANNEL=stack stop them from starting.
run() ( # language program-and-arguments
    language=$1; shift
    case $language in rust) port=8701 ;; go) port=8702 ;; php) port=8703 ;; esac
    [ "$language" = "$main" ] && port=8700
    environment=${E2E_ENV:-local} prohibit=${PROHIBIT_DESTRUCTIVE_COMMANDS:-false}
    previous=$APP_PREVIOUS_KEYS encrypt=${SESSION_ENCRYPT:-false} ids=${HARMONY_USER_IDS:-number} connection=$SESSION_CONNECTION timezone=$HARMONY_TIMEZONE allowed=$HARMONY_ALLOWED_USERS db_timezone=$HARMONY_DATABASE_TIMEZONE
    db_connection=${DB_CONNECTION:-sqlite} db_host=$DB_HOST db_port=$DB_PORT db_database=${DB_DATABASE:-$app/database/database.sqlite}
    db_username=$DB_USERNAME db_password=$DB_PASSWORD redis_host=${REDIS_HOST:-127.0.0.1} redis_port=${REDIS_PORT:-6379}
    settings=$(export -p)
    # Start clean: Artisan passes the PHP app's own variables to every process it starts.
    # These are exported, not given to a command, because the process list shows commands to everyone.
    for name in $(compgen -e); do case $name in PATH|HOME|TMPDIR) ;; *) unset "$name" ;; esac; done
    export APP_NAME=Harmony APP_ENV=$environment PROHIBIT_DESTRUCTIVE_COMMANDS=$prohibit APP_DEBUG=false APP_KEY=$key APP_URL=http://127.0.0.1:8700
    export LOG_CHANNEL=stderr LOG_LEVEL=warn QUEUE_CONNECTION=sync BCRYPT_ROUNDS=10
    if [ -n "$coverage" ]; then
        export GOCOVERDIR=$coverage/go LLVM_PROFILE_FILE=$coverage/rust/%p-%m.profraw
    fi
    export SESSION_DRIVER=$driver SESSION_COOKIE=harmony_session SESSION_LIFETIME=120 SESSION_ENCRYPT=$encrypt HARMONY_USER_IDS=$ids
    export SANCTUM_EXPIRATION=600 PASSPORT_PUBLIC_KEY=file://$app/storage/oauth-public.key
    # Rust and Go find a view with the standard name themselves.
    [ -n "$allowed" ] && { [ $language = php ] || [ "$allowed" != harmony_allowed_users ]; } && export HARMONY_ALLOWED_USERS=$allowed
    [ -n "$timezone" ] && export HARMONY_TIMEZONE=$timezone
    [ -n "$db_timezone" ] && export HARMONY_DATABASE_TIMEZONE=$db_timezone
    [ "$language" = "$main" ] && export MODULES_PATH=$app/Modules MODULES_RUNNER=$e2e/serve.sh E2E_SETTINGS=$settings
    [ -n "$previous" ] && export APP_PREVIOUS_KEYS=$previous
    [ -n "$connection" ] && export SESSION_CONNECTION=$connection
    case $language in
        php)
            cd "$app/Modules/.runtime/php"
            export PASSPORT_PRIVATE_KEY=file://$app/storage/oauth-private.key
            export CACHE_STORE=array REDIS_HOST=$redis_host REDIS_PORT=$redis_port DB_CONNECTION=$db_connection DB_DATABASE=$db_database
            [ "$db_connection" = sqlite ] || export DB_HOST=$db_host DB_PORT=$db_port DB_USERNAME=$db_username DB_PASSWORD=$db_password
            [ -n "$connection" ] && export SESSION_DATABASE="$app/database/$connection.sqlite"
            if [ "$1" = serve ]; then
                cd public
                export PHP_CLI_SERVER_WORKERS=4
                exec php -S 127.0.0.1:$port ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
            fi
            exec php artisan "$@" ;;
        *)
            export DATABASE_URL=$database REDIS_URL=$redis CACHE_STORE=memory SERVER_HOST=127.0.0.1 SERVER_PORT=$port
            [ -n "$connection" ] && export SESSION_DATABASE_URL="sqlite://$app/database/$connection.sqlite"
            case $language in
                rust) cd "$rust_folder"; exec "$rust" "$@" ;;
                go) cd "$go_folder"; exec "$go_program" "$@" ;;
            esac ;;
    esac
)
if [ "$1" = exec ]; then
    shift; run "$@"
    exit
fi
pids=()
# PHP's server starts workers of its own, which outlive it unless they are stopped too.
stop_all() { local p; for p in "$@"; do stop_all $(pgrep -P "$p"); kill "$p" || true; done; }
stop() { stop_all "${pids[@]}" 2>/dev/null; wait || true; }
trap 'stop; exit' INT TERM
trap stop EXIT
# "serve.sh alone" leaves the modules in other languages out, for forward.py.
for language in rust go php; do
    [ "$language" = "$main" ] && continue
    [ "$1" = alone ] || { run $language serve & pids+=($!); }
done
if [ "$main" = php ]; then
    cd public
    PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8700 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php & pids+=($!)
else
    run "$main" serve & pids+=($!)
fi
wait
