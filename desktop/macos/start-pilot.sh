#!/bin/bash
set -euo pipefail
umask 077

resource_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$1"
project_dir="$PWD"
runtime_dir="$HOME/Library/Application Support/Goodform/Pilot"
data_dir="$runtime_dir/postgres"
socket_dir="/private/tmp/goodform-pilot-$(id -u)"
pg_port=55436
label_prefix="studio.goodform.pilot"
mkdir -p "$runtime_dir"
chmod 700 "$runtime_dir"
exec >>"$runtime_dir/startup.log" 2>&1

for brew_prefix in /opt/homebrew /usr/local; do
    if [[ -x "$brew_prefix/opt/php@8.5/bin/php" && -x "$brew_prefix/opt/postgresql@16/bin/pg_ctl" ]]; then
        php_bin="$brew_prefix/opt/php@8.5/bin/php"
        pg_bin="$brew_prefix/opt/postgresql@16/bin"
        break
    fi
done
: "${php_bin:?Goodform needs Homebrew PHP 8.5 and PostgreSQL 16 on this Mac}"
[[ -f "$project_dir/.env" && -f "$project_dir/vendor/autoload.php" ]] || exit 1

if [[ ! -d "$socket_dir" ]]; then
    mkdir -m 700 "$socket_dir"
fi
[[ ! -L "$socket_dir" && -O "$socket_dir" ]] || exit 1
chmod 700 "$socket_dir"

if [[ ! -f "$data_dir/PG_VERSION" ]]; then
    "$pg_bin/initdb" -D "$data_dir" --auth-local=peer --auth-host=scram-sha-256 --encoding=UTF8 --locale=C
fi

if ! "$pg_bin/pg_ctl" -D "$data_dir" status >/dev/null; then
    "$pg_bin/pg_ctl" -D "$data_dir" -l "$runtime_dir/postgres.log" \
        -o "-p $pg_port -k $socket_dir -c listen_addresses=''" -w -t 20 start
fi

if ! "$pg_bin/psql" -X -h "$socket_dir" -p "$pg_port" -d postgres -Atc \
    "SELECT 1 FROM pg_database WHERE datname = 'goodform_desktop'" | /usr/bin/grep -qx 1; then
    "$pg_bin/createdb" -h "$socket_dir" -p "$pg_port" goodform_desktop
fi

pilot_env=(
    "PATH=$brew_prefix/opt/php@8.5/bin:$brew_prefix/bin:/usr/bin:/bin"
    "APP_NAME=Goodform" "APP_URL=http://127.0.0.1:8946" "APP_ENV=local" "APP_DEBUG=false"
    "GOODFORM_MAC_PILOT=true" "SELF_HOSTED=true" "DB_CONNECTION=pgsql" "DB_HOST=$socket_dir"
    "DB_PORT=$pg_port" "DB_DATABASE=goodform_desktop" "DB_USERNAME=$(id -un)" "DB_PASSWORD="
    "FILESYSTEM_DISK=local" "CACHE_STORE=database" "SESSION_DRIVER=database" "QUEUE_CONNECTION=database"
    "MAIL_MAILER=log" "TELESCOPE_ENABLED=false"
)

if [[ ! -f "$runtime_dir/seeded" ]]; then
    /usr/bin/env "${pilot_env[@]}" "$php_bin" artisan migrate --seed --force --no-interaction
    touch "$runtime_dir/seeded"
else
    /usr/bin/env "${pilot_env[@]}" "$php_bin" artisan migrate --force --no-interaction
fi

start_service() {
    local service="$1"
    shift
    local target="gui/$(id -u)/$label_prefix.$service"
    if /bin/launchctl print "$target" 2>/dev/null | /usr/bin/grep 'state = running' >/dev/null; then
        return
    fi
    /bin/launchctl remove "$label_prefix.$service" 2>/dev/null || true
    /bin/launchctl submit -l "$label_prefix.$service" -o "$runtime_dir/$service.out" -e "$runtime_dir/$service.err" -- \
        /usr/bin/env "${pilot_env[@]}" "$php_bin" "$project_dir/artisan" "$@"
}

start_service web serve --host=127.0.0.1 --port=8946 --no-reload
start_service queue queue:work database --queue=default,analytics,social-instagram,social-instagram-facebook,media-imports --sleep=3
start_service scheduler schedule:work

start_instagram_return() {
    local node_bin="$brew_prefix/bin/node"
    local tls_dir="$runtime_dir/instagram-return-ip"
    local target="gui/$(id -u)/$label_prefix.instagram-return"
    [[ -x "$node_bin" ]] || return 1

    if /bin/launchctl print "$target" 2>/dev/null | /usr/bin/grep 'state = running' >/dev/null; then
        return 0
    fi

    mkdir -p "$tls_dir" || return 1
    chmod 700 "$tls_dir" || return 1
    if [[ ! -f "$tls_dir/cert.pem" || ! -f "$tls_dir/key.pem" ]]; then
        cat >"$tls_dir/openssl.conf" <<'CERTIFICATE'
[req]
distinguished_name = subject
x509_extensions = extensions
prompt = no
[subject]
CN = Goodform Instagram Return
[extensions]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = IP:127.0.0.1
CERTIFICATE
        /usr/bin/openssl req -new -x509 -nodes -newkey rsa:2048 -days 180 -sha256 \
            -config "$tls_dir/openssl.conf" -keyout "$tls_dir/key.pem" -out "$tls_dir/cert.pem" || return 1
    fi

    /bin/launchctl remove "$label_prefix.instagram-return" 2>/dev/null || true
    /bin/launchctl submit -l "$label_prefix.instagram-return" \
        -o "$runtime_dir/instagram-return.out" -e "$runtime_dir/instagram-return.err" -- \
        "$node_bin" "$resource_dir/instagram-return.cjs" "$tls_dir/cert.pem" "$tls_dir/key.pem"
}

start_instagram_return || printf '%s\n' 'Could not start the local HTTPS return for Instagram.'

for attempt in {1..12}; do
    if /usr/bin/curl --fail --silent --max-time 2 http://127.0.0.1:8946/login >/dev/null; then
        exit 0
    fi
    /bin/sleep 1
done
exit 1
