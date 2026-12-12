#!/bin/bash
# Builds the companions, then serves the PHP app on http://127.0.0.1:8700 with Rust and Go behind it.
set -e
cd "$(dirname "$0")/app"
export PATH="/opt/homebrew/opt/rustup/bin:$PATH"
(cd Modules/.runtime/rust && cargo build -q)
(cd Modules/.runtime/go && go build -o bin/runtime .)
app=$PWD
rust="${CARGO_TARGET_DIR:-$PWD/Modules/.runtime/rust/target}/debug/runtime"
key=${APP_KEY:-$(php -r 'echo parse_ini_file(".env", false, INI_SCANNER_RAW)["APP_KEY"];')}
# The PHP app's database, as the URL that Rust and Go read.
case ${DB_CONNECTION:-sqlite} in
    sqlite) database="sqlite://$PWD/database/database.sqlite" ;;
    mysql) database="mysql://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE" ;;
    pgsql) database="postgres://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE?sslmode=disable" ;;
esac
redis="redis://${REDIS_HOST:-127.0.0.1}:${REDIS_PORT:-6379}"
driver=${SESSION_DRIVER:-harmony}
# A companion runs in its own folder. In the app's folder it would read the PHP app's .env,
# and values such as LOG_CHANNEL=stack stop Rust and Go from starting.
companion() ( # language port binary-and-arguments
    language=$1 port=$2; shift 2
    cd "$app/Modules/.runtime/$language"
    previous=$APP_PREVIOUS_KEYS encrypt=${SESSION_ENCRYPT:-false} ids=${HARMONY_USER_IDS:-number} connection=$SESSION_CONNECTION
    # Start clean: Artisan passes the PHP app's own variables to every process it starts.
    # These are exported, not given to a command, because the process list shows commands to everyone.
    for name in $(compgen -e); do case $name in PATH|HOME|TMPDIR) ;; *) unset "$name" ;; esac; done
    export APP_NAME=Harmony APP_ENV=local APP_DEBUG=false APP_KEY=$key APP_URL=http://127.0.0.1:8700
    export DATABASE_URL=$database REDIS_URL=$redis LOG_CHANNEL=stderr LOG_LEVEL=warn CACHE_STORE=memory QUEUE_CONNECTION=sync
    export SESSION_DRIVER=$driver SESSION_COOKIE=harmony_session SESSION_LIFETIME=120 SESSION_ENCRYPT=$encrypt HARMONY_USER_IDS=$ids
    export SERVER_HOST=127.0.0.1 SERVER_PORT=$port BCRYPT_ROUNDS=10
    [ -n "$previous" ] && export APP_PREVIOUS_KEYS=$previous
    [ -n "$connection" ] && export SESSION_CONNECTION=$connection SESSION_DATABASE_URL="sqlite://$app/database/$connection.sqlite"
    exec "$@"
)
if [ "$1" = exec ]; then
    case $2 in
        rust) shift 2; companion rust 8701 "$rust" "$@" ;;
        go) shift 2; companion go 8702 ./bin/runtime "$@" ;;
    esac
    exit
fi
pids=()
stop() { for p in "${pids[@]}"; do pkill -P "$p" || true; kill "$p" || true; done 2>/dev/null; wait || true; }
trap 'stop; exit' INT TERM
trap stop EXIT
companion rust 8701 "$rust" serve & pids+=($!)
companion go 8702 ./bin/runtime serve & pids+=($!)
cd public
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8700 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php & pids+=($!)
wait
