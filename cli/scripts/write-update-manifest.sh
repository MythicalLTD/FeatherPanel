#!/usr/bin/env bash
# Writes feathercli-version.json, the file `feathercli update` reads from a release.
# Usage: write-update-manifest.sh <stable|dev> <version> <commit> [dist-dir]
set -euo pipefail

channel="${1:?channel}"
version="${2:?version}"
commit="${3:?commit}"
dir="${4:-dist}"

assets=(
  feathercli-linux-x64 feathercli-linux-arm64 feathercli-linux-arm
  feathercli-osx-x64 feathercli-osx-arm64
  feathercli-win-x64.exe feathercli-win-arm64.exe feathercli-win-x86.exe
)

{
  printf '{\n  "channel": "%s",\n  "version": "%s",\n  "commit": "%s",\n  "assets": {\n' "$channel" "$version" "$commit"
  sep=""
  for asset in "${assets[@]}"; do
    hash="$(sha256sum "$dir/$asset" | cut -d' ' -f1)"
    printf '%s    "%s": "%s"' "$sep" "$asset" "$hash"
    sep=$',\n'
  done
  printf '\n  }\n}\n'
} > "$dir/feathercli-version.json"

cat "$dir/feathercli-version.json"
