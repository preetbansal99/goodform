#!/bin/bash
set -euo pipefail

source_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
project_dir="$(cd "$source_dir/../.." && pwd)"
workspace_url="${GOODFORM_DESKTOP_URL:-http://127.0.0.1:8946/workspace}"
runtime_dir="${GOODFORM_RUNTIME_DIR:-$HOME/Library/Application Support/Goodform/Pilot/workspace}"
output_dir="${1:-$project_dir/build/macos}"
mkdir -p "$output_dir"
output_dir="$(cd "$output_dir" && pwd)"
bundle="$output_dir/Goodform.app"
scratch="$(mktemp -d "${TMPDIR:-/tmp}/goodform-macos.XXXXXXXX")"
trap 'rm -rf "$scratch"' EXIT

staged="$scratch/Goodform.app/Contents"
mkdir -p "$staged/MacOS" "$staged/Resources"
cp "$source_dir/Info.plist" "$staged/Info.plist"
cp "$source_dir/start-pilot.sh" "$staged/Resources/start-pilot.sh"
cp "$source_dir/instagram-return.cjs" "$staged/Resources/instagram-return.cjs"
cp "$project_dir/LICENSE.md" "$staged/Resources/LICENSE.md"
plutil -replace GoodformWorkspaceURL -string "$workspace_url" "$staged/Info.plist"
plutil -insert GoodformProjectDirectory -string "$runtime_dir" "$staged/Info.plist"

requested_arch="${GOODFORM_DESKTOP_ARCH:-$(uname -m)}"
case "$requested_arch" in
    arm64|x86_64) architectures=("$requested_arch") ;;
    universal) architectures=(arm64 x86_64) ;;
    *) printf 'Unsupported Mac architecture: %s\n' "$requested_arch" >&2; exit 1 ;;
esac

for arch in "${architectures[@]}"; do
    xcrun swiftc -swift-version 5 -O -module-cache-path "$scratch/SwiftCache" \
        -target "${arch}-apple-macosx13.0" \
        "$source_dir/WorkspaceOrigin.swift" "$source_dir/main.swift" \
        -o "$scratch/Goodform-$arch"
done
if [[ "$requested_arch" == universal ]]; then
    xcrun lipo -create "$scratch/Goodform-arm64" "$scratch/Goodform-x86_64" -output "$staged/MacOS/Goodform"
else
    mv "$scratch/Goodform-$requested_arch" "$staged/MacOS/Goodform"
fi

xcrun swift -module-cache-path "$scratch/SwiftCache" "$source_dir/DrawIcon.swift" "$project_dir/public/favicon.svg" "$staged/Resources/Goodform.icns"

codesign --force --sign - --timestamp=none "$scratch/Goodform.app"
codesign --verify --strict "$scratch/Goodform.app"
if [[ -e "$bundle" ]]; then
    mv "$bundle" "$scratch/Previous.app"
fi
if ! mv "$scratch/Goodform.app" "$bundle"; then
    if [[ -e "$scratch/Previous.app" ]]; then mv "$scratch/Previous.app" "$bundle"; fi
    exit 1
fi
printf '%s\n' "$bundle"
