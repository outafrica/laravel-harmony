#!/bin/bash
# Serves the app on http://127.0.0.1:8700. Its module:serve, from laravel-harmony-modules, runs the modules in the
# other two languages behind it, in their companions. MAIN picks the language of the app itself: php (the default),
# rust or go.
#
#   serve.sh                 the app and its companions
#   serve.sh exec ARGUMENTS  one command of the app, with no one to answer, such as: module:migrate Payments --force
set -e
cd "$(dirname "$0")/app"
export PATH="/opt/homebrew/opt/rustup/bin:$PATH"
main=${MAIN:-php}
app=$PWD
e2e=$(dirname "$PWD")
# E2E_COVERAGE names a folder for coverage. Go and Rust then record which lines of this package run,
# in $E2E_COVERAGE/go and $E2E_COVERAGE/rust. Rust also needs RUSTFLAGS="-C instrument-coverage" for its build.
coverage=$E2E_COVERAGE
go_cover=()
if [ -n "$coverage" ]; then
    mkdir -p "$coverage/go" "$coverage/rust"
    go_cover=(-cover -coverpkg=.,github.com/outafrica/laravel-harmony/go) # Go writes nothing unless main is covered too
    export GOCOVERDIR=$coverage/go LLVM_PROFILE_FILE=$coverage/rust/%p-%m.profraw
fi

# Build the programs first, and name them, so the app starts its companions at once. The modules in the app's
# own language are compiled into it.
rust_folder=$app/Modules/.runtime/rust go_folder=$app/Modules/.runtime/go
case $main in
    php) ;;
    rust) (cd "$e2e/rust-app" && cargo build -q); program=${CARGO_TARGET_DIR:-$e2e/rust-app/target}/debug/rust-app ;;
    go) (cd "$e2e/go-app" && go build "${go_cover[@]}" -o bin/go-app .); program=$e2e/go-app/bin/go-app ;;
esac
if [ "$main" != rust ]; then
    (cd "$rust_folder" && cargo build -q)
    export MODULES_RUST_COMPANION=${CARGO_TARGET_DIR:-$rust_folder/target}/debug/companion
fi
if [ "$main" != go ]; then
    (cd "$go_folder" && go build "${go_cover[@]}" -o companion .)
    export MODULES_GO_COMPANION=$go_folder/companion
fi

# The settings of the app, which laravel-harmony-modules hands on to the companions.
export APP_ENV=${E2E_ENV:-local} PROHIBIT_DESTRUCTIVE_COMMANDS=${PROHIBIT_DESTRUCTIVE_COMMANDS:-false}
export SANCTUM_EXPIRATION=600 # Sanctum's tokens last 600 minutes here.
# A view that leaves out banned users. Only the runs with number IDs have it.
[ "${HARMONY_USER_IDS:-number}" = number ] && export HARMONY_ALLOWED_USERS=${HARMONY_ALLOWED_USERS:-harmony_allowed_users}

if [ "$main" != php ]; then
    key=${APP_KEY:-$(php -r 'echo parse_ini_file(".env", false, INI_SCANNER_RAW)["APP_KEY"];')}
    # The database, as the URL that Rust and Go read.
    case ${DB_CONNECTION:-sqlite} in
        sqlite) database="sqlite://$app/database/database.sqlite" ;;
        mysql) database="mysql://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE" ;;
        pgsql) database="postgres://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE?sslmode=disable" ;;
    esac
    driver=${SESSION_DRIVER:-harmony} encrypt=${SESSION_ENCRYPT:-false} ids=${HARMONY_USER_IDS:-number} connection=$SESSION_CONNECTION
    previous=$APP_PREVIOUS_KEYS timezone=$HARMONY_TIMEZONE allowed=$HARMONY_ALLOWED_USERS db_timezone=$HARMONY_DATABASE_TIMEZONE
    redis="redis://${REDIS_HOST:-127.0.0.1}:${REDIS_PORT:-6379}" environment=$APP_ENV prohibit=$PROHIBIT_DESTRUCTIVE_COMMANDS
    # Start clean: Laravel Rust and Laravel Go reject values that the PHP app's settings may have. These are
    # exported, not given to a command, because the process list shows commands to everyone.
    for name in $(compgen -e); do
        case $name in PATH|HOME|TMPDIR|GOCOVERDIR|LLVM_PROFILE_FILE|MODULES_RUST_COMPANION|MODULES_GO_COMPANION) ;; *) unset "$name" ;; esac
    done
    export APP_NAME=Harmony APP_ENV=$environment APP_DEBUG=false APP_KEY=$key APP_URL=http://127.0.0.1:8700
    export PROHIBIT_DESTRUCTIVE_COMMANDS=$prohibit LOG_CHANNEL=stderr LOG_LEVEL=warn QUEUE_CONNECTION=sync BCRYPT_ROUNDS=10
    export DATABASE_URL=$database REDIS_URL=$redis CACHE_STORE=memory SERVER_HOST=127.0.0.1 SERVER_PORT=8700
    export SESSION_DRIVER=$driver SESSION_COOKIE=harmony_session SESSION_LIFETIME=120 SESSION_ENCRYPT=$encrypt HARMONY_USER_IDS=$ids
    export SANCTUM_EXPIRATION=600 PASSPORT_PUBLIC_KEY=file://$app/storage/oauth-public.key PASSPORT_PRIVATE_KEY=file://$app/storage/oauth-private.key
    [ -n "$allowed" ] && export HARMONY_ALLOWED_USERS=$allowed
    [ -n "$timezone" ] && export HARMONY_TIMEZONE=$timezone
    [ -n "$db_timezone" ] && export HARMONY_DATABASE_TIMEZONE=$db_timezone
    [ -n "$previous" ] && export APP_PREVIOUS_KEYS=$previous
    if [ -n "$connection" ]; then
        # The runs with the sessions in a database of their own: Rust and Go read the URL, the PHP companion the file.
        export SESSION_CONNECTION=$connection SESSION_DATABASE_URL="sqlite://$app/database/$connection.sqlite" SESSION_DATABASE="$app/database/$connection.sqlite"
    fi
    # The modules and their statuses are the PHP app's. The PHP companion gets only some of the app's settings:
    # these are the rest that it needs.
    export MODULES_PATH=$app/Modules MODULES_STATUSES=file:$e2e/$main-app/modules_statuses.json
    export MODULES_PHP_ENV=PASSPORT_PUBLIC_KEY,PASSPORT_PRIVATE_KEY,SANCTUM_EXPIRATION,BCRYPT_ROUNDS,PROHIBIT_DESTRUCTIVE_COMMANDS,QUEUE_CONNECTION
    cd "$e2e/$main-app"
fi

if [ "$1" = exec ]; then
    shift
    if [ "$main" = php ]; then exec php artisan "$@"; fi
    exec "$program" "$@"
fi

pids=()
descendants() { local p c; for p in "$@"; do for c in $(pgrep -P "$p"); do echo "$c"; descendants "$c"; done; done; }
# Only what this started: module:serve stops the companions itself. A second SIGTERM reaches a Laravel Rust
# companion once it has stopped listening for one, and kills it before it writes its coverage. PHP's server
# starts workers of its own, which outlive it, so whatever is left is stopped afterwards.
stop() {
    local rest
    rest=$(descendants "${pids[@]}")
    kill "${pids[@]}" 2>/dev/null
    wait || true
    [ -z "$rest" ] || kill $rest 2>/dev/null || true
}
trap 'stop; exit' INT TERM
trap stop EXIT
if [ "$main" = php ]; then
    php artisan module:serve & pids+=($!)
    cd public
    PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8700 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php & pids+=($!)
else
    "$program" module:serve & pids+=($!)
    "$program" serve & pids+=($!)
fi
wait
