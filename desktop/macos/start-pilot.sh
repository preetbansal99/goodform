#!/bin/bash
set -euo pipefail
umask 077

read_env_value() {
    local env_file="$1"
    local target_key="$2"
    local value=""
    local line key raw_value
    local comment_or_empty='^[[:space:]]*(#|$)'
    local ws_pattern='^[[:space:]]*(export[[:space:]]+)?([A-Za-z_][A-Za-z0-9_]*)[[:space:]]*=(.*)$'
    local dq_pattern='^"(([^"\\]|\\.)*)"([[:space:]]*(#.*)?)?$'
    local sq_pattern="^'([^']*)'([[:space:]]*(#.*)?)?$"
    local trim_ws='^[[:space:]]*(.*[^[:space:]])[[:space:]]*$'

    [[ -f "$env_file" ]] || return 0

    while IFS= read -r line || [[ -n "$line" ]]; do
        line="${line%$'\r'}"
        [[ "$line" =~ $comment_or_empty ]] && continue
        if [[ "$line" =~ $ws_pattern ]]; then
            key="${BASH_REMATCH[2]}"
            if [[ "$key" != "$target_key" ]]; then
                continue
            fi
            raw_value="${BASH_REMATCH[3]}"
            if [[ "$raw_value" =~ $trim_ws ]]; then
                raw_value="${BASH_REMATCH[1]}"
            else
                raw_value=""
            fi
            if [[ "$raw_value" =~ $dq_pattern ]]; then
                value="${BASH_REMATCH[1]}"
            elif [[ "$raw_value" =~ $sq_pattern ]]; then
                value="${BASH_REMATCH[1]}"
            else
                value="${raw_value%%#*}"
                if [[ "$value" =~ $trim_ws ]]; then
                    value="${BASH_REMATCH[1]}"
                else
                    value=""
                fi
            fi
        fi
    done <"$env_file"

    printf '%s' "$value"
}

write_env_value() {
    local env_file="$1"
    local target_key="$2"
    local new_value="$3"
    local env_dir tmp_file

    [[ -f "$env_file" ]] || return 1
    env_dir="$(dirname "$env_file")"
    tmp_file="$(/usr/bin/mktemp "$env_dir/.env.tmp.XXXXXX")"

    if GOODFORM_ENV_VALUE="$new_value" /usr/bin/awk -v key="$target_key" '
        BEGIN {
            updated = 0
            val = ENVIRON["GOODFORM_ENV_VALUE"]
        }
        {
            line = $0
            sub(/\r$/, "", line)
            if (line ~ "^[[:space:]]*(export[[:space:]]+)?" key "[[:space:]]*=") {
                if (!updated) {
                    print key "=" val
                    updated = 1
                }
                next
            }
            print $0
        }
        END {
            if (!updated) {
                print key "=" val
            }
        }
    ' "$env_file" >"$tmp_file"; then
        /bin/chmod 600 "$tmp_file"
        /bin/mv -f "$tmp_file" "$env_file"
    else
        /bin/rm -f "$tmp_file"
        return 1
    fi
}

ensure_env_value() {
    local env_file="$1"
    local target_key="$2"
    local default_value="$3"
    local placeholder="${4:-}"
    local current_value

    current_value="$(read_env_value "$env_file" "$target_key")"
    if [[ -z "$current_value" || ( -n "$placeholder" && "$current_value" == "$placeholder" ) ]]; then
        if [[ "$default_value" == "generate_hex" ]]; then
            current_value="$(/usr/bin/openssl rand -hex 16)"
        else
            current_value="$default_value"
        fi
        write_env_value "$env_file" "$target_key" "$current_value"
    fi

    printf '%s' "$current_value"
}

ensure_reverb_env() {
    local env_file="$1"
    reverb_app_id="$(ensure_env_value "$env_file" "REVERB_APP_ID" "1001")"
    reverb_app_key="$(ensure_env_value "$env_file" "REVERB_APP_KEY" "generate_hex" "your-reverb-key")"
    reverb_app_secret="$(ensure_env_value "$env_file" "REVERB_APP_SECRET" "generate_hex" "your-reverb-secret")"
}

init_pilot_env() {
    local filesystem_disk
    filesystem_disk="$(read_env_value "$project_dir/.env" "FILESYSTEM_DISK")"
    filesystem_disk="${filesystem_disk:-local}"

    ensure_reverb_env "$project_dir/.env"

    pilot_env=(
        "PATH=$brew_prefix/opt/php@8.5/bin:$brew_prefix/bin:/usr/bin:/bin"
        "PHP_CLI_SERVER_WORKERS=8"
        "APP_NAME=Goodform" "APP_URL=http://127.0.0.1:8946" "APP_ENV=local" "APP_DEBUG=false"
        "GOODFORM_MAC_PILOT=true" "SELF_HOSTED=true" "DB_CONNECTION=pgsql" "DB_HOST=$socket_dir"
        "DB_PORT=$pg_port" "DB_DATABASE=goodform_desktop" "DB_USERNAME=$(id -un)" "DB_PASSWORD="
        "FILESYSTEM_DISK=$filesystem_disk" "CACHE_STORE=database" "SESSION_DRIVER=database" "QUEUE_CONNECTION=database"
        "BROADCAST_CONNECTION=reverb" "REVERB_HOST=127.0.0.1" "REVERB_PORT=8080" "REVERB_SCHEME=http"
        "REVERB_APP_ID=$reverb_app_id" "REVERB_APP_KEY=$reverb_app_key" "REVERB_APP_SECRET=$reverb_app_secret"
        "MAIL_MAILER=log" "TELESCOPE_ENABLED=false"
    )
}

resolve_queue_list() {
    local resolved=""
    resolved="$(/usr/bin/env ${pilot_env[@]+"${pilot_env[@]}"} "$php_bin" -d display_errors=0 -r '
        require $argv[1] . "/vendor/autoload.php";
        $app = require $argv[1] . "/bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $queues = [];
        foreach (config("horizon.defaults", []) as $supervisor) {
            foreach (($supervisor["queue"] ?? []) as $queue) {
                if (is_string($queue) && $queue !== "" && $queue !== "agents" && !in_array($queue, $queues, true)) {
                    $queues[] = $queue;
                }
            }
        }
        echo implode(",", $queues);
    ' "$project_dir" 2>/dev/null || true)"

    if [[ -n "$resolved" ]]; then
        printf '%s' "$resolved"
    else
        printf '%s' 'default,posthog,broadcasts,social-linkedin,social-linkedin-page,social-x,social-tiktok,social-youtube,social-facebook,social-instagram,social-instagram-facebook,social-threads,social-pinterest,social-bluesky,social-mastodon,social-telegram,social-discord,social-google_business,webhooks,analytics,media-imports,media-adoption,rss-feeds'
    fi
}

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

main() {
    local brew_prefix pg_bin queue_list attempt

    resource_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    cd "$1"
    project_dir="$PWD"
    runtime_dir="$HOME/Library/Application Support/Goodform/Pilot"
    data_dir="$runtime_dir/postgres"
    # Keep the PostgreSQL socket path short and free of spaces for PDO.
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

    init_pilot_env

    if [[ ! -f "$runtime_dir/seeded" ]]; then
        /usr/bin/env "${pilot_env[@]}" "$php_bin" artisan migrate --seed --force --no-interaction
        touch "$runtime_dir/seeded"
    else
        /usr/bin/env "${pilot_env[@]}" "$php_bin" artisan migrate --force --no-interaction
    fi

    queue_list="$(resolve_queue_list)"

    start_service web serve --host=127.0.0.1 --port=8946 --no-reload
    start_service queue queue:work database --queue="$queue_list" --sleep=3 --tries=3 --timeout=120 --memory=256
    start_service queue-agents queue:work database_agents --queue=agents --sleep=3 --tries=1 --timeout=900 --memory=256
    start_service scheduler schedule:work
    start_service reverb reverb:start --host=127.0.0.1 --port=8080

    start_instagram_return || printf '%s\n' 'Could not start the local HTTPS return for Instagram.'

    for attempt in {1..12}; do
        if /usr/bin/curl --fail --silent --max-time 2 http://127.0.0.1:8946/login >/dev/null; then
            exit 0
        fi
        /bin/sleep 1
    done
    exit 1
}

if [[ "${BASH_SOURCE[0]:-}" == "$0" ]]; then
    main "$@"
fi
