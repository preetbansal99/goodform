#!/bin/bash
set -euo pipefail
umask 077

source_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
runtime_dir="${1:-$HOME/Library/Application Support/Goodform/Pilot/workspace}"
[[ -f "$source_dir/.env" && -f "$source_dir/public/build/manifest.json" && -f "$source_dir/vendor/autoload.php" ]]

mkdir -p "$runtime_dir" "$runtime_dir/resources" "$runtime_dir/bootstrap/cache" \
    "$runtime_dir/storage/framework/cache/data" "$runtime_dir/storage/framework/sessions" \
    "$runtime_dir/storage/framework/views" "$runtime_dir/storage/logs"
chmod 700 "$runtime_dir"

for directory in app config database lang routes vendor; do
    /usr/bin/rsync -a "$source_dir/$directory/" "$runtime_dir/$directory/"
done
/usr/bin/rsync -a --exclude=hot --exclude=storage --exclude=/build "$source_dir/public/" "$runtime_dir/public/"
/usr/bin/rsync -a --delete "$source_dir/public/build/" "$runtime_dir/public/build/"
for retired_logo in icon.png logo-dark.png logo-light.png; do
    rm -f "$runtime_dir/public/images/trypost/$retired_logo"
done
/usr/bin/rsync -a "$source_dir/resources/views/" "$runtime_dir/resources/views/"
/usr/bin/rsync -a "$source_dir/bootstrap/app.php" "$source_dir/bootstrap/providers.php" "$runtime_dir/bootstrap/"
/usr/bin/rsync -a "$source_dir/artisan" "$source_dir/composer.json" "$source_dir/composer.lock" "$runtime_dir/"
/usr/bin/rsync -a --ignore-existing "$source_dir/storage/app/" "$runtime_dir/storage/app/"

if [[ ! -e "$runtime_dir/.env" ]]; then
    /usr/bin/install -m 600 "$source_dir/.env" "$runtime_dir/.env"
fi

for key in oauth-private.key oauth-public.key; do
    if [[ -f "$source_dir/storage/$key" && ! -e "$runtime_dir/storage/$key" ]]; then
        /usr/bin/install -m 600 "$source_dir/storage/$key" "$runtime_dir/storage/$key"
    fi
done

printf '%s\n' "$runtime_dir"
