#!/bin/bash
# Runs test.py on every store: ./databases.sh, or name some: ./databases.sh mysql redis
# Add options to a name with dashes: uuid, ulid, encrypted, connection, nairobi, newyork, offset. For example: pgsql-uuid-encrypted
# MAIN=rust or MAIN=go tests the Laravel Rust or Laravel Go app instead of the PHP one.
# Starts its own empty MySQL, PostgreSQL and Redis servers and removes them afterwards.
# It never connects to a server that was already running, unless SERVERS=running says they are there
# for this test, as in GitHub's checks. Everything in their "harmony" database is deleted.
# E2E_MYSQL_PORT, E2E_PGSQL_PORT and E2E_REDIS_PORT say where those servers are, or where to start them.
cd "$(dirname "$0")"
pg=${PG_BIN:-$(dirname "$(command -v postgres || ls /Users/Shared/DBngin/postgresql/*/bin/postgres 2>/dev/null | tail -1)")}
mysql=${MYSQL_BIN:-$(dirname "$(command -v mysqld)")}
redis=${REDIS_BIN:-$(dirname "$(command -v redis-server || ls /Users/Shared/DBngin/redis/*/bin/redis-server 2>/dev/null | tail -1)")}
mysql_port=${E2E_MYSQL_PORT:-33306} pgsql_port=${E2E_PGSQL_PORT:-35432} redis_port=${E2E_REDIS_PORT:-36379}
data=$(mktemp -d /tmp/harmony.XXXXXX)
servers=()
site=
stop_site() { [ -n "$site" ] && kill "$site" 2>/dev/null && wait "$site" 2>/dev/null; site=; }
trap 'stop_site; kill "${servers[@]}" 2>/dev/null; wait; rm -rf "$data"' EXIT
trap 'exit 130' INT TERM

listening() { nc -z 127.0.0.1 "$1" 2>/dev/null; }
must_be_free() { for p in "$@"; do if listening "$p"; then echo "Port $p is in use"; exit 1; fi; done; }
wait_for() { for _ in $(seq 1 120); do listening "$1" && return; sleep 1; done; echo "Nothing started on port $1"; exit 1; }

start_mysql() {
    [ "$SERVERS" = running ] && { wait_for $mysql_port; return; }
    must_be_free $mysql_port
    "$mysql/mysqld" --no-defaults --initialize-insecure --datadir="$data/mysql" 2> "$data/mysql.log" || { cat "$data/mysql.log"; exit 1; }
    "$mysql/mysqld" --no-defaults --datadir="$data/mysql" --default-time-zone=-08:00 --bind-address=127.0.0.1 --port=$mysql_port --mysqlx=OFF --socket="$data/mysql.sock" 2>> "$data/mysql.log" & servers+=($!)
    wait_for $mysql_port
    "$mysql/mysql" --no-defaults -uroot -S "$data/mysql.sock" -e "create database harmony; create user harmony@'127.0.0.1' identified by 'harmony'; grant all on harmony.* to harmony@'127.0.0.1'"
}
start_pgsql() {
    [ "$SERVERS" = running ] && { wait_for $pgsql_port; return; }
    must_be_free $pgsql_port
    "$pg/initdb" -D "$data/pgsql" -U harmony -A trust -E UTF8 --locale=C > "$data/pgsql.log" 2>&1 || { cat "$data/pgsql.log"; exit 1; }
    "$pg/postgres" -D "$data/pgsql" -p $pgsql_port -c listen_addresses=127.0.0.1 -k "$data" >> "$data/pgsql.log" 2>&1 & servers+=($!)
    wait_for $pgsql_port; sleep 1
    "$pg/createdb" -h 127.0.0.1 -p $pgsql_port -U harmony harmony
}
start_redis() {
    [ "$SERVERS" = running ] && { wait_for $redis_port; return; }
    must_be_free $redis_port
    "$redis/redis-server" --port $redis_port --bind 127.0.0.1 --save "" --dir "$data" > "$data/redis.log" 2>&1 & servers+=($!)
    wait_for $redis_port
}

# The first build takes minutes, so do it before waiting for a server to answer.
export PATH="/opt/homebrew/opt/rustup/bin:$PATH"
export MAIN=${MAIN:-php}
case $MAIN in
    php) rust=app/Modules/.runtime/rust ports="8700 8701 8702" ;;
    rust) rust=rust-app ports="8700 8702 8703" ;;
    go) rust=app/Modules/.runtime/rust ports="8700 8701 8703" ;;
    *) echo "Unknown MAIN: $MAIN"; exit 1 ;;
esac
(cd $rust && cargo build -q) || exit 1
(cd modules/go && go test ./...) || exit 1

result=0
must_be_free $ports
./setup.sh > "$data/setup.txt" 2>&1 || { tail -30 "$data/setup.txt"; exit 1; }
./forward.py > "$data/forward.txt" 2>&1 || result=1
head -1 "$data/forward.txt"; grep -v '^ok\|^==\|^$\|^all passed\|failed$' "$data/forward.txt"; grep -c '^ok' "$data/forward.txt" | sed 's/$/ checks passed/'
everything="sqlite mysql pgsql redis sqlite-ulid-encrypted mysql-uuid-encrypted-offset pgsql-uuid-encrypted-newyork redis-uuid-encrypted mysql-ulid-nairobi-offset pgsql-ulid-nairobi sqlite-connection-newyork"
started=" "
for name in "${@:-$everything}"; do for run in $name; do
    store=${run%%-*}
    must_be_free $ports
    (
        export DB_CONNECTION=sqlite SESSION_DRIVER=harmony
        case $store in
            mysql) export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=$mysql_port DB_DATABASE=harmony DB_USERNAME=harmony DB_PASSWORD=harmony ;;
            pgsql) export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=$pgsql_port DB_DATABASE=harmony DB_USERNAME=harmony DB_PASSWORD=harmony ;;
            redis) export SESSION_DRIVER=harmony-redis REDIS_HOST=127.0.0.1 REDIS_PORT=$redis_port ;;
        esac
        case $run in *-uuid*) export HARMONY_USER_IDS=uuid ;; *-ulid*) export HARMONY_USER_IDS=ulid ;; *) export HARMONY_USER_IDS=number HARMONY_ALLOWED_USERS=harmony_allowed_users ;; esac
        case $run in *-encrypted*) export SESSION_ENCRYPT=true ;; *) export SESSION_ENCRYPT=false ;; esac
        case $run in *-nairobi*) export HARMONY_TIMEZONE=Africa/Nairobi ;; *-newyork*) export HARMONY_TIMEZONE=America/New_York ;; esac
        case $run in *-offset*) export HARMONY_DATABASE_TIMEZONE=+05:30 ;; esac
        [ $run = redis ] && export HARMONY_ALLOWED_USERS=people_allowed_in # Another name than the standard one
        case $run in *-connection*) export SESSION_CONNECTION=sessions ;; esac
        export APP_KEY="base64:$(openssl rand -base64 32)"
        export -p > "$data/env"
    )
    case $started in *" $store "*) ;; *)
        case $store in mysql|pgsql|redis) "start_$store" ;; sqlite) ;; *) echo "Unknown store: $store"; exit 1 ;; esac
        started="$started$store " ;;
    esac
    with_settings() { (. "$data/env"; exec "$@"); }
    start_site() {
        (. "$data/env"; exec ./serve.sh) >> "$data/serve.log" 2>&1 & site=$!
        for port in $ports; do wait_for $port; done
    }
    restart_site() { stop_site; for port in $ports; do for _ in $(seq 1 20); do listening $port || break; sleep 0.5; done; done; }

    with_settings ./setup.sh > "$data/setup.txt" 2>&1 || { echo "FAIL  preparing $run"; tail -30 "$data/setup.txt"; exit 1; }
    with_settings ./rollback.php > "$data/rollback.txt" 2>&1 || result=1
    : > "$data/serve.log"; start_site
    with_settings ./test.py > "$data/$run.txt" 2>&1 || result=1
    if [ "$MAIN" = php ]; then check="php app/artisan"; else check="./serve.sh exec php"; fi
    if with_settings $check harmony:check > "$data/check.txt" 2>&1; then echo "ok    harmony:check" >> "$data/$run.txt"
    else echo "FAIL  harmony:check: $(tr -s '\n ' ' ' < "$data/check.txt")" >> "$data/$run.txt"; result=1; fi

    # Change APP_KEY, first keeping the old key and then forgetting it.
    with_settings ./keys.py before "$data/cookies" > /dev/null || result=1
    (. "$data/env"; export APP_PREVIOUS_KEYS=$APP_KEY APP_KEY="base64:$(openssl rand -base64 32)"; export -p > "$data/env.new"); mv "$data/env.new" "$data/env"
    restart_site; start_site; with_settings ./keys.py kept "$data/cookies" >> "$data/$run.txt" 2>&1 || result=1
    (. "$data/env"; unset APP_PREVIOUS_KEYS; export -p > "$data/env.new"); mv "$data/env.new" "$data/env"
    restart_site; start_site; with_settings ./keys.py forgotten "$data/cookies" >> "$data/$run.txt" 2>&1 || result=1

    cat "$data/rollback.txt" >> "$data/$run.txt"
    head -1 "$data/$run.txt"; grep -v '^ok\|^==\|^$\|^all passed\|failed$' "$data/$run.txt" | head -60; grep -c '^ok' "$data/$run.txt" | sed 's/$/ checks passed/'
    grep -iE 'error|panic' "$data/serve.log" | grep -v ' \[[0-9]*\]: ' | cut -c1-250 | sort | uniq -c | head -5
    restart_site
done; done
exit $result
